<?php
declare(strict_types=1);

// Run with PHP CLI, pdo_sqlite and mbstring. No network or application database.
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
        public static function get(string $key): string { return ''; }
    }
}

namespace {
    use App\Service\Bind\Shared as Protocol;
    use App\Service\FeishuBalance;
    use App\Service\FeishuOrder;
    use App\Service\MaplePass;
    use App\Service\Shared;
    use App\Util\Http;
    use GuzzleHttp\Promise\Create;
    use GuzzleHttp\Psr7\Response;
    use Illuminate\Database\Capsule\Manager as DB;
    use Kernel\Container\Di;
    use Kernel\Util\Log;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require dirname(__DIR__) . '/vendor/autoload.php';
    define('BASE_PATH', sys_get_temp_dir() . '/feishu-balance-' . bin2hex(random_bytes(8)));
    register_shutdown_function(static function (): void {
        foreach (glob(BASE_PATH . '/runtime/throttle/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (['/runtime/throttle', '/runtime', ''] as $dir) {
            if (is_dir(BASE_PATH . $dir)) {
                rmdir(BASE_PATH . $dir);
            }
        }
    });
    function check(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }
    function event(string $text, string $sender = 'ou_operator', string $group = 'oc_group'): array
    {
        return [
            'sender' => ['sender_type' => 'user', 'sender_id' => ['open_id' => $sender]],
            'message' => [
                'chat_id' => $group, 'chat_type' => 'group', 'message_type' => 'text', 'message_id' => 'om_test',
                'content' => json_encode(['text' => $text], JSON_THROW_ON_ERROR),
                'mentions' => str_contains($text, '@_user_1') ? [['key' => '@_user_1']] : [],
            ],
        ];
    }
    function body(array $reply): string
    {
        return $reply['card']['body']['elements'][0]['text']['content'];
    }

    $db = new DB();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $db->setAsGlobal();
    $db->bootEloquent();
    $db->getConnection()->getPdo()->exec(<<<'SQL'
CREATE TABLE shared(id INTEGER PRIMARY KEY, type INTEGER, name TEXT, currency TEXT, domain TEXT, app_id TEXT, app_key TEXT, balance REAL);
INSERT INTO shared VALUES (1,3,'测试站点','CNY','https://one.invalid','api-id','private-key',8888.88);
INSERT INTO shared VALUES (3,5,'熊猫','CNY','https://two.invalid','api-id','private-key',8888.88);
INSERT INTO shared VALUES (4,6,'权益站','CNY','https://three.invalid','api-id','private-key',8888.88);
CREATE TABLE "order"(id INTEGER PRIMARY KEY, trade_no TEXT, commodity_id INTEGER, user_id INTEGER, substation_user_id INTEGER, status INTEGER, delivery_status INTEGER, refund_status INTEGER, card_num INTEGER, amount REAL);
INSERT INTO "order" VALUES (3,'202612190000000003',1,0,0,1,1,0,1,9.99);
CREATE TABLE commodity(id INTEGER PRIMARY KEY, name TEXT, owner INTEGER, delivery_way INTEGER, delivery_auto INTEGER, delivery_message TEXT, shared_id INTEGER);
INSERT INTO commodity VALUES (1,'示例商品',0,0,0,'',0);
SQL);

    $client = new class extends Protocol {
        public array $calls = [];
        public function connect(string $domain, string $appId, string $appKey, int $type = 0): ?array
        {
            $this->calls[] = [$type, $appId];
            return match ($type) {
                self::TYPE_DUJIAO_NEXT => ['shopName' => $appKey, 'balance' => '0', 'currency' => 'usd'],
                self::TYPE_PANDA => throw new RuntimeException($domain . $appKey),
                self::TYPE_CCAI => ['balance' => '120.0532'],
                self::TYPE_MAPLE_PASS => ['balance' => $appId === 'maple_card' ? '0.17' : '99.88'],
                default => ['balance' => 'invalid'],
            };
        }
    };
    Di::inst()->set(Shared::class, $client);
    $settings = ['enabled' => true, 'chat_id' => 'oc_group', 'allow_all_members' => false, 'operators' => ['ou_operator']];
    $all = ['allow_all_members' => true, 'operators' => []] + $settings;
    foreach (['查余额', '余额', '查询对接余额', '上游余额查询', '查询上游余额', '查询余额', 'balance'] as $command) {
        check(FeishuBalance::selector($command) === '', 'Unrecognized command: ' . $command);
    }
    foreach (['余额不足', '钱包还有多少余额？', '查单 3', '202612190000000003'] as $text) {
        check(FeishuBalance::selector($text) === null, 'Unrelated text matched');
    }
    $invalid = event('查余额');
    foreach (['chat_id' => 'oc_elsewhere', 'chat_type' => 'p2p', 'message_type' => 'image', 'message_id' => ''] as $key => $value) {
        $changed = $invalid;
        $changed['message'][$key] = $value;
        check(FeishuOrder::buildMessageReply($all, $changed) === null, "Unexpected reply for $key");
    }
    $invalid['sender']['sender_type'] = 'bot';
    check(FeishuOrder::buildMessageReply($all, $invalid) === null, 'Bot loop');
    check(FeishuOrder::buildMessageReply(['enabled' => false] + $all, event('查余额')) === null, 'Disabled');
    foreach ([[$settings, 'ou_other'], [$all, '']] as [$config, $sender]) {
        $denied = FeishuOrder::buildMessageReply($config, event('查余额', $sender));
        check(str_contains(body($denied), '已授权'), 'Permission check');
    }
    check(!$client->calls, 'Unauthorized upstream access');
    $result = FeishuOrder::buildMessageReply($settings, event('@_user_1 查询对接余额'));
    check($result['message_id'] === 'om_test' && $result['uuid'] === 'query-om_test', 'Reply routing');
    check(str_contains(body($result), '0.00 USD') && str_contains(body($result), '120.0532 CNY'), 'Live balances');
    check(str_contains(body($result), '查询失败') && str_contains(body($result), '2/3'), 'Partial result');
    check($result['card']['header']['template'] === 'orange', 'Warning style');
    foreach (['8888.88', 'api-id', 'private-key', '.invalid'] as $secret) {
        check(!str_contains(json_encode([$result, Log::$lines]), $secret), 'Credential, error or cached balance exposed');
    }
    check(count($client->calls) === 3 && DB::table('shared')->where('balance', 8888.88)->count() === 3, 'No writes');
    foreach (['查余额 4', '查余额 #4', '查询余额：ccai', '上游余额 权益站'] as $text) {
        $client->calls = [];
        $one = FeishuOrder::buildMessageReply($all, event($text, 'ou_member'));
        check(count($client->calls) === 1 && $client->calls[0][0] === 6 && str_contains(body($one), '#4 CCAI'), $text);
    }
    $client->calls = [];
    foreach (['查单 3', '202612190000000003', '@_user_1 3'] as $text) {
        check(str_contains(body(FeishuOrder::buildMessageReply($settings, event($text))), '示例商品'), 'Order query regression');
    }
    check(str_contains(body(FeishuOrder::buildMessageReply($all, event('查余额 202612190000000003'))), '店铺共享'), 'ID read as order');
    check(!$client->calls, 'Incorrect upstream request');
    for ($i = 0; $i < 4; ++$i) {
        FeishuOrder::buildMessageReply($all, event('查余额 4'));
    }
    $limited = FeishuOrder::buildMessageReply($all, event('查余额 4'));
    check(count($client->calls) === 4 && str_contains(body($limited), '稍后再试'), 'Group throttle');

    DB::table('shared')->insert(['id' => 5, 'type' => 7, 'name' => 'MaplePass 卡台', 'app_id' => 'maple']);
    $maple = FeishuBalance::query('MaplePass')[1];
    check(str_contains($maple, '99.88 USDT'), 'MaplePass balance');
    if (defined(MaplePass::class . '::CARD_ACCOUNT')) {
        check(str_contains($maple, '0.17 USDT'), 'Card wallet balance');
        check(!str_contains(FeishuBalance::query('卡台')[1], '99.88'), 'Wallet filter');
    }
    for ($id = 6; $id <= 15; ++$id) {
        DB::table('shared')->insert(['id' => $id, 'type' => 0, 'name' => '分页']);
    }
    $last = FeishuBalance::query('分页 第2页')[1];
    check(str_contains($last, '#14 ') && str_contains($last, '0/2') && !str_contains($last, '#13 '), 'Pagination or invalid values');
    DB::table('shared')->delete();
    check(str_contains(FeishuBalance::query('')[0], '未找到'), 'Empty store list');

    // Verify the cap applies to explicit Guzzle options and is restored after a failed call.
    $timeouts = [];
    $probe = static function () use (&$timeouts): void {
        $handler = static function ($request, $options) use (&$timeouts) {
            $timeouts[] = [$options['timeout'], $options['connect_timeout']];
            return Create::promiseFor(new Response(200));
        };
        Http::make(['handler' => $handler])->get('https://mock.invalid', ['timeout' => 30, 'connect_timeout' => 2]);
    };
    try {
        Http::withTimeoutLimit(5, static function () use ($probe): void {
            $probe();
            Http::withTimeoutLimit(1, $probe);
            throw new RuntimeException('fixture');
        });
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'fixture', 'Unexpected timeout exception');
    }
    $probe();
    check($timeouts == [[5, 2], [1, 1], [30, 2]], 'Timeout leaked or was ignored');
    echo "Feishu balance and order query tests passed.\n";
}
