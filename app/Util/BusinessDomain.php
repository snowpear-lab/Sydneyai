<?php
declare(strict_types=1);

namespace App\Util;

use Kernel\Exception\JSONException;

final class BusinessDomain
{
    private static function key(): string
    {
        $database = config('database');
        return hash('sha256', 'business-domain-v1|' . json_encode([
            $database['database'] ?? '',
            $database['username'] ?? '',
            $database['password'] ?? '',
            $database['prefix'] ?? '',
        ]), true);
    }

    public static function ownershipToken(int $userId): string
    {
        return 'bsxai=' . hash_hmac('sha256', 'owner:' . $userId, self::key());
    }

    public static function probeSignature(string $nonce): string
    {
        return hash_hmac('sha256', 'probe:' . $nonce, self::key());
    }

    public static function verify(string $domain, int $userId): void
    {
        $records = @dns_get_record('_bsxai-verify.' . $domain, DNS_TXT);
        $token = self::ownershipToken($userId);
        $verified = false;
        foreach (is_array($records) ? $records : [] as $record) {
            $text = isset($record['entries']) ? implode('', $record['entries']) : ($record['txt'] ?? '');
            if (is_string($text) && hash_equals($token, $text)) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            throw new JSONException('域名归属验证未通过，请检查 TXT 记录并等待 DNS 生效');
        }

        $records = @dns_get_record($domain, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? '';
            if ($address !== '') {
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new JSONException('域名解析包含内网或保留地址，无法绑定');
                }
                $addresses[$address] = $address;
            }
        }
        if ($addresses === []) {
            throw new JSONException('域名尚未解析，请检查 DNS 配置');
        }

        $nonce = bin2hex(random_bytes(16));
        $expected = self::probeSignature($nonce);
        foreach (array_slice(array_values($addresses), 0, 4) as $address) {
            $body = '';
            $curl = curl_init('https://' . $domain . '/user/api/index/domainProbe?nonce=' . $nonce);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RESOLVE => [$domain . ':443:' . (str_contains($address, ':') ? '[' . $address . ']' : $address)],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    $body .= $chunk;
                    return strlen($body) <= 4096 ? strlen($chunk) : 0;
                },
            ]);
            $success = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            $response = json_decode($body, true);
            if ($success !== false && $status === 200 && is_string($response['data']['signature'] ?? null)
                && hash_equals($expected, $response['data']['signature'])) {
                return;
            }
        }
        throw new JSONException('域名 HTTPS 证书或平台接入尚未就绪，请联系平台管理员检查自定义域名配置');
    }
}
