<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Order;
use App\Model\Shared;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

/** MaplePass 会员升级商品配置、历史订单脱敏和已受理任务查询。 */
final class MapleUpgrade
{
    public const PREFIX = 'upgrade:';
    public const PLAN_ID = 'subscription-upgrade';
    public const AUTO = 'AUTO';
    public const UNAVAILABLE = '会员升级暂未开放，无法报价或付款。请勿提交账号登录信息。';
    public const PENDING = 'MaplePass 会员升级待处理';
    public const MAX_AUTO_RECHARGE_USD = '600.00';
    private const MAX_MANUAL_CARD_USD = '1000.00';

    public static function draftSettings(): array
    {
        return [
            'draft' => true, 'pricing' => 'regional_20', 'openingReserve' => 'wallet',
            'planId' => self::PLAN_ID, 'checkoutCountry' => self::AUTO, 'targetPlan' => self::AUTO,
            'autoOpenCard' => true, 'autoRechargeCard' => true, 'autoRechargeCapUsd' => self::MAX_AUTO_RECHARGE_USD,
        ];
    }

    public static function available(Commodity $item): bool
    {
        return self::isProduct($item) && (int)$item->status === 1
            && (self::config($item)['draft'] ?? false) === false;
    }

    public static function productCode(string $planId, string $country, string $targetPlan): string
    {
        if ($planId !== self::PLAN_ID || !in_array($targetPlan, [self::AUTO, 'plus', 'pro5x', 'pro20x', 'promax'], true)) {
            throw new JSONException('请选择有效的升级目标套餐');
        }
        if ($country !== self::AUTO) {
            $country = MapleCardRequest::country($country);
        }
        $code = self::PREFIX . $planId . ':' . $country . ':' . $targetPlan;
        if (strlen($code) > 64) {
            throw new JSONException('会员升级商品编号过长');
        }
        return $code;
    }

    public static function marked(Commodity $commodity, ?Shared $source = null): bool
    {
        return (bool)$commodity->maple_upgrade || (str_starts_with((string)$commodity->shared_code, self::PREFIX)
            && (int)($source ?? $commodity->shared)?->type === Bind\Shared::TYPE_MAPLE_PASS);
    }

    /** 商品页和公开详情接口只展示介绍，不带旧版升级控件或付款指引。 */
    public static function storefrontDetail(array $item): array
    {
        $item['maple_upgrade'] = true;
        $item['minimum'] = $item['maximum'] = 1;
        $item['widget'] = [];
        $item['coupon'] = 0;
        $item['merchant_member_hint'] = '';
        $item['name'] = strip_tags($item['name']);
        $item['description'] = self::introduction((string)($item['description'] ?? ''));
        return $item;
    }

    private static function introduction(string $html): string
    {
        $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(strip_tags($decoded));
        if ($text === '' || $text === self::UNAVAILABLE
            || str_contains($text, '确认报价并付款')
            || preg_match('~auth[_-]?session|/api/auth/session|(?:access|refresh|session)[_-]?token~i', $decoded . "\n" . $text)
            || preg_match('~<(?:input|textarea|select|button|form)\b~i', $html)) {
            return '';
        }

        if (!str_contains($html, '<')) {
            return nl2br($html);
        }

        // 即使是自营商品也只保留正文排版，不嵌入外部页面、跳转或交互控件。
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.Allowed', 'p,div,br,strong,b,em,i,u,ul,ol,li,h2,h3,h4,h5,h6,blockquote');
        return (new \HTMLPurifier($config))->purify($html);
    }

    public static function isProduct(Commodity $commodity): bool
    {
        return str_starts_with((string)$commodity->shared_code, self::PREFIX)
            && (int)$commodity->shared?->type === Bind\Shared::TYPE_MAPLE_PASS
            && $commodity->shared?->app_id === MaplePass::CARD_ACCOUNT
            && $commodity->shared?->domain === MaplePass::DOMAIN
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
            || $value['planId'] !== self::PLAN_ID) {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        try {
            if ($value['checkoutCountry'] !== self::AUTO) {
                $value['checkoutCountry'] = MapleCardRequest::country($value['checkoutCountry']);
            }
            $value['autoRechargeCapUsd'] = self::autoRechargeCap($value['autoRechargeCapUsd'] ?? null);
        } catch (JSONException) {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        return $value;
    }

    public static function manualCardAmount(mixed $value): string
    {
        return self::normalizeAmount($value, self::MAX_MANUAL_CARD_USD);
    }

    /** 单笔美元补差上限，不含通道费和开卡预留。 */
    public static function autoRechargeCap(mixed $value): string
    {
        return self::normalizeAmount($value, self::MAX_AUTO_RECHARGE_USD);
    }

    private static function normalizeAmount(mixed $value, string $limit): string
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || (is_float($value) && !is_finite($value))) {
            throw new JSONException('充值金额或上限格式无效');
        }
        $value = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)
            || bccomp($value, '0', 2) <= 0
            || bccomp($value, $limit, 2) > 0) {
            throw new JSONException('充值金额必须大于 0 且不超过上限 ' . $limit . ' USD');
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

    private static function record(Order $order, array $task): void
    {
        $status = $task['status'];
        $done = $status === 'succeeded';
        DB::transaction(static function () use ($order, $task, $status, $done): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
                || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== self::RUNNING) {
                return;
            }
            $issue = DB::table('maple_upgrade_issue')->where('reference', 'order:' . $locked->trade_no)
                ->where('task_id', $task['id'])->lockForUpdate()->first();
            if (!$issue || !$locked->commodity?->shared
                || $locked->maple_upgrade_target !== self::target($locked->commodity, 1)
                || (int)$issue->shared_id !== (int)$locked->commodity->shared_id || $issue->product !== $locked->commodity->shared_code) {
                return;
            }
            DB::table('maple_upgrade_issue')->where('reference', $issue->reference)->update([
                'result' => json_encode(['status' => $status], JSON_THROW_ON_ERROR),
            ]);
            $locked->delivery_status = $done ? 1 : 0;
            $locked->shared_error = $done ? null : 'MaplePass 升级任务失败或已取消，请核对退款';
            $locked->secret = $done ? '会员升级成功，请在账号中查看订阅。' : '会员升级未完成，请联系商家处理。';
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
        if (!$issue || !$issue->task_id || !$order->commodity?->shared
            || (int)$issue->shared_id !== (int)$order->commodity->shared_id || $issue->product !== $order->commodity->shared_code
            || $order->maple_upgrade_target !== self::target($order->commodity, 1)) {
            return;
        }
        try {
            $client = MaplePass::forDesk($order->commodity->shared, true);
            $response = $client->card('task', ['taskId' => $issue->task_id]);
            $task = MapleUpgradeTask::read($response, $issue->task_id);
        } catch (JSONException) {
            // 临时网络故障不会把已受理的任务改成失败。
            return;
        }
        if (in_array($task['status'], ['succeeded', 'failed', 'cancelled'], true)) {
            self::record($order, $task);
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
