<?php
declare(strict_types=1);

namespace App\Service;

use App\Util\Http;
use App\Util\SharedTradeFailure;
use Kernel\Exception\JSONException;

/** MaplePass 批发商品与卡台共用的固定地址客户端。 */
final class MaplePass
{
    public const DOMAIN = 'https://maple1189ai.com';
    public const CARD_ACCOUNT = 'maple_card';
    public const WHOLESALE_ACCOUNT = 'maple';
    public const RECIPIENT_PATTERN = '^@[A-Za-z0-9_]{1,32}$';

    public function __construct(private string $apiKey)
    {
    }

    public static function forStore(\App\Model\Shared $store): self
    {
        if ((int)$store->type !== Bind\Shared::TYPE_MAPLE_PASS || $store->domain !== self::DOMAIN) {
            throw new JSONException('请选择 MaplePass 店铺');
        }
        return new self((string)$store->app_key);
    }

    /** 后台允许已登记的批发店铺继续管理 CDK，卡台资金操作仅限钱包账户。 */
    public static function forDesk(\App\Model\Shared $store, bool $walletOnly = false): self
    {
        if ($store->app_id !== self::CARD_ACCOUNT && ($walletOnly || $store->app_id !== self::WHOLESALE_ACCOUNT)) {
            throw new JSONException('该操作需要 MaplePass 卡台钱包授权');
        }
        return self::forStore($store);
    }

    public function card(string $action, array $params = []): array
    {
        [$method, $path, $payload] = MapleCardRequest::build($action, $params);
        return $this->request($method, $path, $payload, true);
    }

    /** 有扣费的升级提交，只接受订单流程整理好的参数。 */
    public function submitUpgrade(array $params): array
    {
        return $this->request('POST', '/upgrades', MapleCardRequest::subscriptionUpgrade($params), true);
    }

    public function walletBalance(): string
    {
        $result = $this->card('wallet');
        $data = $result['data'] ?? $result;
        $wallet = $data['wallet'] ?? $data;
        $amount = $wallet['availableUsdt'] ?? $wallet['availableBalanceUsdt'] ?? $wallet['available_usdt']
            ?? $wallet['available'] ?? $wallet['walletBalanceUsdt'] ?? $wallet['balanceUsdt']
            ?? $wallet['balance_usdt'] ?? $wallet['balance'] ?? $data['walletBalanceUsdt'] ?? null;
        if (!is_numeric($amount) || !preg_match('/^\d+(?:\.\d+)?$/D', (string)$amount) || !is_finite((float)$amount)
            || ($wallet['currency'] ?? $data['currency'] ?? 'USDT') !== 'USDT') {
            throw new JSONException('MaplePass 卡台钱包未返回有效的 USDT 余额');
        }
        return (string)$amount;
    }

    /** 即使上游回显输入，也不能把 API 密钥、会话或完整卡资料发给页面。 */
    public function displayResult(array $data, array $input): array
    {
        $session = is_string($input['authSessionJson'] ?? null) ? json_decode($input['authSessionJson'], true) : [];
        $secrets = array_filter([
            $this->apiKey, $input['authSessionJson'] ?? null, $session['accessToken'] ?? null,
            $session['sessionToken'] ?? null, $session['refreshToken'] ?? null, $input['card']['number'] ?? null,
        ], static fn($s) => is_string($s) && $s !== '');
        $securityCode = $input['card']['cvc'] ?? null;
        $clean = static function (string $text) use ($secrets, $securityCode): string {
            $text = str_replace($secrets, '***', $text);
            if (is_string($securityCode) && preg_match('/^\d{3,4}$/D', $securityCode)) {
                $text = preg_replace('/(?<![\w-])' . $securityCode . '(?![\w-])/', '***', $text);
            }
            return $text;
        };
        $filter = static function (array $values) use (&$filter, $clean): array {
            $result = [];
            foreach ($values as $key => $value) {
                if (preg_match('/token|session|secret|authorization|api.?key|password|card.?(number|no|pan)|^(full.?)?(number|pan)$|cvc|cvv|security.?code|^request$|^headers$|^payload$/i', (string)$key)) {
                    continue;
                }
                $name = is_string($key) ? $clean($key) : $key;
                $result[$name] = is_array($value) ? $filter($value)
                    : (is_string($value) ? $clean($value) : $value);
            }
            return $result;
        };
        return $filter($data);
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
    private function request(string $method, string $path, ?array $payload = null, bool $card = false): array
    {
        $path = '/api/v1/wholesale' . $path;
        $options = [
            'headers' => [
                'User-Agent' => 'Sydneyai/1.0 (MaplePass integration)',
                'Accept' => 'application/json',
                'x-api-key' => $this->apiKey,
            ],
            'timeout' => 30,
            'connect_timeout' => 10,
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($payload !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        if (!$card) {
            // 批发商品协议的签名与发送共用同一份字节。卡台按文档只传 x-api-key。
            $timestamp = (string)time();
            $message = implode("\n", [$timestamp, $method, $path, hash('sha256', $options['body'] ?? '')]);
            $options['headers'] += [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'x-maple-timestamp' => $timestamp,
                'x-maple-signature' => hash_hmac('sha256', $message, $this->apiKey),
            ];
        }

        try {
            // 卡台制码等操作没有重放保护，避免 cURL 在无响应时自动重发 POST。
            $transport = $card && $method === 'POST' ? ['handler' => new \GuzzleHttp\Handler\StreamHandler()] : [];
            $response = Http::make($transport)->request($method, self::DOMAIN . $path, $options);
            $raw = (string)$response->getBody()->getContents();
            $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
        } catch (\Throwable $exception) {
            throw new SharedTradeFailure(
                $method === 'POST' && $card ? '未收到 MaplePass 的操作结果，请先核对原记录，勿重复提交' : '上游暂时无法连接，请稍后重试',
                SharedTradeFailure::UNCERTAIN,
                'MaplePass API 连接失败：' . get_class($exception)
            );
        }

        $status = $response->getStatusCode();
        if ($response->getHeaderLine('cf-mitigated') === 'challenge'
            || ($status === 403 && !is_array($data) && strtolower($response->getHeaderLine('Server')) === 'cloudflare')) {
            throw new SharedTradeFailure(
                'MaplePass 的 Cloudflare 拦截了请求（HTTP ' . $status . '），请联系上游放行服务器 API 访问',
                SharedTradeFailure::UNCERTAIN
            );
        }
        if ($status === 429) {
            throw new SharedTradeFailure('MaplePass 请求过于频繁，请稍后再试', SharedTradeFailure::REJECTED);
        }
        if (!is_array($data)) {
            throw new SharedTradeFailure(
                'MaplePass 未返回 JSON（HTTP ' . $status . '），请检查上游服务',
                SharedTradeFailure::UNCERTAIN,
                'MaplePass API HTTP ' . $status . ' 非 JSON'
            );
        }
        if ($status < 200 || $status >= 300 || ($data['success'] ?? true) === false
            || ($data['ok'] ?? true) === false || !empty($data['error'])) {
            $error = $data['error'] ?? null;
            $code = is_array($error) ? ($error['code'] ?? '') : (is_scalar($error) ? $error : ($data['code'] ?? ''));
            $code = is_string($code) && preg_match('/^[A-Z_]{1,64}$/D', $code) ? $code : '';
            $rejected = in_array($code, [
                'INVALID_REQUEST', 'CARD_REQUIRED', 'CARD_NOT_FOUND',
                'INSUFFICIENT_CARD_WALLET_BALANCE', 'INSUFFICIENT_CARD_BALANCE',
                'INSUFFICIENT_BALANCE', 'INSUFFICIENT_STOCK',
                'SCOPE_DENIED', 'DAILY_SPEND_LIMIT_EXCEEDED', 'AUTH_REQUIRED', 'AUTH_INVALID',
                'IP_WHITELIST_REQUIRED', 'IP_NOT_ALLOWED', 'RATE_LIMITED',
            ], true);
            $message = match ($code) {
                'AUTH_REQUIRED', 'AUTH_INVALID' => 'MaplePass 密钥无效或缺失，请检查 API Key',
                'IP_WHITELIST_REQUIRED', 'IP_NOT_ALLOWED' => '请在 MaplePass「密钥 & IP」中放行服务器出口 IP',
                'SCOPE_DENIED' => 'MaplePass 密钥缺少此接口的权限，请检查授权范围',
                'RATE_LIMITED' => 'MaplePass 请求过于频繁，请稍后再试',
                'DAILY_SPEND_LIMIT_EXCEEDED' => 'MaplePass 密钥已达到每日消费限额',
                'INSUFFICIENT_CARD_WALLET_BALANCE' => 'MaplePass 虚拟卡钱包余额不足',
                'INSUFFICIENT_CARD_BALANCE' => 'MaplePass 虚拟卡余额不足',
                'INSUFFICIENT_BALANCE' => 'MaplePass 批发账户余额不足',
                'CARD_REQUIRED', 'CARD_NOT_FOUND' => '请选择当前账户下的有效虚拟卡',
                'INVALID_REQUEST' => 'MaplePass 请求参数不符合要求，请检查填写内容',
                'WHOLESALE_IDEMPOTENCY_REUSED' => '请求编号已使用且参数不同，请先核对原记录',
                'CARD_OPEN_FAILED', 'CARD_RECHARGE_FAILED' => '开卡或充值失败，请核对钱包流水',
                'INSUFFICIENT_STOCK' => '库存不足',
                default => 'MaplePass 请求失败（HTTP ' . $status . '），请检查账户权限和上游服务状态',
            };
            throw new SharedTradeFailure(
                $message,
                $code === 'WHOLESALE_IDEMPOTENCY_REUSED' ? SharedTradeFailure::DUPLICATE
                    : ($rejected ? SharedTradeFailure::REJECTED : SharedTradeFailure::UNCERTAIN),
                'MaplePass API HTTP ' . $status . ' ' . $message
            );
        }
        return $data;
    }
}
