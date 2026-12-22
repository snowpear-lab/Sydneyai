<?php
declare(strict_types=1);

use App\Controller\User\Api\Index;
use App\Controller\User\Api\Master;
use App\Model\User;
use App\Model\UserGroup;
use App\Service\Bind\Order;
use App\Service\Bind\Query;
use App\Service\Bind\Shop;
use App\Util\Context;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

if (PHP_SAPI !== 'cli') {
    exit;
}
define('BASE_PATH', sys_get_temp_dir() . '/sydney-catalog-' . bin2hex(random_bytes(8)));
if (!mkdir(BASE_PATH, 0700)) {
    throw new RuntimeException('Cannot prepare test directory');
}
register_shutdown_function(static function (): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir(BASE_PATH);
});
require dirname(__DIR__) . '/vendor/autoload.php';
function lang(string $text): string { return $text; }
function hook(...$args): void {}
function config(string $key): array { return ['password' => 'fixture']; }
function checkCatalog(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$_SERVER['HTTP_HOST'] = 'main.invalid';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Catalog test';
$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fixture_']);
$db->setAsGlobal();
$db->bootEloquent();
$db->getConnection()->getPdo()->exec(<<<'SQL'
CREATE TABLE fixture_user (id integer primary key, business_level int, recharge real, username text, avatar text);
CREATE TABLE fixture_user_group (id integer primary key, recharge real);
CREATE TABLE fixture_business_level (id integer primary key, name text, price real);
CREATE TABLE fixture_business (id integer primary key, user_id int, subdomain text, topdomain text, master_display int);
CREATE TABLE fixture_user_commodity (id integer primary key, user_id int, commodity_id int, name text, description text,
    status int default 1, premium int default 0, rounding int default 0, unique(user_id,commodity_id));
CREATE TABLE fixture_user_category (id integer primary key, user_id int, category_id int, name text, status int default 1);
CREATE TABLE fixture_category (id integer primary key, name text, owner int, status int, hide int, sort int default 0, icon text, pid int, user_level_config text);
CREATE TABLE fixture_order (id integer primary key, commodity_id int, delivery_status int);
CREATE TABLE fixture_commodity (
    id integer primary key, name text, category_id int, price real, user_price real, merchant_prices text,
    config text, owner int default 0, status int default 1, hide int default 0, substation_disable int default 0,
    ban int default 0, sort int default 0, cover text, maximum int default 0, delivery_way int default 1,
    level_disable int, level_price text, inventory_hidden int, recommend int, stock int default 0,
    shared_id int default 0, shared_code text, shared_stock text, maple_upgrade text,
    seckill_status int, seckill_start_time text, seckill_end_time text
);
INSERT INTO fixture_user VALUES (42, 2, 0, 'shop', '');
INSERT INTO fixture_business_level VALUES (9, 'First', 10), (2, 'Second', 20);
INSERT INTO fixture_business VALUES (1,42,'shop.invalid',NULL,1);
INSERT INTO fixture_category (id,name,owner,status,hide) VALUES
    (1,'Cards',0,1,0),(2,'Other',0,1,0),(3,'Old',0,0,0),(4,'Private',0,1,1),(5,'Merchant',11,1,0),
    (6,'Shop members',42,1,1);
UPDATE fixture_category SET user_level_config='{"9":{"show":1}}' WHERE id IN (4,6);
UPDATE fixture_category SET pid=4 WHERE id=2;
INSERT INTO fixture_commodity (id,name,category_id,price,user_price,merchant_prices) VALUES
    (1,'Plus',1,130,119,'{"2":"110","9":"115"}'), (2,'Plus US',1,161.6,145,NULL),
    (3,'Standard',2,32,0,NULL), (4,'Variants',2,100,80,'{"2":"70"}'),
    (5,'Low',2,0.21,0,NULL), (6,'Old category',3,10,10,NULL), (7,'Hidden category',4,10,10,NULL),
    (8,'Foreign category',5,10,10,NULL), (9,'Missing category',999,10,10,NULL),
    (10,'Unlisted',1,10,10,NULL), (11,'Hidden',1,10,10,NULL), (12,'Main only',1,10,10,NULL),
    (13,'Other shop',1,10,10,NULL), (14,'Unavailable',1,100,50,NULL);
UPDATE fixture_commodity SET status=0 WHERE id=10;
UPDATE fixture_commodity SET hide=1 WHERE id=11;
UPDATE fixture_commodity SET substation_disable=1 WHERE id=12;
UPDATE fixture_commodity SET owner=11 WHERE id=13;
UPDATE fixture_commodity SET maple_upgrade='{}' WHERE id=14;
INSERT INTO fixture_user_commodity (user_id,commodity_id,premium,status) VALUES (42,10,10,1),(99,1,99,0);
SQL);
DB::table('commodity')->where('id', 4)->update(['config' =>
    "[category]\nA=100\nB=130\n[category_agent]\nB.2=60.25\nB.9=55\n[sku]\nsize.small=2\nsize.large=5"]);
\Kernel\Util\Lang::reset('zh-cn');
Context::set('_DB_CONFIG_SNAPSHOT', ['substation_display' => '0', 'commodity_recommend' => '0', "\0complete" => '1']);
$merchant = User::findOrFail(42);
$request = new class extends \Kernel\Context\Abstract\Request {
    public function __construct() {}
    public function post(?string $key = null, int $flags = 0): mixed
    {
        return $key === null ? $_POST : ($_POST[$key] ?? null);
    }
};
$master = new Master();
$store = new Index();
foreach ([$master, $store] as $controller) {
    (new ReflectionProperty($controller, 'request'))->setValue($controller, $request);
    (new ReflectionProperty($controller, 'order'))->setValue($controller, new Order());
    (new ReflectionProperty($controller, 'query'))->setValue($controller, new Query());
}
(new ReflectionProperty($store, 'shop'))->setValue($store, new Shop());
$catalog = static function (int $category = 0, int $page = 1, int $limit = 50) use ($master, $merchant): array {
    $_SERVER['HTTP_HOST'] = 'main.invalid';
    Context::set(\App\Consts\User::SESSION, $merchant);
    $_POST = ['category_id' => $category, 'page' => $page, 'limit' => $limit];
    $result = $master->commodity()['data'];
    $result['list'] = array_column($result['list'], null, 'id');
    return $result;
};
$storefront = static function (string $host) use ($store): array {
    $_SERVER['HTTP_HOST'] = $host;
    Context::set(\App\Consts\User::SESSION, null);
    $_GET = ['keywords' => '', 'categoryId' => 0, 'limit' => 0, 'page' => 1];
    return array_column($store->commodity()['data'], null, 'id');
};

$data = $catalog();
$rows = $data['list'];
$ids = [1, 2, 3, 4, 5, 14];
checkCatalog($data['total'] === count($ids) && array_keys($rows) === $ids, 'Wrong master catalog or count');
$main = $storefront('main.invalid');
unset($main[12]); // Only the main site is allowed to sell this product.
checkCatalog(array_keys($main) === $ids, 'Store settings differ from the main site');
checkCatalog(array_keys($catalog(1)['list']) === [1, 2, 14] && !$catalog(3)['total'], 'Wrong category scope');
$categories = $master->category()['data'];
checkCatalog($categories['total'] === 2 && array_column($categories['list'], 'id') === [1, 2], 'Settings must only list public main categories');
checkCatalog($categories['list'][1]['pid'] === null, 'Public child of hidden category must be reachable');
checkCatalog($catalog(4)['total'] === 0, 'A stale category filter exposed hidden products');
$group = new UserGroup();
$group->id = 9;
$shopService = new Shop();
checkCatalog(array_column($shopService->getCategory($group), 'id') === [1, 2, 4], 'Main site membership visibility changed');
$_SERVER['HTTP_HOST'] = 'shop.invalid';
checkCatalog(array_column($shopService->getCategory($group), 'id') === [1, 2, 6], 'Substation inherited a private main category or lost its own');
$_SERVER['HTTP_HOST'] = 'main.invalid';
checkCatalog(array_keys($catalog(0, 1, 3)['list'] + $catalog(0, 2, 3)['list']) === $ids, 'Pagination lost a product');
checkCatalog($rows[1]['marked_price'] === '110.00' && $rows[1]['price'] === 130.0 && !$rows[1]['user_commodity'], 'Wrong agent or retail price');
checkCatalog($rows[3]['marked_price'] === '32.00' && $rows[14]['marked_price'] === null, 'Retail fallback or unavailable item');
checkCatalog($rows[4]['marked_price'] === '62.25' && $rows[4]['price_from'], 'Wrong starting price across variants');
checkCatalog(!array_intersect(['config', 'merchant_prices', 'shared_id', 'shared_code', 'maple_upgrade'], array_keys($rows[4])), 'Internal data exposed');

$_POST = ['premium' => 10, 'premium_type' => 1, 'override' => 0];
$master->setCommodityAllPremium();
checkCatalog($catalog()['list'][1]['marked_price'] === '121.00', 'Shop markup failed');
$_POST = ['category_id' => 1, 'premium_type' => 0, 'premium' => '1.25', 'rounding' => 2, 'status' => 1];
$master->setCategory();
$_POST = ['commodity_id' => 2, 'premium_type' => 1, 'premium' => 15, 'rounding' => 1, 'status' => 1];
$master->setCommodity();
$_POST = ['commodity_id' => 5, 'premium_type' => 1, 'premium' => 1, 'rounding' => 1, 'status' => 1];
$master->setCommodity();
$rows = $catalog()['list'];
checkCatalog($rows[1]['marked_price'] === '112.00' && $rows[1]['premium_rule']['source'] === 'category', 'Category markup and ceiling');
checkCatalog($rows[2]['marked_price'] === '167.00' && $rows[2]['premium_rule']['source'] === 'commodity', 'Product override and rounding');
checkCatalog($rows[3]['marked_price'] === '35.20' && $rows[3]['premium_rule']['source'] === 'shop', 'Shop fallback');
checkCatalog($rows[5]['marked_price'] === '0.21', 'Rounding undercut the base price');
$shop = $storefront('shop.invalid');
foreach ([1, 2, 3, 4, 5] as $id) {
    $_POST = ['item_id' => $id, 'num' => 1, 'race' => $id === 4 ? 'B' : '', 'sku' => $id === 4 ? ['size' => 'small'] : []];
    checkCatalog($rows[$id]['marked_price'] === $shop[$id]['price']
        && $rows[$id]['marked_price'] === $store->valuation()['data']['price'], "Listing and quote differ for item $id");
}

DB::table('commodity')->where('id', 2)->update(['status' => 0]);
DB::table('category')->where('id', 2)->update(['status' => 0]);
DB::table('commodity')->insert(['id' => 15, 'category_id' => 1, 'name' => 'New', 'price' => 25, 'user_price' => 20]);
$rows = $catalog()['list'];
checkCatalog(array_keys($rows) === [1, 14, 15] && $rows[15]['marked_price'] === '22.00', 'New, removed or disabled category products out of sync');
$_POST = ['category_id' => 0, 'status' => 0];
$master->setCommodityAllStatus();
checkCatalog($catalog()['list'][15]['user_commodity']['status'] === 0, 'Hidden items must remain configurable');
checkCatalog(DB::table('user_commodity')->where('user_id', 42)->where('status', 0)->count() === 3, 'Bulk visibility changed unlisted products');
$_POST = ['category_id' => 4, 'status' => 0];
$master->setCommodityAllStatus();
checkCatalog(!DB::table('user_commodity')->where('commodity_id', 7)->exists(), 'Bulk edit modified a hidden category');

// 主站在代理打开页面后隐藏分类。旧记录、过期表单和全部显示都不能绕过主站的限制。
$setting = $master->category()['data']['list'][0]['user_category'];
DB::table('category')->where('id', 1)->update(['hide' => 1]);
checkCatalog($master->category()['data']['total'] === 0 && !$catalog()['total'], 'Agent display setting overrode a hidden main category');
DB::table('category')->where('id', 1)->update(['hide' => 0]);
$_POST = ['id' => $setting['id'], 'category_id' => 1];
$master->setCategoryStatus();
DB::table('category')->where('id', 1)->update(['hide' => 1]);
checkCatalog($master->category()['data']['total'] === 0 && !$catalog()['total'], 'Newly hidden category is still visible');
foreach (['setCategoryStatus', 'setCategory', 'setCommodityAllPremium'] as $action) {
    $_POST = ['id' => $setting['id'], 'category_id' => 1, 'status' => 1, 'premium' => 99];
    try {
        $master->$action();
        throw new RuntimeException("Stale $action succeeded");
    } catch (JSONException $e) {
        checkCatalog($e->getMessage() === '分类不存在，请刷新网页', "Unexpected $action failure");
    }
}
$_POST = ['status' => 1];
$master->setCategoryAllStatus();
checkCatalog(DB::table('user_category')->where('user_id', 42)->count() === 1, 'Bulk show created hidden category settings');
DB::table('category')->where('id', 1)->update(['hide' => 0]);
$restored = $master->category()['data']['list'][0]['user_category'];
checkCatalog($restored['status'] === 0 && $restored['premium_fixed'] === 1.25, 'Reopening lost agent preferences');
$master->setCategoryAllStatus();
checkCatalog($master->category()['data']['list'][0]['user_category']['status'] === 1, 'Cannot show reopened category');

// 不同规格经分类规则加价并向上取整后可能同价，此时无须标「起」。
DB::table('commodity')->where('id', 15)->update(['config' => "[category]\nA=25.10\nB=25.20\n[sku]\nsize.small=0\nsize.large=0.10"]);
$rounded = $catalog()['list'][15];
checkCatalog($rounded['marked_price'] === '22.00' && !$rounded['price_from'], 'Rounded variants have the same selling price');
DB::table('commodity')->where('id', 15)->update(['config' => "[category]\nA=25.10\nB=25.20\n[sku]\nsize.small=0\nsize.large=1"]);
checkCatalog($catalog()['list'][15]['price_from'], 'More expensive SKU must show a starting price');

// 新上架商品大量同序时，核对前端可选的每页条数与主站顺序，包含最后一个不满页。
$newItems = [];
foreach (range(16, 120) as $id) {
    $newItems[] = ['id' => $id, 'category_id' => 1, 'name' => "New $id", 'price' => 25, 'user_price' => 20,
        'sort' => $id === 119 ? -1 : 0];
}
DB::table('commodity')->insert($newItems);
$main = $storefront('main.invalid');
unset($main[12]);
$expected = array_keys($main);
checkCatalog(count($expected) === 108 && $expected[0] === 119 && end($expected) === 120, 'Unexpected main catalog order');
foreach ([10, 20, 50, 100] as $limit) {
    foreach (array_chunk($expected, $limit) as $index => $pageIds) {
        $result = $catalog(0, $index + 1, $limit);
        checkCatalog($result['total'] === count($expected) && array_keys($result['list']) === $pageIds,
            "Missing or duplicated items at page size $limit, index $index");
    }
    checkCatalog($result['list'][120]['marked_price'] === '22.00', 'Last page lost inherited markup');
}
echo "Master category visibility, relisting, pagination, agent prices, markup and storefront quotes passed.\n";
