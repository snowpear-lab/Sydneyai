<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Config;

final class Promotion
{
    public static function enabled(): bool
    {
        return Config::cached("promote_state") !== "0";
    }

    public static function fixedCommission(mixed $unit, int $quantity, string $amount, ?string $sellerShare = null): ?string
    {
        if ($unit === null || $unit === '') {
            return null;
        }
        $commission = bcmul((string)$unit, (string)max(0, $quantity), 2);
        $limit = bccomp($amount, '0', 2) > 0 ? $amount : '0';
        if ($sellerShare !== null && bccomp($sellerShare, $limit, 2) < 0) {
            $limit = bccomp($sellerShare, '0', 2) > 0 ? $sellerShare : '0';
        }
        return bccomp($commission, $limit, 2) > 0 ? bcadd($limit, '0', 2) : $commission;
    }

    public static function profitCommission(mixed $percent, string $amount, string $cost, ?string $sellerShare = null): ?string
    {
        if ($percent === null || $percent === '') {
            return null;
        }
        $profit = bcsub($amount, $cost, 2);
        if (bccomp($profit, '0', 2) <= 0) {
            return '0.00';
        }
        $commission = bcdiv(bcmul($profit, (string)$percent, 4), '100', 2);
        return self::fixedCommission($commission, 1, $amount, $sellerShare);
    }
}
