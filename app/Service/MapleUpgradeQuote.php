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
use Kernel\Util\Session;

/** 询价只在当前浏览器会话中有效。支付回调按订单号读取已确认的快照。 */
final class MapleUpgradeQuote
{
    private const TTL = 300;
    private const CACHE = 'maple-upgrade';
    private const INVALID = '升级报价已失效，请重新查询并确认';

    private static function binding(Commodity $item, int $owner): string
    {
        return hash('sha256', json_encode([
            Client::getHost(), $owner, Business::get()?->user_id, $item->id, $item->shared_id, $item->shared_code,
            $item->maple_upgrade, $item->shared->app_id, $item->shared->app_key,
            MapleUpgradePricing::factor($item), Currency::code(), Currency::rate(),
        ], JSON_THROW_ON_ERROR));
    }

    private static function state(Commodity $item, int $owner, mixed $token): array
    {
        $state = Session::get('maple_quote_' . $item->id);
        if (is_array($state) && $state['expires'] <= time()) {
            Session::remove('maple_quote_' . $item->id);
            throw new JSONException(self::INVALID);
        }
        if (!is_string($token) || !is_array($state) || !hash_equals($state['token'], $token)
            || $state['binding'] !== self::binding($item, $owner)) {
            throw new JSONException(self::INVALID);
        }
        return $state;
    }

    /** 仅使用经授权的原始会话。普通查库存、估价、轮询和订单控件均无需传递它。 */
    public static function query(Commodity $item, int $owner, array $input): array
    {
        $settings = MapleUpgrade::config($item);
        $client = MaplePass::forStore($item->shared);
        if (isset($input['maple_quote_token'])) {
            $state = self::state($item, $owner, $input['maple_quote_token']);
            if (isset($state['price']) && !isset($input['targetPlan'])) {
                return self::present($state);
            }
            if (isset($input['targetPlan'])) {
                $target = $input['targetPlan'];
                if (!is_string($target) || !in_array($target, $state['targets'] ?? [], true)) {
                    throw new JSONException('请选择账号支持的升级套餐');
                }
                $state['target'] = $target;
                unset($state['price']);
                $job = MapleUpgradeTask::read($client->card('quote', [
                    'targetPlan' => $target,
                    'authSessionJson' => self::open($state['sealed'], hash('sha256', $state['token'])),
                ]));
            } elseif (isset($state['job'])) {
                $id = $state['job'];
                $job = MapleUpgradeTask::read($client->card('task', ['taskId' => $id]), $id);
            } else {
                return self::present($state);
            }
        } else {
            $session = $input['secret_payload'] ?? $input['authSessionJson'] ?? null;
            if (($input['authorized'] ?? '') !== '1' || !is_string($session)) {
                throw new JSONException('请确认本人授权并填写有效的账号会话');
            }
            if (!RequestLogCrypto::available()) {
                throw new JSONException('暂时无法安全处理授权，请联系商家');
            }
            $token = bin2hex(random_bytes(24));
            $binding = self::binding($item, $owner);
            $job = MapleUpgradeTask::read($client->card('accountCheck', ['authSessionJson' => $session]));
            $state = [
                'token' => $token, 'binding' => $binding, 'expires' => time() + self::TTL,
                'sealed' => RequestLogCrypto::encrypt(json_encode([
                    'reference' => hash('sha256', $token), 'session' => $session,
                ], JSON_THROW_ON_ERROR)),
            ];
        }

        if ($job['result'] === null) {
            $state['job'] = $job['id'];
        } elseif (!isset($state['account'])) {
            $state['account'] = MapleUpgradePricing::account($job['result'], $settings);
            $config = $client->card('config');
            $state['targets'] = array_keys(MapleUpgradePricing::targets($item, $state['account'], $config['data'] ?? $config));
            unset($state['job']);
        } else {
            $config = $client->card('config');
            $wallet = $client->card('wallet');
            $wallet = $wallet['data'] ?? $wallet;
            $price = MapleUpgradePricing::calculate($item, $state['account'], $state['target'], $job['result'],
                $config['data'] ?? $config, $wallet['wallet'] ?? $wallet);
            $price['amount'] = $price['base'];
            $business = Business::get();
            if ($business && (int)$item->owner !== (int)$business->user_id) {
                $price['amount'] = Di::inst()->make(Shop::class)->getSubstationPrice($item, $price['base']);
            }
            $state['price'] = $price;
            foreach ([$job['result']['expiresAt'] ?? null, $job['result']['quote']['expiresAt'] ?? null] as $expiry) {
                if ($expiry !== null) {
                    $end = is_int($expiry) ? $expiry : (is_string($expiry) ? (int)strtotime($expiry) : 0);
                    $state['expires'] = min($state['expires'], $end);
                }
            }
            unset($state['job']);
        }
        if ($state['expires'] <= time()) {
            throw new JSONException(self::INVALID);
        }
        Session::set('maple_quote_' . $item->id, $state);
        return self::present($state);
    }

    private static function present(array $state): array
    {
        $data = ['token' => $state['token'], 'remaining' => $state['expires'] - time()];
        if (isset($state['targets']) && !isset($state['price']) && !isset($state['job'])) {
            return $data + ['status' => 'select', 'targets' => $state['targets']] + $state['account'];
        }
        if (!isset($state['price'])) {
            return $data + ['status' => isset($state['account']) ? 'quoting' : 'checking'];
        }
        return $data + ['status' => 'ready'] + array_intersect_key($state['price'],
            array_flip(['country', 'source', 'target', 'amount', 'currency']));
    }

    public static function confirmed(Commodity $item, int $owner, array $map): array
    {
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
    public static function bind(array $state, Commodity $item, Order $order, string $payable): string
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
            'snapshot' => json_encode($price + ['payable' => $payable, 'item' => (int)$item->id,
                'targetKey' => MapleUpgrade::target($item, 1)], JSON_THROW_ON_ERROR),
            'expires_at' => $state['expires'],
        ]);
        // 网关回调不带浏览器会话。只短时保留密文，绑定报价编号，不写入订单、控件或快照。
        $cacheId = hash('sha256', $reference . ':' . $order->trade_no);
        FileCache::clearCache(self::CACHE);
        FileCache::setJsonFile(self::CACHE, $cacheId, ['sealed' => $state['sealed']], max(1, $state['expires'] - time()));
        if ((FileCache::getJsonFile(self::CACHE, $cacheId)['sealed'] ?? null) !== $state['sealed']) {
            self::forget($cacheId);
            throw new JSONException('无法安全保存本次升级授权，请稍后重试');
        }
        return $cacheId;
    }

    private static function open(string $sealed, string $reference): string
    {
        $data = json_decode((string)RequestLogCrypto::decrypt($sealed), true);
        if (($data['reference'] ?? null) !== $reference || !is_string($data['session'] ?? null)) {
            throw new JSONException('本次升级授权无效，请重新查询');
        }
        return $data['session'];
    }

    public static function forOrder(Order $order): array
    {
        $row = DB::table('maple_upgrade_quote')->where('trade_no', $order->trade_no)->first();
        if (!$row) {
            throw new JSONException('订单缺少升级报价，请人工核对');
        }
        $cacheId = hash('sha256', $row->reference . ':' . $order->trade_no);
        if ((int)$row->expires_at <= time()) {
            self::forget($cacheId);
            throw new JSONException('已付款，升级报价过期，请人工核对');
        }
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        if ($snapshot['targetKey'] !== $order->maple_upgrade_target || $snapshot['item'] !== (int)$order->commodity_id
            || bccomp($snapshot['payable'], (string)$order->amount, 2) !== 0
            || bccomp($snapshot['cost'], (string)$order->rent, 2) !== 0) {
            throw new JSONException('升级报价与订单不符，请人工核对');
        }
        $cached = FileCache::getJsonFile(self::CACHE, $cacheId);
        $snapshot['session'] = self::open($cached['sealed'] ?? '', $row->reference);
        $snapshot['reference'] = $cacheId;
        return $snapshot;
    }

    public static function forget(string $reference): void
    {
        $file = BASE_PATH . '/runtime/' . self::CACHE . '/' . $reference . '.json';
        if (is_file($file)) {
            unlink($file);
        }
    }
}
