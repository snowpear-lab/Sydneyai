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
    public const AUTO = 'AUTO';
    public const PENDING = 'MaplePass 会员升级待处理';
    public const MAX_AUTO_RECHARGE_USD = '1000.00';

    public static function productCode(string $planId, string $country, string $targetPlan): string
    {
        if (!in_array($targetPlan, [self::AUTO, 'plus', 'pro5x', 'pro20x', 'promax'], true)) {
            throw new JSONException('请选择有效的升级目标套餐');
        }
        MapleCardRequest::plan(['planId' => $planId, 'checkoutCountry' => $country === self::AUTO ? 'US' : $country]);
        if ($country !== self::AUTO) {
            $country = MapleCardRequest::plan(compact('planId') + ['checkoutCountry' => $country])['checkoutCountry'];
        }
        $code = self::PREFIX . $planId . ':' . $country . ':' . $targetPlan;
        if (strlen($code) > 64) {
            throw new JSONException('会员升级商品编号过长');
        }
        return $code;
    }

    public static function isProduct(Commodity $commodity): bool
    {
        return str_starts_with((string)$commodity->shared_code, self::PREFIX)
            && (int)$commodity->shared?->type === Bind\Shared::TYPE_MAPLE_PASS
            && $commodity->shared?->app_id === MaplePass::CARD_ACCOUNT
            && is_string($commodity->maple_upgrade) && $commodity->maple_upgrade !== '';
    }

    public static function config(Commodity $commodity): array
    {
        $value = json_decode((string)$commodity->maple_upgrade, true);
        if (!is_array($value) || !is_string($value['planId'] ?? null)
            || !is_string($value['checkoutCountry'] ?? null)
            || !in_array($value['targetPlan'] ?? null, [self::AUTO, 'plus', 'pro5x', 'pro20x', 'promax'], true)
            || !is_bool($value['autoOpenCard'] ?? null)
            || !is_bool($value['autoRechargeCard'] ?? null)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $value['planId'])) {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        try {
            if ($value['checkoutCountry'] !== self::AUTO) {
                $value['checkoutCountry'] = MapleCardRequest::plan($value)['checkoutCountry'];
            }
            $value['autoRechargeCapUsd'] = self::autoRechargeCap($value['autoRechargeCapUsd'] ?? null);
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

    /** 只改查单和通知使用的副本，不改变其他商品的控件值或订单存储格式。 */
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
            if (is_string($key) && preg_match('/^(?:auth[_-]?session(?:[_-]?json)?|(?:access|session|refresh)[_-]?token|secret[_-]?payload)$/iD', $key)) {
                // 旧控件的 value 也可能是数组。仅保留字段标题，丢弃其他附带数据。
                $value[$key] = is_array($item) && array_key_exists('value', $item)
                    ? ['cn' => is_string($item['cn'] ?? null) ? $item['cn'] : $key, 'value' => '[已隐藏]']
                    : '[已隐藏]';
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::redactWidgetValue($item);
            }
        }
        return $value;
    }

    public const RUNNING = 'MaplePass 会员升级处理中';
    public const WAITING = '升级任务已受理，请稍后刷新订单查看结果。';

    public static function target(Commodity $commodity, int $quantity): string
    {
        return hash('sha256', json_encode([
            $commodity->id, $commodity->shared_id, $commodity->shared_code, $commodity->maple_upgrade,
            $commodity->shared?->app_id, $commodity->shared?->app_key, $quantity,
        ], JSON_THROW_ON_ERROR));
    }

    /** 先登记唯一提交记录。网络超时后只能核对原任务，不能再次请求扣款。 */
    public static function submitForOrder(Order $order): Order
    {
        $reference = 'order:' . $order->trade_no;
        [$client, $payload, $quoteId] = DB::transaction(static function () use ($reference, $order): array {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
                || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== self::PENDING) {
                throw new JSONException('当前订单状态不允许提交升级');
            }
            $commodity = Commodity::query()->lockForUpdate()->findOrFail($locked->commodity_id);
            $store = Shared::query()->lockForUpdate()->findOrFail($commodity->shared_id);
            $commodity->setRelation('shared', $store);
            if (!self::isProduct($commodity) || (int)$locked->card_num !== 1 || $locked->maple_upgrade_target !== self::target($commodity, 1)) {
                throw new JSONException('升级店铺、套餐或数量与原订单不符，请人工核对');
            }
            if (DB::table('maple_upgrade_issue')->where('reference', $reference)->exists()) {
                throw new JSONException('升级任务已提交，请查询原订单状态');
            }
            $settings = self::config($commodity);
            $quote = MapleUpgradeQuote::forOrder($locked);
            // 单笔授权上限只覆盖这次升级的补差，向上取整到美分，不能把整笔商家限额作为充值额。
            $cap = bcadd($quote['principal'], '0.009999', 2);
            if (bccomp($cap, $settings['autoRechargeCapUsd'], 2) > 0) {
                throw new JSONException('该订单超出商家自动充值上限');
            }
            $payload = [
                'planId' => $settings['planId'], 'checkoutCountry' => $quote['country'],
                'targetPlan' => $quote['target'], 'upgradePath' => $quote['path'],
                'authSessionJson' => $quote['session'], 'clientOrderId' => $locked->trade_no,
                'cancelAutoRenew' => true, 'paymentMode' => 'virtual',
                'autoOpenCard' => $settings['autoOpenCard'], 'autoRechargeCard' => $settings['autoRechargeCard'],
                'autoRechargeCapUsd' => $cap,
            ];
            $client = MaplePass::forStore($store);
            DB::table('maple_upgrade_issue')->insert([
                'reference' => $reference, 'shared_id' => $store->id,
                'product' => $commodity->shared_code, 'created_at' => Date::current(),
            ]);
            return [$client, $payload, $quote['reference']];
        });
        MapleUpgradeQuote::forget($quoteId);
        $task = MapleUpgradeTask::read($client->card('upgrade', $payload), null, true);
        self::record($order, $task, self::PENDING);
        return $order->refresh();
    }

    private static function record(Order $order, array $task, string $expected): void
    {
        $status = $task['status'];
        $done = $status === 'succeeded';
        $failed = in_array($status, ['failed', 'cancelled'], true);
        if (!$done && !$failed && !$task['id']) {
            throw new JSONException('升级结果未确认，请核对原任务');
        }
        DB::transaction(static function () use ($order, $task, $expected, $status, $done, $failed): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
                || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== $expected) {
                return;
            }
            DB::table('maple_upgrade_issue')->where('reference', 'order:' . $locked->trade_no)->update([
                'task_id' => $task['id'], 'result' => json_encode(['status' => $status], JSON_THROW_ON_ERROR),
            ]);
            $locked->delivery_status = $done ? 1 : 0;
            $locked->shared_error = $done ? null : ($failed ? 'MaplePass 升级任务失败或已取消，请核对退款' : self::RUNNING);
            $locked->secret = $done ? '会员升级成功，请在账号中查看订阅。'
                : ($failed ? '会员升级未完成，请联系商家处理。' : self::WAITING);
            $locked->save();
        });
    }

    /** 仅在已通过订单授权的查单入口读任务。查询失败保留处理中状态，不再触发付款或升级。 */
    public static function refreshTask(Order $order): void
    {
        if (!$order->maple_upgrade_target || $order->shared_error !== self::RUNNING
            || (int)$order->status !== 1 || (int)$order->delivery_status !== 0
            || (int)$order->refund_status !== Order::REFUND_NONE
            || \App\Util\Throttle::tooMany('maple:task:' . $order->id, 1, 5)) {
            return;
        }
        $issue = DB::table('maple_upgrade_issue')->where('reference', 'order:' . $order->trade_no)->first();
        if (!$issue || !$issue->task_id || !$order->commodity
            || $order->maple_upgrade_target !== self::target($order->commodity, 1)) {
            return;
        }
        $client = MaplePass::forStore($order->commodity->shared);
        try {
            $response = $client->card('task', ['taskId' => $issue->task_id]);
        } catch (\App\Util\SharedTradeFailure) {
            // 临时网络故障不会把已受理的任务改成失败。
            return;
        }
        $task = MapleUpgradeTask::read($response, $issue->task_id, true);
        if (in_array($task['status'], ['succeeded', 'failed', 'cancelled'], true)) {
            self::record($order, $task, self::RUNNING);
            $order->refresh();
        }
    }

    public static function refreshRow(array &$item): void
    {
        if (($item['secret'] ?? null) !== self::WAITING || (int)$item['status'] !== 1 || (int)$item['delivery_status'] !== 0) {
            return;
        }
        $order = Order::query()->find($item['id']);
        if ($order && $order->trade_no === $item['trade_no']) {
            self::refreshTask($order);
            $item['delivery_status'] = $order->delivery_status;
            $item['secret'] = $order->secret;
        }
    }
}
