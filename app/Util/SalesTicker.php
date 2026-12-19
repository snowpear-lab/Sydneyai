<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Config;

class SalesTicker
{
    public const KEY = 'sales_ticker_settings';

    public static function settings(): array
    {
        $settings = json_decode((string)Config::get(self::KEY), true);
        return array_replace([
            'enabled' => 1,
            'duration' => 3,
            'interval' => 30,
            'order_mode' => 'all',
            'order_ids' => [],
            'cards' => [],
        ], is_array($settings) ? $settings : []);
    }
}
