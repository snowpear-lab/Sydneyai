<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Business;
use App\Model\Commodity;
use App\Model\Order;
use App\Util\Client;
use App\Util\Currency;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;
use Kernel\Util\Session;

/** 询价只在当前浏览器会话中有效。支付回调按订单号读取已确认的快照。 */
final class MapleUpgradeQuote
{
    private const TTL = 300;
    private const KEY = 'maple_settlement_';
    private const INVALID = '升级报价已失效，请重新查询并确认';

    private static function binding(Commodity $item, int $owner): string
    {
        return hash('sha256', json_encode([
            Client::getHost(), $owner, Business::get()?->user_id, $item->id, $item->shared_id, $item->shared_code,
            $item->maple_upgrade, $item->shared->app_id, $item->shared->app_key,
            MapleUpgradePricing::factor($item->shared), Currency::code(), Currency::rate(),
        ], JSON_THROW_ON_ERROR));
    }

    private static function state(Commodity $item, int $owner, mixed $token): array
    {
        $state = Session::get(self::KEY . $item->id);
        if (is_array($state) && (!is_int($state['expires'] ?? null) || $state['expires'] <= time())) {
            Session::remove(self::KEY . $item->id);
            throw new JSONException(self::INVALID);
        }
        if (!is_string($token) || !is_string($state['token'] ?? null) || !hash_equals($state['token'], $token)
            || ($state['binding'] ?? null) !== self::binding($item, $owner)) {
            throw new JSONException(self::INVALID);
        }
        return $state;
    }

    /**
     * 仅供服务端已核验的结算数据。浏览器、后台试算和草稿均不能签发可支付报价。
     * 按白名单保留计价字段，不保存上游原始响应、账号标识或任何授权凭证。
     */
    public static function prepare(Commodity $item, int $owner, array $account, string $target,
                                   array $result, array $config, array $fees, int $expiresAt): array
    {
        if (!MapleUpgrade::available($item)) {
            throw new JSONException(MapleUpgrade::UNAVAILABLE);
        }
        $account = MapleUpgradePricing::account($account, MapleUpgrade::config($item));
        $price = MapleUpgradePricing::calculate($item, $account, $target, $result, $config, $fees);
        $price['amount'] = $price['base'];
        $business = Business::get();
        if ($business && (int)$item->owner !== (int)$business->user_id) {
            $price['amount'] = \Kernel\Container\Di::inst()->make(Shop::class)->getSubstationPrice($item, $price['base']);
        }
        $expires = min(time() + self::TTL, $expiresAt);
        foreach ([$result['expiresAt'] ?? null, $result['quote']['expiresAt'] ?? null] as $limit) {
            if ($limit !== null) {
                $end = is_int($limit) ? $limit : (is_string($limit) ? (int)strtotime($limit) : 0);
                $expires = min($expires, $end);
            }
        }
        if ($expires <= time()) {
            throw new JSONException(self::INVALID);
        }
        $token = bin2hex(random_bytes(24));
        $binding = self::binding($item, $owner);
        Session::set(self::KEY . $item->id, compact('token', 'binding', 'price', 'expires'));
        return ['token' => $token, 'remaining' => $expires - time()] + array_intersect_key($price,
            array_flip(['country', 'source', 'target', 'amount', 'currency']));
    }

    public static function forget(Commodity $item): void
    {
        Session::remove(self::KEY . $item->id);
    }

    public static function confirmed(Commodity $item, int $owner, array $map): array
    {
        if (!MapleUpgrade::available($item)) {
            throw new JSONException(MapleUpgrade::UNAVAILABLE);
        }
        $state = self::state($item, $owner, $map['maple_quote_token'] ?? null);
        if (($map['maple_confirmed'] ?? null) !== '1' || !isset($state['price'])
            || ($map['maple_target'] ?? null) !== $state['price']['target']
            || ($map['maple_country'] ?? null) !== $state['price']['country']
            || ($map['maple_expected'] ?? null) !== $state['price']['amount']) {
            throw new JSONException('请重新查询并确认会员升级报价');
        }
        return $state;
    }

    /** 在订单事务内抢占唯一报价。回滚时原报价仍可用于重试。 */
    public static function bind(array $state, Commodity $item, Order $order, string $payable): void
    {
        $price = $state['price'];
        if ($state['expires'] <= time() || $state['binding'] !== self::binding($item, (int)$order->owner)
            || bccomp((string)$order->amount, $price['amount'], 2) !== 0
            || bccomp((string)$order->rent, $price['cost'], 2) !== 0) {
            throw new JSONException(self::INVALID);
        }
        $reference = hash('sha256', $state['token']);
        // 调用方已锁定商品行，并发的同一商品建单在此串行。主键同时约束报价只能绑定一次。
        if (DB::table('maple_upgrade_quote')->where('reference', $reference)->exists()) {
            throw new JSONException('该报价已创建订单，请查看原订单');
        }
        DB::table('maple_upgrade_quote')->insert([
            'reference' => $reference, 'trade_no' => $order->trade_no,
            'snapshot' => json_encode($price + ['payable' => bcadd($payable, '0', 2), 'item' => (int)$item->id,
                'targetKey' => MapleUpgrade::target($item, 1)], JSON_THROW_ON_ERROR),
            'expires_at' => $state['expires'],
        ]);
    }

    public static function forOrder(Order $order): array
    {
        $row = DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->first();
        if (!$row) {
            throw new JSONException('订单缺少升级报价，请人工核对');
        }
        if ((int)$row->expires_at <= time()) {
            throw new JSONException('已付款，升级报价过期，请人工核对');
        }
        $snapshot = json_decode((string)$row->snapshot, true);
        if (!is_array($snapshot) || !isset($snapshot['targetKey'], $snapshot['item'])
            || $snapshot['targetKey'] !== $order->maple_upgrade_target || $snapshot['item'] !== (int)$order->commodity_id
            || !is_string($snapshot['payable'] ?? null) || !preg_match('/^\d+\.\d{2}$/D', $snapshot['payable'])
            || !is_string($snapshot['cost'] ?? null) || !preg_match('/^\d+\.\d{2}$/D', $snapshot['cost'])
            || bccomp($snapshot['payable'], (string)$order->amount, 2) !== 0
            || bccomp($snapshot['cost'], (string)$order->rent, 2) !== 0) {
            throw new JSONException('升级报价与订单不符，请人工核对');
        }
        return $snapshot;
    }
}
