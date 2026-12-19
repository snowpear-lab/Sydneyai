<?php
declare(strict_types=1);

namespace App\Util;

use App\Entity\Store\Authentication;
use Kernel\Plugin\Plugin;
use Kernel\Util\Aes;
use Kernel\Util\Str;

/**
 *
 */
class Http
{
    private static ?float $timeoutLimit = null;

    /** 限制当前同步调用内的请求时间，结束后恢复原配置，不改变下单等其他请求的超时。 */
    public static function withTimeoutLimit(float $seconds, callable $operation): mixed
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new \InvalidArgumentException('请求超时必须是正数');
        }
        $previous = self::$timeoutLimit;
        self::$timeoutLimit = min($seconds, $previous ?? $seconds);
        try {
            return $operation();
        } finally {
            self::$timeoutLimit = $previous;
        }
    }

    /**
     * @param array $opt
     * @return \GuzzleHttp\Client
     */
    public static function make(array $opt = []): \GuzzleHttp\Client
    {
        // 各上游在 request() 里显式设置超时，须在 Guzzle 合并选项之后再限制。
        if (self::$timeoutLimit !== null) {
            $limit = self::$timeoutLimit;
            $stack = \GuzzleHttp\HandlerStack::create($opt['handler'] ?? null);
            $stack->push(static fn(callable $next) => static function ($request, array $options) use ($next, $limit) {
                foreach (['timeout', 'connect_timeout'] as $key) {
                    if (($options[$key] ?? 0) <= 0 || $options[$key] > $limit) {
                        $options[$key] = $limit;
                    }
                }
                return $next($request, $options);
            });
            $opt['handler'] = $stack;
        }
        return new \GuzzleHttp\Client(array_merge(["verify" => true], $opt));
    }

    /**
     * @param string $url
     * @param string $path
     * @param string $method
     * @param array $data
     * @return bool
     */
    public static function download(string $url, string $path, string $method = "GET", array $data = []): bool
    {
        try {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }

            $options = [
                "verify" => true,
                "sink" => $path,
                "headers" => [
                    "User-Agent" => "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36"
                ]
            ];

            if ($method === "POST" && !empty($data)) {
                $options["form_params"] = $data;
            }

            self::make()->request($method, $url, $options);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

}
