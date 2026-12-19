<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Config;
use App\Model\Order;
use App\Model\Shared as Store;
use App\Model\Ticket;
use App\Model\TicketMessage;
use App\Util\Currency;
use App\Util\Http;
use App\Util\Schema;
use App\Util\Sku;
use App\Util\Throttle;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;
use Kernel\Util\Decimal;
use Kernel\Util\Log;

final class FeishuOrder
{
    public const CONFIG_KEY = 'feishu_order';
    private const API = 'https://open.feishu.cn/open-apis/';
    private const DELIVERY_LIMIT = 1000;
    private const REFUND_REASON_LIMIT = 500;
    private const CARD_REJECTED = 230099;

    public static function settings(): array
    {
        return (json_decode(Config::secret(self::CONFIG_KEY), true) ?: []) + [
            'enabled' => false,
            'app_id' => '',
            'app_secret' => '',
            'chat_id' => '',
            'encrypt_key' => '',
            'verification_token' => '',
            'operators' => [],
            'allow_all_members' => false,
        ];
    }

    private static function canOperate(array $settings): bool
    {
        return $settings['allow_all_members'] === true || $settings['operators'] !== [];
    }

    private static function inScope(Order $order, Commodity $commodity): bool
    {
        return (int)$order->user_id === 0
            && (int)$order->substation_user_id === 0
            && (int)$commodity->owner === 0;
    }

    private static function allowsManualDelivery(Commodity $commodity): bool
    {
        return (int)$commodity->delivery_way === 1
            && (int)$commodity->shared_id === 0
            && ((int)$commodity->delivery_auto !== 1 || trim((string)$commodity->delivery_message) === '');
    }

    private static function isSharedFailure(Order $order): bool
    {
        return trim((string)($order->shared_error ?? '')) !== '';
    }

    private static function canManualDeliver(Order $order, Commodity $commodity): bool
    {
        return self::allowsManualDelivery($commodity) || self::isSharedFailure($order);
    }

    public static function notifyAfterPayment(?array $notice): void
    {
        if ($notice === null) {
            return;
        }
        [$order, $held] = $notice;
        $commodity = $order->commodity;
        if (!self::inScope($order, $commodity)) {
            return;
        }

        register_shutdown_function(static function () use ($order, $commodity, $held): void {
            try {
                $settings = self::settings();
                if (!$settings['enabled']) {
                    return;
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                $delivered = (int)$order->delivery_status === 1;
                $sharedFailed = !$delivered && self::isSharedFailure($order);
                $manual = !$delivered && (!$held || $sharedFailed) && self::canManualDeliver($order, $commodity);
                $status = $sharedFailed ? '上游取货失败，待手动发货' : ($held ? '待人工审核' : ($delivered ? '已发货' : ($manual ? '处理中，待手动发货' : '待发货')));
                $title = $sharedFailed ? '订单上游取货失败' : ($manual ? '订单待手动发货' : '订单已付款');
                [$card, $details] = self::notificationCard($order, $commodity, $settings, $title, $status, $manual);
                $uuid = 'shop-paid-' . $order->id . '-' . $order->trade_no;
                try {
                    self::send($settings, $card, $uuid);
                } catch (JSONException $e) {
                    // 仅在飞书明确拒绝卡片时改发文本，超时等不确定结果不能重复通知。
                    if ($e->getCode() !== self::CARD_REJECTED) {
                        throw $e;
                    }
                    self::log("订单 ID {$order->id} 卡片被拒：" . $e->getMessage());
                    $fallback = "{$title}\n订单号：{$order->trade_no}\n状态：{$status}\n卡片发送失败，请到网站后台查看订单详情并处理。";
                    self::send($settings, $fallback, $uuid . '-text');
                    self::log("订单 ID {$order->id} 已发送备用文字提醒");
                    return;
                }
                self::log("订单 ID {$order->id} 通知卡片已发送");
                for ($part = 1; $details !== ''; $part++) {
                    $chunk = mb_strcut($details, 0, 3000, 'UTF-8');
                    $details = substr($details, strlen($chunk));
                    self::send($settings, self::card("买家填写的信息（{$part}）", "订单号：{$order->trade_no}\n{$chunk}"), $uuid . '-details-' . $part);
                }
            } catch (\Throwable $exception) {
                self::log('订单 ID ' . $order->id . ' 通知失败：' . ($exception instanceof JSONException ? $exception->getMessage() : '内部错误'));
            }
        });
    }

    public static function notifyTicketCreated(Ticket $ticket, TicketMessage $message): void
    {
        self::notifyTicket($ticket, $message, 'created');
    }

    public static function notifyTicketReply(Ticket $ticket, TicketMessage $message): void
    {
        self::notifyTicket($ticket, $message, 'reply');
    }

    private static function notifyTicket(Ticket $ticket, TicketMessage $message, string $event): void
    {
        register_shutdown_function(static function () use ($ticket, $message, $event): void {
            try {
                $settings = self::settings();
                if (!$settings['enabled']) {
                    return;
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                $title = $event === 'created' ? '新工单待处理' : '工单有新回复';
                $lines = [
                    '工单号：' . (string)$ticket->ticket_no,
                    '类型：' . self::ticketTypeText((int)$ticket->type),
                    '优先级：' . self::ticketPriorityText((int)$ticket->priority),
                    '标题：' . self::plainText((string)$ticket->title, 200),
                ];
                if (trim((string)$ticket->order_trade_no) !== '') {
                    $lines[] = '关联订单：' . (string)$ticket->order_trade_no;
                }
                if (trim((string)$message->sender_name) !== '') {
                    $lines[] = '提交人：' . self::plainText((string)$message->sender_name, 80);
                }
                $content = self::plainText((string)$message->content, 1800);
                if ($content !== '') {
                    $lines[] = '内容：' . $content;
                }
                $card = self::card($title, implode("\n", $lines), $event === 'created' ? 'orange' : 'blue');
                $uuid = 'ticket-' . $event . '-' . $ticket->id . '-' . $message->id;
                self::send($settings, $card, $uuid);
                self::log("工单 {$ticket->ticket_no} 飞书通知已发送");
            } catch (\Throwable $exception) {
                self::log('工单 ' . (string)$ticket->ticket_no . ' 飞书通知失败：'
                    . ($exception instanceof JSONException ? $exception->getMessage() : '内部错误'));
            }
        });
    }

    private static function ticketTypeText(int $type): string
    {
        // 未启用商品审核的旧版工单模型没有该常量。
        if (defined(Ticket::class . '::TYPE_COMMODITY_REVIEW') && $type === Ticket::TYPE_COMMODITY_REVIEW) {
            return '商品发布审核';
        }
        return $type === Ticket::TYPE_AFTER_SALE ? '售后支持' : '售前咨询';
    }

    private static function ticketPriorityText(int $priority): string
    {
        return match ($priority) {
            Ticket::PRIORITY_HIGH => '高',
            Ticket::PRIORITY_LOW => '低',
            default => '普通',
        };
    }

    private static function plainText(string $content, int $limit): string
    {
        $content = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $content = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        return mb_strlen($content, 'UTF-8') > $limit
            ? mb_substr($content, 0, $limit, 'UTF-8') . '…'
            : $content;
    }

    private static function notificationCard(
        Order $order, Commodity $commodity, array $settings, string $title, string $status,
        bool $manual, bool $afterDelivery = false
    ): array {
        $amount = Currency::format((float)$order->amount, false) . ' ' . Currency::code();
        $lines = ["订单号：{$order->trade_no}", "订单 ID：{$order->id}", "商品：{$commodity->name}"];
        if ((string)$order->race !== '') {
            $lines[] = "种类：{$order->race}";
        }
        foreach (Sku::toArray($order->sku) as $name => $value) {
            $lines[] = "{$name}：{$value}";
        }
        array_push($lines, "数量：{$order->card_num}", "金额：{$amount}", "状态：{$status}");
        $summary = implode("\n", $lines);
        $card = self::card($title, $summary, $afterDelivery ? 'green' : 'blue');
        if ($manual && self::canOperate($settings)) {
            $waiting = hash('sha256', (string)$order->secret);
            $card['body']['elements'][] = [
                'tag' => 'form',
                'name' => 'delivery',
                'elements' => [
                    [
                        'tag' => 'input', 'name' => 'delivery_secret', 'input_type' => 'multiline_text',
                        'required' => true, 'max_length' => self::DELIVERY_LIMIT, 'rows' => 3,
                        'placeholder' => self::text('填写发货内容，提交后买家可在网站订单中查看'),
                    ],
                    [
                        'tag' => 'button', 'type' => 'primary_filled', 'text' => self::text('确认发货'),
                        'form_action_type' => 'submit', 'name' => 'confirm_delivery',
                        'behaviors' => [[
                            'type' => 'callback',
                            'value' => [
                                'action' => 'confirm_delivery', 'order_id' => (string)$order->id,
                                'waiting' => $waiting, 'proof' => self::proof($order, $waiting, $settings),
                            ],
                        ]],
                    ],
                ],
            ];
        }
        if (self::canOperate($settings)) {
            // 飞书要求表单和内部按钮的 name 在整张卡片中唯一。
            $card['body']['elements'][] = [
                'tag' => 'form', 'name' => 'confirm_order_form', 'elements' => [[
                    'tag' => 'button', 'type' => 'primary_filled', 'text' => self::text('确认订单'),
                    'form_action_type' => 'submit', 'name' => 'confirm_order',
                    'behaviors' => [['type' => 'callback', 'value' => [
                        'action' => 'confirm_order', 'order_id' => (string)$order->id,
                        'proof' => self::actionProof($order, 'confirm_order', $settings),
                    ]]],
                ]],
            ];
            $card['body']['elements'][] = [
                'tag' => 'form', 'name' => 'register_refund_form', 'elements' => [
                    [
                        'tag' => 'input', 'name' => 'refund_reason', 'input_type' => 'multiline_text',
                        'required' => true, 'max_length' => self::REFUND_REASON_LIMIT, 'rows' => 2,
                        'placeholder' => self::text('填写退款原因，提交后进入后台审核'),
                    ],
                    [
                        'tag' => 'button', 'type' => 'default', 'text' => self::text('登记退款'),
                        'form_action_type' => 'submit', 'name' => 'register_refund',
                        'behaviors' => [['type' => 'callback', 'value' => [
                            'action' => 'register_refund', 'order_id' => (string)$order->id,
                            'proof' => self::actionProof($order, 'register_refund', $settings),
                        ]]],
                    ],
                ],
            ];
        }
        $details = ($afterDelivery || (int)$order->delivery_status !== 1) && self::allowsManualDelivery($commodity) ? self::fulfillmentDetails($order) : '';
        if ($details !== '') {
            $detailsElement = ['tag' => 'div', 'text' => self::text("买家填写的信息\n{$details}")];
            $cardWithDetails = $card;
            array_splice($cardWithDetails['body']['elements'], 1, 0, [$detailsElement]);
            $encodedCard = json_encode($cardWithDetails, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen(json_encode($encodedCard, JSON_THROW_ON_ERROR)) <= 28000) {
                $card = $cardWithDetails;
                $details = '';
            } else {
                $card['body']['elements'][0]['text']['content'] .= "\n买家填写的信息见后续卡片";
            }
        }
        return [$card, $details];
    }

    private static function fulfillmentDetails(Order $order): string
    {
        $lines = [];
        if ((int)$order->owner === 0 && (string)$order->contact !== '') {
            $lines[] = "联系方式：{$order->contact}";
        }
        $fields = MapleUpgrade::redactWidget($order->widget);
        foreach (is_array($fields) ? $fields : [] as $name => $field) {
            if (!is_array($field) || !array_key_exists('value', $field)) {
                continue;
            }
            $label = (string)($field['cn'] ?? $name);
            $value = $field['value'];
            if (is_array($value) || is_bool($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $lines[] = "{$label}：{$value}";
        }
        return implode("\n", $lines);
    }

    public static function test(array $settings): void
    {
        self::send($settings, self::card('飞书订单通知测试', '网站已连接到此群。'));
    }

    public static function replyToMessage(array $settings, array $event): void
    {
        self::deferReply($settings, static fn() => self::buildMessageReply($settings, $event));
    }

    private static function deferReply(array $settings, callable $build): void
    {
        register_shutdown_function(static function () use ($settings, $build): void {
            try {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                $reply = $build();
                if ($reply === null) {
                    return;
                }
                try {
                    self::send($settings, $reply['card'], $reply['uuid'], $reply['message_id']);
                } catch (JSONException $exception) {
                    if ($exception->getCode() !== self::CARD_REJECTED) {
                        throw $exception;
                    }
                    // 仅在飞书明确拒绝卡片时向原消息回复同一份纯文本，不重复请求上游。
                    $text = $reply['card']['header']['title']['content'] . "\n"
                        . $reply['card']['body']['elements'][0]['text']['content'];
                    if (isset($reply['card']['body']['elements'][1])) {
                        $text = '作废确认卡片发送失败，未执行作废。请重新发送指令或到卡台处理。';
                    }
                    self::send($settings, $text, $reply['uuid'] . '-text', $reply['message_id']);
                }
                if (!empty($reply['balance'])) {
                    self::log('飞书余额查询已回复');
                }
            } catch (\Throwable $exception) {
                self::log('飞书查询回复失败：' . ($exception instanceof JSONException ? $exception->getMessage() : '内部错误'));
            }
        });
    }

    public static function buildMessageReply(array $settings, array $event): ?array
    {
        $message = $event['message'] ?? null;
        if (!is_array($message) || $settings['chat_id'] === '' || ($message['chat_id'] ?? null) !== $settings['chat_id']) {
            return null;
        }
        if (($event['sender']['sender_type'] ?? null) !== 'user' || ($message['message_type'] ?? null) !== 'text') {
            return null;
        }
        $mentions = is_array($message['mentions'] ?? null) ? $message['mentions'] : [];
        $text = self::messageText((string)($message['content'] ?? ''), $mentions);
        $messageId = $message['message_id'] ?? null;
        $uuid = is_string($messageId) && $messageId !== '' ? 'query-' . $messageId : '';
        $messageId = is_string($messageId) ? $messageId : '';
        $sender = $event['sender']['sender_id']['open_id'] ?? null;
        $groupMessage = !empty($settings['enabled']) && $messageId !== '' && ($message['chat_type'] ?? '') === 'group';
        $authorized = $groupMessage && self::allowedOperator($settings, $sender);
        // 先识别余额指令，避免把店铺 ID 交给查单逻辑。
        $selector = FeishuBalance::selector($text);
        if ($selector !== null) {
            if (!$groupMessage) {
                return null;
            }
            if (!$authorized) {
                $card = self::card('无法查询上游余额', '仅本群已授权的订单操作人员可以查询余额。', 'orange');
            } elseif (Throttle::tooMany('feishu:balance:' . $settings['chat_id'], 10, 60)) {
                $card = self::card('余额查询过于频繁', '请稍后再试。', 'orange');
            } else {
                try {
                    $card = self::card(...FeishuBalance::query($selector));
                } catch (\Throwable) {
                    self::log('飞书余额查询失败，无法读取店铺列表');
                    $card = self::card('余额查询失败', '暂时无法读取店铺，请稍后重试。', 'orange');
                }
            }
            return ['card' => $card, 'uuid' => $uuid, 'message_id' => $messageId, 'balance' => true];
        }
        $cdk = FeishuCdk::command($text, $mentions !== []);
        if ($cdk !== null) {
            if (!$groupMessage) {
                return null;
            }
            if (!$authorized) {
                $card = self::card('无法操作 CDK', '仅本群已授权的订单操作人员可以查询或作废 CDK。', 'orange');
            } else {
                [$title, $body, $color, $button] = FeishuCdk::query($settings, $sender, $messageId, $cdk);
                $card = self::card($title, $body, $color);
                if ($button !== null) {
                    $card['body']['elements'][] = [
                        'tag' => 'form', 'name' => 'void_cdk_form', 'elements' => [[
                            'tag' => 'button', 'type' => 'danger', 'text' => self::text('确认作废这张 CDK'),
                            'form_action_type' => 'submit', 'name' => 'void_cdk',
                            'behaviors' => [['type' => 'callback', 'value' => $button]],
                        ]],
                    ];
                }
            }
            return ['card' => $card, 'uuid' => $uuid, 'message_id' => $messageId];
        }
        if (stripos($text, 'MPC-') !== false) {
            return $mentions ? [
                'card' => self::card('CDK 操作帮助', FeishuCdk::USAGE), 'uuid' => $uuid, 'message_id' => $messageId,
            ] : null;
        }
        $parsed = self::parseOrderQuery($text, $mentions !== []);
        if ($parsed['candidate'] === null) {
            return $parsed['usage'] ? [
                'card' => self::card('查询帮助', "查订单：发送 18 位订单号，或“查单 订单 ID”。\n"
                    . FeishuCdk::USAGE . "\n查上游余额：查余额，或“查余额 店铺 ID / 名称”。\n授权查询的经营明细、CDK 状态和余额将在本群公开显示。"),
                'uuid' => $uuid, 'message_id' => $messageId,
            ] : null;
        }
        $order = self::findQueryOrder($parsed['candidate']);
        if (!$order) {
            return [
                'card' => self::card('未找到订单', "未找到可查询的主站订单：{$parsed['candidate']}\n请核对订单号或订单 ID。", 'orange'),
                'uuid' => $uuid, 'message_id' => $messageId,
            ];
        }
        return ['card' => self::orderStatusCard($order, $authorized ? $settings['chat_id'] : null), 'uuid' => $uuid, 'message_id' => $messageId];
    }

    public static function findQueryOrder(string $candidate): ?Order
    {
        $with = ['commodity' => static function ($relation) {
            $relation->select(['id', 'name', 'owner', 'delivery_way', 'delivery_auto', 'delivery_message', 'shared_id']);
        }];
        $order = Order::query()->with($with)->where('trade_no', $candidate)->first();
        if (!$order && ctype_digit($candidate) && strlen($candidate) <= 10) {
            $id = filter_var($candidate, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $order = Order::query()->with($with)->where('id', $id)->first();
            }
        }
        if (!$order || !$order->commodity || !self::inScope($order, $order->commodity)) {
            return null;
        }
        return $order;
    }

    private static function orderStatusCard(Order $order, ?string $authorizedChat): array
    {
        $commodity = $order->commodity;
        $paid = (int)$order->status === 1;
        $delivered = (int)$order->delivery_status === 1;
        $refunded = (int)$order->refund_status === Order::REFUND_DONE;
        $abnormal = $paid && !$delivered && trim((string)($order->shared_error ?? '')) !== '';
        if ($refunded) {
            $title = '订单状态：已退款';
            $template = 'grey';
        } elseif (!$paid) {
            $title = '订单状态：未支付';
            $template = 'orange';
        } elseif ($abnormal) {
            $title = '订单状态：订单异常';
            $template = 'red';
        } elseif ($delivered) {
            $title = '订单状态：已发货';
            $template = 'green';
        } elseif (self::allowsManualDelivery($commodity)) {
            $title = '订单状态：处理中';
            $template = 'orange';
        } else {
            $title = '订单状态：已支付，待发货';
            $template = 'orange';
        }
        $lines = [
            "订单号：{$order->trade_no}",
            "订单 ID：{$order->id}",
            "商品：{$commodity->name}",
        ];
        if ((string)$order->race !== '') {
            $lines[] = "种类：{$order->race}";
        }
        foreach (Sku::toArray($order->sku) as $name => $value) {
            $lines[] = "{$name}：{$value}";
        }
        $lines[] = "数量：{$order->card_num}";
        if ($authorizedChat !== null) {
            array_push($lines, ...self::financialLines($order));
        } else {
            $lines[] = '金额：' . Currency::format((float)$order->amount, false) . ' ' . Currency::code();
        }
        $lines[] = '支付状态：' . ($paid ? '已支付' : '未支付');
        $lines[] = '发货状态：' . ($delivered ? '已发货' : ($paid && !$abnormal && self::allowsManualDelivery($commodity) ? '处理中，待手动发货' : '未发货'));
        if ($refunded) {
            $lines[] = '退款状态：已退款';
        }
        if ($abnormal) {
            $lines[] = '异常状态：上游取货失败，待处理';
        }
        if ((string)$order->create_time !== '') {
            $lines[] = "下单时间：{$order->create_time}";
        }
        if ($paid && (string)$order->pay_time !== '') {
            $lines[] = "支付时间：{$order->pay_time}";
        }
        if ($authorizedChat !== null && $order->maple_cdk_target) {
            array_push($lines, ...FeishuCdk::orderStatus($order, $authorizedChat));
        }
        return self::card($title, implode("\n", $lines), $template);
    }

    /** 与后台 Dashboard 的净赚口径一致。金额和成本均为订单总额，不能再乘数量。 */
    public static function financialLines(Order $order): array
    {
        $currency = Currency::code();
        $money = static fn($value): string => Currency::format((string)$value, false) . ' ' . $currency;
        $fee = $order->pay_cost ?? 0;
        $sale = (new Decimal($order->amount))->sub($fee);
        $cost = $order->rent;
        $rebate = $order->rebate ?? 0;
        $commission = $order->divide_amount ?? 0;
        $lines = [
            '对接来源：' . self::source($order),
            '成本：' . ($cost === null ? '未记录' : $money($cost)),
            '售价：' . $money($sale->getAmount()) . '（整单，不含支付手续费）',
        ];
        if ((float)$fee > 0) {
            $lines[] = '支付手续费：' . $money($fee);
        }
        $lines[] = ((int)$order->status === 1 ? '实付金额：' : '应付金额：') . $money($order->amount);
        if ($rebate > 0) {
            $lines[] = '分成：' . $money($rebate);
        }
        if ($commission > 0) {
            $lines[] = '推广佣金：' . $money($commission);
        }
        $lines[] = '利润：' . match (true) {
            (int)$order->refund_status === Order::REFUND_DONE => '已退款，不计入利润',
            (int)$order->status !== 1 => '未支付，不计入利润',
            $cost === null => '成本未记录，无法计算',
            default => $money($sale->sub($cost)->sub($rebate)->sub($commission)->getAmount()),
        };
        return $lines;
    }

    public static function source(Order $order): string
    {
        $source = json_decode((string)$order->supply_source, true);
        if (!empty($source['manual'])) {
            return '本站手动发货';
        }
        // 自助 CDK 以建单时绑定的卡台为准，避免商品改绑后指向另一家店铺。
        if (preg_match('/^([1-9]\d*)\|cdk:/D', (string)$order->maple_cdk_target, $match)) {
            return "MaplePass 卡台 · 自助 CDK（店铺 #{$match[1]}）";
        }
        $recorded = is_array($source) && isset($source['shared_id'], $source['delivery_way']);
        $suffix = $recorded ? '' : '（按商品当前配置）';
        $id = (int)($recorded ? $source['shared_id'] : $order->commodity->shared_id);
        if ($id === 0) {
            $way = $recorded ? $source['delivery_way'] : $order->commodity->delivery_way;
            if ((int)$way === 0) {
                return '本站卡库' . $suffix;
            }
            $fixed = $source['fixed'] ?? ((int)$order->commodity->delivery_auto === 1
                && trim((string)$order->commodity->delivery_message) !== '');
            return ($fixed ? '本站固定内容发货' : '本站手动发货') . $suffix;
        }
        // 店铺名可能是上游返回的商户账号。与查余额一样只展示协议和店铺 ID。
        $type = $recorded ? ($source['type'] ?? null) : Store::query()->whereKey($id)->value('type');
        $label = $type === null ? '店铺已失效' : (FeishuBalance::protocolName((int)$type) ?? '其他上游');
        return "{$label} · 店铺 #{$id}{$suffix}";
    }

    private static function messageText(string $content, array $mentions): string
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !is_string($decoded['text'] ?? null)) {
            return '';
        }
        $text = $decoded['text'];
        foreach ($mentions as $mention) {
            $key = is_array($mention) ? ($mention['key'] ?? null) : null;
            if (is_string($key) && $key !== '') {
                $text = str_replace($key, ' ', $text);
            }
        }
        $text = preg_replace('/@_user_\d+|@_all/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function parseOrderQuery(string $text, bool $mentioned): array
    {
        // 卡密、链接及其他文字里的数字不能用作订单号或订单 ID。
        if (preg_match('/^(\d{18})$/D', $text, $match) === 1) {
            return ['candidate' => $match[1], 'directed' => $mentioned, 'usage' => false];
        }
        $fromCommand = false;
        $rest = $text;
        if (preg_match('/^(?:查单|查订单|订单查询状态|查询订单状态|订单查询|查询订单|订单状态|订单号|订单ID|查询|订单|status|query)[\s:：#]*(?:订单(?:号|ID)?[\s:：#]*)?(\d*)$/iuD', $text, $match) === 1) {
            $fromCommand = true;
            $rest = trim((string)($match[1] ?? ''), " :：#");
        }
        if ($rest !== '' && preg_match('/^(\d{1,10}|\d{18})$/D', $rest, $match) === 1) {
            if ($fromCommand || $mentioned) {
                return ['candidate' => $match[1], 'directed' => true, 'usage' => false];
            }
        }
        if ($mentioned) {
            return ['candidate' => null, 'directed' => true, 'usage' => true];
        }
        if ($fromCommand && preg_match('/^(?:查单|查订单|订单查询状态|查询订单状态|订单查询|查询订单)$/u', $text) === 1) {
            return ['candidate' => null, 'directed' => true, 'usage' => true];
        }
        return ['candidate' => null, 'directed' => false, 'usage' => false];
    }

    private static function send(array $settings, array|string $card, string $uuid = '', string $replyMessageId = ''): void
    {
        $client = Http::make(['base_uri' => self::API, 'connect_timeout' => 2, 'timeout' => 3, 'allow_redirects' => false]);
        try {
            $auth = $client->post('auth/v3/tenant_access_token/internal', ['json' => [
                'app_id' => $settings['app_id'], 'app_secret' => $settings['app_secret'],
            ], 'http_errors' => false]);
            $token = json_decode((string)$auth->getBody(), true);
            if (($token['code'] ?? null) !== 0 || empty($token['tenant_access_token'])) {
                throw new JSONException('获取飞书应用令牌失败（' . (int)($token['code'] ?? $auth->getStatusCode()) . '）');
            }

            $message = [
                'msg_type' => is_string($card) ? 'text' : 'interactive',
                'content' => json_encode(is_string($card) ? ['text' => $card] : $card, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
            if ($uuid !== '') {
                $message['uuid'] = substr(hash('sha256', $uuid), 0, 32);
            }
            $headers = ['Authorization' => 'Bearer ' . $token['tenant_access_token']];
            if ($replyMessageId !== '') {
                $sent = $client->post('im/v1/messages/' . rawurlencode($replyMessageId) . '/reply', [
                    'json' => $message, 'headers' => $headers, 'http_errors' => false,
                ]);
            } else {
                $message['receive_id'] = $settings['chat_id'];
                $sent = $client->post('im/v1/messages', [
                    'query' => ['receive_id_type' => 'chat_id'], 'json' => $message,
                    'headers' => $headers, 'http_errors' => false,
                ]);
            }
            $result = json_decode((string)$sent->getBody(), true);
            if (($result['code'] ?? null) !== 0) {
                $code = (int)($result['code'] ?? $sent->getStatusCode());
                $detail = '';
                // 飞书的原始错误可能包含买家输入，只记录数字子错误码。
                if ($code === self::CARD_REJECTED && preg_match('/ErrCode:\s*(\d+)/', (string)($result['msg'] ?? ''), $match)) {
                    $detail = '，子错误码 ' . $match[1];
                }
                throw new JSONException("发送飞书消息失败（{$code}{$detail}）", $code);
            }
        } catch (GuzzleException) {
            throw new JSONException('连接飞书接口失败，请稍后重试');
        }
    }

    public static function decodeCallback(array $settings, string $raw, string $timestamp, string $nonce, string $signature): ?array
    {
        if ($settings['encrypt_key'] === '' || $settings['verification_token'] === '' || strlen($raw) > 65536) {
            return null;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return null;
        }
        $encryptedBody = is_string($payload['encrypt'] ?? null);
        if ($encryptedBody) {
            $encrypted = base64_decode($payload['encrypt'], true);
            if ($encrypted === false || strlen($encrypted) < 32 || strlen($encrypted) % 16 !== 0) {
                return null;
            }
            $plaintext = openssl_decrypt(substr($encrypted, 16), 'aes-256-cbc', hash('sha256', $settings['encrypt_key'], true), OPENSSL_RAW_DATA, substr($encrypted, 0, 16));
            $payload = $plaintext === false ? null : json_decode($plaintext, true);
            if (!is_array($payload)) {
                return null;
            }
        }

        if (($payload['type'] ?? null) === 'url_verification') {
            $token = $payload['token'] ?? null;
        } else {
            // 按原始请求头和原始密文验签，不能用解密后的时间或随机数替换签名输入。
            if ($timestamp === '' || $nonce === ''
                || !hash_equals(hash('sha256', $timestamp . $nonce . $settings['encrypt_key'] . $raw), $signature)) {
                return null;
            }
            $isCard = $encryptedBody && ($payload['header']['event_type'] ?? null) === 'card.action.trigger';
            $sentAt = ctype_digit($timestamp) ? (int)$timestamp : 0;
            if ($isCard && !ctype_digit($timestamp)) {
                // 卡片的签名时间头可能不是整数秒。只用已验签密文里的事件时间检查时效。
                $created = $payload['header']['create_time'] ?? null;
                if ((is_string($created) || is_int($created)) && preg_match('/^\d{10}(?:\d{3}|\d{6}|\d{9}|\.\d{1,9})?$/D', (string)$created)) {
                    $sentAt = (int)substr((string)$created, 0, 10);
                }
            }
            if (abs(time() - $sentAt) > 300) {
                self::log('回调验证失败：' . ($sentAt === 0 ? '时间格式无效' : '时间超出有效期'));
                return null;
            }
            $token = $payload['header']['token'] ?? null;
        }
        if (!is_string($token) || !hash_equals($settings['verification_token'], $token)) {
            if ($isCard ?? false) {
                self::log('卡片回调验证失败：令牌不匹配');
            }
            return null;
        }
        return $payload;
    }

    public static function confirm(array $settings, array $event): array
    {
        $operator = self::operator($settings, $event);
        $value = $event['action']['value'] ?? [];
        if (!is_array($value)) {
            throw new JSONException('飞书订单卡片无效，请到网站后台处理');
        }
        $action = $value['action'] ?? null;
        if ($action === 'void_cdk') {
            [$messageId, $execute] = FeishuCdk::confirm($settings, $operator, $value);
            self::deferReply($settings, static function () use ($execute, $messageId): array {
                $result = $execute();
                // 并发回调的「请勿重复作废」不能顶掉先受理请求的最终结果。
                return [
                    'card' => self::card(...$result), 'uuid' => 'void-cdk-' . $messageId . '-' . $result[0],
                    'message_id' => $messageId,
                ];
            });
            return [
                'toast' => ['type' => 'success', 'content' => '正在复核 CDK，结果将回复到本群。'],
                'card' => ['type' => 'raw', 'data' => self::card('已收到作废确认', '正在复核卡台状态，请以稍后的作废结果为准。')],
            ];
        }
        if ($action === 'confirm_order') {
            return self::confirmOrder($settings, $operator, $value);
        }
        if ($action === 'register_refund') {
            return self::registerRefund($settings, $event, $operator, $value);
        }
        $id = filter_var($value['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $waiting = $value['waiting'] ?? null;
        $proof = $value['proof'] ?? null;
        if ($action !== 'confirm_delivery' || $id === false || !is_string($waiting) || !is_string($proof)) {
            throw new JSONException('发货卡片无效，请到网站后台处理');
        }
        $secret = $event['action']['form_value']['delivery_secret'] ?? null;
        if (!is_string($secret) || trim($secret) === '' || mb_strlen($secret, 'UTF-8') > self::DELIVERY_LIMIT) {
            throw new JSONException('请填写发货内容，最多 ' . self::DELIVERY_LIMIT . ' 字');
        }

        $changed = ManualOrderDelivery::deliver($id, $secret, authorize: static function (Order $order, Commodity $commodity) use ($settings, $waiting, $proof, &$deliveryOrder, &$deliveryCommodity): void {
            $delivered = (int)$order->delivery_status === 1;
            if (!self::inScope($order, $commodity) || (!$delivered && !self::canManualDeliver($order, $commodity))
                || (int)$order->refund_status !== Order::REFUND_NONE
                || !hash_equals(self::proof($order, $waiting, $settings), $proof)
                || (!$delivered && !hash_equals($waiting, hash('sha256', (string)$order->secret)))) {
                throw new JSONException('订单状态已变更，请到网站后台核对');
            }
            $deliveryOrder = $order;
            $deliveryCommodity = $commodity;
        });

        if ($changed) {
            self::log("订单 ID {$id} 由飞书用户 {$operator} 确认发货");
        }
        [$card] = self::notificationCard($deliveryOrder, $deliveryCommodity, $settings, '订单已发货', '已发货', false, true);
        return [
            'toast' => ['type' => 'success', 'content' => $changed ? '发货成功' : '此订单已发货'],
            'card' => ['type' => 'raw', 'data' => $card],
        ];
    }

    private static function confirmOrder(array $settings, string $operator, array $value): array
    {
        $order = self::actionOrder($value, 'confirm_order', $settings);
        Schema::ensureFeishuOrderActions();
        [$changed, $keepDeliveryCard] = DB::transaction(static function () use ($order, $operator): array {
            $locked = Order::query()->where('id', $order->id)->lockForUpdate()->first();
            if (!$locked || (int)$locked->status !== 1 || (int)$locked->refund_status !== Order::REFUND_NONE) {
                throw new JSONException('订单状态已变更，请刷新订单通知');
            }
            $keepDeliveryCard = self::canManualDeliver($locked, $order->commodity);
            $table = DB::table('feishu_order_action');
            if ($table->where('order_id', $locked->id)->where('action', 'confirm_order')->exists()) {
                return [false, $keepDeliveryCard];
            }
            $table->insert([
                'order_id' => $locked->id, 'action' => 'confirm_order', 'operator_open_id' => $operator,
                'reason' => null, 'status' => 'confirmed', 'created_at' => date('Y-m-d H:i:s'),
            ]);
            return [true, $keepDeliveryCard];
        });
        self::log("订单 ID {$order->id} 由飞书用户 {$operator} " . ($changed ? '确认订单' : '重复确认订单'));
        $response = ['toast' => ['type' => 'success', 'content' => $changed ? '订单已确认' : '此订单已确认']];
        if (!$keepDeliveryCard) {
            $response['card'] = ['type' => 'raw', 'data' => self::card('订单已确认', "订单 ID：{$order->id}\n状态：已确认")];
        }
        return $response;
    }

    private static function registerRefund(array $settings, array $event, string $operator, array $value): array
    {
        $order = self::actionOrder($value, 'register_refund', $settings);
        Schema::ensureFeishuOrderActions();
        $reason = $event['action']['form_value']['refund_reason'] ?? null;
        if (!is_string($reason) || ($reason = trim($reason)) === '' || mb_strlen($reason, 'UTF-8') > self::REFUND_REASON_LIMIT) {
            throw new JSONException('请填写退款原因，最多 ' . self::REFUND_REASON_LIMIT . ' 字');
        }
        $changed = DB::transaction(static function () use ($order, $operator, $reason): bool {
            $locked = Order::query()->where('id', $order->id)->lockForUpdate()->first();
            if (!$locked || (int)$locked->status !== 1 || (int)$locked->refund_status !== Order::REFUND_NONE) {
                throw new JSONException('订单状态已变更，当前不能登记退款');
            }
            $table = DB::table('feishu_order_action');
            if ($table->where('order_id', $locked->id)->where('action', 'register_refund')->exists()) {
                return false;
            }
            $table->insert([
                'order_id' => $locked->id, 'action' => 'register_refund', 'operator_open_id' => $operator,
                'reason' => $reason, 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s'),
            ]);
            return true;
        });
        self::log("订单 ID {$order->id} 由飞书用户 {$operator} " . ($changed ? '登记退款' : '重复登记退款'));
        return [
            'toast' => ['type' => 'success', 'content' => $changed ? '退款已登记，等待后台审核' : '此订单已登记退款'],
            'card' => ['type' => 'raw', 'data' => self::card('退款已登记', "订单 ID：{$order->id}\n状态：待后台审核")],
        ];
    }

    private static function allowedOperator(array $settings, mixed $openId): bool
    {
        return is_string($openId) && trim($openId) !== ''
            && (($settings['allow_all_members'] ?? false) === true || in_array($openId, $settings['operators'] ?? [], true));
    }

    private static function operator(array $settings, array $event): string
    {
        $operator = $event['operator']['open_id'] ?? null;
        if (($event['context']['open_chat_id'] ?? null) !== $settings['chat_id']
            || !self::allowedOperator($settings, $operator)) {
            throw new JSONException('当前飞书账号无权操作此群订单');
        }
        return $operator;
    }

    private static function actionOrder(array $value, string $action, array $settings): Order
    {
        Schema::ensureOrderRefund();
        $id = filter_var($value['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $proof = $value['proof'] ?? null;
        if ($id === false || !is_string($proof)) {
            throw new JSONException('订单卡片无效，请到网站后台处理');
        }
        $order = Order::query()->with('commodity')->find($id);
        if (!$order || !$order->commodity || !self::inScope($order, $order->commodity)
            || !hash_equals(self::actionProof($order, $action, $settings), $proof)) {
            throw new JSONException('订单卡片已失效，请到网站后台处理');
        }
        return $order;
    }

    private static function actionProof(Order $order, string $action, array $settings): string
    {
        return hash_hmac('sha256', implode('|', [
            'feishu-order-action', $action, $settings['app_id'], $settings['chat_id'], $order->id,
            $order->trade_no, $order->commodity_id, $order->pay_time,
        ]), $settings['encrypt_key']);
    }

    private static function proof(Order $order, string $waiting, array $settings): string
    {
        return hash_hmac('sha256', implode('|', [
            'feishu-manual-delivery', $settings['app_id'], $settings['chat_id'], $order->id,
            $order->trade_no, $order->commodity_id, $order->pay_time, $waiting,
        ]), $settings['encrypt_key']);
    }

    private static function text(string $content): array
    {
        return ['tag' => 'plain_text', 'content' => $content];
    }

    private static function card(string $title, string $summary, string $template = 'blue'): array
    {
        return [
            'schema' => '2.0', 'config' => ['update_multi' => true],
            'header' => ['template' => $template, 'title' => self::text($title)],
            'body' => ['elements' => [['tag' => 'div', 'text' => self::text($summary)]]],
        ];
    }

    public static function log(string $message): void
    {
        try {
            Log::inst()->write($message, 'feishu_order');
        } catch (\Throwable) {
            error_log($message);
        }
    }
}
