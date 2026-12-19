<?php
declare(strict_types=1);

// PHP CLI + pdo_sqlite, mbstring, bcmath, openssl. Both MaplePass and Feishu are simulated.
namespace Kernel\Util {
    final class Log
    {
        public static array $lines = [];
        public static function inst(): self { return new self(); }
        public function write(string $line, string $file): void { self::$lines[] = $line; }
    }
}

namespace App\Model {
    final class Config
    {
        public static function get(string $key): string { return $key === 'currency_code' ? 'USD' : ''; }
        public static function secret(string $key): string { return json_encode($GLOBALS['settings'], JSON_THROW_ON_ERROR); }
    }
}

namespace App\Util {
    use GuzzleHttp\Client;
    use GuzzleHttp\Promise\Create;
    use GuzzleHttp\Psr7\Response;
    use Illuminate\Database\Capsule\Manager as DB;

    final class Http
    {
        public static array $cdks = [];
        public static array $calls = [];
        public static array $posts = [];
        public static array $replies = [];
        public static mixed $nextList = null;
        public static mixed $nextVoid = null;
        public static bool $rejectCard = false;

        public static function withTimeoutLimit(float $seconds, callable $operation): mixed
        {
            \check($seconds > 0 && $seconds <= 6, 'Unbounded upstream call');
            return $operation();
        }

        public static function make(array $options = []): Client
        {
            $options['handler'] = static function ($request) {
                $path = $request->getUri()->getPath();
                $payload = json_decode((string)$request->getBody(), true);
                self::$calls[] = [$request->getMethod(), $path];
                if ($request->getUri()->getHost() === 'open.feishu.cn') {
                    if (str_ends_with($path, '/internal')) {
                        $data = ['code' => 0, 'tenant_access_token' => 'mock-token'];
                    } else {
                        self::$replies[] = [$path, $payload];
                        $data = ['code' => self::$rejectCard ? 230099 : 0];
                        self::$rejectCard = false;
                    }
                } else {
                    \check($request->getHeaderLine('x-api-key') === 'private-store-key', 'Incorrect account');
                    \check(DB::connection()->transactionLevel() === 0, 'Network call inside a transaction');
                    if ($request->getMethod() === 'GET' && $path === '/api/v1/wholesale/cdks') {
                        $data = self::$nextList ?? ['data' => ['cdks' => self::$cdks]];
                        self::$nextList = null;
                    } elseif ($request->getMethod() === 'POST' && $path === '/api/v1/wholesale/cdks/void') {
                        self::$posts[] = $payload;
                        $data = self::$nextVoid ?? ['data' => ['cdk' => ['code' => $payload['code'], 'status' => 'VOIDED']]];
                        self::$nextVoid = null;
                    } else {
                        throw new \LogicException('Unexpected route');
                    }
                }
                if ($data instanceof \Closure) {
                    $data = $data();
                }
                return Create::promiseFor(new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR)));
            };
            return new Client($options);
        }
    }
}

namespace {
    use App\Model\Order;
    use App\Service\FeishuCdk;
    use App\Service\FeishuOrder;
    use App\Util\Http;
    use App\Util\Schema;
    use App\Util\Throttle;
    use Illuminate\Database\Capsule\Manager as DB;
    use Kernel\Exception\JSONException;
    use Kernel\Util\Log;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    ob_start();
    require dirname(__DIR__) . '/vendor/autoload.php';
    define('BASE_PATH', sys_get_temp_dir() . '/feishu-cdk-' . bin2hex(random_bytes(8)));
    function cleanup(): void
    {
        foreach (['throttle', 'schema'] as $dir) {
            $path = BASE_PATH . '/runtime/' . $dir;
            foreach (glob($path . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($path)) {
                rmdir($path);
            }
        }
        foreach ([BASE_PATH . '/runtime', BASE_PATH] as $path) {
            if (is_dir($path)) {
                rmdir($path);
            }
        }
    }
    function check(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }
    function reject(callable $call, string $hint): void
    {
        try {
            $call();
        } catch (JSONException $e) {
            check(str_contains($e->getMessage(), $hint), 'Unexpected rejection ' . $e->getMessage());
            return;
        }
        throw new RuntimeException('Expected rejection ' . $hint);
    }
    function event(string $text, string $sender = 'ou_operator'): array
    {
        return [
            'sender' => ['sender_type' => 'user', 'sender_id' => ['open_id' => $sender]],
            'message' => [
                'chat_id' => 'oc_group', 'chat_type' => 'group', 'message_type' => 'text', 'message_id' => 'om_cdk',
                'content' => json_encode(['text' => $text], JSON_THROW_ON_ERROR),
                'mentions' => str_contains($text, '@_user_1') ? [['key' => '@_user_1']] : [],
            ],
        ];
    }
    function reply(string $text, string $sender = 'ou_operator', array $overrides = []): array
    {
        global $settings;
        $reply = FeishuOrder::buildMessageReply($overrides + $settings, event($text, $sender));
        check($reply['message_id'] === 'om_cdk' && $reply['uuid'] === 'query-om_cdk', 'Incorrect routing');
        safe($reply);
        return $reply['card'];
    }
    function safe(mixed $record): void
    {
        $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['MPC-TEST-', 'MPC-MANUAL-', 'MPC-BULK-', 'MPC-2026', 'private-store-key', 'private-account',
                  'contact@', 'redeemer@', 'private-secret', 'private-error', 'maple11.app', 'private-widget'] as $secret) {
            check(!str_contains($encoded, $secret), 'Sensitive data in card, log, or audit row');
        }
    }
    function body(array $card): string { return $card['body']['elements'][0]['text']['content']; }
    function button(array $card): ?array
    {
        return $card['body']['elements'][1]['elements'][0]['behaviors'][0]['value'] ?? null;
    }
    function action(array $value, string $operator = 'ou_operator', string $chat = 'oc_group'): array
    {
        return ['operator' => ['open_id' => $operator], 'context' => ['open_chat_id' => $chat], 'action' => ['value' => $value]];
    }
    function execute(array $value): array
    {
        global $settings;
        [$messageId, $run] = FeishuCdk::confirm($settings, 'ou_operator', $value);
        check($messageId === 'om_cdk', 'Lost original message ID');
        $result = $run();
        safe($result);
        return $result;
    }
    function resetLimit(): void { Throttle::clear('feishu:cdk:oc_group'); }

    $db = new DB();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'f_']);
    $db->setAsGlobal();
    $db->bootEloquent();
    DB::connection()->getPdo()->exec(<<<'SQL'
CREATE TABLE f_shared(id INTEGER PRIMARY KEY, type INTEGER, name TEXT, domain TEXT, app_key TEXT);
INSERT INTO f_shared VALUES (7,7,'private-account','https://maple1189ai.com','private-store-key');
INSERT INTO f_shared VALUES (8,6,'private-account','https://shop.invalid','private-store-key');
CREATE TABLE f_commodity(id INTEGER PRIMARY KEY, name TEXT, owner INTEGER, delivery_way INTEGER, delivery_auto INTEGER,
    delivery_message TEXT, shared_id INTEGER);
CREATE TABLE f_card(id INTEGER PRIMARY KEY, owner INTEGER, secret TEXT, status INTEGER DEFAULT 0);
INSERT INTO f_card (id,owner,secret) VALUES (1,0,'LOCAL-202612190000000002'), (2,0,'MPC-LOCAL-0001'), (3,99,'EXTERNAL-123');
INSERT INTO f_commodity VALUES (1,'订阅套餐',0,1,0,'',7),(2,'其他商品',0,0,0,'',8),(3,'本地商品',0,0,0,'',0);
CREATE TABLE f_order(id INTEGER PRIMARY KEY, trade_no TEXT UNIQUE, commodity_id INTEGER, user_id INTEGER DEFAULT 0,
    substation_user_id INTEGER DEFAULT 0, status INTEGER DEFAULT 1, delivery_status INTEGER DEFAULT 1, refund_status INTEGER DEFAULT 0,
    card_num INTEGER DEFAULT 1, amount DECIMAL DEFAULT 101.25, rent DECIMAL DEFAULT 62.34, pay_cost DECIMAL DEFAULT 1.25,
    rebate DECIMAL DEFAULT 3.22, divide_amount DECIMAL DEFAULT 0.56, cost DECIMAL DEFAULT 999, maple_cdk_target TEXT, shared_error TEXT,
    contact TEXT DEFAULT 'contact@example.invalid', secret TEXT DEFAULT 'private-secret', widget TEXT DEFAULT 'private-widget');
INSERT INTO f_order (id,trade_no,commodity_id,card_num,maple_cdk_target) VALUES
    (1,'202612190000000001',1,3,'7|cdk:PH:plan|3'), (2,'202612190000000002',2,1,NULL),
    (3,'202612190000000003',3,1,NULL), (4,'202612190000000004',1,1,'7|cdk:PH:plan|1');
CREATE TABLE f_maple_cdk_issue(reference TEXT PRIMARY KEY, shared_id INTEGER, product TEXT, quantity INTEGER, receipt TEXT);
INSERT INTO f_maple_cdk_issue VALUES
    ('order:202612190000000001',7,'cdk:PH:plan',3,'["MPC-TEST-1111","MPC-TEST-2222","MPC-TEST-3333"]'),
    ('order:202612190000000004',7,'cdk:PH:plan',1,'["MPC-TEST-4444"]');
SQL);
    $settings = [
        'enabled' => true, 'app_id' => 'cli_shop', 'app_secret' => 'app-test', 'chat_id' => 'oc_group',
        'encrypt_key' => 'test-key', 'verification_token' => 'test-token',
        'operators' => ['ou_operator', 'ou_other'], 'allow_all_members' => false,
    ];
    register_shutdown_function('cleanup');
    Http::$cdks = [
        ['code' => 'MPC-TEST-2222', 'status' => 'UNUSED', 'email' => 'redeemer@invalid'],
        ['code' => 'MPC-TEST-1111', 'status' => 'USED'],
        ['code' => 'MPC-TEST-3333', 'status' => 'VOIDED'],
        ['code' => 'MPC-TEST-4444', 'status' => 'UNUSED'],
        ['code' => 'MPC-MANUAL-5555', 'status' => 'UNUSED'],
        ['code' => 'MPC-202612190000000002', 'status' => 'UNUSED'],
    ];
    foreach (['查CDK', '查 cdk 状态', '查询CDK状态', 'cdk状态查询', '查询 cdk', 'CDK查询'] as $cmd) {
        $parsed = FeishuCdk::command($cmd . '：202612190000000001');
        check(!$parsed['void'] && $parsed['candidate'] === '202612190000000001', 'Parse ' . $cmd);
    }
    foreach (['作废CDK', '作废CDK 1 第0张', '作废CDK 1 第2页', '作废CDK 1 全部', '查CDK ../1', '查CDK MPC-!', '作废CDK MPC-AB 2'] as $text) {
        check(FeishuCdk::command($text) === [], 'Invalid CDK command: ' . $text);
    }
    foreach (['查余额', '查单 1', '202612190000000001', '普通对话', 'cdkey是什么', 'CDK兑换失败'] as $text) {
        check(FeishuCdk::command($text) === null, 'Unrelated message');
    }
    foreach (['chat_id' => 'oc_other', 'chat_type' => 'p2p', 'message_id' => '', 'message_type' => 'image'] as $field => $value) {
        $event = event('作废CDK 1 2');
        $event['message'][$field] = $value;
        check(FeishuOrder::buildMessageReply($settings, $event) === null, $field);
    }
    check(FeishuOrder::buildMessageReply(['enabled' => false] + $settings, event('查CDK 1')) === null, 'Disabled');
    check(str_contains(body(reply('作废CDK 1 2', 'ou_visitor')), '已授权'), 'Operator required');
    check(str_contains(body(reply('查CDK 1', '', ['allow_all_members' => true])), '已授权'), 'Missing ID');
    $visitor = body(reply('查单 1', 'ou_visitor'));
    check(str_contains($visitor, '101.25 USD') && !preg_match('/利润|成本|来源|CDK|佣金/u', $visitor), 'Private fields visible on ordinary query');
    $financial = body(reply('查单 2'));
    foreach (['CCAI', '店铺 #8', '按商品当前配置', '成本：62.34 USD', '售价：100.00 USD', '实付金额：101.25 USD', '利润：33.88 USD', '推广佣金：0.56 USD'] as $expected) {
        check(str_contains($financial, $expected), 'Missing order field ' . $expected);
    }
    check(Schema::ensureOrderSupplySource() && Schema::ensureOrderSupplySource(), 'Source upgrade');
    $historical = Order::query()->findOrFail(2);
    $historical->recordSupplySource($historical->commodity);
    $historical->save();
    check(!array_key_exists('supply_source', $historical->refresh()->toArray()), 'Source snapshot in public order');
    DB::table('commodity')->where('id', 2)->update(['shared_id' => 7]);
    DB::table('shared')->where('id', 8)->delete();
    $historicalCard = body(reply('查单 2'));
    check(str_contains($historicalCard, 'CCAI') && str_contains($historicalCard, '店铺 #8')
        && !str_contains($historicalCard, '当前配置'), 'Historical source changed');
    $local = DB::table('order')->where('id', 3);
    $local->update(['pay_cost' => null, 'rebate' => null, 'divide_amount' => null, 'rent' => 102.25]);
    $financial = body(reply('查单 3', 'ou_member', ['allow_all_members' => true]));
    check(str_contains($financial, '本站卡库') && str_contains($financial, '利润：-1.00 USD'), 'Loss or nullable fees');
    $local->update(['status' => 0]);
    check(str_contains(body(reply('查单 3')), '未支付，不计入利润'), 'Unpaid profit');
    $local->update(['status' => 1, 'refund_status' => 1]);
    check(str_contains(body(reply('查单 3')), '已退款，不计入利润'), 'Refunded profit');
    check(!Http::$calls, 'Unexpected upstream access');
    echo "Command parsing, group access and net order amounts passed.\n";

    DB::table('order')->where('id', 2)->update(['secret' => "OTHER-CCAI-1\r\nOTHER-CCAI-2"]);
    DB::table('order')->insert(['id' => 6, 'trade_no' => '202612190000000006', 'commodity_id' => 1,
        'secret' => '', 'delivery_status' => 0, 'shared_error' => 'pending', 'substation_user_id' => null,
        'supply_source' => '{"shared_id":7,"type":7,"delivery_way":1}']);
    check(\App\Service\ManualOrderDelivery::deliver(6, 'MPC-HAND-0002'), 'Manual fallback delivery');
    $delivered = Order::query()->findOrFail(6);
    check(json_decode($delivered->supply_source, true) === ['manual' => true] && $delivered->shared_error === null
        && !array_key_exists('supply_source', $delivered->toArray()) && str_contains(body(reply('查单 6')), '手动发货'),
        'Manual fulfillment did not replace the original supplier');
    foreach ([
        '@_user_1 LOCAL-202612190000000002' => '本站卡库',
        '作废卡密 MPC-HAND-0002' => '手动发货',
        '查CDK 6' => '手动发货',
        '查询卡密状态：OTHER-CCAI-2' => 'CCAI',
        '查CDK 2' => 'CCAI',
        '查卡密 202612190000000002' => '无法确认卡密来源',
        '卡密 1' => '无法确认卡密来源',
        '查卡密 EXTERNAL-123' => '无法确认卡密来源',
        '查询卡密 OTHER-CCAI' => '无法确认卡密来源',
        '@_user_1 ABC-202612190000000002-Z' => '无法确认卡密来源',
        '查询卡密 OTHER_CCAI-2' => '无法确认卡密来源',
    ] as $text => $expected) {
        $card = reply($text);
        check(str_contains(body($card), $expected) && !button($card)
            && !preg_match('/订单号：|利润：|202612190000000002|其他商品|MPC-HAND|OTHER-CCAI/u', body($card)), 'Incorrect card source: ' . $text);
    }
    foreach (['@_user_1 请帮忙核对 2 这张卡', '@_user_1 查单 ABC-2', '@_user_1 https://example.invalid/202612190000000002'] as $text) {
        check(!str_contains(body(reply($text)), '其他商品'), 'Lookup by embedded digits');
    }
    check(FeishuOrder::buildMessageReply($settings, event('abc-202612190000000002-xyz')) === null, 'Unsolicited order reply');
    check(str_contains(body(reply('@_user_1 MPC-TEST-2222', 'ou_visitor')), '已授权'), 'Bare code lacks permission guard');
    check(!Http::$calls, 'Non-card source or visitor called MaplePass');
    resetLimit();
    $noMatch = reply('查卡密 MPC-LOCAL-0001');
    check(str_contains(body($noMatch), '本站卡库') && str_contains(body($noMatch), '未找到') && !button($noMatch), 'Inventory is not proof of redemption status');
    Http::$cdks[] = ['code' => 'MPC-LOCAL-0001', 'status' => 'UNUSED'];
    $stock = reply('MPC-LOCAL-0001');
    check(str_contains(body($stock), '本站卡库：待售') && str_contains(body($stock), '未使用') && !button($stock), 'Imported MaplePass status');
    check(!button(reply('作废CDK MPC-LOCAL-0001')), 'Available inventory can be voided');
    DB::table('card')->where('id', 2)->update(['status' => 2]);
    check(!button(reply('作废CDK MPC-LOCAL-0001')), 'Locked inventory can be voided');
    DB::table('card')->where('id', 2)->update(['status' => 1]);
    $issued = button(reply('作废CDK MPC-LOCAL-0001'));
    check($issued !== null, 'Sold inventory does not allow confirmation');
    DB::table('card')->where('id', 2)->update(['status' => 0]);
    check(execute($issued)[0] === '未提交作废' && !Http::$posts, 'Restocked code voided during confirmation');
    array_pop(Http::$cdks);
    resetLimit();
    foreach (['@_user_1 MPC-202612190000000002', 'mpc-202612190000000002', '查询卡密 MPC-202612190000000002',
              '查询 MPC-202612190000000002', '查卡密状态：MPC-202612190000000002'] as $text) {
        $before = count(Http::$calls);
        $result = reply($text);
        check(count(Http::$calls) === $before + 1 && Http::$calls[$before] === ['GET', '/api/v1/wholesale/cdks']
            && str_contains(body($result), '未使用') && str_contains(body($result), '未关联')
            && !str_contains(body($result), '其他商品') && !button($result), 'Direct card lookup: ' . $text);
    }
    $unlinked = body(reply('@_user_1 MPC-202612190000000003'));
    check(str_contains($unlinked, '未找到') && !str_contains($unlinked, '对接来源：') && !str_contains($unlinked, '本地商品'), 'Unverified source');
    check(str_contains(body(reply('查单 订单ID 2')), '其他商品'), 'Explicit order query stopped working');
    Http::$calls = [];
    resetLimit();
    echo "Direct card routing, manual delivery, inventory, other providers and numeric collisions passed.\n";

    $order = DB::table('order')->where('id', 1);
    $product = DB::table('commodity')->where('id', 1);
    $issue = DB::table('maple_cdk_issue')->where('reference', 'order:202612190000000001');
    foreach (['user_id', 'substation_user_id'] as $field) {
        $order->update([$field => 99]);
        check(str_contains(body(reply('查CDK 1')), '未找到') && str_contains(body(reply('作废CDK MPC-TEST-2222')), '未找到'), 'Order scope ' . $field);
        $order->update([$field => 0]);
    }
    $product->update(['owner' => 7]);
    check(str_contains(body(reply('查CDK 1')), '未找到'), 'Merchant item');
    $product->update(['owner' => 0, 'shared_id' => 8]);
    $issue->update(['quantity' => 2]);
    check(str_contains(body(reply('作废CDK 1 2')), '不一致'), 'Receipt quantity mismatch');
    $issue->update(['quantity' => 3]);
    check(!Http::$calls, 'Upstream called for ineligible order');
    resetLimit();
    foreach (['@_user_1 查询cdk状态 1', '查单 1', '202612190000000001'] as $text) {
        $card = reply($text);
        foreach (['MaplePass 卡台', '店铺 #7', '第1张 MPC-****1111　已使用', '第2张 MPC-****2222　未使用',
                  '第3张 MPC-****3333　已作废', '成本：62.34 USD', '售价：100.00 USD', '利润：33.88 USD'] as $expected) {
            check(str_contains(body($card), $expected), 'Wrong receipt, source, status or amount: ' . $expected);
        }
        check(!button($card), 'Read-only card included destructive action');
    }
    $single = body(reply('CDK状态 mpc-test-2222'));
    check(str_contains($single, '202612190000000001') && str_contains($single, '第2张') && !str_contains($single, '第1张'), 'Reverse lookup');
    $manual = body(reply('查询CDK MPC-202612190000000002'));
    check(str_contains($manual, '未关联') && !str_contains($manual, '其他商品'), 'CDK digits parsed as an order');
    check(str_contains(body(reply('查CDK MPC-TEST-4040')), '未找到'), 'Missing code reported as unused');
    check(str_contains(body(reply('作废CDK 1')), '指定序号'), 'Multi-code order requires position');
    foreach (['作废CDK 1 1', '作废CDK 1 第3张', '作废CDK 1 4', '作废CDK 1', '作废CDK MPC-TEST-4040'] as $text) {
        check(button(reply($text)) === null, 'Invalid void button ' . $text);
    }
    Http::$nextList = ['items' => [Http::$cdks[0], Http::$cdks[0]]];
    check(button(reply('作废CDK 1 2')) === null, 'Duplicate list entries');
    Http::$nextList = ['items' => [['code' => 'MPC-TEST-2222', 'status' => 'PENDING']]];
    check(button(reply('作废CDK 1 2')) === null, 'Unknown status');
    Http::$nextList = ['error' => 'private-error'];
    $unavailable = body(reply('查单 1'));
    check(str_contains($unavailable, '利润：33.88 USD') && str_contains($unavailable, '暂时无法'), 'Order lost on upstream failure');
    $before = count(Http::$calls);
    check(str_contains(body(reply('查CDK 1')), '过于频繁') && count(Http::$calls) === $before, 'Rate limit');
    resetLimit();
    $bulk = [];
    foreach (range(1, 11) as $i) {
        $code = 'MPC-BULK-' . str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        $bulk[] = $code;
        Http::$cdks[] = ['code' => $code, 'status' => 'UNUSED'];
    }
    DB::table('order')->insert(['id' => 5, 'trade_no' => '202612190000000005', 'commodity_id' => 1,
        'card_num' => 11, 'maple_cdk_target' => '7|cdk:PH:plan|11']);
    DB::table('maple_cdk_issue')->insert(['reference' => 'order:202612190000000005', 'shared_id' => 7,
        'product' => 'cdk:PH:plan', 'quantity' => 11, 'receipt' => json_encode($bulk)]);
    check(str_contains(body(reply('查CDK 5')), '第2页'), 'Missing pagination hint');
    $page = body(reply('查CDK 5 第2页'));
    check(str_contains($page, '第11张') && !str_contains($page, '第10张'), 'Wrong page numbering');
    check(!Http::$posts && !DB::schema()->hasTable('feishu_cdk_void'), 'Query attempted to void or create tables');
    echo "Receipt validation, redaction, order status, pagination and failure handling passed.\n";

    $order->update(['delivery_status' => 0]);
    check(button(reply('作废CDK 1 2')) === null, 'Pending delivery could be voided');
    $order->update(['refund_status' => 1]);
    $value = button(reply('@_user_1 作废 CDK 202612190000000001 第2张'));
    $again = button(reply('CDK作废 MPC-TEST-2222'));
    check(($value['action'] ?? '') === 'void_cdk' && !Http::$posts, 'Missing confirmation or premature POST');
    $before = count(Http::$calls);
    reject(fn() => FeishuOrder::confirm($settings, action($value, 'ou_visitor')), '无权');
    reject(fn() => FeishuOrder::confirm($settings, action($value, 'ou_other')), '非本人');
    reject(fn() => FeishuOrder::confirm($settings, action($value, 'ou_operator', 'oc_other')), '无权');
    reject(fn() => FeishuOrder::confirm(['enabled' => false] + $settings, action($value)), '无效');
    reject(fn() => FeishuOrder::confirm($settings, action(['request' => $value['request'] . ' '] + $value)), '无效');
    $expired = $value;
    $expired['request'] = json_encode(['expires' => time() - 1] + json_decode($value['request'], true));
    $expired['proof'] = hash_hmac('sha256', 'feishu-void-cdk|cli_shop|oc_group|ou_operator|' . $expired['request'], 'test-key');
    reject(fn() => FeishuOrder::confirm($settings, action($expired)), '过期');
    check(count(Http::$calls) === $before, 'Invalid callback made network requests');
    Http::$cdks[0]['status'] = 'USED';
    check(str_contains(execute($value)[1], '已使用') && !Http::$posts, 'Status changed before click');
    Http::$cdks[0]['status'] = 'UNUSED';
    $order->update(['user_id' => 8]);
    check(execute($value)[0] === '未提交作废' && !Http::$posts, 'Order scope not rechecked');
    $order->update(['user_id' => 0]);
    $beforeOrder = (array)$order->first();
    $duringPost = null;
    Http::$nextVoid = static function () use ($again, &$duringPost) {
        // A second card for the same code is confirmed before the first POST returns.
        $duringPost = execute($again);
        return ['code' => 'MPC-TEST-2222', 'status' => 'VOIDED'];
    };
    check(execute($value)[0] === 'CDK 已作废', 'Could not void a paid refunded order');
    check($duringPost[0] === '请勿重复作废', 'Concurrent confirmation was not stopped');
    check(Http::$posts === [['code' => 'MPC-TEST-2222']], 'Wrong upstream payload');
    check((array)$order->first() === $beforeOrder && DB::table('feishu_cdk_void')->value('status') === 'voided', 'Order mutated or receipt missing');
    check(execute($value)[0] === '请勿重复作废' && count(Http::$posts) === 1, 'Replay resubmitted');
    check(execute($again)[0] === '请勿重复作废' && count(Http::$posts) === 1, 'Duplicate via raw code');
    check(!button(reply('作废CDK 1 2')), 'Stale upstream status allowed another confirmation');
    $manual = button(reply('作废CDK MPC-MANUAL-5555'));
    Http::$nextVoid = static function () {
        Http::$cdks[4]['status'] = 'VOIDED';
        return ['success' => true];
    };
    check(execute($manual)[0] === 'CDK 已作废' && count(Http::$posts) === 2, 'Manual code or read-back failed');
    check(DB::table('feishu_cdk_void')->whereNull('order_id')->count() === 1, 'Manual audit');
    $uncertain = button(reply('作废CDK 5 第11张'));
    Http::$nextVoid = static fn() => throw new RuntimeException('private-error');
    check(execute($uncertain)[0] === '作废结果未确认', 'Timeout marked successful');
    check(execute($uncertain)[0] === '请勿重复作废' && count(Http::$posts) === 3, 'Timeout resubmitted');
    check(!button(reply('作废CDK 5 11')), 'Uncertain result allowed another confirmation');
    $lost = button(reply('作废CDK 5 1'));
    Http::$nextVoid = static function () {
        Http::$cdks[6]['status'] = 'VOIDED';
        throw new RuntimeException('private-error');
    };
    check(execute($lost)[0] === 'CDK 已作废' && count(Http::$posts) === 4, 'Lost response not reconciled');
    Http::$nextList = ['error' => 'private-error'];
    $offline = reply('查CDK 1');
    check(str_contains(body($offline), '成本：62.34 USD') && str_contains(body($offline), '暂时无法'), 'CDK outage lost amounts');
    $rejected = button(reply('作废CDK 5 2'));
    Http::$nextVoid = ['success' => false, 'error' => 'RATE_LIMITED'];
    check(execute($rejected)[0] === '卡台拒绝作废' && count(Http::$posts) === 5, 'Upstream rejection misreported');
    check(execute($rejected)[0] === '请勿重复作废' && count(Http::$posts) === 5, 'Rejected callback was replayed');
    DB::table('feishu_cdk_void')->where('status', 'rejected')->update(['expires_at' => time() - 1]);
    check(execute(button(reply('作废CDK 5 2')))[0] === 'CDK 已作废' && count(Http::$posts) === 6, 'Retry after explicit rejection');
    safe(DB::table('feishu_cdk_void')->get());
    safe(Log::$lines);
    echo "Confirmation, authorization, refund isolation, race, replay and timeout checks passed.\n";

    // Exercise the encrypted callback controller, deferred work and text fallback without sending a message.
    resetLimit();
    $final = button(reply('作废CDK 4'));
    Http::$rejectCard = true;
    $payload = json_encode([
        'header' => ['event_type' => 'card.action.trigger', 'app_id' => 'cli_shop',
            'token' => 'test-token', 'create_time' => time() . '000'],
        'event' => action($final),
    ], JSON_THROW_ON_ERROR);
    $iv = random_bytes(16);
    $encrypted = openssl_encrypt($payload, 'aes-256-cbc', hash('sha256', 'test-key', true), OPENSSL_RAW_DATA, $iv);
    $raw = json_encode(['encrypt' => base64_encode($iv . $encrypted)], JSON_THROW_ON_ERROR);
    $timestamp = time() . '.123';
    $request = new class extends \Kernel\Context\Abstract\Request {
        public function __construct() { $this->method = 'POST'; }
    };
    $request->setProperty('raw', $raw);
    $headers = ['XLarkRequestTimestamp' => $timestamp, 'XLarkRequestNonce' => 'nonce'];
    $request->setProperty('header', $headers);
    $callback = new \App\Controller\Shared\Feishu();
    (new ReflectionProperty($callback, 'request'))->setValue($callback, $request);
    $callback->callback();
    check(http_response_code() === 401, 'Unsigned callback accepted');
    $headers['XLarkSignature'] = hash('sha256', $timestamp . 'nonce' . 'test-key' . $raw);
    $request->setProperty('header', $headers);
    $ack = json_decode($callback->callback(), true, 32, JSON_THROW_ON_ERROR);
    check(http_response_code() === 200, 'Signed card callback rejected');
    check(str_contains($ack['toast']['content'], '复核') && count(Http::$posts) === 6, 'Callback blocked on the upstream');
    ob_end_flush();
    register_shutdown_function(static function (): void {
        check(count(Http::$posts) === 7 && Http::$posts[6] === ['code' => 'MPC-TEST-4444'], 'Unexpected submission count');
        check(count(Http::$replies) === 2 && Http::$replies[0][1]['msg_type'] === 'interactive'
            && Http::$replies[1][1]['msg_type'] === 'text', 'Missing result or fallback');
        foreach (Http::$replies as [$path, $payload]) {
            check(str_ends_with($path, '/om_cdk/reply') && str_contains($payload['content'], 'CDK 已作废'), 'Wrong reply target or result');
        }
        safe([Http::$replies, Log::$lines]);
        echo "Deferred card callback and plain-text result fallback passed.\n";
    });
}
