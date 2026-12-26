<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Order;
use App\Model\Shared;
use App\Util\Currency;
use App\Util\Date;
use App\Util\Schema;
use App\Util\SharedCurrency;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;
use Kernel\Util\Decimal;

final class MapleCdk
{
    public const PENDING = 'MaplePass CDK 待制码';
    public const ISSUE_FEE_USDT = '0.10';
    /** 每生成一个账号预留的开卡成本，业务口径固定为人民币。 */
    public const OPENING_FEE_CNY = '1.00';

    /** 把固定人民币开卡预留换算为本站货币，供所有卡台成本入口共用。 */
    public static function openingFeeLocal(): string
    {
        return (new Decimal(self::OPENING_FEE_CNY, 6))->div(Currency::rate())->getAmount(6);
    }

    /** 把固定人民币开卡预留换算为卡台 USDT，供旧的 USDT 配置入口校验。 */
    public static function openingFeeUsdt(Shared $shared): string
    {
        return bcdiv(self::openingFeeLocal(), SharedCurrency::factor($shared), 6);
    }

    public static function catalog(Shared $shared): array
    {
        if ($shared->maple_catalog === null) {
            return [];
        }
        $catalog = json_decode($shared->maple_catalog, true);
        if (!is_array($catalog)) {
            throw new JSONException('MaplePass 自助兑换套餐配置损坏');
        }
        return $catalog;
    }

    public static function productCode(array $plan): string
    {
        $code = 'cdk:' . $plan['checkoutCountry'] . ':' . $plan['planId'];
        if (strlen($code) > 64) {
            throw new JSONException('自助兑换套餐编号过长');
        }
        return $code;
    }

    /** 没有批发商品或外币套餐时，编辑原卡台授权也无需补填汇率。 */
    public static function usesOnlySiteCosts(Shared $account): bool
    {
        $catalog = self::catalog($account);
        foreach ($catalog as $item) {
            if (!isset($item['unit_price_local']) || ($item['local_currency'] ?? null) !== \App\Util\Currency::code()) {
                return false;
            }
        }
        $linked = Commodity::query()->where('shared_id', $account->id);
        if ($catalog) {
            $linked->where(static fn($query) => $query->whereNull('shared_code')->orWhereNotIn('shared_code', array_keys($catalog)));
        }
        return !$linked->exists();
    }

    /** 制码费和每个账号的开卡预留都必须包含在站长录入的完整成本内。 */
    public static function configure(Shared $shared, array $input): array
    {
        $plan = MapleCardRequest::plan($input);
        $code = self::productCode($plan);
        $name = is_string($input['title'] ?? null) ? trim(strip_tags($input['title'])) : '';
        $cost = $input['unit_price_usdt'] ?? null;
        $maximum = filter_var($input['max_quantity'] ?? null, FILTER_VALIDATE_INT);
        $minimum = bcadd(self::ISSUE_FEE_USDT, self::openingFeeUsdt($shared), 6);
        if ($name === '' || mb_strlen($name) > 128 || !is_numeric($cost)
            || !preg_match('/^\d{1,9}(?:\.\d{1,6})?$/D', (string)$cost) || bccomp((string)$cost, $minimum, 6) <= 0
            || $maximum === false || $maximum < 0 || $maximum > MapleCardRequest::MAX_CDK_BATCH || !is_bool($input['in_stock'] ?? null)) {
            throw new JSONException('请填写套餐名称、含订阅费、制码费和开卡预留的完整单张成本、启用状态及限购量（0 不限购，1 至 1000 张）');
        }
        Schema::ensureMapleCdk();
        return DB::transaction(static function () use ($shared, $code, $plan, $cost, $maximum, $name, $input): array {
            $locked = Shared::query()->lockForUpdate()->findOrFail($shared->id);
            MaplePass::forStore($locked);
            if (isset(self::catalog($locked)[$code]['unit_price_local'])) {
                throw new JSONException('该商品已从卡台直接上架，请在商品管理调整售价或下架');
            }
            return self::saveProduct($locked, $plan + [
                'product' => $code, 'title' => $name, 'unit_price_usdt' => (string)$cost,
                'max_quantity' => $maximum, 'in_stock' => $input['in_stock'],
            ]);
        });
    }

    /** 独立卡台按本站币种录入完整成本。调用方已在上架事务中锁定这条授权记录。 */
    public static function addLocalProduct(Shared $locked, array $plan, string $name, string $cost, int $maximum): array
    {
        if (DB::connection()->transactionLevel() === 0) {
            throw new JSONException('请在上架时保存套餐');
        }
        $plan = MapleCardRequest::plan($plan);
        $code = self::productCode($plan);
        if (isset(self::catalog($locked)[$code])) {
            throw new JSONException('已有同一套餐的配置，请刷新后重试');
        }
        return self::saveProduct($locked, $plan + [
            'product' => $code, 'title' => $name, 'unit_price_local' => $cost,
            'local_currency' => \App\Util\Currency::code(), 'max_quantity' => $maximum, 'in_stock' => true,
        ]);
    }

    private static function saveProduct(Shared $locked, array $product): array
    {
        $catalog = self::catalog($locked);
        $code = $product['product'];
        foreach (array_keys($catalog) as $existing) {
            if ($existing !== $code && strcasecmp($existing, $code) === 0) {
                throw new JSONException('套餐编号与已有套餐仅大小写不同');
            }
        }
        $catalog[$code] = $product;
        $json = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > 65535) {
            throw new JSONException('自助兑换套餐已超过配置容量');
        }
        $locked->maple_catalog = $json;
        if (!$locked->save()) {
            throw new JSONException('保存自助兑换套餐失败');
        }
        return $product;
    }

    public static function product(Shared $shared, string $code): array
    {
        return self::catalog($shared)[$code] ?? throw new JSONException('MaplePass 自助兑换套餐不存在');
    }

    /** 0 表示商家不限购。一次付款只发起一次制码，付款前和发码时使用同一批量上限。 */
    public static function batchCapacity(array $product): int
    {
        $limit = $product['max_quantity'] ?? null;
        if (!is_int($limit) || $limit < 0 || $limit > MapleCardRequest::MAX_CDK_BATCH || !is_bool($product['in_stock'] ?? null)) {
            throw new JSONException('自助兑换套餐库存或限购数量无效');
        }
        return $product['in_stock'] ? ($limit ?: MapleCardRequest::MAX_CDK_BATCH) : 0;
    }

    public static function isProduct(Commodity $commodity, ?Shared $source = null): bool
    {
        return str_starts_with((string)$commodity->shared_code, 'cdk:')
            && (int)($source ?? $commodity->shared)?->type === Bind\Shared::TYPE_MAPLE_PASS;
    }

    /**
     * 卡台只提供套餐是否启用。max_quantity 是商家限购量，不能当剩余库存展示。
     * 只供商城使用，订单校验和下游接口仍读原有数量。
     */
    public static function storefrontStock(Commodity $commodity, ?Shared $source = null): ?array
    {
        if (!self::isProduct($commodity, $source)) {
            return null;
        }

        try {
            $plan = self::product($source ?? $commodity->shared, (string)$commodity->shared_code);
            $enabled = self::batchCapacity($plan) > 0;
        } catch (JSONException) {
            $enabled = null;
        }
        return match ($enabled) {
            true => ['stock_state' => 3, 'stock' => lang('库存充足', 'tpl')],
            false => ['stock_state' => 0, 'stock' => $commodity->inventory_hidden ? lang('已售罄', 'tpl') : 0],
            default => ['stock_state' => -1, 'stock' => lang('库存待确认', 'tpl')],
        };
    }

    public static function target(Commodity $commodity, int $quantity): string
    {
        return $commodity->shared_id . '|' . $commodity->shared_code . '|' . $quantity;
    }

    public static function assertTarget(Order $order, Commodity $commodity): void
    {
        if (!self::isProduct($commodity) || $order->maple_cdk_target !== self::target($commodity, (int)$order->card_num)) {
            throw new JSONException('制码店铺、套餐或数量与原订单不符，请人工核对');
        }
    }

    public static function issueForOrder(Order $order): bool
    {
        $commodity = $order->commodity;
        self::assertTarget($order, $commodity);
        $shared = $commodity->shared;
        $plan = self::product($shared, $commodity->shared_code);
        return self::issue($shared, 'order:' . $order->trade_no, [
            'planId' => $plan['planId'],
            'checkoutCountry' => $plan['checkoutCountry'],
            'quantity' => (int)$order->card_num,
        ], $order) !== [];
    }

    /**
     * 上游 /cdks 不提供幂等键。支付提交后在订单行锁内占用唯一请求号，
     * 占用成功并提交事务后才允许发出 POST。挂起后的补查只读已核验的回执。
     */
    public static function issue(Shared $shared, string $reference, array $params, ?Order $order = null): array
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new JSONException('必须先完成付款事务才能制码');
        }
        [, , $payload] = MapleCardRequest::build('createCdks', $params);
        $product = self::productCode($payload);
        $quantity = $payload['quantity'];
        if ($order ? $reference !== 'order:' . $order->trade_no : !preg_match('/^admin:[a-f0-9]{32}$/D', $reference)) {
            throw new JSONException('制码请求与订单不匹配');
        }
        $client = DB::transaction(static function () use ($reference, $shared, $quantity, $product, $order): ?MaplePass {
            if ($order) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                if (DB::table('maple_cdk_issue')->where('reference', $reference)->exists()) {
                    return null;
                }
                if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
                    || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== self::PENDING
                    || $locked->trade_no !== $order->trade_no
                    || $locked->maple_cdk_target !== $shared->id . '|' . $product . '|' . $quantity) {
                    throw new JSONException('当前订单状态不允许自动制码');
                }
                $commodity = Commodity::query()->lockForUpdate()->findOrFail($locked->commodity_id);
                self::assertTarget($locked, $commodity);
            }
            $store = Shared::query()->lockForUpdate()->findOrFail($shared->id);
            $client = MaplePass::forStore($store);
            if ($order) {
                $sku = self::product($store, $product);
                if ($quantity > self::batchCapacity($sku)) {
                    throw new JSONException('自助兑换套餐已停用或超出限购量');
                }
            }
            try {
                DB::table('maple_cdk_issue')->insert([
                    'reference' => $reference, 'shared_id' => $shared->id, 'product' => $product,
                    'quantity' => $quantity, 'created_at' => Date::current(),
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                if ((string)$e->getCode() !== '23000') {
                    throw $e;
                }
                throw new JSONException('这笔制码请求已提交，请核对原有卡密记录');
            }
            return $client;
        });

        if (!$client) {
            return [];
        }
        $response = $client->card('createCdks', $payload);
        $data = $response['data'] ?? $response;
        $items = $data['cdks'] ?? $data['codes'] ?? $data['items'] ?? $data;
        if (!is_array($items) || count($items) !== $quantity || array_keys($items) !== range(0, $quantity - 1)) {
            throw new JSONException('上游制码数量异常，请核对卡密列表，勿重复提交');
        }
        $codes = [];
        foreach ($items as $item) {
            $code = MapleCardRequest::code(is_array($item) ? ($item['code'] ?? $item['cdk'] ?? null) : $item);
            if (is_array($item) && (($item['status'] ?? 'UNUSED') !== 'UNUSED'
                || ($item['planId'] ?? $payload['planId']) !== $payload['planId']
                || ($item['checkoutCountry'] ?? $payload['checkoutCountry']) !== $payload['checkoutCountry'])) {
                throw new JSONException('上游返回的兑换卡状态或套餐不正确，请核对卡密列表');
            }
            if (isset($codes[strtoupper($code)])) {
                throw new JSONException('上游返回了重复卡密，请核对卡密列表');
            }
            $codes[strtoupper($code)] = $code;
        }
        $values = array_values($codes);
        if ($order && DB::table('maple_cdk_issue')->where('reference', $reference)->whereNull('receipt')
            ->update(['receipt' => json_encode($values, JSON_THROW_ON_ERROR)]) !== 1) {
            throw new JSONException('保存制码回执失败，请核对卡密列表');
        }
        return $values;
    }

    public static function delivery(Order $order, Commodity $commodity): string
    {
        self::assertTarget($order, $commodity);
        $receipt = DB::table('maple_cdk_issue')->where('reference', 'order:' . $order->trade_no)
            ->where('shared_id', $commodity->shared_id)->where('product', $commodity->shared_code)
            ->where('quantity', $order->card_num)->value('receipt');
        if (!$receipt) {
            throw new JSONException('没有已核验的制码回执，请在卡台核对卡密后手动发货，不会重复制码');
        }
        $codes = json_decode($receipt, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($codes) || count($codes) !== (int)$order->card_num) {
            throw new JSONException('制码回执数量异常');
        }
        return implode(PHP_EOL, array_map(static fn($code) => MapleCardRequest::code($code)
            . PHP_EOL . 'https://cdk.bsxai.shop/?code=' . rawurlencode($code), $codes));
    }
}
