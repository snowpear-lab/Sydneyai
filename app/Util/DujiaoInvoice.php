<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Commodity;
use App\Service\Shared;
use Kernel\Container\Di;
use Kernel\Exception\JSONException;

final class DujiaoInvoice
{
    public static function customerFee(string $type, string $salePrice, array $quote): string
    {
        if (bccomp($salePrice, '500', 2) <= 0) {
            return $type === 'special' ? '110.00' : '40.00';
        }
        if (bccomp($salePrice, '1000', 2) < 0) {
            return $type === 'special' ? '120.00' : '50.00';
        }
        return bcadd(bcmul($salePrice, '0.05', 4), '0.005', 2);
    }

    public static function supported(Commodity $commodity): bool
    {
        return $commodity->shared && (int)$commodity->shared->type === \App\Service\Bind\Shared::TYPE_DUJIAO_NEXT;
    }

    public static function details(array $input): ?array
    {
        $rawType = $input['dj_invoice_type'] ?? '';
        if (!is_scalar($rawType)) {
            throw new JSONException('发票类型不正确');
        }
        $type = trim((string)$rawType);
        if ($type === '') {
            return null;
        }
        if (!in_array($type, ['normal', 'special'], true)) {
            throw new JSONException('发票类型不正确');
        }
        $fields = ['title', 'tax_no', 'email'];
        if ($type === 'special') {
            $fields = array_merge($fields, ['registered_address', 'registered_phone', 'bank_name', 'bank_account']);
        }
        $result = ['type' => $type];
        foreach ($fields as $field) {
            $value = $input['dj_invoice_' . $field] ?? '';
            if (!is_scalar($value)) {
                throw new JSONException('发票信息格式不正确');
            }
            $result[$field] = trim((string)$value);
        }
        $result['tax_no'] = strtoupper((string)preg_replace('/\s+/', '', $result['tax_no']));
        if (mb_strlen($result['title']) < 2 || mb_strlen($result['title']) > 100
            || !preg_match('/^[A-Z0-9]{15,20}$/D', $result['tax_no'])
            || strlen($result['email']) > 254 || !filter_var($result['email'], FILTER_VALIDATE_EMAIL)) {
            throw new JSONException('请填写正确的发票抬头、税号和邮箱');
        }
        if ($type === 'special') {
            $result['bank_account'] = (string)preg_replace('/\s+/', '', $result['bank_account']);
            if (mb_strlen($result['registered_address']) < 2 || mb_strlen($result['registered_address']) > 200
                || !preg_match('/^[0-9+() -]{6,32}$/D', $result['registered_phone'])
                || mb_strlen($result['bank_name']) < 2 || mb_strlen($result['bank_name']) > 100
                || !preg_match('/^\d{8,32}$/D', $result['bank_account'])) {
                throw new JSONException('请填写正确的专票地址、电话和银行信息');
            }
        }
        return $result;
    }

    public static function quote(Commodity $commodity, string $type, int $quantity, string $race): array
    {
        if (!self::supported($commodity) || !in_array($type, ['normal', 'special'], true) || $quantity < 1) {
            throw new JSONException('该商品暂不支持开票');
        }
        $shared = $commodity->shared;
        $upstreamCurrency = strtoupper(trim((string)($shared->currency ?? ''))) ?: 'CNY';
        if (Currency::code() !== 'CNY' || $upstreamCurrency !== 'CNY'
            || bccomp(SharedCurrency::factor($shared), '1', 6) !== 0) {
            throw new JSONException('该商品暂不支持跨币种开票');
        }
        try {
            $response = Http::make()->request('GET', rtrim((string)$shared->domain, '/') . '/api/v1/public/config', [
                'timeout' => 10, 'allow_redirects' => false, 'http_errors' => false,
            ]);
            $data = json_decode((string)$response->getBody(), true);
            $config = $data['data'] ?? null;
        } catch (\Throwable $exception) {
            throw new JSONException('开票费用暂时无法获取，请稍后重试');
        }
        if ($response->getStatusCode() !== 200 || !is_array($config) || ($config['invoice_enabled'] ?? false) !== true) {
            throw new JSONException('该商品暂未开放开票');
        }
        $prefix = $type === 'special' ? 'invoice_special_fee_' : 'invoice_fee_';
        $fixed = $config[$prefix . 'fixed'] ?? null;
        $percent = $config[$prefix . 'percent'] ?? null;
        if (!is_scalar($fixed) || !is_scalar($percent)
            || !preg_match('/^\d{1,9}(?:\.\d{1,4})?$/D', (string)$fixed)
            || !preg_match('/^\d{1,3}(?:\.\d{1,4})?$/D', (string)$percent)
            || (float)$fixed < 0 || (float)$percent < 0
            || (float)$fixed > 100000000 || (float)$percent > 100) {
            throw new JSONException('开票费用配置异常，请联系商家');
        }
        $service = Di::inst()->make(Shared::class);
        $goods = (string)$service->getValuation($commodity, $shared, (string)$commodity->shared_code, $quantity, $race);
        if (!is_numeric($goods) || bccomp($goods, '0', 2) <= 0) {
            throw new JSONException('开票费用暂时无法获取，请稍后重试');
        }
        $fee = bccomp($goods, '1000', 2) < 0
            ? bcadd((string)$fixed, '0', 2)
            : bcadd(bcdiv(bcmul($goods, (string)$percent, 4), '100', 4), '0.005', 2);
        return ['goods' => bcadd($goods, '0', 2), 'fee' => $fee, 'fixed_fee' => bcadd((string)$fixed, '0', 2)];
    }
}
