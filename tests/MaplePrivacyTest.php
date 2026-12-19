<?php
declare(strict_types=1);

// 独立运行。真实的日志序列化与加密，只使用临时目录和内存中的测试配置。
namespace App\Model {
    final class Config
    {
        public static function cached(string $name): string
        {
            return $name === 'request_log_enabled' ? '1' : '0';
        }

        public static function secret(string $name): string
        {
            static $key;
            return $key ??= base64_encode(random_bytes(32));
        }
    }
}

namespace {
    use App\Service\MapleUpgrade;
    use App\Util\RequestLogCrypto;
    use Kernel\Util\RequestLogger;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('BASE_PATH', sys_get_temp_dir() . '/sydney-privacy-' . bin2hex(random_bytes(8)));
    require dirname(__DIR__) . '/vendor/autoload.php';
    require_once dirname(__DIR__) . '/kernel/Helper.php';

    function checkPrivacy(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }

    $marker = 'fixture-private';
    $normal = ['region' => ['cn' => '地区', 'value' => 'PH'], 'options' => ['value' => [0, false, 'A', null]]];
    $input = $normal + [
        'authSessionJson' => ['cn' => '历史字段', 'value' => $marker, 'extra' => $marker],
        'nested' => ['AUTH_SESSION_JSON' => [$marker], 'accessToken' => $marker],
        'secret_payload' => ['value' => $marker],
    ];
    $raw = json_encode($input, JSON_THROW_ON_ERROR);
    $view = MapleUpgrade::redactWidget($raw);
    checkPrivacy(!str_contains(json_encode($view), $marker), 'Sensitive data reached order display');
    checkPrivacy($view['authSessionJson']['value'] === '[已隐藏]' && $view['authSessionJson']['cn'] === '历史字段'
        && array_intersect_key($view, $normal) === $normal, 'Normal fields or labels changed');
    checkPrivacy(MapleUpgrade::redactWidget($input) === $view && json_encode($input) === $raw, 'Original order modified');
    checkPrivacy(MapleUpgrade::redactWidget('invalid') === null && MapleUpgrade::redactWidget('[]') === null, 'Invalid widget');

    checkPrivacy(mkdir(BASE_PATH . '/kernel/Install', 0700, true), 'Cannot create test directory');
    register_shutdown_function(static function () {
        $files = new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(BASE_PATH);
    });
    touch(BASE_PATH . '/kernel/Install/Lock');
    Kernel\Util\Context::set('config_database', ['password' => 'fixture']);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/item/7?item=7&auth%53essionJson=' . $marker . '&card%5Bnumber%5D=' . $marker;
    $_SERVER['HTTP_REFERER'] = 'https://example.invalid/item/7?item=7&secret_payload=' . $marker;
    $request = new class($marker) extends Kernel\Context\Abstract\Request {
        public function __construct(private readonly string $marker)
        {
            $this->header = ['Referer' => $_SERVER['HTTP_REFERER'], 'Authorization' => $marker];
            $this->cookie = ['id' => $marker];
        }
        public function get(?string $key = null, int $flags = 0): array { return ['item' => 7, 'maple_quote_token' => $this->marker]; }
        public function post(?string $key = null, int $flags = 0): array { return ['widget' => ['value' => $this->marker], 'secret_payload' => $this->marker]; }
        public function json(?string $key = null, int $flags = 0): array
        {
            return ['raw' => ['authSessionJson' => ['value' => $this->marker], 'card' => ['number' => $this->marker, 'cvc' => $this->marker]]];
        }
    };
    RequestLogger::logCurrentRequest($request);
    $logs = glob(BASE_PATH . '/runtime/request/*/*.log');
    checkPrivacy(count($logs) === 1, 'Expected exactly one temporary log');
    $plain = RequestLogCrypto::decrypt(trim(file_get_contents($logs[0])));
    $entry = json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
    checkPrivacy(!str_contains($plain, $marker), 'Sensitive value in serialized request');
    checkPrivacy($entry['get']['item'] === 7 && str_contains($entry['uri'], 'item=7')
        && $entry['raw_body'] === '' && $entry['cookies']['id'] === '***', 'Unexpected request shape');
    echo "Order display and encrypted request-log privacy checks passed.\n";
}
