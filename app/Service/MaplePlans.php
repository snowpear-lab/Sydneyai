<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Shared;
use App\Util\Currency;
use App\Util\SharedCurrency;
use Kernel\Exception\JSONException;

/** 只保留上架要用的套餐与地区。报价表中还有没有开放购买的国家。 */
final class MaplePlans
{
    public static function read(Shared $account): array
    {
        $client = MaplePass::forStore($account);
        $response = $client->displayResult($client->card('config'), []);
        return self::fromConfig($account, $response['data'] ?? $response);
    }

    public static function fromConfig(Shared $account, array $config): array
    {
        if (!is_array($config['plans'] ?? null) || !is_array($config['planRegions'] ?? null)) {
            throw new JSONException('卡台未返回套餐和可用地区，请核对套餐查询权限后刷新');
        }
        $factor = SharedCurrency::resolveFactor('USDT', (string)$account->currency_rate, Currency::code(), Currency::rate());
        $plans = [];
        foreach ($config['plans'] as $plan) {
            if (!is_array($plan) || !self::available($plan)) {
                continue;
            }
            $id = $plan['id'] ?? '';
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,56}$/D', $id)) {
                continue;
            }
            if (isset($plans[$id])) {
                throw new JSONException('卡台返回重复套餐编号，请刷新后再试');
            }
            // 升级路径、团队席位和点数还需其他参数，不能仅凭套餐与国家自动制码。
            $direct = ($plan['taskType'] ?? null) === 'purchase'
                && ($plan['productType'] ?? null) === 'subscription'
                && ($plan['cdkEnabled'] ?? true) === true;
            $regions = [];
            foreach ((array)($config['planRegions'][$id] ?? []) as $region) {
                if (!is_array($region) || !self::available($region)) {
                    continue;
                }
                $code = $region['code'] ?? '';
                if (!is_string($code) || !preg_match('/^[A-Z]{2}$/D', $code) || isset($regions[$code])) {
                    continue;
                }
                $local = $config['planLocalPrices'][$id][$code] ?? [];
                $currency = $local['currency'] ?? null;
                $quote = self::positive($local['amount'] ?? null);
                $estimate = ($config['currency'] ?? null) === 'USDT'
                    ? self::positive($config['planPrices'][$id][$code] ?? null) : null;
                $regions[$code] = [
                    'code' => $code, 'name' => self::name($region['label'] ?? '', $code),
                    'quote' => $quote && is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency)
                        ? "{$quote} {$currency}" : null,
                    // 参考成本包含订阅本金、通道费、单笔制码费和每个账号 1 元人民币的开卡预留。
                    'estimate' => $estimate && $factor !== null && $factor !== '0'
                        ? (new \Kernel\Util\Decimal(
                            SharedCurrency::amount(
                                bcadd(bcadd($estimate, MapleCdk::ISSUE_FEE_USDT, 6),
                                    self::positive($config['serviceFeeUsdt'] ?? null) ?? '0', 6),
                                $factor
                            ), 2
                        ))->add(MapleCdk::openingFeeLocal())->getAmount(2) : null,
                ];
            }
            $plans[$id] = [
                'id' => $id, 'name' => self::name($plan['name'] ?? $plan['label'] ?? '', $id),
                'direct' => $direct, 'regions' => array_values($regions),
            ];
        }
        return $plans;
    }

    private static function positive(mixed $value): ?string
    {
        return is_numeric($value) && preg_match('/^\d{1,8}(?:\.\d{1,6})?$/D', (string)$value) && (float)$value > 0
            ? (string)$value : null;
    }

    private static function available(array $value): bool
    {
        return ($value['enabled'] ?? true) === true && ($value['available'] ?? true) === true
            && ($value['disabled'] ?? false) === false;
    }

    private static function name(mixed $name, string $fallback): string
    {
        $value = is_string($name) ? trim(strip_tags($name)) : '';
        return $value !== '' ? mb_substr($value, 0, 100) : $fallback;
    }
}
