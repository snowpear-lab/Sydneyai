<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Shared as Store;
use App\Service\Bind\Shared as Protocol;
use App\Util\Http;
use Kernel\Container\Di;

/** 只读查询已配置店铺的可用余额。调用方先校验群、发送者和权限。 */
final class FeishuBalance
{
    private const PAGE_SIZE = 8;
    private const QUERY_SECONDS = 16;
    private const STORE_SECONDS = 5;

    /** null 表示其他消息，空串表示全部账户。 */
    public static function selector(string $text): ?string
    {
        $command = '/^(?:(?:查(?:询)?\s*)?(?:(?:对接(?:店铺)?|上游|店铺|供应商)(?:的)?\s*)?余额(?:查询)?|balance)(?:[\s:：#]+(.+)|(\d+))?$/iuD';
        if (preg_match($command, $text, $match) !== 1) {
            return null;
        }
        return trim($match[2] ?? $match[1] ?? '');
    }

    /** @return array{string, string, string} 卡片标题、正文和颜色 */
    public static function query(string $selector): array
    {
        $page = 1;
        if (preg_match('/(?:^|\s)第\s*([1-9]\d{0,5})\s*页$/uD', $selector, $match)) {
            $page = (int)$match[1];
            $selector = trim(substr($selector, 0, -strlen($match[0])));
        }
        if (in_array(strtolower($selector), ['全部', '所有', 'all'], true)) {
            $selector = '';
        }
        $stores = Store::query()->orderBy('id');
        if (preg_match('/^(?:(?:店铺)?id\s*[:：]?\s*)?#?\s*(\d+)$/iuD', $selector, $match)) {
            $stores->where('id', (int)$match[1]);
            $selector = '';
        }
        $accounts = [];
        foreach ($stores->get(['id', 'name', 'type', 'currency', 'domain', 'app_id', 'app_key']) as $store) {
            // MaplePass 的默认店名可能含“卡台”，只能按各自钱包的名称匹配。
            $name = (int)$store->type === Protocol::TYPE_MAPLE_PASS ? '' : (string)$store->name;
            foreach (self::accounts($store) as [$label, $appId]) {
                if ($selector !== '' && mb_stripos($label, $selector, 0, 'UTF-8') === false
                    && mb_stripos($name, $selector, 0, 'UTF-8') === false) {
                    continue;
                }
                $accounts[] = [$store, $label, $appId];
            }
        }
        if (!$accounts) {
            return ['未找到对接账户', '请在后台「店铺共享」核对店铺 ID 或名称。发送“查余额”可查询全部已配置的上游。', 'orange'];
        }
        $pages = (int)ceil(count($accounts) / self::PAGE_SIZE);
        if ($page > $pages) {
            return ['余额查询页码超出范围', "当前结果共 {$pages} 页，请重新选择页码。", 'orange'];
        }

        $batch = array_slice($accounts, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $client = Di::inst()->make(Shared::class);
        $deadline = hrtime(true) + self::QUERY_SECONDS * 1_000_000_000;
        $lines = [];
        $success = 0;
        foreach ($batch as [$store, $label, $appId]) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
            $value = '本次超时，请单独查询';
            if ($remaining >= 0.5) {
                try {
                    $result = Http::withTimeoutLimit(min(self::STORE_SECONDS, $remaining), static fn() =>
                        $client->connect((string)$store->domain, $appId, (string)$store->app_key, (int)$store->type)
                    );
                    $value = self::amount($store, $result);
                    $success++;
                } catch (\Throwable) {
                    // 上游错误可能回显账号或密钥。不给群里发送原文，也不把旧缓存当作实时余额。
                    $value = '查询失败，请稍后重试';
                    FeishuOrder::log('飞书余额查询失败，店铺 ID ' . (int)$store->id);
                }
            }
            $lines[] = "#{$store->id} {$label}　{$value}";
        }
        $time = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('m-d H:i:s');
        $lines[] = "\n北京时间 {$time} · 查询成功 {$success}/" . count($batch);
        if ($pages > 1) {
            $lines[] = "第 {$page}/{$pages} 页" . ($page < $pages ? '，指令末尾加“第' . ($page + 1) . '页”继续查看。' : '');
        }
        return ['上游账户余额', implode("\n", $lines), $success === count($batch) ? 'blue' : 'orange'];
    }

    /** 使用固定的协议名和店铺 ID 标识账户，避免在群里公开商户账号或上游返回的用户名。 */
    private static function accounts(Store $store): array
    {
        $type = (int)$store->type;
        if ($type === Protocol::TYPE_MAPLE_PASS && defined(MaplePass::class . '::CARD_ACCOUNT')) {
            // 同一店铺可能同时拥有两个独立结算的钱包。
            return [['MaplePass 批发', 'maple'], ['MaplePass 卡台钱包', MaplePass::CARD_ACCOUNT]];
        }
        $label = self::protocolName($type);
        return $label === null ? [] : [[$label, (string)$store->app_id]];
    }

    public static function protocolName(int $type): ?string
    {
        return match ($type) {
            0 => '异次元',
            1 => '萌次元',
            2 => '异次元旧版',
            Protocol::TYPE_DUJIAO_NEXT => 'Dujiao Next',
            Protocol::TYPE_HERO_SMS => 'HeroSMS',
            Protocol::TYPE_PANDA => '熊猫卡网',
            Protocol::TYPE_CCAI => 'CCAI',
            Protocol::TYPE_MAPLE_PASS => 'MaplePass 批发',
            default => null,
        };
    }

    private static function amount(Store $store, ?array $result): string
    {
        $value = $result['balance'] ?? null;
        $currency = (int)$store->type === Protocol::TYPE_MAPLE_PASS
            ? 'USDT' : ($result['currency'] ?? $store->currency ?? 'CNY');
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0 || (float)$value > 999999999999.99
            || !is_string($currency) || !preg_match('/^[a-z0-9]{1,8}$/iD', $currency)) {
            throw new \UnexpectedValueException('无效的上游余额或币种');
        }
        $amount = number_format((float)$value, 6, '.', '');
        $amount = substr($amount, 0, -4) . rtrim(substr($amount, -4), '0');
        if ((float)$value > 0 && $amount === '0.00') {
            $amount = '<0.000001';
        }
        return $amount . ' ' . strtoupper($currency);
    }
}
