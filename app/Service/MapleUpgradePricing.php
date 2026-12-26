<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Shared;
use App\Util\Currency;
use App\Util\SharedCurrency;
use Kernel\Exception\JSONException;

/** 只接受卡台的账号检测、实时报价和同一店铺的结算参数。 */
final class MapleUpgradePricing
{
    public const NO_SUBSCRIPTION = '该账号没有生效中的订阅，无法补差升级。请先开通会员，或换用已订阅的账号';
    /** 总成本加价 10% */
    private const MARKUP = '1.10';
    private const PLANS = [
        'plus' => 'plus-monthly', 'pro5x' => 'pro5x-monthly',
        'pro20x' => 'pro20x-direct-monthly', 'promax' => 'promax-monthly',
    ];

    public static function factor(Shared $store): string
    {
        $factor = SharedCurrency::resolveFactor('USDT', (string)$store->currency_rate, Currency::code(), Currency::rate());
        if (!$factor || bccomp($factor, '0', 6) <= 0) {
            throw new JSONException('店铺结算汇率不可用，请联系商家');
        }
        return $factor;
    }

    private static function number(mixed $value, bool $allowZero = false): string
    {
        if (!is_numeric($value) || !preg_match('/^\d{1,9}(?:\.\d{1,6})?$/D', (string)$value)
            || (!$allowZero && bccomp((string)$value, '0', 6) <= 0)) {
            throw new JSONException('卡台未返回有效的升级金额或费用，请重新查询');
        }
        return (string)$value;
    }

    /** 仅取账单或卡台检测的账号地区，不按浏览器、IP 或店铺所在国推断。 */
    private static function country(array $data): ?string
    {
        $fields = [$data['billingCountry'] ?? null, $data['billingAddress']['country'] ?? null, $data['country'] ?? null];
        $code = null;
        foreach ($fields as $field) {
            if ($field === null) {
                continue;
            }
            if (!is_string($field) || !preg_match('/^[a-zA-Z]{2}$/D', $field)
                || ($code !== null && strtoupper($field) !== $code)) {
                throw new JSONException('账号账单地区不一致或无效，请重新查询');
            }
            $code = strtoupper($field);
        }
        return $code;
    }

    /** 统一 ChatGPT 与卡台的套餐写法，如 chatgptplusplan、Pro Lite。无法对应的原样保留，由升级路径拒绝。 */
    private static function plan(string $name): string
    {
        $key = preg_replace('/^chatgpt|[^a-z0-9]|plan$/', '', strtolower($name));
        return ['prolite' => 'pro5x'][$key] ?? $key;
    }

    /** 升级支持的地区币种各不相同，可由账单币种确定结算地区。同币种有多个地区时不猜测。 */
    private static function regionByCurrency(mixed $currency, array $config): ?string
    {
        $codes = [];
        foreach ((array)($config['planRegions'][MapleUpgrade::PLAN_ID] ?? []) as $region) {
            if (is_array($region) && is_string($currency) && ($region['currency'] ?? null) === strtoupper($currency)
                && is_string($region['code'] ?? null)) {
                $codes[] = $region['code'];
            }
        }
        return count($codes) === 1 ? $codes[0] : null;
    }

    /** 卡台按 accounts 列出个人和工作区账号，取会话当前选中的那个。 */
    private static function selected(array $result): ?array
    {
        $accounts = array_values(array_filter((array)($result['accounts'] ?? []), 'is_array'));
        foreach ($accounts as $account) {
            if (($account['accountId'] ?? null) !== null && $account['accountId'] === ($result['selectedAccountId'] ?? null)) {
                return $account;
            }
        }
        return count($accounts) === 1 ? $accounts[0] : null;
    }

    public static function account(array $result, array $settings, array $config = []): array
    {
        $country = $source = null;
        if (isset($result['accounts'])) {
            $result = self::selected($result);
            if ($result === null) {
                throw new JSONException('未能确定要升级的账号，请在 ChatGPT 切换到个人账号后重新复制');
            }
            // subscriptionPlan 会保留已失效的旧套餐，是否有效以订阅状态和 planType 为准。
            if (($result['hasActiveSubscription'] ?? true) === false || ($result['planType'] ?? null) === 'free') {
                throw new JSONException(self::NO_SUBSCRIPTION);
            }
        }
        foreach ([$result['account'] ?? null, $result['subscription'] ?? null, $result['billing'] ?? null, $result] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $country ??= self::country($node);
            foreach (['currentPlan', 'plan', 'planType', 'subscriptionPlan', 'sourcePlan'] as $key) {
                $source ??= is_string($node[$key] ?? null) ? $node[$key] : null;
            }
        }
        $inferred = $country === null;
        $country ??= self::regionByCurrency($result['billingCurrency'] ?? null, $config);
        if (!$country) {
            throw new JSONException('未检测到账单地区，请检查账号后重试');
        }
        if ($settings['checkoutCountry'] !== MapleUpgrade::AUTO && $country !== $settings['checkoutCountry']) {
            throw new JSONException('账号账单地区与该商品不符，请选择对应地区的商品');
        }
        if (!is_string($source) || !preg_match('/^[a-zA-Z0-9_ -]{1,32}$/D', $source)) {
            throw new JSONException('卡台未识别当前订阅套餐，无法确认升级资格');
        }
        return ['country' => $country, 'source' => self::plan($source)] + ($inferred ? ['inferred' => true] : []);
    }

    /** 检测前只按商品限制列出目标，检测后再核对账号实际可走的升级路径。 */
    public static function targetPlans(string $target): array
    {
        return $target === MapleUpgrade::AUTO ? array_keys(self::PLANS) : [$target];
    }

    public static function targets(Commodity $item, array $account, array $config): array
    {
        $settings = MapleUpgrade::config($item);
        $country = $account['country'];
        $choices = self::targetPlans($settings['targetPlan']);
        $plan = MaplePlans::fromConfig($item->shared, $config)[$settings['planId']] ?? null;
        if (!$plan || !in_array($country, array_column($plan['regions'], 'code'), true)) {
            throw new JSONException('该账号的账单地区暂不支持升级');
        }
        $paths = [];
        foreach ((array)($config['upgradePaths'] ?? []) as $path) {
            if (!is_array($path)) {
                continue;
            }
            $choice = $path['targetPlan'] ?? null;
            if (!in_array($choice, $choices, true) || ($path['sourcePlan'] ?? null) !== $account['source']
                || ($path['enabled'] ?? true) !== true
                || ($path['available'] ?? true) !== true || ($path['disabled'] ?? false) !== false) {
                continue;
            }
            if (!is_string($path['id'] ?? null) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/D', $path['id'])
                || isset($paths[$choice])) {
                throw new JSONException('卡台升级路径异常，请稍后重试');
            }
            $paths[$choice] = $path['id'];
        }
        if (!$paths) {
            throw new JSONException('该账号当前套餐没有可用的升级选项');
        }
        return $paths;
    }

    /** amount 是主单位，amountDue 是已含税和抵扣的最小货币单位。展示文本只用于核对。 */
    private static function quoteAmount(array $quote, string $currency): string
    {
        if (!array_key_exists('amountDue', $quote)) {
            return self::number($quote['amount'] ?? null);
        }
        $minor = self::number($quote['amountDue']);
        if (!ctype_digit($minor)) {
            throw new JSONException('卡台返回的升级应付金额必须为整数');
        }
        $amount = match ($currency) {
            'JPY', 'CLP' => $minor,
            'PHP', 'SEK', 'EGP', 'USD', 'EUR', 'MXN', 'GBP' => bcdiv($minor, '100', 2),
            default => throw new JSONException('无法确认该币种的升级金额单位'),
        };
        if (array_key_exists('amount', $quote) && bccomp(self::number($quote['amount']), $amount, 6) !== 0) {
            throw new JSONException('卡台返回的升级金额不一致，请重新查询');
        }
        if (isset($quote['amountDueDisplay'])) {
            $display = $quote['amountDueDisplay'];
            // 只核对一个带币种的数值，兼容 1,234.56 和 1 234,56 等地区格式。
            if (!is_string($display)
                || !preg_match('/^[\p{Sc}\p{L}\s]*([0-9]+(?:[.,\s][0-9]{3})*)(?:[.,]([0-9]{1,2}))?[\p{Sc}\p{L}\s]*$/uD', $display, $parts)
                || bccomp(preg_replace('/\D/', '', $parts[1]) . '.' . ($parts[2] ?? '0'), $amount, 2) !== 0) {
                throw new JSONException('卡台展示金额与应付金额不一致，请重新查询');
            }
        }
        return $amount;
    }

    public static function calculate(Commodity $item, array $account, string $target, array $result, array $config, array $wallet): array
    {
        $settings = MapleUpgrade::config($item);
        if (!empty($account['inferred'])) {
            // 地区由账单币种推定时，以实时报价写明的地区或当地币种为准。
            $live = is_array($result['quote'] ?? null) ? $result['quote'] : $result;
            $currency = $live['currency'] ?? null;
            $account['country'] = self::country($live)
                ?? (in_array($currency, ['USD', 'USDT'], true) ? null : self::regionByCurrency($currency, $config))
                ?? $account['country'];
        }
        $country = $account['country'];
        $path = self::targets($item, $account, $config)[$target] ?? null;
        if ($path === null) {
            throw new JSONException('该账号当前套餐无法升级到所选套餐');
        }
        $quote = $result['quote'] ?? $result;
        if (!is_array($quote)) {
            throw new JSONException('卡台未返回有效的升级报价，请重新查询');
        }
        // 报价任务由服务端按本账号和套餐创建并核对编号。返回里没写的字段沿用请求值，写了就必须一致。
        // 只列字段名，方便联调时核对上游返回，不带出账号数据。
        $mismatch = array_keys(array_filter([
            'targetPlan' => ($quote['targetPlan'] ?? $target) !== $target,
            'sourcePlan' => self::plan((string)($quote['sourcePlan'] ?? $account['source'])) !== $account['source'],
            'currentPlan' => self::plan((string)($quote['currentPlan'] ?? $account['source'])) !== $account['source'],
            'upgradePath' => ($quote['upgradePath'] ?? $path) !== $path,
            'billingCountry' => (self::country($quote) ?? $country) !== $country,
            'checkoutCountry' => ($quote['checkoutCountry'] ?? $country) !== $country,
        ]));
        if ($mismatch) {
            throw new JSONException('卡台报价与账号账单地区或套餐不一致，请重新查询（' . implode('、', $mismatch) . '）');
        }
        $currency = $quote['currency'] ?? null;
        if (!is_string($currency) || !preg_match('/^[A-Z]{3,4}$/D', $currency)) {
            throw new JSONException('卡台未返回有效的报价币种');
        }
        $amount = self::quoteAmount($quote, $currency);
        $sku = self::PLANS[$target];
        $local = $config['planLocalPrices'][$sku][$country] ?? null;
        if (!in_array($currency, ['USD', 'USDT'], true) && $currency !== ($local['currency'] ?? null)) {
            throw new JSONException('实时报价币种与账单地区不符，请重新查询');
        }
        $usd = in_array($currency, ['USD', 'USDT'], true) ? $amount : null;
        foreach (['amountUsdt', 'amountUsd'] as $key) {
            if (array_key_exists($key, $quote)) {
                $value = self::number($quote[$key]);
                if ($usd !== null && bccomp($usd, $value, 6) !== 0) {
                    throw new JSONException('卡台返回的结算金额不一致，请重新查询');
                }
                $usd = $value;
            }
        }
        $converted = $usd === null;
        if ($converted) {
            // 只返回当地货币时，按卡台同一套餐和地区的「当地价 / 美元价」换算。整月标价只取汇率，不代替补差金额。
            $month = $config['planPrices'][$sku][$country] ?? null;
            if ($month !== null && $currency === ($local['currency'] ?? null)) {
                $usd = bcadd(bcdiv(bcmul($amount, self::number($month), 12), self::number($local['amount'] ?? null), 12), '0.0000005', 6);
            }
        }
        if ($usd === null || bccomp($usd, '0', 6) <= 0) {
            throw new JSONException('卡台未提供本次升级的美元结算金额，暂时无法报价');
        }
        return [
            'country' => $country, 'source' => $account['source'], 'target' => $target, 'path' => $path,
            'localAmount' => $amount, 'localCurrency' => $currency, 'converted' => $converted,
        ] + self::totals($item->shared, self::principal($usd, $settings['autoRechargeCapUsd']), $settings, $config, $wallet);
    }

    /** 后台仅按输入的补差金额试算，不读取任何买家信息，不签发报价。 */
    public static function preview(Shared $store, mixed $principal): array
    {
        $client = MaplePass::forDesk($store, true);
        $usd = self::principal($principal, MapleUpgrade::MAX_AUTO_RECHARGE_USD);
        $config = $client->card('config');
        $wallet = $client->card('wallet');
        $wallet = $wallet['data'] ?? $wallet;
        return self::totals($store, $usd, MapleUpgrade::draftSettings(), $config['data'] ?? $config, $wallet['wallet'] ?? $wallet);
    }

    private static function principal(mixed $principal, string $cap): string
    {
        $usd = self::number($principal);
        if (bccomp($usd, $cap, 6) > 0) {
            throw new JSONException('升级金额超出该商品的自动充值范围，请联系商家');
        }
        return $usd;
    }

    private static function totals(Shared $store, string $usd, array $settings, array $config, array $wallet): array
    {
        if (($config['currency'] ?? null) !== 'USDT' || ($wallet['currency'] ?? null) !== 'USDT') {
            throw new JSONException('卡台结算币种不可用，请联系商家');
        }
        $fee = self::number($config['serviceFeeUsdt'] ?? null, true);
        $rate = $settings['autoRechargeCard'] ? self::number($wallet['cardRechargeFeeRate'] ?? null, true) : '0';
        if (bccomp($rate, '1', 6) >= 0) {
            throw new JSONException('卡台充值费率无效，请联系商家');
        }
        $factor = self::factor($store);
        $opening = $settings['autoOpenCard'] ? self::number($wallet['openFeeUsdt'] ?? null, true) : '0';
        // 本金和充值费率各有 6 位小数。保留乘积的 12 位，换算本站币种后再分别舍入到分。
        $total = bcadd(bcadd($usd, bcmul($usd, $rate, 12), 12), bcadd($fee, $opening, 6), 12);
        $cost = SharedCurrency::amount($total, $factor);
        $base = SharedCurrency::amount(bcmul($total, self::MARKUP, 14), $factor);
        return [
            'cost' => $cost, 'base' => $base, 'currency' => Currency::code(),
            'principal' => $usd, 'serviceFee' => $fee, 'openingFee' => $opening, 'rechargeRate' => $rate, 'factor' => $factor,
        ];
    }
}
