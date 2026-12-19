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
    foreach (['coupon int', 'shared_sync int'] as $column) {
        $connection->statement('ALTER TABLE fixture_commodity ADD COLUMN ' . $column);
    }
    $connection->statement('ALTER TABLE fixture_order ADD COLUMN pay_cost real');
    $connection->statement('ALTER TABLE fixture_order ADD COLUMN pay_url text');
    $connection->statement('ALTER TABLE fixture_pay ADD COLUMN cost real default 0');
    $connection->statement('ALTER TABLE fixture_pay ADD COLUMN cost_type int default 0');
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
        'currency' => 'CNY', 'planId' => 'subscription-upgrade', 'checkoutCountry' => 'AUTO', 'targetPlan' => 'AUTO',
        'category' => 2, 'title' => 'Membership', 'autoRechargeCapUsd' => '600'];
    rejects(fn() => $call('publishUpgrade', ['autoRechargeCapUsd' => '1000.01'] + $offer), '上限');
    rejects(fn() => $call('publishUpgrade', ['pricing' => 'fixed'] + $offer), '20%');
    Http::$responses[] = $plans;
    $listed = $call('publishUpgrade', $offer);
    $upgradeItem = Commodity::with('shared')->findOrFail($listed['id']);
    check($upgradeItem->status === 1 && $upgradeItem->maximum === 1 && $upgradeItem->widget === '[]', 'Upgrade listing');
    Http::$responses[] = $plans;
    rejects(fn() => $call('publishUpgrade', $offer), '已入库');
    check($stores->getItemStock($upgradeItem, $direct, $upgradeItem->shared_code) === '1'
        && !$stores->inventoryState($direct, $upgradeItem, 0, 2, '') && !$stores->syncRemoteItem($upgradeItem), 'Upgrade stock');
    rejects(fn() => $orders->valuation($upgradeItem), '报价');
    rejects(fn() => $stores->getValuation($upgradeItem, $direct, $upgradeItem->shared_code, 1), '报价');
    $accountData = ['country' => 'PH', 'source' => 'plus'];
    $priceData = ['amount' => '640', 'currency' => 'PHP', 'amountUsd' => '10.00', 'billingCountry' => 'PH', 'targetPlan' => 'pro5x'];
    $calculate = static fn($price, $account, $wallet) => MapleUpgradePricing::calculate($upgradeItem, $account, 'pro5x', $price, $plans, $wallet);
    $p = $calculate($priceData, $accountData, $fees);
    check($p['base'] === '89.04' && $p['cost'] === '74.20', 'Markup must include service and opening fees');
    rejects(fn() => $calculate(['currency' => 'USD'] + $priceData, $accountData, $fees), '金额不一致');
    rejects(fn() => $calculate(['amount' => '640', 'currency' => 'PHP'], $accountData, $fees), '结算金额');
    rejects(fn() => $calculate(['amountUsd' => '600.01'] + $priceData, $accountData, $fees), '自动充值');
    rejects(fn() => $calculate(['checkoutCountry' => 'US'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate(['targetPlan' => 'plus'] + $priceData, $accountData, $fees), '不一致');
    rejects(fn() => $calculate($priceData, ['country' => 'JP'] + $accountData, $fees), '地区');
    rejects(fn() => $calculate($priceData, $accountData, ['openFeeUsdt' => null] + $fees), '费用');
    check(!str_contains(json_encode(MapleUpgrade::redactWidget(['authSessionJson' => ['value' => 'private-fixture']])), 'private-fixture'), 'Legacy widget exposure');
    echo "Upgrade listing, eligibility, stock isolation, regional amounts, cap, currency and fee checks passed.\n";

    Context::set(\App\Consts\User::SESSION, $buyer);
    $api = new \App\Controller\User\Api\Maple();
    $query = static function (array $params) use ($api, $upgradeItem) {
        $_POST = ['item_id' => $upgradeItem->id] + $params;
        return $api->upgradeQuote()['data'];
    };
    $authorized = ['authorized' => '1', 'secret_payload' => json_encode(['accessToken' => 'private-fixture'])];
    rejects(fn() => $query(['authorized' => '0'] + $authorized), '授权');
    $makeQuote = static function () use ($query, $authorized, $plans, $priceData, $fees): array {
        Http::$responses[] = ['data' => ['job' => ['id' => 'checking']]];
        $start = $query($authorized);
        check($start['status'] === 'checking', 'No detected job');
        $token = ['maple_quote_token' => $start['token']];
        Http::$responses[] = ['job' => ['id' => 'checking', 'state' => 'succeeded', 'result' => [
            'billingCountry' => 'PH', 'currentPlan' => 'plus', 'email' => 'private-fixture',
        ]]];
        Http::$responses[] = $plans;
        $choices = $query($token);
        check($choices['status'] === 'select' && $choices['targets'] === ['pro5x', 'pro20x'] && $choices['country'] === 'PH'
            && !str_contains(json_encode($choices), 'private-fixture'), 'Wrong choice or private field exposed');
        rejects(fn() => $query($token + ['targetPlan' => 'plus']), '请选择');
        Http::$responses[] = ['job' => ['id' => 'pricing', 'status' => 'running']];
        $poll = $query($token + ['targetPlan' => 'pro5x']);
        check($poll['status'] === 'quoting', 'No quote job');
        Http::$responses[] = ['job' => ['id' => 'pricing', 'status' => 'succeeded', 'result' => ['quote' => $priceData]]];
        Http::$responses[] = $plans;
        Http::$responses[] = $fees;
        $ready = $query($token);
        check($ready['status'] === 'ready' && $ready['amount'] === '89.04' && $ready['currency'] === 'CNY'
            && !isset($ready['cost']) && !isset($ready['principal']) && !isset($ready['sealed']), 'Quote mismatch');
        return $token + ['maple_country' => 'PH', 'maple_target' => 'pro5x', 'maple_expected' => '89.04',
            'maple_confirmed' => '1', 'maple_payable' => '89.04'];
    };
    $map = ['item_id' => $upgradeItem->id, 'request_no' => ''] + $checkout;
    rejects(fn() => $orders->trade($buyer, null, $map), '报价');
    $quote = $makeQuote();
    $stateKey = 'maple_quote_' . $upgradeItem->id;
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
    Http::$responses[] = ['job' => ['id' => 'upgrading', 'status' => 'running', 'account' => 'private-fixture']];
    $result = $orders->trade($buyer, null, $quote + $map);
    $paidOrder = Order::query()->where('trade_no', $result['tradeNo'])->firstOrFail();
    $body = json_decode((string)lastHttp()[0]->getBody(), true);
    check($result['delivery_pending'] && $paidOrder->status === 1 && $paidOrder->delivery_status === 0 && $paidOrder->amount == 89.04
        && $paidOrder->rent == 74.20 && $buyer->refresh()->balance === 5.18 && $body['checkoutCountry'] === 'PH'
        && $body['targetPlan'] === 'pro5x' && $body['upgradePath'] === 'plus_to_pro5x' && $body['autoRechargeCapUsd'] == 10
        && $body['autoOpenCard'] && $body['autoRechargeCard'] && lastHttp()[3] === 0, 'Paid order or upgrade mismatch');
    check(!glob(BASE_PATH . '/runtime/maple-upgrade/*.json')
        && !str_contains(json_encode([$paidOrder->getAttributes(), DB::table('maple_upgrade_quote')->get(),
            DB::table('maple_upgrade_issue')->get(), $result]), 'private-fixture'), 'Private field persisted');
    Session::set($stateKey, $readyState);
    rejects(fn() => $orders->trade($buyer, null, $quote + $map), '已创建订单');
    Http::$responses[] = ['job' => ['id' => 'upgrading', 'status' => 'succeeded']];
    MapleUpgrade::refreshTask($paidOrder);
    check($paidOrder->delivery_status === 1 && !str_contains($paidOrder->secret, 'private-fixture'), 'Successful job not delivered');
    echo "Asynchronous lookup, exact 89.04 debit, buyer isolation, rollback, replay and pending fulfillment passed.\n";

    DB::table('pay')->where('id', 2)->update(['cost_type' => 1, 'cost' => 0.025]);
    $quote = $makeQuote();
    $online = ['pay_id' => 2, 'maple_payable' => '91.26'] + $quote + $map;
    rejects(fn() => $orders->trade($buyer, null, ['maple_payable' => '89.04'] + $online), '实付');
    $purchase = $orders->trade($buyer, null, $online);
    $order = Order::query()->where('trade_no', $purchase['tradeNo'])->firstOrFail();
    check($order->amount == 91.26 && $order->gateway_amount == 91.26 && $order->status === 0, 'Gateway charge mismatch');
    $callback = ['trade_no' => $order->trade_no, 'amount' => '91.26'];
    rejects(fn() => $gateway->callback($order->trade_no, ['amount' => '89.04'] + $callback));
    Http::$responses[] = ['task' => ['id' => 'instant', 'status' => 'succeeded']];
    check($gateway->callback($order->trade_no, $callback) === 'accepted' && $order->refresh()->delivery_status === 1, 'Gateway fulfillment');
    rejects(fn() => $gateway->callback($order->trade_no, $callback));
    $purchase = $orders->trade($buyer, null, ['pay_id' => 2, 'maple_payable' => '91.26'] + $makeQuote() + $map);
    $trade = $purchase['tradeNo'];
    DB::table('maple_upgrade_quote')->where('trade_no', $trade)->update(['expires_at' => time() - 1]);
    $count = count(Http::$requests);
    check($gateway->callback($trade, ['trade_no' => $trade, 'amount' => '91.26']) === 'accepted', 'Late notification must be accounted');
    $order = Order::query()->where('trade_no', $trade)->firstOrFail();
    check($order->status === 1 && $order->delivery_status === 0 && count(Http::$requests) === $count
        && !glob(BASE_PATH . '/runtime/maple-upgrade/*.json') && Http::$responses === [], 'Late payment charged upstream');
    echo "Gateway fee confirmation, duplicate rejection and late-payment hold passed.\n";
}
