<?php
declare(strict_types=1);

// Uses the SQLite checkout fixture and fake supplier transport from MaplePassTest.php.
use App\Controller\Shared\Authentication;
use App\Controller\Shared\Commodity;
use App\Interceptor\SharedValidation;
use App\Util\Context;
use App\Util\Http;
use App\Util\Str;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Annotation\Interceptor;

Context::set(\App\Consts\User::SESSION, null);
$connection->statement('ALTER TABLE fixture_user ADD COLUMN app_key text');
$connection->statement('CREATE UNIQUE INDEX fixture_request_no ON fixture_order(request_no)');
$merchantKey = 'fixture-merchant';
DB::table('user')->where('id', 1)->update(['app_key' => $merchantKey, 'balance' => 1000]);
DB::table('commodity')->where('id', $directItem->id)->update(['api_status' => 1, 'code' => 'fixture-product']);
$sharedApi = new Commodity();
(new ReflectionProperty($sharedApi, 'order'))->setValue($sharedApi, $orders);
$signedRequest = static function (array $params, ?string $key = null) use ($sharedApi, $merchantKey) {
    $params['app_id'] = '1';
    $params['sign'] = Str::generateSignature($params, $key ?? $merchantKey);
    $guard = new SharedValidation();
    Context::set(\App\Consts\Shared::SESSION, null);
    submit($guard, $params);
    $guard->handle(Interceptor::TYPE_API);
    $request = (new ReflectionProperty($guard, 'request'))->getValue($guard);
    (new ReflectionProperty($sharedApi, 'request'))->setValue($sharedApi, $request);
    return $request;
};
$purchase = static function (array $params) use ($signedRequest, $sharedApi, $checkout): array {
    $fields = ['shared_code' => 'fixture-product'] + $params + array_diff_key($checkout, array_flip(['request_no', 'item_id', 'pay_id']));
    return $sharedApi->trade($signedRequest($fields))['data'];
};
$lookup = static function (array $params) use ($signedRequest, $sharedApi): array {
    $signedRequest($params);
    return $sharedApi->queryByRequest()['data'];
};

$signedRequest([]);
check((new Authentication())->connect()['data']['balance'] === 1000.0, 'Signed balance lookup');
DB::table('user')->where('id', 1)->update(['status' => 0]);
rejects(fn() => $signedRequest([], 'incorrect'), '密钥错误');
rejects(fn() => $signedRequest([]), '已停用');
rejects(fn() => $lookup(['request_no' => 'fixture-five']), '已停用');
rejects(fn() => $purchase(['request_no' => 'blocked']), '已停用');
check(Context::get(\App\Consts\Shared::SESSION) === null, 'Disabled merchant session');
DB::table('user')->where('id', 1)->update(['status' => 1]);
check($lookup(['request_no' => 'fixture-five'])['trade_no'] === $bulk['tradeNo'], 'Existing order lookup after reactivation');
DB::table('order')->where('request_no', 'fixture-five')->update(['owner' => 2]);
check($lookup(['request_no' => 'fixture-five']) === ['found' => false], 'Another merchant’s order returned');
foreach ([str_repeat('A', 20), 'abc.1', ' abc', "x\n", ['abc']] as $invalid) {
    rejects(fn() => $purchase(['request_no' => $invalid]), '请求号');
    rejects(fn() => $lookup(['request_no' => $invalid]), '请求号');
}
rejects(fn() => $lookup([]), '请求号');
rejects(fn() => $lookup(['request_no' => '']), '请求号');
foreach (['0', 'A-_' . str_repeat('7', 16)] as $index => $number) {
    $params = ['request_no' => $number];
    $bills = DB::table('bill')->count();
    Http::$responses = [$wallet, ['cdks' => ['MPC-TEST-00' . $index]]];
    $sale = $purchase($params);
    $found = $lookup($params);
    check($found['found'] && $found['request_no'] === $number && $found['trade_no'] === $sale['tradeNo'], 'Recovery after balance purchase');
    check($found['delivery_status'] === 1 && $found['secret'] === $sale['secret'], 'Delivery mismatch');
    Http::$responses = [$wallet];
    rejects(fn() => $purchase($params), 'request ID already exists');
    check(DB::table('bill')->count() === $bills + 1 && Http::$responses === [], 'Duplicate merchant debit');
}
Http::$responses = [$wallet, ['cdks' => ['MPC-TEST-LEGACY']]];
$legacy = $purchase([]);
check($sharedApi->query($legacy['tradeNo'])['data']['request_no'] === '', 'Legacy purchase without request number');
echo "Shared API authentication, order recovery, owner isolation and duplicate debit checks passed.\n";
