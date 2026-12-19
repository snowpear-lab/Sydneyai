<?php
declare(strict_types=1);

// Run with PHP CLI, pdo_sqlite, mbstring and bcmath. Never sends network requests.
namespace App\Util {
    use GuzzleHttp\Client;
    use GuzzleHttp\Promise\Create;
    use GuzzleHttp\Psr7\Response;
    use Illuminate\Database\Capsule\Manager as DB;

    final class Http
    {
        public static array $requests = [];
        public static array $responses = [];

        public static function make(array $options = []): Client
        {
            return new Client(['handler' => static function ($request, $opts) use ($options) {
                self::$requests[] = [$request, $opts, $options, DB::connection()->transactionLevel()];
                if (!self::$responses) {
                    throw new \LogicException('Unexpected MaplePass request');
                }
                $response = array_shift(self::$responses);
                if ($response instanceof \Closure) {
                    $response = $response();
                }
                if (is_array($response)) {
                    $response = new Response(200, [], json_encode($response, JSON_THROW_ON_ERROR));
                }
                return Create::promiseFor($response);
            }]);
        }
    }
}

namespace {
    use App\Controller\Admin\Api\Store;
    use App\Model\Commodity;
    use App\Model\Manage;
    use App\Model\Order;
    use App\Model\Shared;
    use App\Service\Bind\Order as Orders;
    use App\Service\Bind\Shared as Stores;
    use App\Service\ManualOrderDelivery;
    use App\Service\MapleCardRequest;
    use App\Service\MapleCdk;
    use App\Service\MaplePass;
    use App\Util\Context;
    use App\Util\Http;
    use GuzzleHttp\Psr7\Response;
    use Illuminate\Database\Capsule\Manager as DB;
    use Kernel\Exception\JSONException;

    if (PHP_SAPI !== 'cli') {
        exit;
    }

    ob_start();
    define('BASE_PATH', sys_get_temp_dir() . '/sydneyai-test-' . bin2hex(random_bytes(8)) . '/');
    if (!mkdir(BASE_PATH, 0700)) {
        throw new RuntimeException('Cannot prepare a temporary test directory');
    }
    require dirname(__DIR__) . '/vendor/autoload.php';
    register_shutdown_function(static function () {
        $files = new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(BASE_PATH);
    });
    function lang($text): string { return (string)$text; }
    function hook($event, ...$args): void
    {
        if ($event === \App\Consts\Hook::USER_API_ORDER_DELIVERY_BEGIN && !empty($GLOBALS['review'])) {
            $args[0]->escalate(\App\Entity\RiskContext::REVIEW, 'test');
        }
    }
    function check(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }
    function rejects(callable $action, string $message = ''): void
    {
        try {
            $action();
        } catch (JSONException $error) {
            check(str_contains($error->getMessage(), $message), 'Unexpected error: ' . $error->getMessage());
            return;
        }
        throw new RuntimeException('Expected rejection ' . $message);
    }
    function api(Store $controller, string $action, array $params = []): array
    {
        $_POST = ['id' => 1, 'action' => $action, 'secret_payload' => json_encode($params)];
        return $controller->maple()['data'];
    }
    function lastHttp(): array
    {
        return Http::$requests[array_key_last(Http::$requests)];
    }
    function createOrder(Commodity $product, int $quantity = 2): Order
    {
        $order = new Order();
        $order->commodity_id = $product->id;
        $order->trade_no = '20261219' . str_pad((string)(Order::count() + 1), 10, '0', STR_PAD_LEFT);
        $order->card_num = $quantity;
        $order->maple_cdk_target = MapleCdk::target($product, $quantity);
        $order->save();
        return $order->refresh();
    }
    function paid(Orders $orders, Order $order, int $mode = 2): array
    {
        $before = count(Http::$requests);
        [, $notice] = DB::transaction(static function () use ($orders, $order, $mode) {
            return (new ReflectionMethod($orders, 'payWithNotice'))->invoke($orders, $order, $mode);
        });
        check(count(Http::$requests) === $before, 'Issued inside payment');
        return $notice;
    }
    function finish(Orders $orders, array $notice): Order
    {
        return (new ReflectionMethod($orders, 'finishMapleDelivery'))->invoke($orders, $notice)[0]->refresh();
    }

    $db = new DB();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fixture_']);
    $db->setAsGlobal();
    $db->bootEloquent();
    $connection = DB::connection();
    $connection->setPdo(new class('sqlite::memory:') extends PDO {
        public function exec(string $statement): int|false
        {
            // SQLite transactions are serializable by default.
            return strtolower($statement) === 'set session transaction isolation level serializable' ? 0 : parent::exec($statement);
        }
    });
    $connection->statement('CREATE TABLE fixture_shared(id integer primary key, name text, type integer, app_id text, app_key text, domain text, currency text, currency_rate text, factory_base integer, balance real, create_time text)');
    $connection->statement('CREATE TABLE fixture_commodity(id integer primary key, shared_id integer, shared_code text, owner int, contact_type int, delivery_way int, price real, user_price real, factory_price real, shared_amount_sync int, shared_config_sync int, shared_premium_type int, shared_premium real, config text, draft_status int, draft_premium real, widget text, stock int, shared_stock text, minimum int, maximum int)');
    $connection->statement('CREATE TABLE fixture_order(id integer primary key, trade_no text unique, commodity_id integer, pay_id int, card_num integer, secret text, shared_error text, delivery_status int default 0, status int default 0, refund_status int default 0, pay_time text)');
    $connection->statement('CREATE TABLE fixture_pay(id integer primary key)');
    $connection->statement('CREATE TABLE fixture_manage_log(id integer primary key, email text, nickname text, content text, create_time text, create_ip text, ua text, risk integer)');
    Context::set('_DB_CONFIG_SNAPSHOT', ['currency_code' => 'CNY', 'currency_rate' => '1', 'currency_decimals' => '2',
        'force_login' => '0', 'callback_domain' => '', "\0complete" => '1']);
    $_SERVER['HTTP_USER_AGENT'] = 'Integration test';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $manage = new Manage();
    $manage->type = 0;
    $manage->nickname = 'tester';
    $manage->email = 'owner@example.invalid';
    Context::set(\App\Consts\Manage::SESSION, $manage);
    $controller = new Store();
    $stores = new Stores();
    $orders = new Orders();
    (new ReflectionProperty($controller, 'shared'))->setValue($controller, $stores);
    (new ReflectionProperty($orders, 'shared'))->setValue($orders, $stores);
    $key = 'mp_live_' . 'fixture';
    $client = new MaplePass($key);
    $wallet = ['data' => ['wallet' => ['balanceUsdt' => '56.75']]];
    Http::$responses[] = $wallet;
    $_POST = ['type' => 7, 'app_id' => 'maple_card', 'app_key' => $key];
    check($controller->save()['data']['id'] === 1, 'Create card store');
    $store = Shared::findOrFail(1);
    check($store->balance === 56.75 && $store->app_id === 'maple_card' && !str_contains($store->toJson(), $key), 'Wallet store');
    check(str_ends_with(lastHttp()[0]->getUri()->getPath(), '/cards/wallet'), 'Wallet URL');
    rejects(fn() => api($controller, 'open'), '后台');
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    rejects(fn() => api($controller, 'recharge'), '确认');
    rejects(fn() => api($controller, 'invalid'), '不支持');
    rejects(fn() => api($controller, 'createCdks', ['confirm' => true]), '编号');
    check(count(Http::$requests) === 1, 'Unconfirmed API request');

    $session = ['authSessionJson' => '{"accessToken":"test-session","sessionToken":"test-cookie"}'];
    $plan = ['planId' => 'plus-monthly', 'checkoutCountry' => 'PH'];
    $opening = ['productCode' => 'P5556XV', 'initialAmount' => '20.05', 'idempotencyKey' => 'open_1'];
    $confirmed = ['confirm' => true];
    $task = ['taskId' => 'upg_1'];
    $payment = ['cardId' => '104829'];
    $manual = ['paymentMode' => 'card', 'card' => ['number' => '4242424242424242', 'cvc' => '123', 'expMonth' => '08', 'expYear' => '2099']];
    $cdk = $plan + ['quantity' => 2, 'requestId' => str_repeat('a', 32)];
    $codes = ['MPC-TEST-1', 'MPC-TEST-2'];
    $cases = [
        'config' => ['GET', '/upgrades/config', []],
        'accountCheck' => ['POST', '/upgrades/account-check', $session],
        'quote' => ['POST', '/upgrades/quote', $session + ['targetPlan' => 'plus']],
        'upgrade' => ['POST', '/upgrades', $plan + $session + $payment + ['clientOrderId' => 'ord_1', 'autoOpenCard' => true, 'autoRechargeCard' => true, 'cancelAutoRenew' => true]],
        'task' => ['GET', '/upgrades/upg_1', $task],
        'cancel' => ['POST', '/upgrades/upg_1/cancel', $task],
        'subscriptionCancel' => ['POST', '/upgrades/subscription-cancel', $session],
        'subscriptionRenew' => ['POST', '/upgrades/subscription-renew', $session + ['cardId' => 'vc_123']],
        'invoice' => ['GET', '/upgrades/upg_1/invoice', $task],
        'cardProducts' => ['GET', '/cards/products', []],
        'wallet' => ['GET', '/cards/wallet', []],
        'ledger' => ['GET', '/cards/wallet/ledger?page=1&pageSize=50&kind=OPEN&orderId=ord_1&startAt=2026-01-01T00%3A00%3A00Z&endAt=2026-02-01T00%3A00%3A00Z',
            ['page' => 1, 'pageSize' => 50, 'kind' => 'OPEN', 'orderId' => 'ord_1', 'startAt' => '2026-01-01T00:00:00Z', 'endAt' => '2026-02-01T00:00:00Z']],
        'open' => ['POST', '/cards/open', $opening],
        'batchOpen' => ['POST', '/cards/batch-open', $opening + ['quantity' => '20']],
        'recharge' => ['POST', '/cards/104829/recharge', $payment + ['amountUsd' => '20', 'idempotencyKey' => 'rech_1']],
        'transactions' => ['GET', '/cards/104829/transactions', $payment],
        'cdks' => ['GET', '/cdks', []],
        'createCdks' => ['POST', '/cdks', $cdk],
        'voidCdk' => ['POST', '/cdks/void', ['code' => 'MPC-TEST-3']],
    ];
    foreach ($cases as $action => [$method, $path, $input]) {
        Http::$responses[] = $action === 'createCdks' ? ['data' => ['cdks' => $codes]] : ['job' => ['id' => 'job_1']];
        $result = api($controller, $action, $input + $confirmed + ['unused' => 'never-send']);
        [$request, $opts, $transport] = lastHttp();
        check($request->getMethod() === $method && (string)$request->getUri() === MaplePass::DOMAIN . '/api/v1/wholesale' . $path, $action . ' route');
        check($request->getHeaderLine('x-api-key') === $key && str_starts_with($request->getHeaderLine('User-Agent'), 'Sydneyai/')
            && !$opts['allow_redirects'] && $opts['verify'] === true, $action . ' transport');
        check(!str_contains((string)$request->getBody(), 'never-send') && !str_contains((string)$request->getBody(), 'requestId'), $action . ' extra fields');
        if ($method === 'POST') {
            check($transport['handler'] instanceof \GuzzleHttp\Handler\StreamHandler, 'POST transport');
        }
        if ($action === 'upgrade') {
            $body = json_decode((string)$request->getBody(), true);
            check($body['cardId'] === 104829 && $body['autoOpenCard'] === true && $body['autoRechargeCard'] === true && $body['cancelAutoRenew'] === true, 'Card options');
        }
        if ($action === 'createCdks') {
            check($result['cdks'] === $codes, 'Manual CDKs');
        }
    }
    rejects(fn() => api($controller, 'createCdks', $cdk + $confirmed), '已提交');
    $base = $plan + $session + ['clientOrderId' => 'order_2'];
    check(MapleCardRequest::build('upgrade', $base + $manual)[2]['card'] === $manual['card'], 'Custom card');
    check(MapleCardRequest::build('upgrade', $base + ['paymentMode' => 'original_card'])[2]['paymentMode'] === 'original_card', 'Original card');
    check(MapleCardRequest::build('upgrade', $base + ['autoOpenCard' => true])[2]['autoOpenCard'], 'Auto open');
    check(MapleCardRequest::build('subscriptionRenew', $session + $manual)[2]['card'] === $manual['card'], 'Renew');
    foreach ([
        ['batchOpen', $opening + ['quantity' => 21]], ['createCdks', $plan + ['quantity' => 1001]],
        ['voidCdk', ['code' => '../bad']], ['task', ['taskId' => '../config']], ['upgrade', $base],
        ['accountCheck', ['authSessionJson' => '{}']], ['ledger', ['pageSize' => 51]],
        ['ledger', ['startAt' => '2026-02-31T00:00:00Z']], ['quote', $session + ['targetPlan' => 'other']],
        ['recharge', $payment + ['amountUsd' => '0.001']], ['upgrade', $base + ['autoOpenCard' => 'false']],
        ['subscriptionRenew', $session + ['paymentMode' => 'original_card']],
    ] as [$action, $invalid]) {
        rejects(fn() => MapleCardRequest::build($action, $invalid));
    }
    check(count(Http::$requests) === count($cases) + 1, 'Replayed manual issue');
    echo "19 card endpoints, parameter boundaries, confirmation and duplicate request guards passed.\n";

    foreach ([
        [new Response(403, ['Server' => 'cloudflare'], '<html>Challenge</html>'), 'Cloudflare'],
        [new Response(401, [], '{"error":"AUTH_INVALID"}'), '密钥'],
        [new Response(403, [], '{"error":{"code":"IP_NOT_ALLOWED"}}'), '出口 IP'],
        [new Response(403, [], '{"error":"SCOPE_DENIED"}'), '权限'],
        [new Response(429), '频繁'], [new Response(503, [], 'not json'), '未返回 JSON'],
    ] as [$response, $hint]) {
        Http::$responses[] = $response;
        rejects(fn() => $client->walletBalance(), $hint);
    }
    Http::$responses[] = ['accessToken' => 'test-session', 'request' => $session, 'apiKey' => $key, 'card' => $manual['card'], 'echo' => $key . 'test-sessiontest-cookie', 'job' => ['id' => 'test_id']];
    $clean = json_encode(api($controller, 'upgrade', $confirmed + $base + $manual));
    foreach ([$key, 'test-session', 'test-cookie', '4242424242424242', '123'] as $value) {
        check(!str_contains($clean, $value) && !str_contains(json_encode(DB::table('manage_log')->get()), $value), 'Secret leakage');
    }
    check(str_contains($clean, 'test_id'), 'Job ID removed');
    echo "Connection diagnostics and redaction passed.\n";

    $config = $confirmed + $plan + ['title' => 'Fixture', 'unit_price_usdt' => '20.10', 'max_quantity' => 2, 'in_stock' => true];
    rejects(fn() => api($controller, 'configure', $config), '汇率');
    $_POST = ['id' => 1, 'type' => 7, 'app_key' => '', 'currency_rate' => '7.25'];
    Http::$responses[] = $wallet;
    check($controller->save()['data']['id'] === 1 && $store->refresh()->app_id === 'maple_card', 'Card-only store edit');
    rejects(fn() => api($controller, 'configure', ['unit_price_usdt' => '0.10'] + $config), '成本');
    $item = api($controller, 'configure', $config);
    check($item['product'] === 'cdk:PH:plus-monthly' && count(api($controller, 'catalog')['products']) === 1, 'Catalog');
    $store->refresh();
    $catalog = $stores->items($store);
    check($catalog[0]['children'][0]['price'] === '145.73' && count($catalog) === 1, 'Catalog conversion');
    $db->table('commodity')->insert(['id' => 1, 'shared_id' => 1, 'shared_code' => $item['product'], 'owner' => 0, 'delivery_way' => 1,
        'shared_amount_sync' => 1, 'shared_config_sync' => 1, 'shared_premium_type' => 0, 'shared_premium' => 5, 'config' => '']);
    $product = Commodity::findOrFail(1);
    $stores->syncRemoteItem($product);
    $product->refresh();
    check($product->maximum === 2 && (float)$product->price === 150.73, 'CDK sync');
    Http::$responses[] = $wallet;
    check((float)$stores->getValuation($product, $store, $item['product'], 2) === 291.45, 'Full cost conversion');
    Http::$responses[] = ['walletBalanceUsdt' => '0.19'];
    rejects(fn() => $stores->getValuation($product, $store, $item['product'], 2), '暂不可售');
    rejects(fn() => $stores->trade($store, $product, '', 1, 0, 0, '', '', [], null, 'unpaid'), '付款');
    check(!str_contains($store->toJson(), 'plus-monthly'), 'Internal data exposed');
    echo "Pricing, inventory, catalog and wallet fee checks passed.\n";

    $order = createOrder($product);
    $before = count(Http::$requests);
    rejects(fn() => MapleCdk::issueForOrder($order), '订单状态');
    $notice = paid($orders, $order, 1);
    $duplicate = [clone $notice[0], false];
    rejects(fn() => DB::transaction(fn() => MapleCdk::issueForOrder($order)), '付款事务');
    Http::$responses[] = ['cdks' => [['code' => $codes[0], 'status' => 'UNUSED'] + $plan, ['code' => $codes[1]]]];
    $sent = finish($orders, $notice);
    check($sent->delivery_status === 1 && $sent->shared_error === null && str_contains($sent->secret, 'https://maple11.app/?code=' . $codes[1]), 'Automatic CDK delivery');
    check(lastHttp()[3] === 0 && json_decode((string)lastHttp()[0]->getBody(), true) === $plan + ['quantity' => 2], 'Post-commit request');
    check(finish($orders, $duplicate)->secret === $sent->secret && count(Http::$requests) === $before + 1, 'Duplicate automatic issue');
    check(!str_contains($sent->toJson(), 'maple_cdk_target'), 'Internal delivery target exposed');
    rejects(fn() => $orders->retrySharedDelivery($sent), '已发货');
    $before = count(Http::$requests);
    $review = true;
    $held = finish($orders, paid($orders, createOrder($product)));
    $review = false;
    check(!$held->delivery_status && !$held->shared_error && count(Http::$requests) === $before, 'Review bypass');
    $notice = paid($orders, createOrder($product));
    $notice[0]->refund_status = Order::REFUND_DONE;
    $notice[0]->save();
    $refunded = finish($orders, $notice);
    check(!$refunded->delivery_status && count(Http::$requests) === $before, 'Issued after refund');
    rejects(fn() => ManualOrderDelivery::deliver($refunded->id, 'invalid', true), '退款');
    $notice = paid($orders, createOrder($product));
    $db->table('commodity')->where('id', 1)->update(['shared_code' => 'something_else']);
    check(!finish($orders, $notice)->delivery_status && count(Http::$requests) === $before, 'Issued after rebind');
    $db->table('commodity')->where('id', 1)->update(['shared_code' => $product->shared_code]);
    $notice = paid($orders, createOrder($product));
    Http::$responses[] = static function () use ($notice, $codes) {
        Order::query()->whereKey($notice[0]->id)->update(['refund_status' => Order::REFUND_DONE]);
        return ['cdks' => $codes];
    };
    $late = finish($orders, $notice);
    check(!$late->delivery_status && !str_contains($late->secret, 'MPC-'), 'Issued during refund');
    rejects(fn() => $orders->retrySharedDelivery($late), '退款');
    $notice = paid($orders, createOrder($product));
    Http::$responses[] = ['codes' => $codes];
    MapleCdk::issueForOrder($notice[0]);
    $before = count(Http::$requests);
    $recovered = DB::transaction(fn() => $orders->retrySharedDelivery(Order::query()->lockForUpdate()->find($notice[0]->id)));
    check($recovered->delivery_status === 1 && count(Http::$requests) === $before, 'Recovery replayed POST');
    foreach ([
        ['cdks' => [$codes[0]]], ['cdks' => [$codes[0], $codes[0]]], ['cdks' => [$codes[0], 'not-a-code']],
        ['cdks' => [$codes[0], ['code' => $codes[1], 'status' => 'USED']]],
        ['cdks' => [$codes[0], ['code' => $codes[1], 'planId' => 'other']]],
        new Response(402, [], '{"error":"INSUFFICIENT_CARD_WALLET_BALANCE"}'),
        static fn() => throw new RuntimeException('timeout'),
    ] as $bad) {
        $notice = paid($orders, createOrder($product));
        $retry = [clone $notice[0], false];
        $before = count(Http::$requests);
        Http::$responses[] = $bad;
        $pending = finish($orders, $notice);
        check($pending->status === 1 && $pending->delivery_status === 0 && $pending->shared_error && !str_contains($pending->secret, 'MPC-'), 'Unsafe delivery');
        rejects(fn() => $orders->retrySharedDelivery($pending), '回执');
        finish($orders, $retry);
        check(count(Http::$requests) === $before + 1, 'Uncertain POST replayed');
    }
    check(Http::$responses === [], 'Unused responses');
    echo "Payment, review, retry, refund, race and invalid receipt checks passed.\n";

    // Exercise the checkout entry point, including the balance debit and the response returned to a buyer.
    $_SERVER['HTTP_HOST'] = 'fixture.invalid';
    $_SERVER['REQUEST_URI'] = '/user/api/order/trade';
    $_SERVER['HTTPS'] = 'on';
    $connection->statement('CREATE TABLE fixture_business(id integer primary key, subdomain text, topdomain text)');
    $connection->statement('CREATE TABLE fixture_user(id integer primary key, balance real, status integer, pid integer, recharge real)');
    $connection->statement('CREATE TABLE fixture_bill(id integer primary key, owner integer, type integer, currency integer, balance real, amount real, log text, create_time text)');
    $connection->statement('CREATE TABLE fixture_config(id integer primary key, "key" text, value text)');
    foreach (['handle text', 'commodity int', 'pay_config_id int'] as $column) {
        $connection->statement('ALTER TABLE fixture_pay ADD COLUMN ' . $column);
    }
    foreach (['amount real', 'owner int', 'user_id int', 'widget text', 'leave_message text', 'create_time text', 'create_ip text',
              'create_device int', 'contact text', 'request_no text', 'rent real', 'gateway_amount real'] as $column) {
        $connection->statement('ALTER TABLE fixture_order ADD COLUMN ' . $column);
    }
    $connection->statement('ALTER TABLE fixture_commodity ADD COLUMN status int default 1');
    $db->table('pay')->insert(['id' => 1, 'handle' => '#system', 'commodity' => 1]);
    $db->table('user')->insert(['id' => 1, 'balance' => 400, 'status' => 1, 'pid' => 0, 'recharge' => 0]);
    $shop = new \App\Service\Bind\Shop();
    (new ReflectionProperty($shop, 'shared'))->setValue($shop, $stores);
    \Kernel\Container\Di::inst()->set(\App\Service\Shop::class, $shop);
    $checkout = ['item_id' => 1, 'contact' => 'buyer@example.invalid', 'num' => 1, 'card_id' => 0, 'pay_id' => 1,
        'device' => 0, 'password' => '', 'coupon' => '', 'race' => '', 'request_no' => 'fixture-order', 'sku' => []];
    $buyer = \App\Model\User::findOrFail(1);
    Http::$responses[] = $wallet;
    Http::$responses[] = ['cdks' => ['MPC-BUYER-001']];
    $receipt = $orders->trade($buyer, null, $checkout);
    $purchased = Order::query()->where('trade_no', $receipt['tradeNo'])->firstOrFail();
    check($purchased->maple_cdk_target === '1|' . $product->shared_code . '|1' && $purchased->delivery_status === 1
        && !$receipt['delivery_pending'] && str_contains($receipt['secret'], 'MPC-BUYER-001')
        && $buyer->refresh()->balance === 249.27 && DB::table('bill')->count() === 1, 'Balance checkout failed');
    Http::$responses[] = $wallet;
    rejects(fn() => $orders->trade($buyer, null, $checkout), 'request ID');
    check(DB::table('bill')->count() === 1 && Http::$responses === [], 'Duplicate balance purchase');
    echo "Balance checkout and repeated order number passed.\n";

    // Substitute only the gateway's parsing of a verified notification. Exercise the actual
    // order matching, amount check, callback transaction, fulfillment and duplicate guard.
    $gateway = new class extends Orders {
        public function callbackInitialize(\App\Model\Pay $pay, array $map, ?array $payConfig = null): array
        {
            return $map + ['success' => 'accepted'];
        }
    };
    (new ReflectionProperty(Orders::class, 'shared'))->setValue($gateway, $stores);
    \Kernel\Util\Context::set('pay_profile_value_Fixture_1', ['fixture' => true]);
    $db->table('pay')->insert(['id' => 2, 'handle' => 'Fixture', 'commodity' => 1, 'pay_config_id' => 1]);
    $order = createOrder($product, 1);
    $order->pay_id = 2;
    $order->amount = 150.73;
    $order->save();
    $callback = ['trade_no' => $order->trade_no, 'amount' => '150.73'];
    $before = count(Http::$requests);
    rejects(fn() => $gateway->callback($order->trade_no, ['amount' => '0.01'] + $callback));
    check($order->refresh()->status === 0 && count(Http::$requests) === $before, 'Issued on mismatched payment');
    Http::$responses[] = ['cdks' => ['MPC-GATEWAY-001']];
    check($gateway->callback($order->trade_no, $callback) === 'accepted', 'Callback acknowledgement');
    rejects(fn() => $gateway->callback($order->trade_no, $callback));
    check($order->refresh()->delivery_status === 1 && str_contains($order->secret, 'MPC-GATEWAY-001')
        && count(Http::$requests) === $before + 1 && lastHttp()[3] === 0, 'Payment callback replay');
    echo "Gateway amount, acknowledgement and duplicate callback passed.\n";
    ob_end_flush();
}
