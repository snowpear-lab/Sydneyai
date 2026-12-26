<?php
declare(strict_types=1);

namespace App\Controller\Admin\Api;

use App\Controller\Base\API\Manage;
use App\Interceptor\ManageSession;
use App\Interceptor\Owner;
use App\Model\Category;
use App\Model\Commodity;
use App\Model\ManageLog;
use App\Model\Shared;
use App\Service\Bind\Shared as Protocol;
use App\Service\MapleCardRequest;
use App\Service\MapleCdk;
use App\Service\MaplePass;
use App\Service\MaplePlans;
use App\Service\MapleUpgrade;
use App\Service\MapleUpgradeDraft;
use App\Service\MapleUpgradePricing;
use App\Util\Currency;
use App\Util\Date;
use App\Util\Ini;
use App\Util\Schema;
use App\Util\Str;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Annotation\Inject;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor([ManageSession::class, Owner::class], Interceptor::TYPE_API)]
class Maple extends Manage
{
    #[Inject]
    private \App\Service\Shared $shared;

    public function desk(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            throw new JSONException('请从后台的 MaplePass 卡台操作');
        }
        header('Cache-Control: no-store');
        // 框架会转义 $_POST 里的引号，JSON 只能取原始值，再由下面的格式校验和接口白名单把关。
        $raw = $this->request->unsafePost('secret_payload') ?? '';
        $input = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true, 8) : null;
        $action = $_POST['action'] ?? '';
        if (!is_array($input) || !in_array($action, ['status', 'connect', 'plans', 'publish', 'publishUpgrade', 'previewUpgrade', 'saveUpgradeDraft', 'reconcileUpgrade'], true)) {
            throw new JSONException('卡台请求格式错误，请刷新后重试');
        }
        if (in_array($action, ['connect', 'publish', 'publishUpgrade', 'saveUpgradeDraft', 'reconcileUpgrade'], true) && ($input['confirm'] ?? null) !== true) {
            throw new JSONException('请先核对并确认本次操作');
        }
        try {
            // 由服务端确定唯一授权，不接受自定义地址、协议或其他货源的 ID。
            $account = Shared::query()->where('domain', MaplePass::DOMAIN)->first();
            if ($account) {
                MaplePass::forDesk($account, in_array($action, ['publishUpgrade', 'previewUpgrade', 'saveUpgradeDraft', 'reconcileUpgrade'], true));
            }
            if ($action === 'status') {
                return $this->json(data: [
                    'account' => (int)($account?->id ?? 0), 'currency' => Currency::code(),
                ]);
            }
            if ($action === 'connect') {
                return $this->json(data: $this->connectCard($account, $input));
            }
            if (!$account || ($input['account'] ?? null) !== (int)$account->id) {
                throw new JSONException('卡台授权已变更，请刷新后再试');
            }
            return $this->json(data: match ($action) {
                'plans' => $this->plans($account),
                'publish' => $this->publish($account, $input),
                'previewUpgrade' => MapleUpgradePricing::preview($account, $input['principal'] ?? null),
                'saveUpgradeDraft' => $this->saveUpgradeDraft($account, $input),
                'publishUpgrade' => $this->publishUpgrade($account, $input),
                'reconcileUpgrade' => $this->reconcileUpgrade($input),
            });
        } catch (JSONException $e) {
            throw $e;
        } catch (\Throwable) {
            // 数据库、网络异常中可能含有请求参数。
            throw new JSONException('未能确认卡台操作结果，请刷新核对后重试');
        }
    }

    private function connectCard(?Shared $account, array $input): array
    {
        $key = is_string($input['api_key'] ?? null) ? trim($input['api_key']) : '';
        if (!preg_match('/^mp_live_[!-~]{1,248}$/D', $key)) {
            throw new JSONException('请填写以 mp_live_ 开头的 MaplePass API Key');
        }
        if (($input['account'] ?? null) !== (int)($account?->id ?? 0)) {
            throw new JSONException('卡台已连接其他授权，请刷新页面后核对');
        }
        // 先用只读请求验证权限。已有批发授权的还要确保更换后原有商品可以继续使用。
        $balance = (new MaplePass($key))->walletBalance();
        if ($account && $account->app_id !== MaplePass::CARD_ACCOUNT) {
            $result = $this->shared->connect(MaplePass::DOMAIN, 'maple', $key, Protocol::TYPE_MAPLE_PASS);
            $balance = (string)$result['balance'];
        }
        if (!is_numeric($balance) || (float)$balance < 0 || (float)$balance > 999999999999.99) {
            throw new JSONException('账户余额格式异常，请核对授权后重试');
        }
        Schema::ensureSharedAppIdLength();
        Schema::ensureSharedAppKeyLength();
        Schema::ensureSharedCurrency();
        Schema::ensureSharedFactoryBase();
        return DB::transaction(function () use ($account, $balance, $key): array {
            $source = Shared::query()->where('domain', MaplePass::DOMAIN)->lockForUpdate()->first();
            if ($source?->id !== $account?->id || $source?->app_id !== $account?->app_id
                || $source?->app_key !== $account?->app_key || $source?->type !== $account?->type) {
                throw new JSONException('卡台授权已变更，请刷新后核对');
            }
            if (!$source) {
                // 与商品、付款发码、退款及飞书共用同一关联，不要求管理员另建店铺。
                $source = new Shared();
                $source->domain = MaplePass::DOMAIN;
                $source->type = Protocol::TYPE_MAPLE_PASS;
                $source->app_id = MaplePass::CARD_ACCOUNT;
                $source->name = 'MaplePass 卡台';
                $source->currency = 'USDT';
                $source->currency_rate = '0';
                $source->factory_base = 1;
                $source->create_time = Date::current();
            }
            $source->app_key = $key;
            $source->balance = round((float)$balance, 2);
            if (!$source->save()) {
                throw new JSONException('保存授权失败，请刷新后重试');
            }
            ManageLog::log($this->getManage(), ($account ? '更新' : '连接') . " MaplePass 卡台 #{$source->id}");
            return ['account' => (int)$source->id];
        });
    }

    private function plans(Shared $account): array
    {
        $plans = MaplePlans::read($account);
        $catalog = MapleCdk::catalog($account);
        $imported = Commodity::query()->where('shared_id', $account->id)->where('shared_code', 'like', 'cdk:%')
            ->get(['id', 'shared_code', 'status', 'hide', 'price'])->keyBy('shared_code');
        foreach ($plans as &$plan) {
            foreach ($plan['regions'] as &$region) {
                $code = MapleCdk::productCode(['planId' => $plan['id'], 'checkoutCountry' => $region['code']]);
                $product = $imported->get($code);
                if ($product) {
                    $region['product'] = [
                        'id' => (int)$product->id, 'price' => number_format((float)$product->price, 2, '.', ''),
                        'listed' => $product->status === 1 && $product->hide !== 1,
                    ];
                }
                if (isset($catalog[$code])) {
                    $configured = $catalog[$code];
                    $region['configured'] = [
                        'name' => $configured['title'], 'enabled' => $configured['in_stock'] === true,
                        'maximum' => $configured['max_quantity'],
                        'cost' => number_format((float)$this->shared->item($account, $code)['factory_price'], 2, '.', ''),
                    ];
                }
            }
            unset($region);
        }
        unset($plan);
        return [
            'plans' => array_values($plans), 'categories' => $this->categories(), 'currency' => Currency::code(),
            'upgradeWallet' => $account->app_id === MaplePass::CARD_ACCOUNT,
            'upgrade' => $account->app_id === MaplePass::CARD_ACCOUNT ? MapleUpgradeDraft::state($account) : null,
        ];
    }

    /** 不让隐藏或停用的上级分类导致“上架成功，前台找不到”。 */
    private function categories(bool $lock = false): array
    {
        $query = Category::query()->where('owner', 0)->where('status', 1)->where('hide', 0)->orderBy('id');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get(['id', 'name', 'pid'])->keyBy('id');
        $categories = [];
        foreach ($rows as $category) {
            $path = [];
            $id = $category->id;
            while ($id > 0) {
                if (isset($path[$id]) || !$rows->has($id)) {
                    continue 2;
                }
                $parent = $rows->get($id);
                $path[$id] = trim(strip_tags((string)$parent->name));
                $id = (int)$parent->pid;
            }
            $categories[] = ['id' => $category->id, 'name' => implode(' / ', array_reverse($path))];
        }
        return $categories;
    }

    private function money(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $value)
            || bccomp($value, '0', 2) <= 0) {
            throw new JSONException('请填写大于零、最多两位小数的单张成本和售价');
        }
        return bcadd($value, '0', 2);
    }

    private function publish(Shared $account, array $input): array
    {
        $plan = MapleCardRequest::plan($input);
        $code = MapleCdk::productCode($plan);
        $name = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $category = $input['category'] ?? null;
        $maximum = $input['maximum'] ?? null;
        if ($name === '' || mb_strlen($name) > 128 || strip_tags($name) !== $name || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            throw new JSONException('请填写 1 至 128 个字符的纯文本商品名称');
        }
        if (!is_int($category) || $category < 1 || !is_int($maximum) || $maximum < 0 || $maximum > MapleCardRequest::MAX_CDK_BATCH) {
            throw new JSONException('请选择有效分类，单次限购量填 0 表示不限购，也可填 1 至 1000 张');
        }
        if (($input['currency'] ?? null) !== Currency::code()) {
            throw new JSONException('本站币种已变更，请刷新并重新定价');
        }
        $cost = $this->money($input['cost'] ?? null);
        $price = $this->money($input['price'] ?? null);
        if (Currency::code() === 'USDT' && bccomp($cost, MapleCdk::ISSUE_FEE_USDT, 2) <= 0) {
            throw new JSONException('单张成本应包含订阅费和制码费，请重新核对');
        }
        if (bccomp($price, $cost, 2) < 0) {
            throw new JSONException('售价低于完整成本，请重新核对');
        }
        // 刷新上游配置后才开始数据库事务。发布阶段没有任何付费请求。
        $remote = MaplePlans::read($account)[$plan['planId']] ?? null;
        if (!$remote || !$remote['direct'] || !in_array($plan['checkoutCountry'], array_column($remote['regions'], 'code'), true)) {
            throw new JSONException('该套餐或地区当前无法自动发码，请刷新后重新选择');
        }
        Schema::ensureMapleCdk();
        $product = DB::transaction(function () use ($account, $plan, $code, $category, $name, $cost, $price, $maximum): Commodity {
            $locked = Shared::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            MaplePass::forStore($locked);
            if ($locked->app_key !== $account->app_key) {
                throw new JSONException('卡台授权已更换，请刷新后重试');
            }
            if (Commodity::query()->where('shared_id', $locked->id)->where('shared_code', $code)->lockForUpdate()->first(['id'])) {
                throw new JSONException('该套餐和地区已入库，请到商品管理查看或修改');
            }
            if (!in_array($category, array_column($this->categories(true), 'id'), true)) {
                throw new JSONException('分类已隐藏、停用或不存在，请刷新并重新选择');
            }
            $configured = MapleCdk::catalog($locked)[$code] ?? null;
            if (!$configured) {
                MapleCdk::addLocalProduct($locked, $plan, $name, $cost, $maximum);
            }
            $item = $this->shared->item($locked, $code);
            if (!$item['is_active'] || $maximum !== $item['maximum'] || number_format((float)$item['factory_price'], 2, '.', '') !== $cost) {
                throw new JSONException('套餐已停用或成本与限购已变更，请刷新后核对');
            }
            $product = new Commodity();
            $product->forceFill([
                'category_id' => $category, 'owner' => 0, 'name' => $name,
                'description' => '付款后在订单中查看兑换码和兑换链接，请按兑换页面提示操作。',
                'cover' => '/favicon.ico', 'status' => 1, 'hide' => 0, 'create_time' => Date::current(),
                'code' => strtoupper(Str::generateRandStr(16)), 'delivery_way' => 1, 'api_status' => 0,
                'shared_id' => $locked->id, 'shared_code' => $code, 'shared_premium_type' => 0,
                'shared_premium' => bcsub($price, $cost, 2), 'factory_price' => $cost,
                'price' => $price, 'user_price' => $price, 'minimum' => 1, 'maximum' => $maximum,
                'inventory_hidden' => 1, 'stock' => $item['stock'], 'widget' => $item['widget'],
                'config' => Ini::toConfig($item['config']),
            ]);
            if (!$product->save()) {
                throw new JSONException('商品保存失败，请刷新后重试');
            }
            ManageLog::log($this->getManage(), "MaplePass 卡台上架商品 #{$product->id} {$code}");
            return $product;
        });
        $ids = [(int)$product->id];
        $action = 'create';
        $before = null;
        hook(\App\Consts\Hook::COMMODITY_CHANGE_AFTER, $ids, $action, $before);
        return ['id' => (int)$product->id, 'price' => $price, 'listed' => true];
    }

    private function publishUpgrade(Shared $account, array $input): array
    {
        $trial = $input['trial'] ?? null;
        $cardId = $input['cardId'] ?? '';
        if (!is_string($input['mode'] ?? null) || !is_string($cardId) || ($trial !== null && !is_int($trial))) {
            throw new JSONException('请刷新后重新选择开放范围');
        }
        $result = MapleUpgradeDraft::mode($account, $input['mode'], $trial, $cardId, ($input['acceptRisk'] ?? false) === true);
        $scope = match ($result['mode']) {
            'open' => '对所有买家开放',
            'trial' => "仅对测试会员 {$trial} 开放",
            default => '关闭',
        };
        ManageLog::log($this->getManage(), "MaplePass 会员升级商品 #{$result['id']} {$scope}");
        $ids = [$result['id']];
        $action = 'update';
        $before = null;
        hook(\App\Consts\Hook::COMMODITY_CHANGE_AFTER, $ids, $action, $before);
        return MapleUpgradeDraft::state($account->refresh());
    }

    private function reconcileUpgrade(array $input): array
    {
        $tradeNo = $input['tradeNo'] ?? null;
        $taskId = ($input['taskId'] ?? '') === '' ? null : $input['taskId'];
        $notSubmitted = ($input['notSubmitted'] ?? false) === true;
        if (!is_string($tradeNo) || !preg_match('/^\d{1,64}$/D', $tradeNo)
            || ($taskId !== null && (!is_string($taskId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $taskId)))
            || ($taskId !== null && $notSubmitted)) {
            throw new JSONException('请填写正确的订单号，任务编号和「确认未提交」只能选一项');
        }
        $result = MapleUpgrade::reconcile($tradeNo, $taskId, $notSubmitted);
        ManageLog::log($this->getManage(), "MaplePass 核对会员升级订单 {$tradeNo}" . ($notSubmitted ? '，确认卡台无任务' : ''));
        return $result;
    }

    private function saveUpgradeDraft(Shared $account, array $input): array
    {
        if (($input['currency'] ?? null) !== Currency::code() || ($input['pricing'] ?? null) !== 'regional_10'
            || ($input['autoRechargeCapUsd'] ?? null) !== MapleUpgrade::MAX_AUTO_RECHARGE_USD) {
            throw new JSONException('请刷新后核对币种、总成本加价 10% 和单笔 600 美元上限');
        }
        $result = MapleUpgradeDraft::save($account);
        if ($result['created']) {
            ManageLog::log($this->getManage(), "MaplePass 保存未上架的升级商品草稿 #{$result['id']}");
        }
        return $result;
    }
}
