<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Config;
use App\Model\Order;
use App\Util\Currency;
use App\Util\Http;
use App\Util\Sku;
use GuzzleHttp\Exception\GuzzleException;
use Kernel\Exception\JSONException;
use Kernel\Util\Log;

final class FeishuOrder
{
    public const CONFIG_KEY = 'feishu_order';
    private const API = 'https://open.feishu.cn/open-apis/';
    private const DELIVERY_LIMIT = 1000;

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
        ];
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
                $manual = !$held && !$delivered && self::allowsManualDelivery($commodity);
                $status = $held ? '待人工审核' : ($delivered ? '已发货' : ($manual ? '待手动发货' : '待发货'));
                $title = $manual ? '订单待手动发货' : '订单已付款';
                $amount = Currency::format((float)$order->amount, false) . ' ' . Currency::code();
                $lines = ["订单 ID：{$order->id}", "商品：{$commodity->name}"];
                if ((string)$order->race !== '') {
                    $lines[] = "种类：{$order->race}";
                }
                foreach (Sku::toArray($order->sku) as $name => $value) {
                    $lines[] = "{$name}：{$value}";
                }
                array_push($lines, "数量：{$order->card_num}", "金额：{$amount}", "状态：{$status}");
                $summary = implode("\n", $lines);
                $card = self::card($title, $summary);
                if ($manual && $settings['operators'] !== []) {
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
                self::send($settings, $card, 'shop-paid-' . $order->id . '-' . $order->trade_no);
            } catch (\Throwable $exception) {
                self::log('订单 ID ' . $order->id . ' 通知失败：' . ($exception instanceof JSONException ? $exception->getMessage() : '内部错误'));
            }
        });
    }

    public static function test(array $settings): void
    {
        self::send($settings, self::card('飞书订单通知测试', '网站已连接到此群。'));
    }

    private static function send(array $settings, array $card, string $uuid = ''): void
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
                'receive_id' => $settings['chat_id'], 'msg_type' => 'interactive',
                'content' => json_encode($card, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
            if ($uuid !== '') {
                $message['uuid'] = substr(hash('sha256', $uuid), 0, 32);
            }
            $sent = $client->post('im/v1/messages', [
                'query' => ['receive_id_type' => 'chat_id'], 'json' => $message,
                'headers' => ['Authorization' => 'Bearer ' . $token['tenant_access_token']], 'http_errors' => false,
            ]);
            $result = json_decode((string)$sent->getBody(), true);
            if (($result['code'] ?? null) !== 0) {
                throw new JSONException('发送飞书消息失败（' . (int)($result['code'] ?? $sent->getStatusCode()) . '）');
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
        $signed = ctype_digit($timestamp) && abs(time() - (int)$timestamp) <= 300 && $nonce !== ''
            && hash_equals(hash('sha256', $timestamp . $nonce . $settings['encrypt_key'] . $raw), $signature);
        if (is_string($payload['encrypt'] ?? null)) {
            $encrypted = base64_decode($payload['encrypt'], true);
            if ($encrypted === false || strlen($encrypted) < 32 || strlen($encrypted) % 16 !== 0) {
                return null;
            }
            $plaintext = openssl_decrypt(substr($encrypted, 16), 'aes-256-cbc', hash('sha256', $settings['encrypt_key'], true), OPENSSL_RAW_DATA, substr($encrypted, 0, 16));
            $payload = $plaintext === false ? null : json_decode($plaintext, true);
        }

        if (($payload['type'] ?? null) === 'url_verification') {
            $token = $payload['token'] ?? null;
        } elseif ($signed) {
            $token = $payload['header']['token'] ?? null;
        } else {
            return null;
        }
        return is_string($token) && hash_equals($settings['verification_token'], $token) ? $payload : null;
    }

    public static function confirm(array $settings, array $event): array
    {
        $operator = $event['operator']['open_id'] ?? null;
        if (($event['context']['open_chat_id'] ?? null) !== $settings['chat_id']
            || !is_string($operator) || !in_array($operator, $settings['operators'], true)) {
            throw new JSONException('当前飞书账号无权在此群确认发货');
        }

        $value = $event['action']['value'] ?? [];
        $id = filter_var($value['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $waiting = $value['waiting'] ?? null;
        $proof = $value['proof'] ?? null;
        if (($value['action'] ?? null) !== 'confirm_delivery' || $id === false || !is_string($waiting) || !is_string($proof)) {
            throw new JSONException('发货卡片无效，请到网站后台处理');
        }
        $secret = $event['action']['form_value']['delivery_secret'] ?? null;
        if (!is_string($secret) || mb_strlen($secret, 'UTF-8') > self::DELIVERY_LIMIT) {
            throw new JSONException('请填写发货内容，最多 ' . self::DELIVERY_LIMIT . ' 字');
        }

        $changed = ManualOrderDelivery::deliver($id, $secret, authorize: static function (Order $order, Commodity $commodity) use ($settings, $waiting, $proof): void {
            if (!self::inScope($order, $commodity) || !self::allowsManualDelivery($commodity)
                || (int)$order->refund_status !== Order::REFUND_NONE
                || !hash_equals(self::proof($order, $waiting, $settings), $proof)
                || ((int)$order->delivery_status !== 1 && !hash_equals($waiting, hash('sha256', (string)$order->secret)))) {
                throw new JSONException('订单状态已变更，请到网站后台核对');
            }
        });

        if ($changed) {
            self::log("订单 ID {$id} 由飞书用户 {$operator} 确认发货");
        }
        return [
            'toast' => ['type' => 'success', 'content' => $changed ? '发货成功' : '此订单已发货'],
            'card' => ['type' => 'raw', 'data' => self::card('订单已发货', "订单 ID：{$id}\n状态：已发货")],
        ];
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

    private static function card(string $title, string $summary): array
    {
        return [
            'schema' => '2.0', 'config' => ['update_multi' => true],
            'header' => ['template' => 'blue', 'title' => self::text($title)],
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
