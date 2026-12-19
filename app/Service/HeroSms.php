<?php
declare(strict_types=1);

namespace App\Service;

use App\Util\Http;
use App\Util\SharedTradeFailure;
use GuzzleHttp\ClientInterface;
use Kernel\Exception\JSONException;

final class HeroSms
{
    private const ENDPOINT = 'https://hero-sms.com/stubs/handler_api.php';

    public function __construct(private readonly string $apiKey, private readonly ?ClientInterface $http = null)
    {
    }

    public function balance(): string
    {
        $result = $this->request('getBalance');
        if (!preg_match('/^ACCESS_BALANCE:([0-9]+(?:\.[0-9]+)?)$/D', $result, $matches)) {
            throw new JSONException('上游余额响应异常');
        }
        return $matches[1];
    }

    public function countries(): array
    {
        $result = json_decode($this->request('getCountries'), true);
        if (!is_array($result)) {
            throw new JSONException('上游国家列表响应异常');
        }
        return $result;
    }

    public function services(?int $country = null): array
    {
        $query = $country === null ? [] : ['country' => $country];
        $result = json_decode($this->request('getServicesList', $query), true);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success' || !is_array($result['services'] ?? null)) {
            throw new JSONException('上游服务列表响应异常');
        }
        return $result['services'];
    }

    public function offers(?string $service = null, ?int $country = null): array
    {
        if ($service !== null && !preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $service)) {
            throw new JSONException('上游服务编号格式不正确');
        }
        if ($country !== null && $country < 0) {
            throw new JSONException('上游国家编号格式不正确');
        }
        $query = [];
        if ($service !== null) {
            $query['services'] = $service;
        }
        if ($country !== null) {
            $query['countries'] = $country;
        }
        if ($this->apiKey === '') {
            throw new JSONException('上游 API 密钥尚未配置');
        }
        try {
            $response = ($this->http ?? Http::make())->request('GET', 'https://hero-sms.com/api/v1/activations/offers/sms', [
                'headers' => ['Authorization' => 'ApiKey ' . $this->apiKey],
                'query' => $query,
                'connect_timeout' => 5,
                'timeout' => 20,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
            $result = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $exception) {
            throw new JSONException('上游报价暂时无法连接');
        }
        if ($status !== 200 || !is_array($result) || !is_array($result['data'] ?? null)) {
            throw new JSONException('上游报价暂时不可用');
        }
        return $result['data'];
    }

    public function buy(string $service, int $country, string $maxPrice): array
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $service) || $country < 0
            || !preg_match('/^(?:0|[1-9]\d{0,8})(?:\.\d{1,6})?$/D', $maxPrice)
            || (float)$maxPrice <= 0) {
            throw new JSONException('上游号码购买参数不正确');
        }
        if ($this->apiKey === '') {
            throw new JSONException('上游 API 密钥尚未配置');
        }
        try {
            $response = ($this->http ?? Http::make())->request('GET', self::ENDPOINT, [
                'query' => [
                    'api_key' => $this->apiKey,
                    'action' => 'getNumberV2',
                    'service' => $service,
                    'country' => $country,
                    'maxPrice' => $maxPrice,
                ],
                'connect_timeout' => 5,
                'timeout' => 20,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
            $body = trim((string)$response->getBody());
        } catch (\Throwable $exception) {
            throw new SharedTradeFailure('上游订单状态待确认，请联系商家', SharedTradeFailure::UNCERTAIN, 'HeroSMS 购买请求连接异常，禁止自动重试');
        }
        $result = json_decode($body, true);
        $reason = is_array($result) ? (string)($result['title'] ?? '') : $body;
        if (in_array($reason, ['NO_NUMBERS', 'NO_BALANCE', 'BAD_KEY', 'NO_KEY', 'BAD_SERVICE', 'BAD_COUNTRY', 'WRONG_MAX_PRICE'], true)
            || str_starts_with($reason, 'WRONG_MAX_PRICE:')) {
            throw new SharedTradeFailure('上游暂时无法提供号码，请联系商家', SharedTradeFailure::REJECTED, 'HeroSMS 拒绝号码购买：' . strtok($reason, ':'));
        }
        if ($status !== 200 || !is_array($result)
            || !preg_match('/^\d{1,32}$/D', (string)($result['activationId'] ?? ''))
            || !preg_match('/^\+?\d{5,20}$/D', (string)($result['phoneNumber'] ?? ''))) {
            throw new SharedTradeFailure('上游订单状态待确认，请联系商家', SharedTradeFailure::UNCERTAIN, 'HeroSMS 购买结果无法确认，禁止自动重试');
        }
        return $result;
    }

    public function activation(string $activationId): array
    {
        $this->validateActivationId($activationId);
        $raw = $this->request('getStatusV2', ['id' => $activationId]);
        if ($raw === 'STATUS_CANCEL') {
            return ['status' => 'cancelled'];
        }
        $result = json_decode($raw, true);
        if (!is_array($result)) {
            throw new JSONException('上游号码状态暂时不可用');
        }
        return $result;
    }

    public function finish(string $activationId): string
    {
        return $this->setActivationStatus($activationId, 6);
    }

    public function cancel(string $activationId): string
    {
        return $this->setActivationStatus($activationId, 8);
    }

    private function setActivationStatus(string $activationId, int $status): string
    {
        $this->validateActivationId($activationId);
        $result = $this->request('setStatus', ['id' => $activationId, 'status' => $status]);
        $expected = $status === 6 ? 'ACCESS_ACTIVATION' : 'ACCESS_CANCEL';
        if ($result !== $expected) {
            throw new JSONException('上游尚未确认操作，请稍后核对号码状态');
        }
        return $result;
    }

    private function validateActivationId(string $activationId): void
    {
        if (!preg_match('/^\d{1,32}$/D', $activationId)) {
            throw new JSONException('上游号码订单编号不正确');
        }
    }

    private function request(string $action, array $query = []): string
    {
        if ($this->apiKey === '') {
            throw new JSONException('上游 API 密钥尚未配置');
        }
        try {
            $response = ($this->http ?? Http::make())->request('GET', self::ENDPOINT, [
                'query' => ['api_key' => $this->apiKey, 'action' => $action] + $query,
                'connect_timeout' => 5,
                'timeout' => 15,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
            $body = trim((string)$response->getBody());
        } catch (\Throwable $exception) {
            throw new JSONException('上游服务暂时无法连接');
        }
        if ($status !== 200 || $body === '') {
            throw new JSONException('上游服务暂时不可用');
        }
        if (in_array($body, ['BAD_KEY', 'NO_API_KEY'], true)) {
            throw new JSONException('上游 API 密钥无效');
        }
        return $body;
    }
}
