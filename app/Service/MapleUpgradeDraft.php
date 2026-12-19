<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Category;
use App\Model\Commodity;
use App\Model\Shared;
use App\Util\Date;
use App\Util\Schema;
use App\Util\Str;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

/** 一个主站分类、一个隐藏商品。保存草稿不创建订单、不触发上架或卡台资金操作。 */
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
                    || (int)$item->stock !== 0 || MapleUpgrade::config($item) !== $settings) {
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

    private static function receipt(Commodity $item, bool $created): array
    {
        return [
            'id' => (int)$item->id, 'category' => (int)$item->category_id,
            'created' => $created, 'listed' => false,
        ];
    }
}
