<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Config;
use Kernel\Exception\JSONException;

final class Turnstile
{
    public static function enabled(): bool
    {
        return Config::get('turnstile_login_enabled') === '1';
    }

    public static function siteKey(): string
    {
        return trim(Config::get('turnstile_site_key'));
    }

    public static function verify(mixed $token, string $hostname): void
    {
        if (!self::enabled()) {
            return;
        }
        $secret = trim(Config::secret('turnstile_secret'));
        if ($secret === '' || self::siteKey() === '') {
            throw new JSONException('人机验证配置异常，请联系管理员');
        }
        if (!is_string($token) || $token === '' || strlen($token) > 2048) {
            throw new JSONException('请完成人机验证');
        }
        if (Throttle::tooMany('turnstile:token:' . hash('sha256', $token), 1, 600)) {
            throw new JSONException('人机验证已过期，请重新验证');
        }
        try {
            $response = Http::make()->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'form_params' => ['secret' => $secret, 'response' => $token],
                'connect_timeout' => 5,
                'timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $result = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $exception) {
            throw new JSONException('人机验证暂时不可用，请稍后重试');
        }
        if (!is_array($result) || ($result['success'] ?? false) !== true
            || !is_string($result['hostname'] ?? null)
            || !hash_equals(strtolower($hostname), strtolower($result['hostname']))
            || ($result['action'] ?? '') !== 'login') {
            throw new JSONException('人机验证未通过，请重新验证');
        }
    }
}
