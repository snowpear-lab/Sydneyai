<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Business;
use App\Model\Commodity;
use App\Model\Order;
use App\Util\Client;
use App\Util\Currency;
use App\Util\FileCache;
use App\Util\RequestLogCrypto;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Container\Di;
use Kernel\Exception\JSONException;
use Kernel\Util\Log;
use Kernel\Util\Session;

/**
 * 询价只在当前浏览器会话中有效。支付回调按订单号读取已确认的快照。
 * 买家的账号会话只以密文暂存：下单前放在浏览器会话，下单后按订单存到付款截止，提交升级时删除。
 */
final class MapleUpgradeQuote
{
    /** 检测账号后可以选套餐、查价的时间 */
    private const AUTH_TTL = 900;
    /** 单次报价可用来下单的时间 */
    private const PRICE_TTL = 300;
    /** 下单后可付款并直接提交升级的时间 */
    private const PAY_TTL = 900;
    /** 重新授权时，新成本最多可比原订单高 5%，超出时由商家退款或另行处理 */
    private const RESUME_COST_LIMIT = '1.05';
    private const CACHE = 'maple-upgrade';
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
            self::forget($item);
            throw new JSONException(self::INVALID);
        }
        if (!is_string($token) || !is_string($state['token'] ?? null) || !hash_equals($state['token'], $token)
            || ($state['binding'] ?? null) !== self::binding($item, $owner)) {
            throw new JSONException(self::INVALID);
        }
        return $state;
    }

    /** 首次提交会话检测账号，之后凭编号轮询、选套餐和查价，不再传递会话。 */
    public static function query(Commodity $item, int $owner, array $input): array
    {
        if (!MapleUpgrade::available($item, $owner)) {
            throw new JSONException(MapleUpgrade::UNAVAILABLE);
        }
        FileCache::clearCache(self::CACHE);
        $settings = MapleUpgrade::config($item);
        $client = MaplePass::forDesk($item->shared, true);
        if (isset($input['maple_quote_token'])) {
            $state = self::state($item, $owner, $input['maple_quote_token']);
            if (isset($input['targetPlan'])) {
                $target = $input['targetPlan'];
                if (!is_string($target) || !in_array($target, $state['targets'] ?? [], true)) {
                    throw new JSONException('请选择账号支持的升级套餐');
                }
                $state['target'] = $target;
                unset($state['price'], $state['job']);
                $job = MapleUpgradeTask::lookup($client->card('quote', [
                    'targetPlan' => $target,
                    'authSessionJson' => self::open($state['sealed'], hash('sha256', $state['token'])),
                ]));
            } elseif (isset($state['job'])) {
                $response = $client->card('task', ['taskId' => $state['job'], 'kind' => isset($state['account']) ? 'quote' : 'account-check']);
                $job = MapleUpgradeTask::lookup($response, $state['job']);
            } else {
                return self::present($state);
            }
        } else {
            $session = $input['secret_payload'] ?? null;
            if (($input['authorized'] ?? '') !== '1' || !is_string($session)) {
                throw new JSONException('请确认本人授权并填写有效的账号会话');
            }
            if (!RequestLogCrypto::available()) {
                throw new JSONException('暂时无法安全处理授权，请联系商家');
            }
            self::forget($item);
            $token = bin2hex(random_bytes(24));
            $binding = self::binding($item, $owner);
            $expires = time() + self::AUTH_TTL;
            $job = MapleUpgradeTask::lookup($client->card('accountCheck', ['authSessionJson' => $session]));
            $state = compact('token', 'binding', 'expires')
                + ['sealed' => self::seal($session, hash('sha256', $token), $expires)];
        }

        if ($job['result'] === null) {
            $state['job'] = $job['id'];
        } elseif (!isset($state['account'])) {
            $config = $client->card('config');
            $state['account'] = self::diagnose('account', $job['result'],
                static fn(array $result): array => MapleUpgradePricing::account($result, $settings));
            $state['targets'] = array_keys(self::diagnose('targets', $job['result'],
                static fn(): array => MapleUpgradePricing::targets($item, $state['account'], $config['data'] ?? $config)));
            unset($state['job']);
        } else {
            $state['price'] = self::diagnose('quote', $job['result'],
                static fn(array $result): array => self::price($item, $client, $state, $result));
            unset($state['job']);
        }
        Session::set(self::KEY . $item->id, $state);
        return self::present($state);
    }

    /** 卡台返回无法识别时记录字段结构，供商家调整对接。不记录账号、会话和原始内容。 */
    private static function diagnose(string $stage, array $result, callable $read): array
    {
        try {
            return $read($result);
        } catch (JSONException $error) {
            try {
                Log::inst()->write(json_encode([
                    'stage' => $stage, 'reason' => $error->getMessage(), 'fields' => MapleUpgradeTask::shape($result),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'maple-upgrade');
            } catch (\Throwable) {
            }
            throw $error;
        }
    }

    /** 按白名单保留计价字段，不保存上游原始响应或账号标识。 */
    private static function price(Commodity $item, MaplePass $client, array $state, array $result): array
    {
        $config = $client->card('config');
        $wallet = $client->card('wallet');
        $wallet = $wallet['data'] ?? $wallet;
        $price = MapleUpgradePricing::calculate($item, $state['account'], $state['target'], $result,
            $config['data'] ?? $config, $wallet['wallet'] ?? $wallet);
        $price['amount'] = $price['base'];
        $business = Business::get();
        if ($business && (int)$item->owner !== (int)$business->user_id) {
            $price['amount'] = Di::inst()->make(Shop::class)->getSubstationPrice($item, $price['base']);
        }
        $expires = min(time() + self::PRICE_TTL, $state['expires']);
        foreach ([$result['expiresAt'] ?? null, $result['quote']['expiresAt'] ?? null] as $limit) {
            if ($limit !== null) {
                $expires = min($expires, is_int($limit) ? $limit : (is_string($limit) ? (int)strtotime($limit) : 0));
            }
        }
        if ($expires <= time()) {
            throw new JSONException(self::INVALID);
        }
        return $price + ['expires' => $expires];
    }

    private static function present(array $state): array
    {
        $data = ['token' => $state['token'], 'remaining' => ($state['price']['expires'] ?? $state['expires']) - time()];
        if (isset($state['price'])) {
            return $data + ['status' => 'ready'] + array_intersect_key($state['price'],
                array_flip(['country', 'source', 'target', 'amount', 'currency']));
        }
        if (isset($state['job'])) {
            return $data + ['status' => isset($state['account']) ? 'quoting' : 'checking'];
        }
        return $data + ['status' => 'select', 'targets' => $state['targets']] + $state['account'];
    }

    public static function forget(Commodity $item): void
    {
        Session::remove(self::KEY . $item->id);
    }

    public static function confirmed(Commodity $item, int $owner, array $map): array
    {
        if (!MapleUpgrade::available($item, $owner)) {
            throw new JSONException(MapleUpgrade::UNAVAILABLE);
        }
        $state = self::state($item, $owner, $map['maple_quote_token'] ?? null);
        if (($map['maple_confirmed'] ?? null) !== '1' || !isset($state['price'])
            || ($map['maple_target'] ?? null) !== $state['price']['target']
            || ($map['maple_country'] ?? null) !== $state['price']['country']
            || ($map['maple_expected'] ?? null) !== $state['price']['amount']) {
            throw new JSONException('请重新查询并确认会员升级报价');
        }
        if ($state['price']['expires'] <= time()) {
            throw new JSONException(self::INVALID);
        }
        return $state;
    }

    /** 在订单事务内抢占唯一报价，返回授权密文的编号。回滚时调用方按编号删除密文，原报价仍可用于重试。 */
    public static function bind(array $state, Commodity $item, Order $order, string $payable): string
    {
        $price = $state['price'];
        if ($price['expires'] <= time() || $state['binding'] !== self::binding($item, (int)$order->owner)
            || bccomp((string)$order->amount, $price['amount'], 2) !== 0
            || bccomp((string)$order->rent, $price['cost'], 2) !== 0) {
            throw new JSONException(self::INVALID);
        }
        $reference = self::claim($state);
        $expires = time() + self::PAY_TTL;
        DB::table('maple_upgrade_quote')->insert([
            'reference' => $reference, 'trade_no' => $order->trade_no,
            'snapshot' => json_encode(array_diff_key($price, ['expires' => true]) + [
                'payable' => bcadd($payable, '0', 2), 'item' => (int)$item->id,
                'targetKey' => MapleUpgrade::target($item, 1), 'attempt' => 1,
            ], JSON_THROW_ON_ERROR),
            'expires_at' => $expires,
        ]);
        return self::store($state, $reference, (string)$order->trade_no, $expires);
    }

    /** 已付款但授权过期或未被受理的订单换用新授权。只换授权和升级路径，不改变实付金额。 */
    public static function rebind(array $state, Order $order): string
    {
        $old = self::forOrder($order);
        $price = $state['price'];
        if ($price['target'] !== $old['target']) {
            throw new JSONException('请选择与原订单相同的升级套餐');
        }
        if (bccomp($price['cost'], bcmul($old['cost'], self::RESUME_COST_LIMIT, 4), 4) > 0) {
            throw new JSONException('当前升级价格已高于原订单，请联系商家退款或补差');
        }
        $reference = self::claim($state);
        // 旧授权已不能用于提交，换新之前先删除。
        self::discard($order);
        $expires = time() + self::PAY_TTL;
        DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->update([
            'reference' => $reference,
            'snapshot' => json_encode(['attempt' => (int)($old['attempt'] ?? 1) + 1]
                + array_intersect_key($price, array_flip(['country', 'source', 'path', 'principal', 'converted'])) + $old, JSON_THROW_ON_ERROR),
            'expires_at' => $expires,
        ]);
        return self::store($state, $reference, (string)$order->trade_no, $expires);
    }

    private static function claim(array $state): string
    {
        $reference = hash('sha256', $state['token']);
        // 调用方已锁定商品行，并发的同一商品建单在此串行。主键同时约束报价只能绑定一次。
        if (DB::table('maple_upgrade_quote')->where('reference', $reference)->exists()) {
            throw new JSONException('该报价已创建订单，请查看原订单');
        }
        return $reference;
    }

    /** 网关回调不带浏览器会话，按订单短时保留密文。数据库只存计价快照，不存授权。 */
    private static function store(array $state, string $reference, string $tradeNo, int $expires): string
    {
        $file = self::file($reference, $tradeNo);
        $sealed = self::seal(self::open($state['sealed'], $reference), $file, $expires);
        FileCache::setJsonFile(self::CACHE, $file, ['sealed' => $sealed], $expires - time());
        if ((FileCache::getJsonFile(self::CACHE, $file)['sealed'] ?? null) !== $sealed) {
            self::delete($file);
            throw new JSONException('无法安全保存本次升级授权，请稍后重试');
        }
        return $file;
    }

    private static function file(string $reference, string $tradeNo): string
    {
        return hash('sha256', $reference . ':' . $tradeNo);
    }

    public static function delete(string $file): void
    {
        $path = BASE_PATH . '/runtime/' . self::CACHE . '/' . $file . '.json';
        if (is_file($path)) {
            unlink($path);
        }
    }

    private static function seal(string $session, string $reference, int $expires): string
    {
        return RequestLogCrypto::encrypt(json_encode(compact('session', 'reference', 'expires'), JSON_THROW_ON_ERROR));
    }

    private static function open(string $sealed, string $reference): string
    {
        $data = json_decode((string)RequestLogCrypto::decrypt($sealed), true);
        if (($data['reference'] ?? null) !== $reference || !is_string($data['session'] ?? null)
            || !is_int($data['expires'] ?? null) || $data['expires'] <= time()) {
            throw new JSONException('本次升级授权已过期，请重新授权');
        }
        return $data['session'];
    }

    /** 校验付款金额与下单快照，与授权是否过期无关。 */
    public static function forOrder(Order $order): array
    {
        $row = DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->first();
        if (!$row) {
            throw new JSONException('订单缺少升级报价，请人工核对');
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

    /** 下单后的付款截止时间。过期仍会入账，但需要重新授权。 */
    public static function payable(Order $order): bool
    {
        return (int)DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->value('expires_at') > time();
    }

    /** 取出本单授权。过期、已用或损坏时要求重新授权。 */
    public static function session(Order $order): string
    {
        $row = DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->first();
        if (!$row || (int)$row->expires_at <= time()) {
            throw new JSONException('本次升级授权已过期，请重新授权');
        }
        $file = self::file((string)$row->reference, (string)$order->trade_no);
        return self::open((string)(FileCache::getJsonFile(self::CACHE, $file)['sealed'] ?? ''), $file);
    }

    public static function discard(Order $order): void
    {
        $reference = DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->value('reference');
        if (is_string($reference)) {
            self::delete(self::file($reference, (string)$order->trade_no));
        }
    }
}
