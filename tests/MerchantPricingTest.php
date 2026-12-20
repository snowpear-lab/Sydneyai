<?php

// 离线验证批量代理价规则，不连接真实数据库或外部服务。
namespace App\Model {
    final class Commodity
    {
        public int $id = 1;
        public float $price = 10.0;
        public float $user_price = 8.0;
        public string $merchant_prices = '';

        public function __construct(private array $attributes = ['owner' => 0])
        {
        }

        public function getAttributes(): array
        {
            return $this->attributes;
        }

        public function memberPrice(): float
        {
            return $this->user_price > 0 ? $this->user_price : $this->price;
        }

        public static function query(): object
        {
            return new class {
                public function find(int $id, array $columns = []): ?object
                {
                    return null;
                }
            };
        }
    }

    final class Business
    {
        public static function get(): ?self
        {
            return null;
        }
    }

    final class BusinessLevel
    {
        public static function query(): object
        {
            return new class {
                public function whereKey(int $id): self
                {
                    return $this;
                }

                public function exists(): bool
                {
                    return false;
                }
            };
        }
    }

    final class User
    {
        public ?int $business_level = null;
    }
}

namespace App\Util {
    final class Context
    {
        public static function get(string $key): mixed
        {
            return null;
        }
    }

    final class Client
    {
        public static function getDomain(): string
        {
            return '';
        }
    }
}

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';
    require dirname(__DIR__) . '/app/Util/MerchantPricing.php';

    use App\Model\Commodity;
    use App\Model\User;
    use App\Util\MerchantPricing;

    function checkMerchantPricing(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $commodity = new Commodity(['owner' => 0]);
    checkMerchantPricing(!MerchantPricing::usesMemberPrice($commodity, 4), '4 件仍应使用零售价');
    checkMerchantPricing(MerchantPricing::usesMemberPrice($commodity, 5), '5 件应切换代理价');
    checkMerchantPricing((float)MerchantPricing::basePrice($commodity, 4) === 10.0, '4 件零售价不正确');
    checkMerchantPricing((float)MerchantPricing::basePrice($commodity, 5) === 8.0, '5 件默认代理价不正确');
    checkMerchantPricing(MerchantPricing::memberPriceHint($commodity) === '代理价5件起', '批量代理价提示不正确');

    $agent = new User();
    $agent->business_level = 7;
    $commodity->merchant_prices = json_encode(['7' => '6.50'], JSON_THROW_ON_ERROR);
    checkMerchantPricing((float)MerchantPricing::basePrice($commodity, 5, $agent) === 6.5, '指定代理等级价格不正确');
    checkMerchantPricing(MerchantPricing::usesMemberPrice(new Commodity(['owner' => 99]), 5), '自有商品未遵守批量门槛');
    $disabled = new Commodity(['owner' => 0, 'bulk_agent_price_enabled' => 0]);
    checkMerchantPricing(!MerchantPricing::bulkAgentPriceEnabled($disabled), '商品开关关闭状态不正确');
    checkMerchantPricing(!MerchantPricing::usesMemberPrice($disabled, 5), '关闭开关后不应触发5件代理价');
    checkMerchantPricing((float)MerchantPricing::basePrice($disabled, 5) === 10.0, '关闭开关后不应使用代理价');

    echo "Merchant pricing bulk threshold checks passed.\n";
}
