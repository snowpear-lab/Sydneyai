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
    $connection->statement('ALTER TABLE fixture_order ADD COLUMN password text');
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
    $offer = ['account' => $direct->id, 'confirm' => true, 'pricing' => 'regional_10',
        'currency' => 'CNY', 'autoRechargeCapUsd' => '600.00'];
    $before = count(Http::$requests);
    rejects(fn() => $call('publishUpgrade', $offer), '开放范围');
    rejects(fn() => $call('publishUpgrade', ['mode' => 'open', 'confirm' => false] + $offer), '确认');
    $wrongPlan = ['planId' => 'subscription-upgrade', 'checkoutCountry' => 'PH', 'quantity' => 1];
    rejects(fn() => $call('publish', $wrongPlan + $offer), '发码');
    rejects(fn() => \App\Service\MapleCardRequest::build('createCdks', $wrongPlan), '发码');
    rejects(fn() => \App\Service\MapleCardRequest::build('upgrade', $wrongPlan), '已付款订单');
    rejects(fn() => \App\Service\MapleUpgradeTask::read(['job' => ['id' => 'wrong', 'status' => 'succeeded']], 'original'), '编号');
    rejects(fn() => \App\Service\MapleUpgradeTask::read(['status' => 'succeeded'], 'original'), '编号');
    rejects(fn() => $call('saveUpgradeDraft', ['autoRechargeCapUsd' => '600.01'] + $offer), '上限');
    rejects(fn() => $call('saveUpgradeDraft', ['pricing' => 'fixed'] + $offer), '10%');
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
    check($estimate['base'] === '81.62' && $estimate['cost'] === '74.20' && $estimate['factor'] === '7.000000'
        && !str_contains(json_encode($estimate), 'private-fixture') && !isset($estimate['token']), 'Preview or data minimization error');
    $direct->currency_rate = '6.7';
    $direct->save();
    $estimate = $preview('10.00');
    check($estimate['base'] === '78.12' && $estimate['cost'] === '71.02'
        && $estimate['openingFee'] === '0.50' && $estimate['serviceFee'] === '0.10',
        'Upgrade preview should use the USDT wallet fees at 6.7');
    $direct->currency_rate = '7';
    $direct->save();
    check($preview('600')['base'] === '4624.62', 'Exact cap was rejected');
    check($preview('10.006548')['base'] === '81.67', 'Markup truncated before conversion');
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
    DB::table('commodity')->where('id', $draft['id'])->update(['maple_upgrade' => str_replace('regional_10', 'regional_20', $upgradeItem->maple_upgrade)]);
    Http::$responses[] = $plans;
    check($call('saveUpgradeDraft', $offer)['created'] === false, 'Draft saved at the previous markup was rejected');
    DB::table('commodity')->where('id', $draft['id'])->update(['maple_upgrade' => $upgradeItem->maple_upgrade]);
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
    rejects(fn() => MapleUpgradeQuote::query($upgradeItem, 1, ['secret_payload' => 'private-fixture', 'authorized' => '1']), '暂未开放');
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
    check($p['base'] === '81.62' && $p['cost'] === '74.20', 'Markup must include service and opening reserve');
    check($calculate(['amountUsd' => '12.44'] + $priceData, $accountData, ['cardRechargeFeeRate' => '0.012345'] + $fees)['cost'] === '92.36',
        'Recharge fee truncated early');
    check($calculate($priceData, $accountData, ['openFeeUsdt' => '0.60'] + $fees)['base'] === '82.39', 'Wallet fee not refreshed');
    rejects(fn() => $calculate($priceData, $accountData, ['openFeeUsdt' => null] + $fees), '费用');
    rejects(fn() => $calculate($priceData, $accountData, ['cardRechargeFeeRate' => '1'] + $fees), '费率');
    rejects(fn() => $calculate($priceData, $accountData, ['currency' => 'CNY'] + $fees), '结算币种');
    // 没写的字段沿用服务端请求值，写了但不同必须拒绝。
    foreach (['billingCountry' => 'US', 'sourcePlan' => 'go', 'targetPlan' => 'plus', 'upgradePath' => 'go_to_plus'] as $field => $other) {
        check($calculate(array_diff_key($priceData, [$field => 1]), $accountData, $fees)['base'] === '81.62', 'Optional echo field required');
        rejects(fn() => $calculate([$field => $other] + $priceData, $accountData, $fees), $field);
    }
    // 只有当地货币时按卡台价格表换算：640 PHP * 76.15 / 5000 = 9.7472 USD。
    $localOnly = array_diff_key($priceData, ['amountUsd' => true]);
    $p = $calculate($localOnly, $accountData, $fees);
    check($p['principal'] === '9.747200' && $p['converted'] === true && $p['cost'] === '72.43', 'Local currency conversion');
    // 真实报价的字段结构，使用虚构金额。应付额已包含抵扣与税费。
    $dueQuote = ['currentPlan' => 'plus', 'targetPlan' => 'pro5x', 'billingCurrency' => 'PHP',
        'currency' => 'PHP', 'amountDue' => 64000, 'amountDueDisplay' => '₱640.00', 'amountExcludingTax' => 60000, 'taxAmount' => 4000];
    $duePrice = $calculate($dueQuote, $accountData, $fees);
    check($duePrice['localAmount'] === '640.00' && $duePrice['principal'] === $p['principal']
        && $duePrice['base'] === '79.67', 'PHP amountDue must be converted from centavos exactly once');
    check($calculate(['quote' => ['amountDue' => '123456', 'amountDueDisplay' => 'PHP 1,234.56'] + $dueQuote],
        $accountData, $fees)['localAmount'] === '1234.56', 'Grouped display amount');
    check($calculate(['amountDue' => 123456, 'amountDueDisplay' => '1 234,56 PHP'] + $dueQuote,
        $accountData, $fees)['localAmount'] === '1234.56', 'Localized decimal separator');
    check($calculate(['currency' => 'USD', 'amountDue' => 1001], $accountData, $fees)['principal'] === '10.01', 'USD cents');
    check($calculate(['amount' => '640'] + $dueQuote, $accountData, $fees)['base'] === $duePrice['base'], 'Matching amounts');
    foreach ([0, -1, '1.25', null, 'invalid'] as $invalid) {
        rejects(fn() => $calculate(['amountDue' => $invalid] + $dueQuote, $accountData, $fees), '金额');
    }
    rejects(fn() => $calculate(['amount' => '64000'] + $dueQuote, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['amountDueDisplay' => '₱64,000.00'] + $dueQuote, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['currentPlan' => 'go'] + $dueQuote, $accountData, $fees), 'currentPlan');
    foreach (['JP' => 'JPY', 'CL' => 'CLP'] as $country => $currency) {
        $zeroPlans = $plans;
        $zeroPlans['planRegions']['subscription-upgrade'] = [['code' => $country]];
        $zeroPlans['planLocalPrices']['pro5x-monthly'][$country] = ['currency' => $currency, 'amount' => 10000];
        $zeroPlans['planPrices']['pro5x-monthly'][$country] = '80';
        $zero = MapleUpgradePricing::calculate($upgradeItem, ['country' => $country] + $accountData, 'pro5x',
            ['currency' => $currency, 'amountDue' => 1250, 'amountDueDisplay' => "$currency 1,250"], $zeroPlans, $fees);
        check($zero['principal'] === '10.000000', 'Zero-decimal amount scaled incorrectly');
    }
    check($calculate($priceData, $accountData, $fees)['converted'] === false, 'Settlement amount was converted');
    rejects(fn() => $calculate(['country' => 'US'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['currency' => 'EUR'] + $priceData, $accountData, $fees), '币种');
    rejects(fn() => $calculate(['amountUsdt' => '11'] + $priceData, $accountData, $fees), '金额不一致');
    rejects(fn() => $calculate(['currency' => 'USD'] + $priceData, $accountData, $fees), '金额不一致');
    rejects(fn() => MapleUpgradePricing::calculate($upgradeItem, $accountData, 'pro5x', $localOnly, array_diff_key($plans, ['planPrices' => 1]), $fees), '结算金额');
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
    check($estimate['openingFee'] === '0.50' && $estimate['cost'] === '71.02' && $estimate['base'] === '78.12',
        'Legacy upgrades must use the wallet opening fee');
    check($legacyPrice('0.60')['base'] === '78.86', 'Legacy upgrade ignored a change to the wallet fee');
    rejects(fn() => $legacyPrice(null), '费用');
    check(!str_contains(json_encode(MapleUpgrade::redactWidget(['authSessionJson' => ['value' => 'private-fixture']])), 'private-fixture'), 'Legacy widget exposure');
    echo "Hidden draft, rollback, fee preview, precise markup, stock, regional pricing and cap checks passed.\n";

    // Access modes: a hidden trial for one member, and no public opening before a real success.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $scope = ['account' => $direct->id, 'confirm' => true, 'cardId' => ''];
    rejects(fn() => $call('publishUpgrade', ['mode' => 'open'] + $scope), '真实升级');
    rejects(fn() => $call('publishUpgrade', ['mode' => 'trial', 'trial' => 999] + $scope), '会员 ID');
    rejects(fn() => $call('publishUpgrade', ['mode' => 'trial', 'trial' => 1, 'cardId' => 'a b'] + $scope), '虚拟卡');
    $before = count(Http::$requests);
    check($call('publishUpgrade', ['mode' => 'open', 'acceptRisk' => true] + $scope)['mode'] === 'open'
        && MapleUpgrade::openTo((int)$upgradeItem->id, 0), 'Merchant could not accept the risk of opening');
    $state = $call('publishUpgrade', ['mode' => 'trial', 'trial' => 1, 'cardId' => '2011523'] + $scope);
    $upgradeItem = Commodity::with('shared')->findOrFail($upgradeItem->id);
    check($state === ['id' => (int)$upgradeItem->id, 'mode' => 'trial', 'trial' => 1, 'cardId' => '2011523', 'verified' => false]
        && $upgradeItem->status === 1 && (int)$upgradeItem->hide === 0 && count(Http::$requests) === $before, 'Trial mode');
    check(MapleUpgrade::available($upgradeItem, 1) && !MapleUpgrade::available($upgradeItem) && !MapleUpgrade::available($upgradeItem, 2)
        && MapleUpgrade::openTo((int)$upgradeItem->id, 1) && !MapleUpgrade::openTo((int)$upgradeItem->id, 0), 'Trial leaked to other buyers');
    $target = MapleUpgrade::target($upgradeItem, 1);

    // 与真实会话相同的结构：引号、嵌套、带编码参数的头像地址和 & 都要原样送达卡台。
    $authorization = json_encode(['user' => ['id' => 'user-fixture', 'name' => "O'Neil <Test> & Co", 'email' => 'buyer@example.invalid',
        'image' => 'https://s.gravatar.com/avatar/0?s=480&r=pg&d=https%3A%2F%2Fcdn.auth0.com%2Favatars%2Ffi.png'],
        'expires' => '2027-03-26T05:40:00.000Z', 'account' => ['planType' => 'plus', 'structure' => 'personal'],
        'accessToken' => 'private-fixture.' . rtrim(strtr(base64_encode(random_bytes(600)), '+/', '-_'), '='), 'authProvider' => 'openai'],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $api = new \App\Controller\User\Api\Maple();
    (new \ReflectionProperty($api, 'order'))->setValue($api, $orders);
    $post = static function (string $action, array $params) use ($api, $upgradeItem) {
        // Each step is throttled per address. The limit itself is checked separately.
        array_map('unlink', glob(BASE_PATH . '/runtime/throttle/*') ?: []);
        submit($api, ['item_id' => $upgradeItem->id] + $params);
        return $api->$action()['data'];
    };
    Context::set(\App\Consts\User::SESSION, null);
    rejects(fn() => $post('upgradeQuote', ['secret_payload' => $authorization, 'authorized' => '1']), '暂未开放');
    rejects(fn() => $post('upgradeResume', ['trade_no' => '1']), '暂未开放');
    Context::set(\App\Consts\User::SESSION, $buyer);
    rejects(fn() => $post('upgradeQuote', ['secret_payload' => $authorization]), '授权');
    rejects(fn() => $post('upgradeQuote', ['secret_payload' => 'x', 'authorized' => '1']), '会话');
    check(count(Http::$requests) === $before && Http::$responses === [], 'Closed or invalid request queried an account');
    check(MapleUpgradePricing::account($billing, MapleUpgrade::config($upgradeItem)) === $accountData, 'Billing region detection');
    rejects(fn() => MapleUpgradePricing::account(['currentPlan' => 'plus'], MapleUpgrade::config($upgradeItem)), '账单地区');
    rejects(fn() => MapleUpgradePricing::account(['billingAddress' => ['country' => 'US']] + $billing, MapleUpgrade::config($upgradeItem)), '不一致');
    foreach ([['subscription' => ['planType' => 'chatgptplusplan', 'billingCountry' => 'PH']], ['account' => ['plan' => 'Plus'], 'billing' => ['country' => 'ph']]] as $variant) {
        check(MapleUpgradePricing::account($variant, MapleUpgrade::config($upgradeItem)) === $accountData, 'Account result variant');
    }
    check(MapleUpgradePricing::account(['currentPlan' => 'Pro Lite', 'country' => 'PH'], MapleUpgrade::config($upgradeItem))['source'] === 'pro5x', 'Pro Lite name');
    // 2026-12-26 真实返回的字段结构，值为虚构。卡台只给账单币种，不给地区。
    $regions = $plans;
    $regions['planRegions']['subscription-upgrade'] = [['code' => 'PH', 'currency' => 'PHP'], ['code' => 'US', 'currency' => 'USD'], ['code' => 'DE', 'currency' => 'EUR']];
    $live = static fn(array $change = [], array $more = []) => ['email' => 'private-fixture', 'selectedAccountId' => 'a2', 'accountCount' => 1 + count($more),
        'accounts' => [...$more, $change + ['accountId' => 'a2', 'planType' => 'plus', 'subscriptionPlan' => 'chatgptplusplan', 'tier' => 'x', 'planLabel' => 'Plus',
            'hasActiveSubscription' => true, 'subscriptionStatus' => 'active', 'billingCurrency' => 'PHP']]];
    $readAccount = static fn(array $result) => MapleUpgradePricing::account($result, MapleUpgrade::config($upgradeItem), $regions);
    check($readAccount($live()) === $accountData + ['inferred' => true], 'Billing currency region');
    check($readAccount($live(['billingCurrency' => 'USD'], [['accountId' => 'a1', 'planType' => 'team', 'billingCurrency' => 'EUR']]))['country'] === 'US', 'Selected account');
    check($readAccount($live(['planType' => 'prolite']))['source'] === 'pro5x', 'Live Pro Lite plan');
    rejects(fn() => $readAccount($live(['planType' => 'free', 'hasActiveSubscription' => false, 'subscriptionStatus' => 'inactive'])), '没有生效中的订阅');
    rejects(fn() => $readAccount($live(['billingCurrency' => 'KRW'])), '账单地区');
    rejects(fn() => $readAccount(['selectedAccountId' => 'other'] + $live([], [['accountId' => 'a1']])), '个人账号');
    $inferred = ['country' => 'US', 'inferred' => true] + $accountData;
    $localQuote = array_diff_key($priceData, ['billingCountry' => 1, 'amountUsd' => 1]);
    check(MapleUpgradePricing::calculate($upgradeItem, $inferred, 'pro5x', $localQuote, $regions, $fees)['country'] === 'PH', 'Live quote currency should decide the region');
    check(MapleUpgradePricing::calculate($upgradeItem, $inferred, 'pro5x', ['amount' => '80', 'currency' => 'USD'], $regions, $fees)['country'] === 'US', 'USD quote changed the region');
    $shape = json_encode(\App\Service\MapleUpgradeTask::shape(['email' => 'private-fixture', 'plan' => 'plus', 'country' => 'PH', 'accessToken' => 'private-fixture',
        'user' => ['name' => 'private-fixture'], 'note' => 'private-fixture', 'amount' => 12.5, 'private@fixture' => 1]));
    check(!str_contains($shape, 'private') && str_contains($shape, '"plan":"plus"') && str_contains($shape, '12.5'), 'Diagnostic exposes private data');
    check(array_keys(MapleUpgradePricing::targets($upgradeItem, $accountData, $plans)) === ['pro5x', 'pro20x'], 'Ineligible upgrade target');
    $fixed = clone $upgradeItem;
    $fixed->maple_upgrade = json_encode(['targetPlan' => 'pro20x'] + MapleUpgrade::config($upgradeItem), JSON_THROW_ON_ERROR);
    check(MapleUpgradePricing::targetPlans(MapleUpgrade::config($fixed)['targetPlan']) === ['pro20x']
        && array_keys(MapleUpgradePricing::targets($fixed, $accountData, $plans)) === ['pro20x'], 'Fixed upgrade target changed');

    // Asynchronous account check and quote. The session is sent only by the two documented free lookups.
    $job = static fn(string $id, string $status, array $result = []) => ['job' => compact('id', 'status', 'result')];
    $stateKey = 'maple_settlement_' . $upgradeItem->id;
    $detect = static function () use ($post, $job, $billing, $plans, $authorization): array {
        Http::$responses = [$job('check_1', 'queued')];
        $first = $post('upgradeQuote', ['secret_payload' => $authorization, 'authorized' => '1']);
        check($first['status'] === 'checking', 'Account check state');
        Http::$responses = [$job('check_1', 'running')];
        check($post('upgradeQuote', ['maple_quote_token' => $first['token']])['status'] === 'checking'
            && str_ends_with(lastHttp()[0]->getUri()->getPath(), '/upgrades/account-check/check_1'), 'Account polling');
        Http::$responses = [$job('check_1', 'succeeded', ['account' => $billing]), $plans];
        $ready = $post('upgradeQuote', ['maple_quote_token' => $first['token']]);
        check($ready['status'] === 'select' && $ready['targets'] === ['pro5x', 'pro20x'] && $ready['country'] === 'PH', 'Account result');
        return $ready;
    };
    $makeQuote = static function (array $price = []) use ($post, $job, $detect, $plans, $fees, $priceData, $stateKey): array {
        $token = $detect()['token'];
        rejects(fn() => $post('upgradeQuote', ['maple_quote_token' => $token, 'targetPlan' => 'plus']), '套餐');
        Http::$responses = [$job('quote_1', 'queued')];
        check($post('upgradeQuote', ['maple_quote_token' => $token, 'targetPlan' => 'pro5x'])['status'] === 'quoting', 'Quote state');
        Http::$responses = [$job('quote_1', 'succeeded', ['quote' => $price + $priceData]), $plans, $fees];
        $polled = count(Http::$requests);
        $ready = $post('upgradeQuote', ['maple_quote_token' => $token]);
        check(str_ends_with(Http::$requests[$polled][0]->getUri()->getPath(), '/upgrades/quote/quote_1'), 'Quote polling address');
        check($ready['status'] === 'ready' && $ready['currency'] === 'CNY' && $ready['remaining'] > 0 && $ready['remaining'] <= 300
            && !str_contains(json_encode($ready), 'private-fixture') && !isset($ready['cost']) && !isset($ready['principal']), 'Quote mismatch');
        check(!str_contains(json_encode(Session::get($stateKey)), 'private-fixture'), 'Plaintext session');
        return ['maple_quote_token' => $ready['token'], 'maple_country' => 'PH', 'maple_target' => 'pro5x',
            'maple_expected' => $ready['amount'], 'maple_confirmed' => '1', 'maple_payable' => $ready['amount']];
    };
    $files = static fn(): array => glob(BASE_PATH . '/runtime/maple-upgrade/*.json') ?: [];
    $sent = static fn(): array => array_values(array_filter(array_slice(Http::$requests, $before),
        static fn($row) => $row[0]->getMethod() === 'POST' && str_ends_with($row[0]->getUri()->getPath(), '/wholesale/upgrades')));
    $stored = static fn(Order $order): string => json_encode([$order->getAttributes(), DB::table('maple_upgrade_quote')->get(),
        DB::table('maple_upgrade_issue')->get(), array_map('file_get_contents', $files())]);

    // 没有生效订阅时引导购买最便宜的在售 Plus 月卡，并丢弃授权。
    $plusCard = static fn(string $code, int $price, array $more = []) => DB::table('commodity')->insertGetId($more + ['owner' => 0, 'name' => $code,
        'shared_code' => $code, 'price' => $price, 'status' => 1, 'hide' => 0, 'category_id' => 1]);
    $connection->beginTransaction();
    DB::table('commodity')->where('shared_code', 'like', 'cdk:%')->update(['status' => 0]);
    $freeAccount = static function () use ($post, $live, $regions, $authorization, $job) {
        Http::$responses = [$job('free_1', 'succeeded', $live(['planType' => 'free', 'hasActiveSubscription' => false])), $regions];
        return $post('upgradeQuote', ['secret_payload' => $authorization, 'authorized' => '1']);
    };
    $answer = $freeAccount();
    check($answer['status'] === 'unsubscribed' && $answer['offer'] === null && str_contains($answer['message'], '生效中的订阅')
        && Session::get($stateKey) === null, 'Unsubscribed account without an offer');
    $plusCard('cdk:US:plus-monthly', 161);
    $plusCard('cdk:SE:plus-monthly', 90, ['hide' => 1]);
    $plusCard('cdk:EG:plus-monthly', 80, ['category_id' => 3]);
    $plusCard('cdk:JP:pro5x-monthly', 70);
    $cheapest = $plusCard('cdk:PH:plus-monthly', 130);
    check($freeAccount()['offer'] === ['url' => '/item/' . $cheapest, 'name' => 'cdk:PH:plus-monthly'], 'Cheapest listed Plus card');
    $connection->rollBack();

    rejects(fn() => $orders->trade($buyer, null, $map), '报价');
    $token = $detect()['token'];
    rejects(fn() => $orders->trade($buyer, null, ['maple_quote_token' => $token, 'maple_confirmed' => '1'] + $map), '报价');
    Http::$responses = [$job('wrong', 'succeeded', [])];
    Session::set($stateKey, ['job' => 'expected'] + array_diff_key(Session::get($stateKey), ['price' => true, 'job' => true]));
    rejects(fn() => $post('upgradeQuote', ['maple_quote_token' => $token]), '编号');
    Http::$responses = [$job('expected', 'failed')];
    rejects(fn() => $post('upgradeQuote', ['maple_quote_token' => $token]), '重新检测');
    Http::$responses = [['job' => ['id' => 'expected', 'status' => 'failed', 'errorCode' => 'protocol_tool_account_check_401', 'result' => null]]];
    rejects(fn() => $post('upgradeQuote', ['maple_quote_token' => $token]), '会话已失效');
    Http::$responses = [['job' => ['id' => 'expected', 'status' => 'failed', 'errorCode' => 'not_eligible', 'message' => 'a@b.cc 不满足升级资格']]];
    rejects(fn() => $post('upgradeQuote', ['maple_quote_token' => $token]), '：*** 不满足升级资格');
    for ($i = 0; $i < 7; $i++) {
        submit($api, ['item_id' => $upgradeItem->id, 'secret_payload' => 'x', 'authorized' => '1']);
        rejects(fn() => $api->upgradeQuote(), $i < 6 ? '会话' : '频繁');
    }

    $token = $detect()['token'];
    Http::$responses = [$job('quote_1', 'succeeded', ['quote' => $priceData]), $plans, ['wallet' => ['balanceUsdt' => 0] + $fees]];
    check($post('upgradeQuote', ['maple_quote_token' => $token, 'targetPlan' => 'pro5x'])['status'] === 'ready', 'Empty wallet blocked a quote');
    Http::$responses = [$job('quote_due', 'queued')];
    check($post('upgradeQuote', ['maple_quote_token' => $token, 'targetPlan' => 'pro5x'])['status'] === 'quoting', 'Refresh quote');
    Http::$responses = [$job('quote_due', 'succeeded', $dueQuote), $plans, $fees];
    $dueReady = $post('upgradeQuote', ['maple_quote_token' => $token]);
    check($dueReady['status'] === 'ready' && $dueReady['amount'] === '79.67' && $dueReady['currency'] === 'CNY',
        'Flat amountDue result should enable checkout');
    $quote = $makeQuote();
    $readyState = Session::get($stateKey);
    foreach ([
        ['maple_quote_token' => 'wrong'], ['maple_expected' => '0.01'], ['maple_confirmed' => '0'],
        ['maple_country' => 'US'], ['maple_target' => 'pro20x'], ['maple_payable' => '0.01'],
        ['coupon' => 'random'], ['num' => 2], ['sku' => ['tier' => '2']],
    ] as $change) {
        rejects(fn() => $orders->trade($buyer, null, $change + $quote + $map));
    }
    rejects(fn() => MapleUpgradeQuote::confirmed($upgradeItem, 0, $quote), '暂未开放');
    $_SERVER['HTTP_HOST'] = 'other.invalid';
    rejects(fn() => MapleUpgradeQuote::confirmed($upgradeItem, 1, $quote), '失效');
    $_SERVER['HTTP_HOST'] = 'fixture.invalid';
    Session::set($stateKey, ['price' => ['expires' => time() - 1] + $readyState['price']] + $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '失效');
    Session::set($stateKey, ['expires' => time() - 1] + $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '失效');
    check(Session::get($stateKey) === null, 'Expired authorization retained');
    Session::set($stateKey, $readyState);
    $direct->currency_rate = '8';
    $direct->save();
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '失效');
    $direct->currency_rate = '7';
    $direct->save();
    $buyer->balance = 1;
    $buyer->save();
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '余额');
    check($files() === [] && DB::table('maple_upgrade_quote')->count() === 0, 'Rollback retained authorization');
    $buyer->balance = 1000;
    $buyer->save();
    check($sent() === [], 'Unpaid order submitted an upgrade');

    // Balance payment, single submission after commit, then a successful task.
    Http::$responses = [$job('upg_1', 'queued')];
    // 只提交商品页实际发送的字段，经过线上同样的请求层和下单接口。
    $connection->statement('CREATE TABLE fixture_user_group(id integer primary key, name text, recharge real, discount real)');
    $entry = new \App\Controller\User\Api\Order();
    (new \ReflectionProperty($entry, 'order'))->setValue($entry, $orders);
    submit($entry, ['item_id' => $upgradeItem->id, 'num' => 1, 'pay_id' => 1, 'password' => 'fixture-pass'] + $quote);
    // 商品页不提交的可选字段在原下单代码中按空值处理。
    $level = error_reporting(error_reporting() & ~E_WARNING);
    $result = $entry->trade((new \ReflectionProperty($entry, 'request'))->getValue($entry))['data'];
    error_reporting($level);
    $order = Order::query()->where('trade_no', $result['tradeNo'])->firstOrFail();
    [$submitted] = $sent();
    $body = json_decode((string)$submitted[0]->getBody(), true);
    check($submitted[3] === 0 && $body === [
        'clientOrderId' => $order->trade_no, 'planId' => 'subscription-upgrade', 'checkoutCountry' => 'PH',
        'cancelAutoRenew' => true, 'deletePaymentCard' => true, 'upgradePath' => 'plus_to_pro5x',
        'autoOpenCard' => true, 'autoRechargeCard' => true, 'autoRechargeCapUsd' => 10, 'cardId' => 2011523,
        'authSessionJson' => $authorization,
    ], 'Upgrade request differs from the documented payload');
    check($result['delivery_pending'] && $order->status === 1 && $order->delivery_status === 0 && $order->amount == 81.62
        && $order->rent == 74.20 && $buyer->refresh()->balance === 918.38 && $order->shared_error === MapleUpgrade::RUNNING
        && $order->secret === MapleUpgrade::WAITING, 'Paid order state');
    check($files() === [] && Session::get($stateKey) === null && !str_contains($stored($order) . json_encode($result), 'private-fixture'),
        'Authorization retained after submission');
    rejects(fn() => (new \ReflectionMethod(\App\Util\OrderRefund::class, 'assertRefundable'))->invoke(null, $order), '暂不能退款');
    Session::set($stateKey, $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '已创建订单');
    check(count($sent()) === 1 && MapleUpgrade::submitForOrder($order)->shared_error === MapleUpgrade::RUNNING && count($sent()) === 1,
        'Repeated submission');
    Http::$responses = [$job('upg_1', 'succeeded')];
    MapleUpgrade::refreshTask($order);
    check($order->delivery_status === 1 && $order->shared_error === null && lastHttp()[0]->getMethod() === 'GET'
        && str_ends_with(lastHttp()[0]->getUri()->getPath(), '/upgrades/upg_1'), 'Successful task not delivered');
    echo "Trial access, asynchronous quote, 81.62 debit, documented submission, replay and privacy passed.\n";

    // Gateway payment. Fees are confirmed before checkout and duplicate notifications are rejected.
    DB::table('pay')->where('id', 2)->update(['cost_type' => 1, 'cost' => 0.025]);
    $buy = static function () use ($orders, $buyer, $makeQuote, $map): Order {
        $quote = $makeQuote();
        rejects(fn() => $orders->trade($buyer, null, ['pay_id' => 2] + $quote + $map), '实付');
        $purchase = $orders->trade($buyer, null, ['pay_id' => 2, 'maple_payable' => '83.66'] + $quote + $map);
        return Order::query()->where('trade_no', $purchase['tradeNo'])->firstOrFail();
    };
    $notify = static fn(Order $order, string $amount = '83.66') => $gateway->callback($order->trade_no,
        ['trade_no' => $order->trade_no, 'amount' => $amount]);
    $support = static function (string $text): bool {
        return str_contains($text, '已付款') && str_contains($text, '联系客服') && str_contains($text, '售后群')
            && str_contains($text, '请勿重复付款') && !str_contains($text, 'MaplePass');
    };
    $order = $buy();
    $count = count($sent());
    check($order->amount == 83.66 && $order->status === 0 && count($files()) === 1
        && !str_contains($stored($order), 'private-fixture'), 'Gateway order or plaintext authorization');
    rejects(fn() => $notify($order, '81.62'));
    check(count($sent()) === $count, 'Wrong amount submitted an upgrade');
    Http::$responses = [$job('upg_2', 'failed')];
    check($notify($order) === 'accepted' && count($sent()) === $count + 1 && $files() === [], 'Gateway submission');
    check($order->refresh()->status === 1 && $order->delivery_status === 0 && $support($order->secret) && str_contains($order->shared_error, '核对退款')
        && !MapleUpgrade::resumable($order), 'Failed task state');
    rejects(fn() => $notify($order));
    check(count($sent()) === $count + 1, 'Duplicate notification submitted twice');

    // 卡台拒绝和已受理后失败都应引导售后，但只有明确未受理时才可继续原单。
    $refuse = static fn(string $code) => new \GuzzleHttp\Psr7\Response(402, [], json_encode(['error' => ['code' => $code]]));
    $order = $buy();
    $count = count($sent());
    Http::$responses = [$refuse('INSUFFICIENT_CARD_WALLET_BALANCE')];
    check($notify($order) === 'accepted' && $order->refresh()->status === 1 && MapleUpgrade::resumable($order)
        && $support($order->secret) && str_contains($order->shared_error, '余额不足'), 'Paid wallet rejection needs support');
    rejects(fn() => $notify($order));
    check(count($sent()) === $count + 1, 'Wallet rejection retried a paid upgrade');
    $order = $buy();
    Http::$responses = [$job('upg_low', 'queued')];
    check($notify($order) === 'accepted', 'Delayed balance failure callback');
    $row = $order->refresh()->only(['id', 'trade_no', 'status', 'delivery_status', 'secret']);
    Http::$responses = [['job' => ['id' => 'upg_low', 'status' => 'failed', 'errorCode' => 'INSUFFICIENT_CARD_BALANCE']]];
    MapleUpgrade::refreshRow($row);
    check($support($row['secret']) && !MapleUpgrade::resumable($order->refresh()) && $order->status === 1
        && $order->delivery_status === 0 && str_contains($order->shared_error, '核对退款'), 'Failed task support and retry state');
    $requestsBefore = count(Http::$requests);
    MapleUpgrade::refreshRow($row);
    check(count(Http::$requests) === $requestsBefore && $support($row['secret']), 'Repeated query retried a failed task');

    // Late payment is accounted for, never submitted, and can continue with a new authorization at the same price.
    $order = $buy();
    DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->update(['expires_at' => time() - 1]);
    $count = count($sent());
    check(!MapleUpgradeQuote::payable($order) && $notify($order) === 'accepted' && count($sent()) === $count, 'Late payment submitted');
    check($order->refresh()->status === 1 && $order->shared_error === MapleUpgrade::REAUTHORIZE && $order->secret === MapleUpgrade::RESUME
        && MapleUpgrade::resumable($order) && $files() === [], 'Late payment state');
    check($support($order->secret) && !str_contains($order->secret, '已付款，继续升级'), 'Late payment points to removed form');
    $resume = static fn(array $quote, ?string $no = null) => $post('upgradeResume', ['trade_no' => $no ?? $order->trade_no] + $quote);
    rejects(fn() => $resume($makeQuote(['amountUsd' => '11.00'])), '高于原订单');
    rejects(fn() => $resume($makeQuote(), '1'), '不正确');
    DB::table('order')->where('id', $order->id)->update(['owner' => 2]);
    rejects(fn() => $resume($makeQuote()), '不正确');
    DB::table('order')->where('id', $order->id)->update(['owner' => 0, 'password' => 'fixture-pass']);
    rejects(fn() => $resume(['password' => 'wrong'] + $makeQuote()), '不正确');
    check(count($sent()) === $count, 'Unauthorized resume submitted');
    $balance = $buyer->refresh()->balance;
    // An explicit upstream rejection leaves the order resumable, with a new request number next time.
    $quote = $makeQuote();
    Http::$responses = [$refuse('INSUFFICIENT_CARD_WALLET_BALANCE')];
    $answer = $resume(['password' => 'fixture-pass'] + $quote);
    check($answer['resumable'] && $support($answer['secret']) && $order->refresh()->status === 1 && str_starts_with($order->shared_error, MapleUpgrade::REFUSED)
        && str_contains($order->shared_error, '余额') && $files() === []
        && !DB::table('maple_upgrade_issue')->where('reference', 'order:' . $order->trade_no)->exists(), 'Rejected submission state');
    $quote = $makeQuote();
    // A network failure is uncertain. It is never resubmitted or refunded until the merchant reconciles it.
    Http::$responses = [static fn() => throw new \RuntimeException('timeout')];
    $answer = $resume(['password' => 'fixture-pass'] + $quote);
    $requests = array_map(static fn($row) => json_decode((string)$row[0]->getBody(), true)['clientOrderId'], array_slice($sent(), $count));
    check($requests === [$order->trade_no . '-2', $order->trade_no . '-3'], 'Resumed request numbers');
    check(!$answer['resumable'] && $order->refresh()->shared_error === MapleUpgrade::RUNNING && $buyer->refresh()->balance === $balance,
        'Uncertain submission state');
    rejects(fn() => $resume(['password' => 'fixture-pass'] + $makeQuote()), '无需重新授权');
    $check = static fn(array $input) => $call('reconcileUpgrade', ['account' => $direct->id, 'confirm' => true, 'tradeNo' => $order->trade_no] + $input);
    rejects(fn() => $check(['notSubmitted' => true]), '两分钟');
    rejects(fn() => $check(['notSubmitted' => true, 'taskId' => 'upg_3']), '只能选一项');
    Http::$responses = [['job' => ['id' => 'upg_3', 'status' => 'running', 'clientOrderId' => 'another']]];
    rejects(fn() => $check(['taskId' => 'upg_3']), '其他订单');
    Http::$responses = [['job' => ['id' => 'upg_3', 'status' => 'running', 'clientOrderId' => $order->trade_no . '-3']], $job('upg_3', 'running')];
    array_map('unlink', glob(BASE_PATH . '/runtime/throttle/*') ?: []);
    check($check(['taskId' => 'upg_3'])['status'] === MapleUpgrade::RUNNING, 'Task association');
    array_map('unlink', glob(BASE_PATH . '/runtime/throttle/*') ?: []);
    Http::$responses = [$job('upg_3', 'succeeded')];
    check($check([])['delivered'] && $order->refresh()->delivery_status === 1, 'Reconciled task not delivered');
    $order = $buy();
    Http::$responses = [static fn() => throw new \RuntimeException('timeout')];
    $notify($order);
    DB::table('maple_upgrade_issue')->where('reference', 'order:' . $order->trade_no)->update(['created_at' => '2026-01-01 00:00:00']);
    $check = static fn(array $input) => $call('reconcileUpgrade', ['account' => $direct->id, 'confirm' => true, 'tradeNo' => $order->trade_no] + $input);
    $check(['notSubmitted' => true]);
    check(MapleUpgrade::resumable($order->refresh()), 'Released order cannot be refunded or resumed');
    // The process stopped after recording payment, before submitting.
    DB::table('order')->where('id', $order->id)->update(['shared_error' => MapleUpgrade::PENDING, 'secret' => MapleUpgrade::SUBMITTING,
        'pay_time' => '2026-01-01 00:00:00']);
    array_map('unlink', glob(BASE_PATH . '/runtime/throttle/*') ?: []);
    $row = $order->refresh()->getAttributes();
    MapleUpgrade::refreshRow($row);
    check($row['secret'] === MapleUpgrade::RESUME && $order->refresh()->shared_error === MapleUpgrade::REAUTHORIZE, 'Interrupted payment');
    echo "Gateway fees, duplicate and late payment, reauthorization, rejection, timeout and reconciliation passed.\n";

    // A member order is held if review is required. Changing the access scope does not affect an open order.
    $GLOBALS['review'] = true;
    $order = $buy();
    $count = count($sent());
    $notify($order);
    check($order->refresh()->status === 1 && $order->shared_error === null && $order->delivery_status === 0 && count($sent()) === $count,
        'Reviewed order was submitted');
    $GLOBALS['review'] = false;
    $order = $buy();
    $state = $call('publishUpgrade', ['mode' => 'open'] + $scope);
    check($state['mode'] === 'open' && $state['verified'] && $state['cardId'] === ''
        && (int)DB::table('category')->where('name', 'ChatGPT 会员升级')->value('hide') === 0
        && MapleUpgrade::openTo((int)$upgradeItem->id, 0), 'Public opening');
    check(MapleUpgrade::target($upgradeItem->refresh()->load('shared'), 1) === $target, 'Access scope changed the order terms');
    $home = new \App\Controller\User\Api\Index();
    (new \ReflectionProperty($home, 'shop'))->setValue($home, $shop);
    (new \ReflectionProperty($home, 'order'))->setValue($home, $orders);
    Context::set(\App\Consts\User::SESSION, null);
    $public = $home->commodityDetail((int)$upgradeItem->id)['data'];
    check($public['maple_open'] === true && $public['stock_state'] === 3 && $public['widget'] === []
        && !isset($public['shared_code']), 'Open product detail');
    Context::set(\App\Consts\User::SESSION, $buyer);
    Http::$responses = [$job('upg_5', 'queued')];
    $notify($order);
    check($order->refresh()->shared_error === MapleUpgrade::RUNNING && !isset(json_decode((string)$sent()[$count][0]->getBody(), true)['cardId']),
        'Paid order did not continue after a scope change');
    $order = $buy();
    check($call('publishUpgrade', ['mode' => 'closed'] + $scope)['mode'] === 'closed'
        && !MapleUpgrade::openTo((int)$upgradeItem->id, 1) && $upgradeItem->refresh()->status === 1, 'Closing the product');
    DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->update(['snapshot' => '{']);
    DB::table('commodity')->where('id', $upgradeItem->id)->update(['shared_code' => $directItem->shared_code, 'maple_upgrade' => null]);
    $count = count(Http::$requests);
    check($notify($order) === 'accepted', 'Damaged snapshot blocked payment');
    check($order->refresh()->status === 1 && $order->delivery_status === 0 && str_contains($order->shared_error, '不符')
        && !MapleUpgrade::resumable($order) && count(Http::$requests) === $count && Http::$responses === [], 'Changed product triggered fulfillment');
    echo "Review hold, public opening, scope changes and damaged snapshot holds passed.\n";
}
