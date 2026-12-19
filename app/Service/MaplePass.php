<?php
declare(strict_types=1);

namespace App\Service;

use App\Util\Http;
use App\Util\SharedTradeFailure;
use Kernel\Exception\JSONException;

/** Client for the MaplePass wholesale API. */
final class MaplePass
{
    public const DOMAIN = 'https://maple1189ai.com';
    public const RECIPIENT_PATTERN = '^@[A-Za-z0-9_]{1,32}$';

    public function __construct(private string $apiKey)
    {
    }

    public function balance(): array
    {
        return $this->request('GET', '/balance');
    }

    public function products(): array
    {
        $response = $this->request('GET', '/products');
        $products = $response['products'] ?? null;
        if (!is_array($products) || ($response['currency'] ?? '') !== 'USDT') {
            throw new JSONException('MaplePass 商品列表或币种异常');
        }
        foreach ($products as $product) {
            if (!is_array($product) || !is_string($product['product'] ?? null)
                || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $product['product'])) {
                throw new JSONException('MaplePass 商品编号无效');
            }
        }
        return $products;
    }

    public function order(array $payload): array
    {
        return $this->request('POST', '/orders', $payload);
    }

    public function orderStatus(string $id): array
    {
        return $this->request('GET', '/orders/' . rawurlencode($id));
    }

    /** @return array{secret:string,delivered:bool} */
    public static function delivery(array $order, string $product, int $quantity): array
    {
        if (($order['product'] ?? null) !== $product || ($order['quantity'] ?? null) !== $quantity) {
            throw new SharedTradeFailure('上游订单商品或数量不匹配，请联系商家', SharedTradeFailure::UNCERTAIN);
        }
        $parts = [];
        foreach ((array)($order['deliveries'] ?? []) as $delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            foreach (['content', 'cdk', 'redemption_url'] as $key) {
                if (is_string($delivery[$key] ?? null) && trim($delivery[$key]) !== '') {
                    $parts[] = trim((string)$delivery[$key]);
                }
            }
        }
        $secret = implode(PHP_EOL, array_values(array_unique($parts)));
        return ['secret' => $secret, 'delivered' => ($order['status'] ?? '') === 'DELIVERED' && $secret !== ''];
    }

    /** @throws SharedTradeFailure */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $path = '/api/v1/wholesale' . $path;
        // 签名和发送共用同一份字节，避免 HTTP 客户端再次序列化导致签名不一致。
        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string)time();
        $message = implode("\n", [$timestamp, $method, $path, hash('sha256', $body)]);
        $options = [
            'headers' => [
                'Accept' => 'application/json',
                'x-api-key' => $this->apiKey,
                'Authorization' => 'Bearer ' . $this->apiKey,
                'x-maple-timestamp' => $timestamp,
                'x-maple-signature' => hash_hmac('sha256', $message, $this->apiKey),
            ],
            'timeout' => 30,
            'connect_timeout' => 10,
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($payload !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = $body;
        }

        try {
            $response = Http::make()->request($method, self::DOMAIN . $path, $options);
            $raw = (string)$response->getBody()->getContents();
            $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
        } catch (\Throwable $exception) {
            throw new SharedTradeFailure(
                '上游暂时无法连接，请稍后重试',
                SharedTradeFailure::UNCERTAIN,
                'MaplePass API 连接失败：' . get_class($exception)
            );
        }

        if (!is_array($data)) {
            throw new SharedTradeFailure(
                '上游返回格式异常，请稍后重试',
                SharedTradeFailure::UNCERTAIN,
                'MaplePass API 返回非 JSON'
            );
        }
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            $error = $data['error'] ?? null;
            $code = is_array($error) ? ($error['code'] ?? '') : (is_scalar($error) ? $error : ($data['code'] ?? ''));
            $code = is_string($code) && preg_match('/^[A-Z_]{1,64}$/D', $code) ? $code : '';
            $rejected = in_array($code, [
                'INVALID_REQUEST', 'CARD_REQUIRED', 'CARD_NOT_FOUND',
                'INSUFFICIENT_CARD_WALLET_BALANCE', 'INSUFFICIENT_CARD_BALANCE',
                'INSUFFICIENT_BALANCE', 'INSUFFICIENT_STOCK',
                'SCOPE_DENIED', 'DAILY_SPEND_LIMIT_EXCEEDED', 'AUTH_REQUIRED', 'AUTH_INVALID',
                'IP_WHITELIST_REQUIRED', 'IP_NOT_ALLOWED',
            ], true);
            $message = match ($code) {
                'AUTH_REQUIRED', 'AUTH_INVALID' => '上游身份验证失败',
                'IP_WHITELIST_REQUIRED', 'IP_NOT_ALLOWED', 'SCOPE_DENIED' => '上游访问权限不足',
                'INSUFFICIENT_STOCK' => '库存不足',
                default => '上游请求失败',
            };
            throw new SharedTradeFailure(
                $message,
                $rejected ? SharedTradeFailure::REJECTED : SharedTradeFailure::UNCERTAIN,
                'MaplePass API HTTP ' . $response->getStatusCode() . ' ' . $code
            );
        }
        return $data;
    }
}
