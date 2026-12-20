<?php
declare(strict_types=1);

use App\Controller\Admin\Api\Category as AdminCategory;
use App\Controller\Admin\Api\Commodity as AdminProduct;
use App\Controller\User\Api\Category as MerchantCategory;
use App\Controller\User\Api\Commodity as MerchantProduct;
use App\Util\CommodityPurge;
use App\Util\Context;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

if (PHP_SAPI !== 'cli') {
    exit;
}

define('BASE_PATH', sys_get_temp_dir() . '/sydney-order-retention-' . bin2hex(random_bytes(8)));
if (!mkdir(BASE_PATH . '/runtime', 0700, true)) {
    throw new RuntimeException('Cannot prepare the isolated test directory');
}
register_shutdown_function(static function (): void {
    foreach (glob(BASE_PATH . '/runtime/schema/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_file(BASE_PATH . '/runtime/config')) {
        unlink(BASE_PATH . '/runtime/config');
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
function verifyRetention(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function expectBlocked(callable $action): void
{
    $snapshot = static function (): array {
        $result = [];
        foreach (['order', 'order_option', 'commodity', 'category', 'ticket', 'ticket_message', 'card',
                  'coupon', 'user_category', 'user_commodity', 'commodity_group', 'manage_log'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $result;
    };
    $before = $snapshot();
    try {
        $action();
    } catch (JSONException $e) {
        verifyRetention(str_contains($e->getMessage(), '订单'), 'Unexpected refusal: ' . $e->getMessage());
        verifyRetention($snapshot() === $before, 'A rejected deletion changed related records');
        return;
    }
    throw new RuntimeException('Deletion with linked orders succeeded');
}

$_SERVER['HTTP_HOST'] = 'retention.invalid';
$_SERVER['HTTP_USER_AGENT'] = 'Order retention test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'POST';
$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fixture_']);
$db->setAsGlobal();
$db->bootEloquent();
$db->getConnection()->getPdo()->exec(<<<'SQL'
CREATE TABLE fixture_category (id integer primary key, pid integer, owner int);
CREATE TABLE fixture_commodity (id integer primary key, owner int, category_id int, name text);
CREATE TABLE fixture_order (id integer primary key, commodity_id int, status int, refund_status int);
CREATE TABLE fixture_order_option (id integer primary key, order_id int);
CREATE TABLE fixture_ticket (id integer primary key, commodity_id int);
CREATE TABLE fixture_ticket_message (id integer primary key, ticket_id int);
CREATE TABLE fixture_card (id integer primary key, commodity_id int, status int, order_id int);
CREATE TABLE fixture_coupon (id integer primary key, commodity_id int, category_id int, status int, trade_no text);
CREATE TABLE fixture_user_commodity (id integer primary key, commodity_id int);
CREATE TABLE fixture_user_category (id integer primary key, category_id int);
CREATE TABLE fixture_commodity_group (id integer primary key, name text, commodity_list text);
CREATE TABLE fixture_config (id integer primary key, "key" text, value text);
CREATE TABLE fixture_manage_log (id integer primary key, email text, nickname text, content text,
    create_time text, create_ip text, ua text, risk integer);
INSERT INTO fixture_category VALUES (1,NULL,50),(2,1,50),(3,2,50),(4,NULL,50),(5,NULL,50);
INSERT INTO fixture_commodity VALUES (11,50,3,'Paid'),(12,50,3,'Unpaid'),(13,50,3,'Refunded'),
    (14,50,4,'No orders'),(15,50,5,'Pending checkout'),(16,50,5,'Another product');
INSERT INTO fixture_order VALUES (1,11,1,0),(2,12,0,0),(3,13,1,1);
INSERT INTO fixture_order_option VALUES (1,1),(2,2),(3,3);
INSERT INTO fixture_ticket VALUES (1,11),(2,14);
INSERT INTO fixture_ticket_message VALUES (1,1),(2,2);
INSERT INTO fixture_card VALUES (1,11,1,1),(2,14,0,NULL);
INSERT INTO fixture_coupon VALUES (1,11,3,1,'test'),(2,14,4,0,NULL);
INSERT INTO fixture_user_category VALUES (1,3),(2,4);
INSERT INTO fixture_user_commodity VALUES (1,11),(2,14);
INSERT INTO fixture_commodity_group VALUES (1,'Group','[11,14]');
SQL);
\Kernel\Util\Lang::reset('zh-cn');
Context::set('_DB_CONFIG_SNAPSHOT', ["\0complete" => '1']);
$admin = new App\Model\Manage();
$admin->id = 1;
$admin->type = 0;
$admin->nickname = 'tester';
$admin->email = 'tester@example.invalid';
$admin->password = 'fixture';
Context::set(App\Consts\Manage::SESSION, $admin);
$merchant = new App\Model\User();
$merchant->id = 50;
Context::set(App\Consts\User::SESSION, $merchant);
$products = new AdminProduct();
$categories = new AdminCategory();

foreach ([11, 12, 13] as $id) {
    $_POST = ['list' => [$id]];
    $preview = $products->deleteImpact()['data'];
    verifyRetention(!$preview['can_delete'] && $preview['order_count'] === 1 && $preview['deletable_count'] === 0,
        'Preview allowed a paid, unpaid or refunded order');
    expectBlocked(fn() => $products->del());
    $_POST = ['id' => $id];
    expectBlocked(fn() => (new MerchantProduct())->del());
}
$_POST = ['list' => [14, 11, 11]];
$preview = $products->deleteImpact()['data'];
verifyRetention($preview['blocked_names'] === ['Paid'] && $preview['deletable_count'] === 0, 'Mixed batch preview');
expectBlocked(fn() => $products->del());
expectBlocked(fn() => DB::transaction(fn() => CommodityPurge::cascade([14, 11])));

foreach ([[1], [2], [3], [1, 4]] as $ids) {
    $_POST = ['list' => $ids];
    $preview = $categories->deleteImpact()['data'];
    verifyRetention(!$preview['can_delete'] && $preview['order_count'] === 3 && empty($preview['preview_token'])
        && $preview['preview_expires_in'] === 0, 'Category preview missed an order in a descendant');
}
$_POST = ['id' => 1];
expectBlocked(fn() => (new MerchantCategory())->del());

// Both previews were valid before checkout. A new order must invalidate both delete paths.
$_POST = ['list' => [15]];
verifyRetention($products->deleteImpact()['data']['can_delete'], 'Unexpected protection before checkout');
$_POST = ['list' => [5]];
$token = $categories->deleteImpact()['data']['preview_token'];
verifyRetention(is_string($token) && $token !== '', 'Missing category preview token');
DB::table('order')->insert(['id' => 4, 'commodity_id' => 15, 'status' => 0, 'refund_status' => 0]);
$_POST['preview_token'] = $token;
expectBlocked(fn() => $categories->del());
$_POST = ['list' => [15, 16]];
expectBlocked(fn() => $products->del());

// A disposable product and an unrelated category can still be deleted.
$_POST = ['list' => [16]];
verifyRetention($products->del()['data']['deleted_count'] === 1, 'Unrelated product deletion failed');
$_POST = ['list' => [4]];
$_POST['preview_token'] = $categories->deleteImpact()['data']['preview_token'];
verifyRetention($categories->del()['data']['commodity_count'] === 1, 'Unrelated category deletion failed');
verifyRetention(DB::table('order')->count() === 4 && DB::table('order_option')->count() === 3
    && !DB::table('commodity')->whereIn('id', [14, 16])->exists() && !DB::table('category')->where('id', 4)->exists()
    && DB::table('ticket')->count() === 1 && DB::table('ticket_message')->count() === 1
    && DB::table('card')->count() === 1 && DB::table('coupon')->count() === 1
    && DB::table('commodity_group')->value('commodity_list') === '[11]', 'Unrelated cleanup changed protected data');
echo "Order retention: paid, unpaid, refunded, mixed batches, descendants, merchants, late checkout and safe cleanup passed.\n";
