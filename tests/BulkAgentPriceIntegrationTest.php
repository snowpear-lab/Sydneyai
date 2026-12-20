<?php
declare(strict_types=1);

// Exercise the admin API and both pricing paths on an old, isolated SQLite catalog.
use App\Controller\Admin\Api\Commodity as AdminCommodity;
use App\Controller\User\Api\Index;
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
CREATE TABLE fixture_user_group (id integer primary key, recharge real);
CREATE TABLE fixture_manage_log (id integer primary key, email text, nickname text, content text, create_time text, create_ip text, ua text, risk integer);
CREATE TABLE fixture_user (id integer primary key, username text, avatar text);
CREATE TABLE fixture_order (id integer primary key, commodity_id int, delivery_status int);
CREATE TABLE fixture_category (id integer primary key, name text, icon text, owner int, status int, sort int, hide int);
INSERT INTO fixture_category VALUES (1,'Test','',0,1,0,0);
CREATE TABLE fixture_commodity (
    id integer primary key, owner int default 0, price real, user_price real, config text, merchant_prices text,
    maximum int default 0, status int default 1, name text, sort int, cover text, delivery_way int default 1,
    shared_code text, level_disable int, level_price text, hide int default 0, inventory_hidden int, recommend int,
    category_id int default 1, stock int default 100, shared_id int default 0, shared_stock text,
    seckill_status int, seckill_start_time text, seckill_end_time text
);
INSERT INTO fixture_business_level VALUES (9,'First',10), (2,'Second',20);
INSERT INTO fixture_commodity (id, price, user_price, merchant_prices) VALUES (1,32,0,'{"1":"10","2":"24","9":"27"}'),(2,30,28,'{"9":"26"}');
UPDATE fixture_commodity SET name='Item' || id;
SQL);
\Kernel\Util\Lang::reset('zh-cn');
Context::set('_DB_CONFIG_SNAPSHOT', ['substation_display' => '0', 'commodity_recommend' => '0', "\0complete" => '1']);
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
$api = new Index();
(new ReflectionProperty($api, 'request'))->setValue($api, $request);
(new ReflectionProperty($api, 'order'))->setValue($api, $orders);
(new ReflectionProperty($api, 'shop'))->setValue($api, new \App\Service\Bind\Shop());
$quote = static function (int $id, int $num, string $race = '', array $sku = []) use ($api): array {
    $_POST = ['item_id' => $id, 'num' => $num, 'race' => $race, 'sku' => $sku];
    return $api->valuation()['data'];
};
$card = static function (int $id) use ($api): ?array {
    $_GET = ['categoryId' => 0, 'keywords' => "Item$id", 'limit' => 0, 'page' => 1];
    $rows = $api->commodity()['data'];
    verifyPrice(count($rows) === 1 && $rows[0]['id'] === $id, 'Wrong search result');
    verifyPrice(!array_intersect(['merchant_prices', 'bulk_agent_price_enabled', 'config'], array_keys($rows[0])), 'Internal prices exposed');
    return $rows[0]['bulk_price'];
};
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
verifyPrice($card(1) === null && $quote(1, 1)['bulk_price'] === null, 'Disabled item advertised bulk price');
verifyPrice($card(2) === ['quantity' => 5, 'unit_price' => '26.00', 'total' => '130.00', 'from' => false], 'Wrong card quote');
$_POST = ['list' => [1, 2], 'bulk_agent_price_enabled' => '1', 'coupon' => 'keep'];
$admin->fastEnable();
$expect(1, 4, '128.00');
$expect(1, 5, '135.00');
$expect(1, 6, '162.00');
$single = $quote(1, 1);
verifyPrice($single['price'] === '32.00' && $single['bulk_price'] === $card(1)
    && $single['bulk_price']['total'] === $quote(1, 5)['price'], 'Retail and bulk amounts confused');
$agent = new User();
$agent->recharge = 0;
$agent->business_level = 2;
Context::set(\App\Consts\User::SESSION, $agent);
$expect(1, 5, '120.00');
verifyPrice($card(1)['unit_price'] === '24.00' && $quote(1, 1)['bulk_price'] === $card(1), 'Wrong agent tier on storefront');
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
$product = Commodity::findOrFail(1);
$product->maximum = 4;
$product->save();
verifyPrice($card(1) === null && $quote(1, 4)['bulk_price'] === null, 'Unattainable bulk price displayed');
$product->maximum = 5;
$product->config = "[category]\nA=35\nB=32\n[category_agent]\nA.9=21.35\nB.9=23.10\n[sku]\nsize.large=2.05\nsize.small=0";
$product->save();
verifyPrice($card(1) === ['quantity' => 5, 'unit_price' => '21.35', 'total' => '106.75', 'from' => true],
    'Card must select the lowest bulk price across variants independently of the retail minimum');
$selected = $quote(1, 1, 'B', ['size' => 'large']);
verifyPrice($selected['price'] === '34.05' && $selected['bulk_price'] === [
    'quantity' => 5, 'unit_price' => '25.15', 'total' => '125.75', 'from' => false
] && $selected['bulk_price']['total'] === $quote(1, 5, 'B', ['size' => 'large'])['price'], 'SKU surcharge mismatch');
$product->config = "[category]\nA=35\nB=32\n[category_agent]\nA.9=23.10\nB.9=23.10";
$product->save();
verifyPrice($card(1)['from'] === false, 'Identically priced variants must not show a starting price');
$product->config = "[wholesale]\n5=30\n10=20";
$product->save();
verifyPrice($card(1)['total'] === $quote(1, 5)['price'] && $card(1)['unit_price'] === '24.84', 'Quantity ladder ignored');
echo "Schema, switches, level selection, catalog prices, variants, quotes and order totals passed.\n";
