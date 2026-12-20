<?php
declare(strict_types=1);

// Exercise the admin API and both pricing paths on an old, isolated SQLite catalog.
use App\Controller\Admin\Api\Commodity as AdminCommodity;
use App\Model\Commodity;
use App\Model\Manage;
use App\Model\User;
use App\Service\Bind\Order;
use App\Service\Bind\Query;
use App\Util\Context;
use App\Util\MerchantPricing;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

if (PHP_SAPI !== 'cli') {
    exit;
}
define('BASE_PATH', sys_get_temp_dir() . '/sydney-pricing-' . bin2hex(random_bytes(8)));
if (!mkdir(BASE_PATH, 0700)) {
    throw new RuntimeException('Cannot prepare test directory');
}
register_shutdown_function(static function (): void {
    foreach (glob(BASE_PATH . '/runtime/schema/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (['/runtime/schema', '/runtime', ''] as $suffix) {
        if (is_dir(BASE_PATH . $suffix)) {
            rmdir(BASE_PATH . $suffix);
        }
    }
});
require dirname(__DIR__) . '/vendor/autoload.php';
function lang(string $text): string { return $text; }
function hook(...$args): void {}
function verifyPrice(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$_SERVER['HTTP_HOST'] = 'pricing.invalid';
$_SERVER['HTTP_USER_AGENT'] = 'Pricing integration test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'POST';
$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fixture_']);
$db->setAsGlobal();
$db->bootEloquent();
$db->getConnection()->getPdo()->exec(<<<'SQL'
CREATE TABLE fixture_business (id integer primary key, subdomain text, topdomain text);
CREATE TABLE fixture_business_level (id integer primary key, name text, price real);
CREATE TABLE fixture_manage_log (id integer primary key, email text, nickname text, content text, create_time text, create_ip text, ua text, risk integer);
CREATE TABLE fixture_commodity (id integer primary key, owner int default 0, price real, user_price real, config text, merchant_prices text, maximum int default 0, status int default 1);
INSERT INTO fixture_business_level VALUES (9,'First',10), (2,'Second',20);
INSERT INTO fixture_commodity (id, price, user_price, merchant_prices) VALUES (1,32,0,'{"1":"10","2":"24","9":"27"}'),(2,30,28,'{"9":"26"}');
SQL);
$manage = new Manage();
$manage->type = 0;
$manage->nickname = 'tester';
$manage->email = 'tester@example.invalid';
Context::set(\App\Consts\Manage::SESSION, $manage);
$admin = new AdminCommodity();
$request = new class extends \Kernel\Context\Abstract\Request {
    public function __construct() {}
    public function post(?string $key = null, int $flags = 0): mixed
    {
        return $key === null ? $_POST : ($_POST[$key] ?? null);
    }
};
(new ReflectionProperty($admin, 'request'))->setValue($admin, $request);
(new ReflectionProperty($admin, 'query'))->setValue($admin, new Query());
$orders = new Order();
$expect = static function (int $id, int $num, string $amount) use ($orders): void {
    $item = Commodity::findOrFail($id);
    verifyPrice($orders->valuation($id, $num) === $amount, "Quote mismatch for item $id x $num");
    verifyPrice($orders->calcAmount(0, $num, $item, null) === (float)$amount, "Order mismatch for item $id x $num");
};

verifyPrice(!DB::schema()->hasColumn('commodity', 'bulk_agent_price_enabled'), 'Expected an old catalog');
$_POST = ['id' => 1, 'bulk_agent_price_enabled' => '0'];
$admin->save($request);
verifyPrice(Commodity::findOrFail(1)->bulk_agent_price_enabled === 0, 'Single-product disable did not persist');
verifyPrice(Commodity::findOrFail(2)->bulk_agent_price_enabled === 1, 'Existing product default');
$expect(1, 5, '160.00');
$expect(2, 5, '130.00');
$_POST = ['list' => [1, 2], 'bulk_agent_price_enabled' => '1', 'coupon' => 'keep'];
$admin->fastEnable();
$expect(1, 4, '128.00');
$expect(1, 5, '135.00');
$expect(1, 6, '162.00');
$agent = new User();
$agent->business_level = 2;
Context::set(\App\Consts\User::SESSION, $agent);
$expect(1, 5, '120.00');
Context::set(\App\Consts\User::SESSION, null);
$_POST = ['list' => [1, 2], 'bulk_agent_price_enabled' => '0'];
$admin->fastEnable();
$expect(1, 5, '160.00');
$expect(2, 5, '150.00');
$_POST = ['id' => 1, 'bulk_agent_price_enabled' => '1', 'agent_price_9' => '26.50'];
$admin->save($request);
$expect(1, 5, '132.50');
verifyPrice(MerchantPricing::displayPrices(Commodity::findOrFail(1))[0]['price'] === '26.50', 'Displayed price mismatch');
$_POST = ['id' => 1, 'bulk_agent_price_enabled' => '2'];
try {
    $admin->save($request);
    throw new RuntimeException('Invalid switch accepted');
} catch (JSONException) {
    $expect(1, 5, '132.50');
}
echo "Schema, individual and batch switches, level selection, quotes and order totals passed.\n";
