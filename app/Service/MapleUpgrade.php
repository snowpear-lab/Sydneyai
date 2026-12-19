<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Order;
use App\Model\Shared;
use App\Util\Date;
use App\Util\Schema;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

/** MaplePass 会员升级商品。升级使用客户授权会话，返回异步任务，不生成 CDK。 */
final class MapleUpgrade
{
    public const PREFIX = 'upgrade:';
    public const PENDING = 'MaplePass 会员升级待处理';
    public const MAX_AUTO_RECHARGE_USD = '1000.00';

    public static function productCode(string $planId, string $country): string
    {
        [, , $payload] = MapleCardRequest::build('upgrade', [
            'planId' => $planId, 'checkoutCountry' => $country,
            'authSessionJson' => json_encode(['accessToken' => 'placeholder'], JSON_THROW_ON_ERROR),
            'clientOrderId' => 'placeholder', 'cancelAutoRenew' => true,
            'paymentMode' => 'virtual', 'autoOpenCard' => true, 'autoRechargeCard' => true,
            'autoRechargeCapUsd' => '1000',
        ]);
        $code = self::PREFIX . $payload['planId'] . ':' . $payload['checkoutCountry'];
        if (strlen($code) > 64) {
            throw new JSONException('会员升级商品编号过长');
        }
        return $code;
    }

    public static function isProduct(Commodity $commodity): bool
    {
        return str_starts_with((string)$commodity->shared_code, self::PREFIX)
            && (int)$commodity->shared?->type === Bind\Shared::TYPE_MAPLE_PASS
            && is_string($commodity->maple_upgrade) && $commodity->maple_upgrade !== '';
    }

    public static function config(Commodity $commodity): array
    {
        $value = json_decode((string)$commodity->maple_upgrade, true);
        if (!is_array($value) || !is_string($value['planId'] ?? null)
            || !is_string($value['checkoutCountry'] ?? null)
            || !in_array($value['targetPlan'] ?? null, ['plus', 'pro5x', 'pro20x', 'promax'], true)
            || !is_bool($value['autoOpenCard'] ?? null)
            || !is_bool($value['autoRechargeCard'] ?? null)
            || $value['planId'] !== 'subscription-upgrade') {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        try {
            $value['checkoutCountry'] = MapleCardRequest::plan($value)['checkoutCountry'];
            $value['autoRechargeCapUsd'] = self::autoRechargeCap($value['autoRechargeCapUsd']);
        } catch (JSONException) {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        return $value;
    }

    /** Normalize the cap before it reaches the upstream chargeable endpoint. */
    public static function autoRechargeCap(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || (is_float($value) && !is_finite($value))) {
            throw new JSONException('自动充值上限格式无效');
        }
        $value = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)
            || bccomp($value, '0', 2) <= 0
            || bccomp($value, self::MAX_AUTO_RECHARGE_USD, 2) > 0) {
            throw new JSONException('自动充值上限必须在 0 至 ' . self::MAX_AUTO_RECHARGE_USD . ' USDT 以内');
        }
        return bcadd($value, '0', 2);
    }

    /** Hide the customer authorization session in every order-information response. */
    public static function redactWidget(mixed $widget): ?array
    {
        if (is_string($widget)) {
            $widget = json_decode($widget, true);
        }
        if (!is_array($widget) || $widget === []) {
            return null;
        }
        return self::redactWidgetValue($widget);
    }

    private static function redactWidgetValue(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && strcasecmp($key, 'authSessionJson') === 0) {
                if (is_array($item)) {
                    if (array_key_exists('value', $item)) {
                        $item['value'] = '[已隐藏]';
                    }
                    $value[$key] = $item;
                } else {
                    $value[$key] = '[已隐藏]';
                }
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::redactWidgetValue($item);
            }
        }
        return $value;
    }

    public static function widgetSession(Order $order): string
    {
        $widget = json_decode((string)$order->widget, true);
        $value = is_array($widget) ? ($widget['authSessionJson']['value'] ?? null) : null;
        if (!is_string($value) || trim($value) === '') {
            throw new JSONException('请填写已授权的 MaplePass 账号会话');
        }
        return $value;
    }

    /** 提交升级任务。唯一记录先落库，网络超时后禁止盲目重试。 */
    public static function submitForOrder(Order $order): string
    {
        $commodity = $order->commodity;
        if (!self::isProduct($commodity) || $order->maple_upgrade_target !== self::target($commodity, (int)$order->card_num)) {
            throw new JSONException('升级店铺、套餐或数量与原订单不符，请人工核对');
        }
        $config = self::config($commodity);
        $reference = 'order:' . $order->trade_no;
        $existing = DB::table('maple_upgrade_issue')->where('reference', $reference)->first();
        if ($existing && is_string($existing->result) && $existing->result !== '') {
            $safe = json_decode($existing->result, true);
            if (is_array($safe)) {
                self::clearWidgetSession($order);
                return self::summary(is_string($existing->task_id) ? $existing->task_id : null, $safe);
            }
        }
        if ($existing) {
            self::clearWidgetSession($order);
            throw new JSONException('升级任务已提交，请查询原订单状态');
        }
        $session = self::widgetSession($order);
        $payload = [
            'planId' => $config['planId'], 'checkoutCountry' => $config['checkoutCountry'],
            'authSessionJson' => $session, 'clientOrderId' => $order->trade_no,
            'cancelAutoRenew' => true, 'paymentMode' => 'virtual',
            'autoOpenCard' => $config['autoOpenCard'], 'autoRechargeCard' => $config['autoRechargeCard'],
            'autoRechargeCapUsd' => (string)$config['autoRechargeCapUsd'],
        ];
        [, , $normalized] = MapleCardRequest::build('upgrade', $payload);
        $client = DB::transaction(static function () use ($reference, $order): MaplePass {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
                || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== self::PENDING) {
                throw new JSONException('当前订单状态不允许提交升级');
            }
            if (DB::table('maple_upgrade_issue')->where('reference', $reference)->exists()) {
                throw new JSONException('升级任务已提交，请查询原订单状态');
            }
            $store = Shared::query()->lockForUpdate()->findOrFail($order->commodity->shared_id);
            $client = MaplePass::forStore($store);
            DB::table('maple_upgrade_issue')->insert([
                'reference' => $reference, 'shared_id' => $store->id,
                'product' => $order->commodity->shared_code, 'created_at' => Date::current(),
            ]);
            self::clearWidgetSession($order);
            return $client;
        });
        $response = $client->card('upgrade', $normalized);
        $safe = $client->displayResult($response, $payload);
        $task = self::findTaskId($response);
        DB::table('maple_upgrade_issue')->where('reference', $reference)->update([
            'task_id' => $task, 'result' => json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        self::clearWidgetSession($order);
        return self::summary($task, $safe);
    }

    private static function clearWidgetSession(Order $order): void
    {
        $widget = self::redactWidget($order->widget);
        if ($widget === null) {
            return;
        }
        $encoded = json_encode($widget, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($encoded !== (string)$order->widget) {
            Order::query()->whereKey($order->id)->update(['widget' => $encoded]);
            $order->widget = $encoded;
        }
    }

    public static function target(Commodity $commodity, int $quantity): string
    {
        return $commodity->shared_id . '|' . $commodity->shared_code . '|' . $quantity;
    }

    private static function findTaskId(array $value): ?string
    {
        foreach ($value as $key => $item) {
            if (in_array((string)$key, ['taskId', 'task_id', 'jobId', 'job_id'], true)
                && is_scalar($item) && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', (string)$item)) {
                return (string)$item;
            }
            if (is_array($item) && ($found = self::findTaskId($item)) !== null) {
                return $found;
            }
        }
        return null;
    }

    private static function summary(?string $task, array $safe): string
    {
        $text = $task ? '升级任务已提交，任务编号：' . $task : '升级任务已提交，请在订单中查看任务状态。';
        return $text . PHP_EOL . 'MaplePass 返回：' . json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
