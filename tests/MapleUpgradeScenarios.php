<?php
declare(strict_types=1);

// Loaded by MaplePassTest.php with an isolated SQLite database, temporary runtime and fake HTTP transport.
namespace App\Pay\Fixture\Impl {
    final class Pay extends \App\Pay\Base implements \App\Pay\Pay
    {
        public function trade(): \App\Entity\PayEntity
        {
            $entity = new \App\Entity\PayEntity();
            $entity->setType(self::TYPE_REDIRECT);
            $entity->setUrl('https://gateway.invalid/checkout');
            return $entity;
        }
    }
}

namespace {
    use App\Model\Commodity;
    use App\Model\Order;
    use App\Service\MapleUpgrade;
    use App\Service\MapleUpgradePricing;
    use App\Service\MapleUpgradeQuote;
    use App\Util\Context;
    use App\Util\Http;
    use App\Util\RequestLogCrypto;
    use Illuminate\Database\Capsule\Manager as DB;
    use Kernel\Util\Session;

    session_save_path(BASE_PATH);
    RequestLogCrypto::generate();
    foreach (['coupon int', 'shared_sync int', 'only_user int', 'purchase_count int', 'password_status int',
        'level_price text', 'level_disable int', 'seckill_status int', 'seckill_start_time text', 'seckill_end_time text',
        'sort int', 'recommend int'] as $column) {
        $connection->statement('ALTER TABLE fixture_commodity ADD COLUMN ' . $column);
    }
    $connection->statement('ALTER TABLE fixture_user ADD COLUMN username text');
    $connection->statement('ALTER TABLE fixture_user ADD COLUMN avatar text');
    $connection->statement('CREATE TABLE fixture_business_level(id integer primary key, name text, price real)');
    $connection->statement('ALTER TABLE fixture_category ADD COLUMN create_time text');
    $connection->statement('ALTER TABLE fixture_category ADD COLUMN sort int');
    $connection->statement('ALTER TABLE fixture_category ADD COLUMN icon text');
    $connection->statement('ALTER TABLE fixture_order ADD COLUMN pay_cost real');
    $connection->statement('ALTER TABLE fixture_order ADD COLUMN pay_url text');
    $connection->statement('ALTER TABLE fixture_pay ADD COLUMN cost real default 0');
    $connection->statement('ALTER TABLE fixture_pay ADD COLUMN cost_type int default 0');
    \Kernel\Util\Lang::reset('zh-cn');
    $api = new \App\Controller\User\Api\Index();
    (new \ReflectionProperty($shop, 'order'))->setValue($shop, $orders);
    (new \ReflectionProperty($api, 'shop'))->setValue($api, $shop);
    (new \ReflectionProperty($api, 'order'))->setValue($api, $orders);
    $query = $_GET;
    $_GET = ['keywords' => $directItem->name, 'categoryId' => 0, 'page' => 1, 'limit' => 0];
    check(!DB::schema()->hasColumn('commodity', 'maple_upgrade'), 'Expected a pre-upgrade catalog');
    $ordinary = $api->commodity()['data'];
    check(count($ordinary) === 1 && !isset($ordinary[0]['maple_upgrade'])
        && !isset($api->commodityDetail($directItem->id)['data']['maple_upgrade'])
        && !DB::schema()->hasColumn('commodity', 'maple_upgrade'), 'Browsing changed the pre-upgrade catalog');
    $_GET = $query;
    $direct->currency_rate = '7';
    $direct->save();
    $plans = [
        'currency' => 'USDT', 'serviceFeeUsdt' => '0.10',
        'plans' => [['id' => 'subscription-upgrade', 'taskType' => 'upgrade', 'productType' => 'subscription']],
        'planRegions' => ['subscription-upgrade' => [['code' => 'PH'], ['code' => 'US'], ['code' => 'JP', 'enabled' => false]]],
        'planLocalPrices' => ['pro5x-monthly' => ['PH' => ['amount' => '5000', 'currency' => 'PHP']]],
        'planPrices' => ['pro5x-monthly' => ['PH' => '76.15']],
        'upgradePaths' => [
            ['id' => 'go_to_plus', 'sourcePlan' => 'go', 'targetPlan' => 'plus'],
            ['id' => 'plus_to_pro5x', 'sourcePlan' => 'plus', 'targetPlan' => 'pro5x'],
            ['id' => 'plus_to_pro20x', 'sourcePlan' => 'plus', 'targetPlan' => 'pro20x'],
        ],
    ];
    $fees = ['currency' => 'USDT', 'openFeeUsdt' => '0.50', 'cardRechargeFeeRate' => '0'];
    $offer = ['account' => $direct->id, 'confirm' => true, 'pricing' => 'regional_20',
        'currency' => 'CNY', 'autoRechargeCapUsd' => '600.00'];
    $before = count(Http::$requests);
    rejects(fn() => $call('publishUpgrade', $offer), '暂未开放');
    $wrongPlan = ['planId' => 'subscription-upgrade', 'checkoutCountry' => 'PH', 'quantity' => 1];
    rejects(fn() => $call('publish', $wrongPlan + $offer), '发码');
    rejects(fn() => \App\Service\MapleCardRequest::build('createCdks', $wrongPlan), '发码');
    rejects(fn() => \App\Service\MapleCardRequest::build('upgrade', $wrongPlan), '暂未开放');
    rejects(fn() => \App\Service\MapleUpgradeTask::read(['job' => ['id' => 'wrong', 'status' => 'succeeded']], 'original'), '编号');
    rejects(fn() => \App\Service\MapleUpgradeTask::read(['status' => 'succeeded'], 'original'), '编号');
    rejects(fn() => $call('saveUpgradeDraft', ['autoRechargeCapUsd' => '600.01'] + $offer), '上限');
    rejects(fn() => $call('saveUpgradeDraft', ['pricing' => 'fixed'] + $offer), '20%');
    rejects(fn() => $call('saveUpgradeDraft', ['confirm' => false] + $offer), '确认');
    rejects(fn() => MapleUpgrade::autoRechargeCap('600.01'), '上限');
    check(MapleUpgrade::manualCardAmount('1000') === '1000.00', 'Manual card limit changed');
    rejects(fn() => MapleUpgrade::manualCardAmount('1000.01'), '上限');
    foreach (['0', '-1', '1e2', '1.0000001', '600.000001', [], null] as $bad) {
        rejects(fn() => $call('previewUpgrade', ['account' => $direct->id, 'principal' => $bad]));
    }
    check(count(Http::$requests) === $before, 'Invalid amount or retired action made a request');
    $preview = static function ($principal) use ($call, $direct, $plans, $fees) {
        Http::$responses[] = ['data' => $plans];
        Http::$responses[] = ['data' => ['wallet' => $fees + ['balanceUsdt' => 'private-fixture']]];
        return $call('previewUpgrade', ['account' => $direct->id, 'principal' => $principal]);
    };
    $estimate = $preview('10');
    check($estimate['base'] === '89.04' && $estimate['cost'] === '74.20' && $estimate['factor'] === '7.000000'
        && !str_contains(json_encode($estimate), 'private-fixture') && !isset($estimate['token']), 'Preview or data minimization error');
    $direct->currency_rate = '6.7';
    $direct->save();
    $estimate = $preview('10.00');
    check($estimate['base'] === '85.22' && $estimate['cost'] === '71.02'
        && $estimate['openingFee'] === '0.50' && $estimate['serviceFee'] === '0.10',
        'Upgrade preview should use the USDT wallet fees at 6.7');
    $direct->currency_rate = '7';
    $direct->save();
    check($preview('600')['base'] === '5045.04', 'Exact cap was rejected');
    check($preview('10.006548')['base'] === '89.10', 'Markup truncated before conversion');
    check(!DB::schema()->hasTable('maple_upgrade_quote'), 'Preview created payable storage');
    Http::$responses[] = ['planRegions' => []] + $plans;
    rejects(fn() => $call('saveUpgradeDraft', $offer), '地区');
    $connection->statement("CREATE TRIGGER fixture_stop_item BEFORE INSERT ON fixture_commodity
        WHEN NEW.shared_code LIKE 'upgrade:%' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
    Http::$responses[] = $plans;
    rejects(fn() => $call('saveUpgradeDraft', $offer), '未能确认');
    check(!DB::table('category')->where('name', 'ChatGPT 会员升级')->exists(), 'Category escaped rollback');
    $connection->statement('DROP TRIGGER fixture_stop_item');
    Http::$responses[] = $plans;
    $draft = $call('saveUpgradeDraft', $offer);
    $upgradeItem = Commodity::with('shared')->findOrFail($draft['id']);
    $category = DB::table('category')->where('id', $draft['category'])->first();
    check(!$draft['listed'] && $draft['created'] && $upgradeItem->status === 0 && (int)$upgradeItem->hide === 1
        && $upgradeItem->maximum === 1 && $upgradeItem->widget === '[]' && (int)$upgradeItem->stock === 0
        && (int)$category->hide === 1 && (int)$category->status === 0 && $category->name === 'ChatGPT 会员升级'
        && $upgradeItem->shared_code === 'upgrade:subscription-upgrade:AUTO:AUTO'
        && MapleUpgrade::config($upgradeItem) === MapleUpgrade::draftSettings(), 'Draft isolation');
    Http::$responses[] = $plans;
    check($call('saveUpgradeDraft', $offer) === array_replace($draft, ['created' => false])
        && DB::table('category')->where('name', 'ChatGPT 会员升级')->count() === 1
        && DB::table('commodity')->where('shared_code', 'like', 'upgrade:%')->count() === 1, 'Draft duplicated');
    foreach (array_slice(Http::$requests, $before) as [$req, , , $level]) {
        check($req->getMethod() === 'GET' && !$level && preg_match('#/(upgrades/config|cards/wallet)$#D', $req->getUri()->getPath()),
            'Draft or preview sent a chargeable request or held a lock');
    }
    $before = count(Http::$requests);
    $map = ['item_id' => $upgradeItem->id, 'request_no' => ''] + $checkout;
    $accountData = ['country' => 'PH', 'source' => 'plus'];
    $billing = ['billingCountry' => 'ph', 'currentPlan' => 'plus', 'email' => 'private-fixture'];
    $priceData = ['amount' => '640', 'currency' => 'PHP', 'amountUsd' => '10.00', 'billingCountry' => 'PH',
        'sourcePlan' => 'plus', 'targetPlan' => 'pro5x', 'upgradePath' => 'plus_to_pro5x', 'reference' => 'private-fixture'];
    rejects(fn() => $orders->trade($buyer, null, $map));
    $upgradeItem->status = 1;
    $upgradeItem->save();
    rejects(fn() => $orders->trade($buyer, null, $map), '暂未开放');
    rejects(fn() => MapleUpgradeQuote::prepare($upgradeItem, 1, $billing, 'pro5x', $priceData, $plans, $fees, time() + 300), '暂未开放');
    check($stores->getItemStock($upgradeItem, $direct, $upgradeItem->shared_code) === '0'
        && !$stores->inventoryState($direct, $upgradeItem, 0, 1, '') && $stores->inventory($direct, $upgradeItem)['stock'] === 0,
        'Draft incorrectly available after status toggle');
    check(count(Http::$requests) === $before, 'Draft called upstream');
    Http::$responses[] = $plans;
    rejects(fn() => $call('saveUpgradeDraft', $offer), '未覆盖');
    check($upgradeItem->refresh()->status === 1, 'Existing item was overwritten');

    // A listed draft has a public introduction but remains ineligible for checkout.
    $request = new class($upgradeItem->id) extends \Kernel\Context\Abstract\Request {
        public function __construct(int $id) { $this->post = ['item_id' => $id]; }
        public function post(?string $key = null, int $flags = 0): mixed { return $this->post[$key] ?? null; }
    };
    (new \ReflectionProperty($api, 'request'))->setValue($api, $request);
    $before = count(Http::$requests);
    $beforeOrders = Order::count();
    $public = $api->commodityDetail($upgradeItem->id)['data'];
    check($public['maple_upgrade'] === true && $public['stock_state'] === 0 && $public['description'] === ''
        && $public['widget'] === [] && !isset($public['shared_code']) && !isset($public['shared_id']), 'Draft display state');
    check($public['stock'] === '暂未开放', 'Hidden upgrade stock displayed as ' . $public['stock']);
    $connection->beginTransaction();
    $listing = DB::table('commodity')->where('id', $upgradeItem->id);
    $query = $_GET;
    $_GET = ['keywords' => $upgradeItem->name, 'categoryId' => 0, 'page' => 1, 'limit' => 0];
    check($api->commodity()['data'] === [], 'Hidden draft leaked into search');
    $listing->update(['category_id' => 1, 'hide' => 0, 'cover' => '/covers/upgrade.png',
        'description' => '<p>原账号补差升级</p><strong>30 天订阅质保</strong>'
        . '<a href="https://example.invalid/">详情</a><iframe src="https://example.invalid/"></iframe>',
        'widget' => '[{"name":"authSessionJson","type":"textarea","value":"private-fixture"}]']);
    $cards = $api->commodity()['data'];
    check(count($cards) === 1 && $cards[0]['maple_upgrade'] === true && $cards[0]['stock_state'] === 0
        && $cards[0]['cover'] === '/covers/upgrade.png' && !isset($cards[0]['shared_code']), 'Missing storefront upgrade marker');
    $public = $api->commodityDetail($upgradeItem->id)['data'];
    check($public['cover'] === '/covers/upgrade.png' && str_contains($public['description'], '<p>原账号补差升级</p>')
        && str_contains($public['description'], '<strong>30 天订阅质保</strong>')
        && !str_contains($public['description'], 'example.invalid') && !str_contains(json_encode($public), 'private-fixture')
        && $public['widget'] === [] && $public['stock_state'] === 0, 'Upgrade content or legacy fields in public detail');
    $listing->update(['description' => "原账号升级\n\n请勿向他人提供登录会话或访问令牌。"]);
    $plain = $api->commodityDetail($upgradeItem->id)['data']['description'];
    check(substr_count($plain, '<br') === 2 && str_contains($plain, '请勿向他人提供登录会话或访问令牌。'), 'Plain introduction format');
    $copy = $upgradeItem->name . "\r\n\r\n原账号补差升级\r\n30 天订阅质保";
    $listing->update(['description' => $copy]);
    $plain = $api->commodityDetail($upgradeItem->id)['data']['description'];
    check(!str_contains($plain, $upgradeItem->name) && str_contains($plain, '原账号补差升级')
        && substr_count($plain, '<br') === 1 && (clone $listing)->value('description') === $copy, 'Duplicate heading in pasted copy');
    $listing->update(['description' => $upgradeItem->name . "说明\n30 天订阅质保"]);
    check(str_contains($api->commodityDetail($upgradeItem->id)['data']['description'], '会员升级说明'), 'Different heading removed');
    foreach (['付款后提交 MaplePass 会员升级任务。下单时请填写本人已授权的 authSessionJson。',
        '检测账号账单地区后选择可升级的套餐，确认报价并付款。升级结果可在订单中查看，完成后关闭自动续费。',
        '<a href="https://example.invalid/api/auth/session">请点击获取授权</a>',
        '<p>填写 auth<b>Session</b>Json</p>', '<p>提交</p><textarea>private-fixture</textarea>'] as $obsolete) {
        $listing->update(['description' => $obsolete]);
        check($api->commodityDetail($upgradeItem->id)['data']['description'] === '', 'Obsolete purchase instructions');
    }
    // Old stock snapshots, manual stock and a changed supplier must not enable a display-only item.
    $hash = $shop->getSharedStockHash($upgradeItem->id);
    $cache = json_encode([$hash => 6, '_updated_' . $hash => date('Y-m-d H:i:s')]);
    $listing->update(['name' => '<b>ChatGPT 会员升级</b>', 'stock' => 8, 'shared_stock' => $cache]);
    $otherSource = DB::table('shared')->insertGetId(['type' => 1]);
    foreach ([
        ['shared_id' => $direct->id, 'shared_code' => $upgradeItem->shared_code],
        ['shared_id' => 0, 'shared_code' => ''],
        ['shared_id' => $otherSource, 'shared_code' => 'other', 'shared_sync' => 1],
        ['shared_id' => $direct->id, 'shared_code' => $upgradeItem->shared_code, 'maple_upgrade' => null],
    ] as $change) {
        $listing->update($change);
        $card = $api->commodity()['data'][0];
        $detail = $api->commodityDetail($upgradeItem->id)['data'];
        foreach ([$card, $detail, $api->stock()['data']] as $state) {
            check(($state['maple_upgrade'] ?? null) === true && $state['stock_state'] === 0 && $state['stock'] === '暂未开放'
                && !isset($state['shared']) && !str_contains(json_encode($state), 'private-fixture'), 'Inconsistent upgrade status');
        }
        check($card['name'] === $detail['name'] && $detail['name'] === 'ChatGPT 会员升级'
            && $card['merchant_display_prices'] === [] && $detail['merchant_display_prices'] === []
            && $detail['widget'] === [] && $detail['description'] === '', 'Upgrade title or legacy controls');
        rejects(fn() => $orders->valuation($upgradeItem->id), '报价');
        rejects(fn() => $orders->trade($buyer, null, $map));
    }
    $listing->update(['inventory_hidden' => 0]);
    foreach ([$api->commodity()['data'][0], $api->commodityDetail($upgradeItem->id)['data'], $api->stock()['data']] as $state) {
        check($state['stock_state'] === 0 && (string)$state['stock'] === '0', 'Visible stock should be zero');
    }
    $saved = (clone $listing)->first(['shared_stock', 'stock']);
    check($saved->shared_stock === $cache && (int)$saved->stock === 8, 'Display changed saved stock');
    // Other suppliers can reuse the same code prefix for ordinary goods.
    $listing->update(['shared_id' => $otherSource, 'shared_sync' => 0, 'inventory_hidden' => 1,
        'stock' => 0, 'shared_stock' => null, 'widget' => '[]',
        'description' => '普通商品', 'price' => 25]);
    foreach ([$api->commodity()['data'][0], $api->commodityDetail($upgradeItem->id)['data']] as $state) {
        check(!isset($state['maple_upgrade']) && !isset($state['shared']) && $state['stock'] === '已售罄'
            && $state['stock_state'] === 0 && $state['price'] == 25, 'Unrelated product with the same prefix');
    }
    // A CDK code alone must not change an unrelated supplier's quantity-based stock.
    $listing->update(['shared_code' => $directItem->shared_code, 'stock' => 1]);
    foreach ([$api->commodity()['data'][0], $api->commodityDetail($upgradeItem->id)['data']] as $state) {
        check($state['stock_state'] === 1 && $state['stock'] === '即将售罄', 'Non-Maple stock changed');
    }
    $listing->update(['shared_id' => $direct->id, 'stock' => 0, 'maximum' => 0, 'shared_stock' => $cache]);
    $catalog = \App\Service\MapleCdk::catalog($direct);
    $code = $directItem->shared_code;
    foreach ([
        [true, 0, 1, 3, '库存充足'],
        [false, 0, 1, 0, '已售罄'],
        [true, 1, 0, 3, '库存充足'],
        [false, 100, 1, 0, '已售罄'],
        [true, 5, 1, 3, '库存充足'],
        [false, 1, 0, 0, 0],
        [null, 1, 1, -1, '库存待确认'],
    ] as [$enabled, $cap, $hidden, $expected, $label]) {
        $catalog[$code]['in_stock'] = $enabled;
        $catalog[$code]['max_quantity'] = $cap;
        DB::table('shared')->where('id', $direct->id)->update(['maple_catalog' => json_encode($catalog)]);
        $listing->update(['inventory_hidden' => $hidden]);
        $_GET['limit'] = $hidden ? 10 : 0;
        foreach ([$api->commodity()['data'][0], $api->commodityDetail($upgradeItem->id)['data'], $api->stock()['data']] as $state) {
            check($state['stock_state'] === $expected && $state['stock'] === $label,
                'CDK storefront does not follow the plan switch');
            check(!array_intersect(['shared', 'shared_code', 'shared_id', 'maple_catalog'], array_keys($state)),
                'CDK source leaked in stock response');
        }
    }
    $saved = (clone $listing)->first(['shared_stock', 'stock', 'maximum']);
    check($saved->shared_stock === $cache && (int)$saved->stock === 0 && (int)$saved->maximum === 0,
        'Reading CDK status changed stock, cache or quantity limits');
    DB::table('shared')->where('id', $direct->id)->update(['maple_catalog' => $direct->maple_catalog]);
    echo "CDK plan stock, stale cache, hidden stock and unrelated supplier checks passed.\n";
    $_GET = $query;
    $normal = $api->commodityDetail($directItem->id)['data'];
    check(empty($normal['maple_upgrade']) && $normal['price'] > 0, 'Ordinary subscription marked as upgrade');
    check(count(Http::$requests) === $before, 'Reading a product contacted the card provider');
    check(Order::count() === $beforeOrders, 'Browsing created an order');
    $connection->rollBack();
    echo "Read-only upgrade detail, legacy descriptions and ordinary subscription checks passed.\n";

    // Server-verified numeric fixtures are isolated to this SQLite database. No public route can mint a quote.
    $upgradeItem->maple_upgrade = json_encode(['draft' => false] + MapleUpgrade::draftSettings());
    $upgradeItem->stock = 1;
    $upgradeItem->hide = 0;
    $upgradeItem->save();
    check($stores->getItemStock($upgradeItem, $direct, $upgradeItem->shared_code) === '1'
        && !$stores->inventoryState($direct, $upgradeItem, 0, 2, '') && !$stores->syncRemoteItem($upgradeItem), 'Upgrade stock');
    rejects(fn() => $orders->valuation($upgradeItem), '报价');
    rejects(fn() => $stores->getValuation($upgradeItem, $direct, $upgradeItem->shared_code, 1), '报价');
    $calculate = static fn($price, $account, $wallet) => MapleUpgradePricing::calculate($upgradeItem, $account, 'pro5x', $price, $plans, $wallet);
    $p = $calculate($priceData, $accountData, $fees);
    check($p['base'] === '89.04' && $p['cost'] === '74.20', 'Markup must include service and opening reserve');
    check($calculate(['amountUsd' => '12.44'] + $priceData, $accountData, ['cardRechargeFeeRate' => '0.012345'] + $fees)['cost'] === '92.36',
        'Recharge fee truncated early');
    check($calculate($priceData, $accountData, ['openFeeUsdt' => '0.60'] + $fees)['base'] === '89.88', 'Wallet fee not refreshed');
    rejects(fn() => $calculate($priceData, $accountData, ['openFeeUsdt' => null] + $fees), '费用');
    rejects(fn() => $calculate($priceData, $accountData, ['cardRechargeFeeRate' => '1'] + $fees), '费率');
    rejects(fn() => $calculate($priceData, $accountData, ['currency' => 'CNY'] + $fees), '结算币种');
    foreach (['billingCountry', 'sourcePlan', 'targetPlan', 'upgradePath'] as $field) {
        $incomplete = $priceData;
        unset($incomplete[$field]);
        rejects(fn() => $calculate($incomplete, $accountData, $fees), '不一致');
    }
    rejects(fn() => $calculate(['country' => 'US'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['currency' => 'EUR'] + $priceData, $accountData, $fees), '币种');
    rejects(fn() => $calculate(['amountUsdt' => '11'] + $priceData, $accountData, $fees), '金额不一致');
    rejects(fn() => $calculate(['currency' => 'USD'] + $priceData, $accountData, $fees), '金额不一致');
    rejects(fn() => $calculate(array_diff_key($priceData, ['amountUsd' => true]), $accountData, $fees), '结算金额');
    rejects(fn() => $calculate(['amountUsd' => '600.01'] + $priceData, $accountData, $fees), '自动充值');
    rejects(fn() => $calculate(['checkoutCountry' => 'US'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['targetPlan' => 'plus'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate($priceData, ['country' => 'JP'] + $accountData, $fees), '地区');
    // 旧升级商品没有 openingReserve 字段，也要使用卡台实时开卡费。
    $legacy = clone $upgradeItem;
    $legacy->setRelation('shared', clone $upgradeItem->shared);
    $legacy->shared->currency_rate = '6.7';
    $settings = MapleUpgrade::config($legacy);
    unset($settings['openingReserve']);
    $legacy->maple_upgrade = json_encode($settings, JSON_THROW_ON_ERROR);
    $legacyPrice = static fn($fee) => MapleUpgradePricing::calculate($legacy, $accountData, 'pro5x', $priceData, $plans, ['openFeeUsdt' => $fee] + $fees);
    $estimate = $legacyPrice('0.50');
    check($estimate['openingFee'] === '0.50' && $estimate['cost'] === '71.02' && $estimate['base'] === '85.22',
        'Legacy upgrades must use the wallet opening fee');
    check($legacyPrice('0.60')['base'] === '86.03', 'Legacy upgrade ignored a change to the wallet fee');
    rejects(fn() => $legacyPrice(null), '费用');
    check(!str_contains(json_encode(MapleUpgrade::redactWidget(['authSessionJson' => ['value' => 'private-fixture']])), 'private-fixture'), 'Legacy widget exposure');
    echo "Hidden draft, rollback, fee preview, precise markup, stock, regional pricing and cap checks passed.\n";

    Context::set(\App\Consts\User::SESSION, $buyer);
    $api = new \App\Controller\User\Api\Maple();
    $query = static function (array $params) use ($api, $upgradeItem) {
        $_POST = ['item_id' => $upgradeItem->id] + $params;
        return $api->upgradeQuote()['data'];
    };
    $before = count(Http::$requests);
    rejects(fn() => $query([]), '暂未开放');
    rejects(fn() => $query(['secret_payload' => 'private-fixture']), '暂未开放');
    rejects(fn() => $query(['maple_country' => 'PH', 'amount' => '89.04', 'targetPlan' => 'pro5x']), '暂未开放');
    check(count(Http::$requests) === $before && Http::$responses === [], 'Public route queried an account');
    check(MapleUpgradePricing::account($billing, MapleUpgrade::config($upgradeItem)) === $accountData, 'Billing region detection');
    rejects(fn() => MapleUpgradePricing::account(['currentPlan' => 'plus'], MapleUpgrade::config($upgradeItem)), '账单地区');
    rejects(fn() => MapleUpgradePricing::account(['billingAddress' => ['country' => 'US']] + $billing, MapleUpgrade::config($upgradeItem)), '不一致');
    check(array_keys(MapleUpgradePricing::targets($upgradeItem, $accountData, $plans)) === ['pro5x', 'pro20x'], 'Ineligible upgrade target');
    rejects(fn() => MapleUpgradeQuote::prepare($upgradeItem, 1, $billing, 'plus', $priceData, $plans, $fees, time() + 300), '无法升级');
    rejects(fn() => MapleUpgradeQuote::prepare($upgradeItem, 1, $billing, 'pro5x', $priceData, $plans, $fees, time() - 1), '失效');
    $makeQuote = static function () use ($upgradeItem, $buyer, $billing, $plans, $priceData, $fees): array {
        $ready = MapleUpgradeQuote::prepare($upgradeItem, (int)$buyer->id, $billing, 'pro5x', ['quote' => $priceData],
            $plans, $fees, time() + 600);
        check($ready['amount'] === '89.04' && $ready['currency'] === 'CNY' && $ready['country'] === 'PH'
            && $ready['remaining'] > 0 && $ready['remaining'] <= 300 && !str_contains(json_encode($ready), 'private-fixture')
            && !isset($ready['cost']) && !isset($ready['principal']) && !isset($ready['sealed']), 'Quote mismatch');
        return ['maple_quote_token' => $ready['token'], 'maple_country' => 'PH', 'maple_target' => 'pro5x',
            'maple_expected' => '89.04', 'maple_confirmed' => '1', 'maple_payable' => '89.04'];
    };
    rejects(fn() => $orders->trade($buyer, null, $map), '报价');
    $quote = $makeQuote();
    $stateKey = 'maple_settlement_' . $upgradeItem->id;
    $readyState = Session::get($stateKey);
    check(!str_contains(json_encode($readyState), 'private-fixture'), 'Plaintext session');
    $invalid = [
        ['maple_quote_token' => 'wrong'], ['maple_expected' => '0.01'], ['maple_confirmed' => '0'],
        ['maple_country' => 'US'], ['maple_target' => 'pro20x'], ['maple_payable' => '0.01'],
        ['coupon' => 'random'], ['num' => 2], ['sku' => ['tier' => '2']],
    ];
    foreach ($invalid as $change) {
        rejects(fn() => $orders->trade($buyer, null, $change + $quote + $map));
    }
    rejects(fn() => MapleUpgradeQuote::confirmed($upgradeItem, 0, $quote), '失效');
    $_SERVER['HTTP_HOST'] = 'other.invalid';
    rejects(fn() => MapleUpgradeQuote::confirmed($upgradeItem, 1, $quote), '失效');
    $_SERVER['HTTP_HOST'] = 'fixture.invalid';
    Session::set($stateKey, ['expires' => time() - 1] + $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '失效');
    Session::set($stateKey, $readyState);
    $direct->currency_rate = '8';
    $direct->save();
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '失效');
    $direct->currency_rate = '7';
    $direct->save();
    $originalBalance = $buyer->refresh()->balance;
    $buyer->balance = 1;
    $buyer->save();
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '余额');
    check(!glob(BASE_PATH . '/runtime/maple-upgrade/*.json') && DB::table('maple_upgrade_quote')->count() === 0, 'Rollback retained authorization');
    $buyer->balance = $originalBalance;
    $buyer->save();
    $result = $orders->trade($buyer, null, $quote + $map);
    $paidOrder = Order::query()->where('trade_no', $result['tradeNo'])->firstOrFail();
    check($result['delivery_pending'] && $paidOrder->status === 1 && $paidOrder->delivery_status === 0 && $paidOrder->amount == 89.04
        && $paidOrder->rent == 74.20 && $buyer->refresh()->balance === 5.18 && count(Http::$requests) === $before
        && str_contains($paidOrder->shared_error, '退款') && DB::table('maple_upgrade_issue')->count() === 0,
        'Paid fixture amount or hold mismatch');
    check(MapleUpgradeQuote::forOrder($paidOrder)['payable'] === '89.04', 'Snapshot amount mismatch');
    check(!glob(BASE_PATH . '/runtime/maple-upgrade/*.json')
        && !str_contains(json_encode([$paidOrder->getAttributes(), DB::table('maple_upgrade_quote')->get(),
            DB::table('maple_upgrade_issue')->get(), $result]), 'private-fixture'), 'Private field persisted');
    Session::set($stateKey, $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '已创建订单');
    // A historical job can be reconciled with a read-only request. No order submits an upgrade.
    DB::table('maple_upgrade_issue')->insert([
        'reference' => 'order:' . $paidOrder->trade_no, 'shared_id' => $direct->id, 'product' => $upgradeItem->shared_code,
        'task_id' => 'upgrading', 'result' => '{}', 'created_at' => date('Y-m-d H:i:s'),
    ]);
    $paidOrder->shared_error = MapleUpgrade::RUNNING;
    $paidOrder->save();
    Http::$responses[] = ['job' => ['id' => 'upgrading', 'status' => 'succeeded']];
    MapleUpgrade::refreshTask($paidOrder);
    check($paidOrder->delivery_status === 1 && !str_contains($paidOrder->secret, 'private-fixture'), 'Successful job not delivered');
    check(count(Http::$requests) === $before + 1 && lastHttp()[0]->getMethod() === 'GET', 'Unexpected submission');
    echo "Simulated 89.04 debit, binding, rollback, replay, privacy and historical status lookup passed.\n";

    DB::table('pay')->where('id', 2)->update(['cost_type' => 1, 'cost' => 0.025]);
    $quote = $makeQuote();
    $online = ['pay_id' => 2, 'maple_payable' => '91.26'] + $quote + $map;
    rejects(fn() => $orders->trade($buyer, null, ['maple_payable' => '89.04'] + $online), '实付');
    $purchase = $orders->trade($buyer, null, $online);
    $order = Order::query()->where('trade_no', $purchase['tradeNo'])->firstOrFail();
    check($order->amount == 91.26 && $order->gateway_amount == 91.26 && $order->status === 0, 'Gateway charge mismatch');
    $callback = ['trade_no' => $order->trade_no, 'amount' => '91.26'];
    rejects(fn() => $gateway->callback($order->trade_no, ['amount' => '89.04'] + $callback));
    $count = count(Http::$requests);
    check($gateway->callback($order->trade_no, $callback) === 'accepted' && $order->refresh()->delivery_status === 0
        && $order->status === 1 && count(Http::$requests) === $count && str_contains($order->shared_error, '退款'), 'Gateway hold');
    rejects(fn() => $gateway->callback($order->trade_no, $callback));
    $purchase = $orders->trade($buyer, null, ['pay_id' => 2, 'maple_payable' => '91.26'] + $makeQuote() + $map);
    $trade = $purchase['tradeNo'];
    DB::table('maple_upgrade_quote')->where('trade_no', $trade)->update(['expires_at' => time() - 1]);
    $count = count(Http::$requests);
    check($gateway->callback($trade, ['trade_no' => $trade, 'amount' => '91.26']) === 'accepted', 'Late notification must be accounted');
    $order = Order::query()->where('trade_no', $trade)->firstOrFail();
    check($order->status === 1 && $order->delivery_status === 0 && count(Http::$requests) === $count
        && !glob(BASE_PATH . '/runtime/maple-upgrade/*.json') && Http::$responses === [], 'Late payment charged upstream');
    check(str_contains($order->shared_error, '过期'), 'Expired quote not identified');
    $purchase = $orders->trade($buyer, null, ['pay_id' => 2, 'maple_payable' => '91.26'] + $makeQuote() + $map);
    $trade = $purchase['tradeNo'];
    DB::table('maple_upgrade_quote')->where('trade_no', $trade)->update(['snapshot' => '{']);
    DB::table('commodity')->where('id', $upgradeItem->id)->update(['shared_code' => $directItem->shared_code, 'maple_upgrade' => null]);
    check($gateway->callback($trade, ['trade_no' => $trade, 'amount' => '91.26']) === 'accepted', 'Damaged snapshot blocked payment');
    $order = Order::query()->where('trade_no', $trade)->firstOrFail();
    check($order->status === 1 && $order->delivery_status === 0 && str_contains($order->shared_error, '不符')
        && count(Http::$requests) === $count && Http::$responses === [], 'Changed product triggered fulfillment');
    echo "Gateway fee confirmation, duplicate rejection, late payment and damaged snapshot holds passed.\n";
}
