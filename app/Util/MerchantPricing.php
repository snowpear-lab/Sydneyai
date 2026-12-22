<?php
declare(strict_types=1);

namespace App\Util;

use App\Consts\Shared as SharedConst;
use App\Consts\User as UserConst;
use App\Model\Business;
use App\Model\BusinessLevel;
use App\Model\Commodity;
use App\Model\User;
use App\Util\Client;
use Kernel\Util\Decimal;

/**
 * 「会员价」按商户拿货价使用，而不是按普通登录状态使用。
 *
 * 商品开启批量代理价时，单笔满 5 件按买家的代理等级结算，无相应等级的买家使用一级代理价。
 * 分站：转售主站商品时以主站会员价作为拿货基准，最终售价仍由分站加价规则决定。
 * 店铺共享：下游商户对接主站商品时，拿货价同样以主站会员价为基准。
 */
final class MerchantPricing
{
    public const MEMBER_PRICE_MINIMUM = 5;

    /** @var array<string,Business|null> */
    private static array $businessCache = [];

    /** @var array<int,User|null> */
    private static array $businessOwnerCache = [];
    private static ?array $displayLevels = null;

    public static function currentUser(): ?User
    {
        $user = Context::get(SharedConst::SESSION);
        if ($user instanceof User) {
            return $user;
        }

        $user = Context::get(UserConst::SESSION);
        return $user instanceof User ? $user : null;
    }

    public static function hasMerchantPermission(?User $user = null): bool
    {
        $user ??= self::currentUser();
        if (!$user) {
            return false;
        }

        $level = (int)($user->business_level ?? 0);
        if ($level <= 0) {
            return false;
        }

        try {
            return BusinessLevel::query()->whereKey($level)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isSharedRequest(): bool
    {
        return Context::get(SharedConst::SESSION) instanceof User;
    }

    public static function isSubstation(): bool
    {
        return self::business() !== null;
    }

    private static function business(): ?Business
    {
        $domain = Client::getDomain();
        if (!array_key_exists($domain, self::$businessCache)) {
            try {
                self::$businessCache[$domain] = Business::get();
            } catch (\Throwable) {
                self::$businessCache[$domain] = null;
            }
        }
        return self::$businessCache[$domain];
    }

    private static function businessOwner(): ?User
    {
        $business = self::business();
        $userId = $business ? (int)$business->user_id : 0;
        if ($userId <= 0) {
            return null;
        }
        if (!array_key_exists($userId, self::$businessOwnerCache)) {
            try {
                self::$businessOwnerCache[$userId] = User::query()->find($userId);
            } catch (\Throwable) {
                self::$businessOwnerCache[$userId] = null;
            }
        }
        return self::$businessOwnerCache[$userId];
    }

    public static function bulkAgentPriceEnabled(Commodity $commodity): bool
    {
        // Older installations do not have this column until the commodity schema
        // check runs. Treat a missing value as enabled to preserve existing prices.
        $attributes = $commodity->getAttributes();
        return !array_key_exists('bulk_agent_price_enabled', $attributes)
            || (int)($attributes['bulk_agent_price_enabled'] ?? 1) === 1;
    }

    public static function usesMemberPrice(Commodity $commodity, int $num, ?User $user = null): bool
    {
        $attributes = $commodity->getAttributes();
        if (!array_key_exists('owner', $attributes)) {
            $fresh = Commodity::query()->find((int)$commodity->id, ['id', 'owner']);
            $owner = $fresh ? (int)$fresh->owner : 0;
        } else {
            $owner = (int)($attributes['owner'] ?? 0);
        }

        $user ??= self::currentUser();

        // 满 5 件的批量订单统一使用代理拿货价。这个判断放在归属和身份判断之前，
        // 让主站、分站和共享商品都遵守同一条数量规则；未满 5 件仍沿用原有权限规则。
        if ($num >= self::MEMBER_PRICE_MINIMUM && self::bulkAgentPriceEnabled($commodity)) {
            return true;
        }

        if ($owner !== 0) {
            return false;
        }

        if (self::isSharedRequest()) {
            return self::hasMerchantPermission($user);
        }
        if (self::isSubstation()) {
            return self::hasMerchantPermission(self::businessOwner());
        }

        return false;
    }

    public static function basePrice(Commodity $commodity, int $num, ?User $user = null): float
    {
        if (!self::usesMemberPrice($commodity, $num, $user)) {
            return (float)$commodity->price;
        }
        $buyer = self::isSubstation() && !self::isSharedRequest() ? self::businessOwner() : ($user ?? self::currentUser());
        return self::priceForUser($commodity, $buyer, $num);
    }

    public static function applyCategoryAgentPrice(Commodity $commodity, array &$config, int $num, ?string $race, ?User $merchant = null): void
    {
        if ($race === null || !isset($config['category'][$race], $config['category_agent'][$race])
            || (!$merchant && !self::usesMemberPrice($commodity, $num))) {
            return;
        }
        $user = $merchant ?? (self::isSharedRequest() || !self::isSubstation() ? self::currentUser() : self::businessOwner());
        $price = $config['category_agent'][$race][self::priceLevel($user, $num)] ?? null;
        if (is_numeric($price) && (float)$price > 0) {
            $config['category'][$race] = $price;
            unset($config['category_wholesale'][$race]);
        }
    }

    private static function displayLevels(): array
    {
        return self::$displayLevels ??= BusinessLevel::query()->orderBy('price')->orderBy('id')->limit(3)->get(['id', 'name'])->all();
    }

    private static function priceLevel(?User $user, int $num): int
    {
        $id = (int)($user->business_level ?? 0);
        if ($num < self::MEMBER_PRICE_MINIMUM) {
            return $id;
        }
        // 复用商品编辑页的等级顺序。旧价格表可能还保留已删除的等级，不能取第一个键。
        $levels = self::displayLevels();
        if ($id > 0 && (in_array($id, array_column($levels, 'id'), true) || self::hasMerchantPermission($user))) {
            return $id;
        }
        return (int)($levels[0]->id ?? 0);
    }

    public static function priceForUser(Commodity $commodity, ?User $user, int $num = 1): float
    {
        $prices = json_decode((string)($commodity->merchant_prices ?? ''), true);
        $value = is_array($prices) && $prices ? ($prices[self::priceLevel($user, $num)] ?? null) : null;
        return is_numeric($value) && (float)$value > 0 ? (float)$value : $commodity->memberPrice();
    }

    public static function displayPrices(Commodity $commodity): array
    {
        $prices = json_decode((string)($commodity->merchant_prices ?? ''), true);
        $levels = self::displayLevels();
        $labels = ['一级代理', '二级代理', '三级代理'];
        $result = [];
        foreach ($levels as $index => $level) {
            $value = is_array($prices) ? ($prices[(string)$level->id] ?? null) : null;
            $result[] = [
                'label' => $labels[$index],
                'price' => number_format(is_numeric($value) && (float)$value > 0 ? (float)$value : $commodity->memberPrice(), 2, '.', ''),
            ];
        }
        return $result;
    }

    public static function memberPriceMinimum(Commodity $commodity, ?User $user = null): int
    {
        $maximum = (int)($commodity->getAttributes()['maximum'] ?? 0);
        if (($maximum > 0 && $maximum < self::MEMBER_PRICE_MINIMUM) || self::isSubstation() || self::isSharedRequest()) {
            return 0;
        }
        return self::usesMemberPrice($commodity, self::MEMBER_PRICE_MINIMUM, $user)
            ? self::MEMBER_PRICE_MINIMUM
            : 0;
    }

    public static function memberPriceHint(Commodity $commodity, ?User $user = null): string
    {
        return self::memberPriceMinimum($commodity, $user) > 0 ? '代理价5件起' : '';
    }

    public static function memberPriceRatio(Commodity $commodity, int $num, ?User $user = null, bool $allowSubstation = true): ?string
    {
        if (!$allowSubstation && self::isSubstation()) {
            return null;
        }
        if (!self::usesMemberPrice($commodity, $num, $user)) {
            return null;
        }

        return self::priceRatio((float)$commodity->price, self::basePrice($commodity, $num, $user));
    }

    public static function priceRatio(float $retailPrice, float $memberPrice): ?string
    {
        if ($retailPrice <= 0 || $memberPrice <= 0 || $memberPrice === $retailPrice) {
            return null;
        }

        return (new Decimal((string)$memberPrice, 6))->div((string)$retailPrice)->getAmount(6);
    }

    public static function scalePrice(mixed $price, ?string $ratio): mixed
    {
        if ($ratio === null || !is_numeric($price) || (float)$price <= 0) {
            return $price;
        }
        return (new Decimal((string)$price, 6))->mul($ratio)->getAmount(2);
    }

    public static function scaleConfigSections(array &$config, ?string $ratio): void
    {
        if ($ratio === null) {
            return;
        }
        foreach (['category', 'wholesale'] as $section) {
            if (!is_array($config[$section] ?? null)) {
                continue;
            }
            foreach ($config[$section] as &$price) {
                $price = self::scalePrice($price, $ratio);
            }
            unset($price);
        }
        if (is_array($config['category_wholesale'] ?? null)) {
            foreach ($config['category_wholesale'] as &$ladder) {
                if (!is_array($ladder)) {
                    continue;
                }
                foreach ($ladder as &$price) {
                    $price = self::scalePrice($price, $ratio);
                }
                unset($price);
            }
            unset($ladder);
        }
    }
}
