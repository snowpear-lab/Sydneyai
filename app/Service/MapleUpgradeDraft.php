<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Category;
use App\Model\Commodity;
use App\Model\Shared;
use App\Model\User;
use App\Util\Date;
use App\Util\RequestLogCrypto;
use App\Util\Schema;
use App\Util\Str;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

/** 一个主站分类、一个商品。保存草稿和切换开放状态都不创建订单，也不触发卡台资金操作。 */
final class MapleUpgradeDraft
{
    public const NAME = 'ChatGPT 会员升级';

    public static function save(Shared $account): array
    {
        MaplePass::forDesk($account, true);
        MapleUpgradePricing::factor($account);
        $settings = MapleUpgrade::draftSettings();
        $plan = MaplePlans::read($account)[$settings['planId']] ?? null;
        if (empty($plan['regions']) || $plan['direct']) {
            throw new JSONException('卡台当前没有可用的会员升级套餐或地区');
        }
        $code = MapleUpgrade::productCode($settings['planId'], $settings['checkoutCountry'], $settings['targetPlan']);
        Schema::ensureMapleUpgradeProduct();
        return DB::transaction(static function () use ($account, $settings, $code): array {
            $locked = Shared::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            MaplePass::forDesk($locked, true);
            if ($locked->app_key !== $account->app_key || $locked->currency_rate !== $account->currency_rate) {
                throw new JSONException('卡台授权或汇率已变更，请刷新后核对');
            }

            $items = Commodity::query()->where('owner', 0)->where('shared_id', $locked->id)
                ->where('shared_code', 'like', MapleUpgrade::PREFIX . '%')->lockForUpdate()->get();
            $categories = Category::query()->where('owner', 0)->where('name', self::NAME)
                ->whereNull('pid')->lockForUpdate()->get();
            $category = $categories->first();
            if ($categories->count() > 1 || ($category && ((int)$category->status !== 0 || (int)$category->hide !== 1))) {
                throw new JSONException('已存在同名分类，请核对分类状态。未修改现有分类或商品');
            }
            if ($item = $items->first()) {
                if ($items->count() !== 1 || !$category || (int)$item->category_id !== (int)$category->id
                    || $item->shared_code !== $code || (int)$item->status !== 0 || (int)$item->hide !== 1
                    || (int)$item->stock !== 0
                    // 早期草稿记录的是旧加价标记。售价始终按当前比例计算，不影响草稿。
                    || array_replace(MapleUpgrade::config($item), ['pricing' => $settings['pricing']]) !== $settings) {
                    throw new JSONException('已有升级商品，请到商品管理核对。未覆盖原商品');
                }
                return self::receipt($item, false);
            }
            if (!$category) {
                $category = new Category();
                $category->forceFill([
                    'owner' => 0, 'name' => self::NAME, 'status' => 0, 'hide' => 1,
                    'pid' => null, 'create_time' => Date::current(),
                ]);
                if (!$category->save()) {
                    throw new JSONException('升级分类保存失败，请刷新后重试');
                }
            }
            $item = new Commodity();
            $item->forceFill([
                'category_id' => $category->id, 'owner' => 0, 'name' => self::NAME,
                'description' => MapleUpgrade::UNAVAILABLE,
                'cover' => '/favicon.ico', 'status' => 0, 'hide' => 1, 'create_time' => Date::current(),
                'code' => strtoupper(Str::generateRandStr(16)), 'delivery_way' => 1, 'api_status' => 0,
                'shared_id' => $locked->id, 'shared_code' => $code, 'shared_premium_type' => 0,
                'shared_premium' => 0, 'factory_price' => 0, 'price' => 0, 'user_price' => 0,
                'minimum' => 1, 'maximum' => 1, 'coupon' => 0, 'inventory_hidden' => 1, 'stock' => 0,
                'widget' => '[]', 'shared_sync' => 0, 'shared_amount_sync' => 0, 'shared_config_sync' => 0,
                'maple_upgrade' => json_encode($settings, JSON_THROW_ON_ERROR),
            ]);
            if (!$item->save()) {
                throw new JSONException('升级商品草稿保存失败，请刷新后重试');
            }
            return self::receipt($item, true);
        });
    }

    /** 当前升级商品的开放状态，没有商品时返回 null。 */
    public static function state(Shared $account): ?array
    {
        if (!Schema::hasMapleUpgradeColumn()) {
            return null;
        }
        $items = self::items($account)->get();
        if ($items->count() !== 1) {
            return null;
        }
        $item = $items->first();
        $item->setRelation('shared', $account);
        try {
            $settings = MapleUpgrade::config($item);
        } catch (JSONException) {
            // 配置损坏时买家端已按未开放处理，不影响卡台其他套餐的读取。
            return null;
        }
        $mode = (int)$item->status !== 1 ? 'closed'
            : (($settings['draft'] ?? false) === false ? 'open' : (isset($settings['trial']) ? 'trial' : 'closed'));
        return [
            'id' => (int)$item->id, 'mode' => $mode, 'trial' => $settings['trial'] ?? null,
            'cardId' => $settings['cardId'] ?? '', 'verified' => self::verified($item),
        ];
    }

    /**
     * closed 关闭，trial 只对一个会员开放，open 对所有买家开放。
     * 还没有真实订单升级成功时，对所有买家开放需要商家明确确认风险。
     */
    public static function mode(Shared $account, string $mode, ?int $trial, string $cardId, bool $acceptRisk = false): array
    {
        if (!in_array($mode, ['closed', 'trial', 'open'], true)) {
            throw new JSONException('请选择开放范围');
        }
        $cardId = trim($cardId) === '' ? null : MapleUpgrade::cardId(trim($cardId));
        if ($mode === 'trial' && (!$trial || !User::query()->whereKey($trial)->where('status', 1)->exists())) {
            throw new JSONException('请填写有效的测试会员 ID');
        }
        if ($mode !== 'closed') {
            MaplePass::forDesk($account, true);
            MapleUpgradePricing::factor($account);
            if (!RequestLogCrypto::available()) {
                throw new JSONException('加密密钥不可用，无法安全处理买家授权。请先到「安全设置」保存一次，系统会自动生成密钥');
            }
        }
        Schema::ensureMapleUpgrade();
        $item = DB::transaction(static function () use ($account, $mode, $trial, $cardId, $acceptRisk): Commodity {
            $locked = Shared::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $items = self::items($locked)->lockForUpdate()->get();
            if ($items->count() !== 1) {
                throw new JSONException($items->isEmpty() ? '请先保存升级草稿' : '存在多个升级商品，请到商品管理核对');
            }
            $item = $items->first();
            $item->setRelation('shared', $locked);
            $settings = MapleUpgrade::config($item);
            unset($settings['trial'], $settings['cardId']);
            $settings['draft'] = $mode !== 'open';
            if ($mode === 'trial') {
                $settings['trial'] = $trial;
            }
            if ($cardId !== null) {
                $settings['cardId'] = $cardId;
            }
            if ($mode === 'open' && !$acceptRisk && !self::verified($item)) {
                throw new JSONException('还没有真实升级成功的订单，请先测试一单，或确认风险后再对所有买家开放');
            }
            $item->maple_upgrade = json_encode($settings, JSON_THROW_ON_ERROR);
            // 关闭和测试只控制能否购买。已公开展示的介绍页继续显示「暂未开放」。
            if ($mode !== 'closed') {
                $item->status = 1;
            }
            if ($mode === 'open') {
                $item->hide = 0;
            }
            $item->save();
            // 只显示自动创建的升级分类。商家改用其他分类时不改动分类状态。
            if ($mode === 'open') {
                Category::query()->whereKey($item->category_id)->where('owner', 0)->where('name', self::NAME)
                    ->update(['status' => 1, 'hide' => 0]);
            }
            return $item;
        });
        return ['id' => (int)$item->id, 'mode' => $mode];
    }

    private static function items(Shared $account): \Illuminate\Database\Eloquent\Builder
    {
        return Commodity::query()->where('owner', 0)->where('shared_id', $account->id)
            ->where('shared_code', 'like', MapleUpgrade::PREFIX . '%');
    }

    private static function verified(Commodity $item): bool
    {
        return DB::schema()->hasTable('maple_upgrade_issue')
            && DB::table('maple_upgrade_issue')->where('shared_id', $item->shared_id)->where('product', $item->shared_code)
                ->where('result', json_encode(['status' => 'succeeded']))->exists();
    }

    private static function receipt(Commodity $item, bool $created): array
    {
        return [
            'id' => (int)$item->id, 'category' => (int)$item->category_id,
            'created' => $created, 'listed' => false,
        ];
    }
}
