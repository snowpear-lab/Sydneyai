<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Order;
use App\Model\Shared;
use App\Util\Date;
use App\Util\Schema;
use App\Util\SharedTradeFailure;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Builder;
use Kernel\Exception\JSONException;

/** MaplePass 会员升级商品：开放状态、付款后提交、任务查询和订单脱敏。 */
final class MapleUpgrade
{
    public const PREFIX = 'upgrade:';
    public const PLAN_ID = 'subscription-upgrade';
    public const AUTO = 'AUTO';
    public const UNAVAILABLE = '会员升级暂未开放，无法报价或付款。请勿提交账号登录信息。';
    /** 已付款，尚未向卡台提交 */
    public const PENDING = 'MaplePass 会员升级待处理';
    /** 已向卡台提交，结果未定。此状态不能退款或再次提交 */
    public const RUNNING = 'MaplePass 会员升级处理中';
    /** 确定没有提交，可以重新授权或退款 */
    public const REAUTHORIZE = 'MaplePass 会员升级授权已过期，待买家重新授权或退款';
    /** 卡台明确拒绝，没有扣费，后面附原因。可以重新授权或退款 */
    public const REFUSED = 'MaplePass 会员升级未受理：';
    public const SUBMITTING = '已付款，正在提交会员升级任务，请稍后刷新订单。';
    public const WAITING = '升级任务已受理，请稍后刷新订单查看结果。';
    public const RESUME = '已付款，但升级尚未提交。请打开会员升级商品页，用「已付款，继续升级」重新授权，或联系商家退款。';
    private const SUPPORT = '订单已付款，会员升级暂未完成。请保留订单号，联系客服或在售后群求助。请勿重复付款，也不要发送账号会话或查询密码。';
    public const MAX_AUTO_RECHARGE_USD = '600.00';
    private const MAX_MANUAL_CARD_USD = '1000.00';

    public static function draftSettings(): array
    {
        return [
            'draft' => true, 'pricing' => 'regional_10', 'openingReserve' => 'wallet',
            'planId' => self::PLAN_ID, 'checkoutCountry' => self::AUTO, 'targetPlan' => self::AUTO,
            'autoOpenCard' => true, 'autoRechargeCard' => true, 'autoRechargeCapUsd' => self::MAX_AUTO_RECHARGE_USD,
        ];
    }

    /** 草稿状态只对指定的测试会员开放，其他买家看到的仍是「暂未开放」。 */
    public static function available(Commodity $item, int $owner = 0): bool
    {
        if (!self::isProduct($item) || (int)$item->status !== 1) {
            return false;
        }
        $settings = self::config($item);
        return ($settings['draft'] ?? false) === false || ($owner > 0 && ($settings['trial'] ?? null) === $owner);
    }

    /** 页面展示用。配置损坏或货源变更时按未开放处理。 */
    public static function openTo(int $id, int $owner): bool
    {
        $item = Commodity::query()->find($id);
        if (!$item || !str_starts_with((string)$item->shared_code, self::PREFIX)) {
            return false;
        }
        try {
            return self::available($item, $owner);
        } catch (JSONException) {
            return false;
        }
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

    /** 解绑货源后仍需识别升级商品，公开查询只取标记，不载入整份卡台配置。 */
    public static function selectStorefrontMarker(Builder $query): void
    {
        if (Schema::hasMapleUpgradeColumn()) {
            $query->selectRaw("COALESCE(maple_upgrade, '') NOT IN ('', '0') AS maple_upgrade");
        }
    }

    public static function marked(Commodity $commodity, ?Shared $source = null): bool
    {
        return (bool)$commodity->maple_upgrade || (str_starts_with((string)$commodity->shared_code, self::PREFIX)
            && (int)($source ?? $commodity->shared)?->type === Bind\Shared::TYPE_MAPLE_PASS);
    }

    /** 展示状态独立于手填库存和货源缓存，保留零库存供旧客户端禁止购买。 */
    public static function storefrontStock(bool $hidden, bool $open = false): array
    {
        if ($open) {
            return ['maple_upgrade' => true, 'maple_open' => true, 'stock_state' => 3, 'stock' => lang('按账号报价', 'tpl')];
        }
        return ['maple_upgrade' => true, 'stock_state' => 0, 'stock' => $hidden ? lang('暂未开放', 'tpl') : 0];
    }

    public static function storefrontCard(array $item, bool $open = false): array
    {
        $item['name'] = strip_tags($item['name']);
        $item['merchant_display_prices'] = [];
        $item['merchant_member_minimum'] = 0;
        $item['merchant_member_hint'] = '';
        return self::storefrontStock(!empty($item['inventory_hidden']), $open) + $item;
    }

    /** 商品页和公开详情接口只展示介绍，不带旧版升级控件或付款指引。 */
    public static function storefrontDetail(array $item, bool $open = false): array
    {
        $item = self::storefrontCard($item, $open);
        $item['minimum'] = $item['maximum'] = 1;
        $item['widget'] = [];
        $item['coupon'] = 0;
        $item['description'] = self::introduction((string)($item['description'] ?? ''), $item['name']);
        return $item;
    }

    private static function introduction(string $html, string $name): string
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
            // 纯文本介绍可能自带一行商品名，详情页已经有同名标题。
            $lines = preg_split('/\R/u', $html, 2);
            if (isset($lines[1]) && trim($lines[0]) === $name) {
                $html = ltrim($lines[1], "\r\n");
            }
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
            if (isset($value['cardId'])) {
                $value['cardId'] = self::cardId($value['cardId']);
            }
        } catch (JSONException) {
            throw new JSONException('会员升级商品配置损坏，请联系站长');
        }
        return $value;
    }

    /** 指定付款虚拟卡的编号。留空时由卡台自动开卡。 */
    public static function cardId(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $value)) {
            throw new JSONException('虚拟卡编号格式错误');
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

    /** 订单绑定升级条款和卡台授权。开放范围和付款卡可以随时调整，不影响已下单的订单。 */
    public static function target(Commodity $commodity, int $quantity): string
    {
        $terms = json_decode((string)$commodity->maple_upgrade, true);
        if (is_array($terms)) {
            unset($terms['draft'], $terms['trial'], $terms['cardId']);
        } else {
            $terms = $commodity->maple_upgrade;
        }
        return hash('sha256', json_encode([
            $commodity->id, $commodity->shared_id, $commodity->shared_code, $terms,
            $commodity->shared?->app_id, $commodity->shared?->app_key, $quantity,
        ], JSON_THROW_ON_ERROR));
    }

    /** 付款事务内调用。报价与订单不符时抛出异常，由调用方挂起核对。 */
    public static function acceptPayment(Order $order): void
    {
        MapleUpgradeQuote::forOrder($order);
        $commodity = $order->commodity;
        if (!$commodity || !self::isProduct($commodity) || (int)$order->card_num !== 1
            || $order->maple_upgrade_target !== self::target($commodity, 1)) {
            throw new JSONException('升级店铺、套餐或数量与原订单不符，请人工核对');
        }
        $ready = MapleUpgradeQuote::payable($order);
        if (!$ready) {
            MapleUpgradeQuote::discard($order);
        }
        $order->delivery_status = 0;
        $order->shared_error = $ready ? self::PENDING : self::REAUTHORIZE;
        $order->secret = $ready ? self::SUBMITTING : self::RESUME;
    }

    /**
     * 付款提交后调用。先在事务内登记唯一提交记录，再请求卡台。
     * 网络超时后只能核对原任务，不能再次请求扣款。
     */
    public static function submitForOrder(Order $order): Order
    {
        $sent = false;
        try {
            [$client, $payload] = DB::transaction(static fn(): array => self::prepare($order), 3);
            $sent = true;
            MapleUpgradeQuote::discard($order);
            self::accept($order, MapleUpgradeTask::accepted($client->submitUpgrade($payload)));
        } catch (\Throwable $error) {
            self::suspend($order, $error, $sent);
        }
        return $order->refresh();
    }

    private static function prepare(Order $order): array
    {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        if ((int)$locked->status !== 1 || (int)$locked->delivery_status !== 0
            || (int)$locked->refund_status !== Order::REFUND_NONE || $locked->shared_error !== self::PENDING) {
            throw new JSONException('当前订单状态不允许提交升级');
        }
        $commodity = Commodity::query()->lockForUpdate()->findOrFail($locked->commodity_id);
        $store = Shared::query()->lockForUpdate()->findOrFail($commodity->shared_id);
        $commodity->setRelation('shared', $store);
        if (!self::isProduct($commodity) || (int)$locked->card_num !== 1
            || $locked->maple_upgrade_target !== self::target($commodity, 1)) {
            throw new JSONException('升级店铺、套餐或数量与原订单不符，请人工核对');
        }
        $settings = self::config($commodity);
        $quote = MapleUpgradeQuote::forOrder($locked);
        // 单笔授权上限只覆盖这次升级的补差，向上取整到美分，不能把整笔商家限额作为充值额。
        $cap = bcadd($quote['principal'], '0.009999', 2);
        if (!empty($quote['converted'])) {
            // 换算汇率与实际扣款可能有小幅差异，留 3% 余量，仍不超过商家上限。
            $cap = bcadd(bcmul($quote['principal'], '1.03', 6), '0.009999', 2);
            $cap = bccomp($cap, $settings['autoRechargeCapUsd'], 2) > 0 ? $settings['autoRechargeCapUsd'] : $cap;
        }
        if (bccomp($cap, $settings['autoRechargeCapUsd'], 2) > 0) {
            throw new JSONException('该订单超出商家自动充值上限');
        }
        $attempt = (int)($quote['attempt'] ?? 1);
        $payload = [
            // 只有卡台明确拒绝或从未提交的订单才能重新授权，换编号不会造成重复扣款。
            'clientOrderId' => $locked->trade_no . ($attempt > 1 ? '-' . $attempt : ''),
            'checkoutCountry' => $quote['country'], 'upgradePath' => $quote['path'],
            'autoOpenCard' => $settings['autoOpenCard'], 'autoRechargeCard' => $settings['autoRechargeCard'],
            'autoRechargeCapUsd' => $cap, 'authSessionJson' => MapleUpgradeQuote::session($locked),
        ] + (isset($settings['cardId']) ? ['cardId' => $settings['cardId']] : []);
        // 提前校验参数。登记提交记录后，任何异常都要按结果不明处理。
        MapleCardRequest::subscriptionUpgrade($payload);
        $client = MaplePass::forDesk($store, true);
        DB::table('maple_upgrade_issue')->insert([
            'reference' => 'order:' . $locked->trade_no, 'shared_id' => $store->id,
            'product' => $commodity->shared_code, 'created_at' => Date::current(),
        ]);
        $locked->shared_error = self::RUNNING;
        $locked->secret = self::WAITING;
        $locked->save();
        return [$client, $payload];
    }

    private static function accept(Order $order, array $task): void
    {
        DB::table('maple_upgrade_issue')->where('reference', 'order:' . $order->trade_no)->whereNull('task_id')->update([
            'task_id' => $task['id'], 'result' => json_encode(['status' => $task['status']], JSON_THROW_ON_ERROR),
        ]);
        if (self::finished($task['status'])) {
            self::record($order, $task);
        }
    }

    /** 没有发出或被明确拒绝的可以重新授权、退款。其他情况保留处理中状态，等待核对。 */
    private static function suspend(Order $order, \Throwable $error, bool $sent): void
    {
        $rejected = $sent && $error instanceof SharedTradeFailure && !$error->mayHaveSucceeded();
        if ($sent && !$rejected) {
            return;
        }
        $reason = $error instanceof SharedTradeFailure ? $error->detail()
            : ($error instanceof JSONException ? $error->getMessage() : '提交前检查失败，请重新授权');
        try {
            DB::transaction(static function () use ($order, $reason, $sent): void {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                // 已由另一个请求提交时，状态是处理中，这里不改动。
                if ($locked->shared_error !== ($sent ? self::RUNNING : self::PENDING)) {
                    return;
                }
                if ($sent) {
                    DB::table('maple_upgrade_issue')->where('reference', 'order:' . $locked->trade_no)
                        ->whereNull('task_id')->delete();
                }
                // 卡台明确拒绝时先引导售后，避免买家在商家补足余额前反复提交。
                self::release($locked, self::REFUSED . $reason, $sent ? self::SUPPORT : self::RESUME);
            });
        } catch (\Throwable) {
            // 保留原状态。未提交的订单会在查单时转为待重新授权，已提交的由商家核对。
        }
    }

    private static function release(Order $locked, string $reason, string $message = self::RESUME): void
    {
        $locked->shared_error = mb_substr($reason, 0, 255);
        $locked->secret = $message;
        $locked->save();
    }

    public static function resumable(Order $order): bool
    {
        return (int)$order->status === 1 && (int)$order->delivery_status === 0
            && (int)$order->refund_status === Order::REFUND_NONE
            && ($order->shared_error === self::REAUTHORIZE || str_starts_with((string)$order->shared_error, self::REFUSED));
    }

    private static function finished(string $status): bool
    {
        return in_array($status, ['succeeded', 'failed', 'cancelled'], true);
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
            $locked->secret = $done ? '会员升级成功，请在账号中查看订阅。' : self::SUPPORT;
            $locked->save();
        });
    }

    /** 仅在已通过订单授权的查单入口读任务。查询失败保留处理中状态，不再触发付款或升级。 */
    public static function refreshTask(Order $order): void
    {
        if (!$order->maple_upgrade_target || !in_array($order->shared_error, [self::PENDING, self::RUNNING], true)
            || (int)$order->status !== 1 || (int)$order->delivery_status !== 0
            || (int)$order->refund_status !== Order::REFUND_NONE
            || \App\Util\Throttle::tooMany('maple:task:' . $order->id, 1, 5)) {
            return;
        }
        if ($order->shared_error === self::PENDING) {
            self::expirePending($order);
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
        if (self::finished($task['status'])) {
            self::record($order, $task);
            $order->refresh();
        }
    }

    /** 付款入账后进程中断的订单从未提交，过两分钟转为可重新授权。 */
    private static function expirePending(Order $order): void
    {
        if (strtotime((string)$order->pay_time) > time() - 120) {
            return;
        }
        DB::transaction(static function () use ($order): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->shared_error === self::PENDING && (int)$locked->refund_status === Order::REFUND_NONE) {
                self::release($locked, self::REAUTHORIZE);
            }
        });
        $order->refresh();
    }

    /**
     * 商家核对处理中的订单。填写任务编号时关联并查询结果，
     * 确认卡台没有该任务且未扣款时解除占用，之后可以退款或重新授权。
     */
    public static function reconcile(string $tradeNo, ?string $taskId, bool $notSubmitted): array
    {
        $order = Order::query()->where('trade_no', $tradeNo)->first();
        if (!$order || !$order->maple_upgrade_target) {
            throw new JSONException('未找到该会员升级订单');
        }
        if (in_array($order->shared_error, [self::PENDING, self::RUNNING], true) && ($taskId !== null || $notSubmitted)) {
            if ($taskId !== null) {
                // 先确认编号能查到，再关联，避免填错后无法更正。
                if (!$order->commodity?->shared) {
                    throw new JSONException('该订单的商品已更换货源，请人工处理');
                }
                $response = MaplePass::forDesk($order->commodity->shared, true)->card('task', ['taskId' => $taskId]);
                MapleUpgradeTask::read($response, $taskId);
                $job = $response['data'] ?? $response;
                $remote = ($job['job'] ?? $job['task'] ?? $job)['clientOrderId'] ?? null;
                if ($remote !== null && !str_starts_with((string)$remote, (string)$order->trade_no)) {
                    throw new JSONException('该任务属于其他订单，请核对任务编号');
                }
            }
            DB::transaction(static function () use ($order, $taskId, $notSubmitted): void {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $row = DB::table('maple_upgrade_issue')->where('reference', 'order:' . $locked->trade_no);
                $issue = (clone $row)->lockForUpdate()->first();
                if ($locked->shared_error !== self::RUNNING || !$issue || $issue->task_id) {
                    throw new JSONException('该订单已有任务编号或尚未提交，无需手动处理');
                }
                if ($notSubmitted) {
                    // 请求最长约 40 秒，避免在提交途中解除。
                    if (strtotime((string)$issue->created_at) > time() - 120) {
                        throw new JSONException('升级刚刚提交，请两分钟后再核对');
                    }
                    $row->delete();
                    self::release($locked, self::REFUSED . '商家已确认卡台没有任务和扣款');
                    return;
                }
                if (DB::table('maple_upgrade_issue')->where('task_id', $taskId)->exists()) {
                    throw new JSONException('该任务编号已关联其他订单');
                }
                $row->update(['task_id' => $taskId]);
            });
            $order->refresh();
        }
        self::refreshTask($order);
        return [
            'tradeNo' => $order->trade_no, 'delivered' => (int)$order->delivery_status === 1,
            'status' => (int)$order->delivery_status === 1 ? '升级成功' : ((string)$order->shared_error ?: '无异常'),
        ];
    }

    public static function refreshRow(array &$item): void
    {
        if (!in_array($item['secret'] ?? null, [self::WAITING, self::SUBMITTING], true)
            || (int)$item['status'] !== 1 || (int)$item['delivery_status'] !== 0) {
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
