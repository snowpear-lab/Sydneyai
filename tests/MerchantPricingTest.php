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
    // 一级代理的实际 ID 可以不为 1，历史价格中也可能保留已删除的等级。
    (new ReflectionProperty(MerchantPricing::class, 'displayLevels'))->setValue(null, [
        (object)['id' => 6], (object)['id' => 7],
    ]);
    $commodity->merchant_prices = json_encode(['1' => '2.00', '6' => '7.50', '7' => '6.50'], JSON_THROW_ON_ERROR);
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 4) === 10.0, '未满5件误用等级价');
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 5) === 7.5, '游客满5件未使用一级代理价');
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 6, new User()) === 7.5, '普通用户超过5件未使用一级代理价');
    checkMerchantPricing(MerchantPricing::displayPrices($commodity)[0]['price'] === '7.50', '展示与结算等级不一致');
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 4, $agent) === 10.0, '主站代理未满5件误用等级价');
    checkMerchantPricing((float)MerchantPricing::basePrice($commodity, 5, $agent) === 6.5, '指定代理等级价格不正确');
    $agent->business_level = 1;
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 5, $agent) === 7.5, '误用已删除的等级价');
    $spec = ['category' => ['A' => 20], 'category_agent' => ['A' => [1 => 2, 6 => 14]], 'category_wholesale' => ['A' => [5 => 18]]];
    MerchantPricing::applyCategoryAgentPrice($commodity, $spec, 4, 'A');
    checkMerchantPricing($spec['category']['A'] === 20 && isset($spec['category_wholesale']['A']), '未满5件改写规格价');
    MerchantPricing::applyCategoryAgentPrice($commodity, $spec, 5, 'A');
    checkMerchantPricing($spec['category']['A'] === 14 && !isset($spec['category_wholesale']['A']), '满5件未按规格代理价结算');
    $commodity->merchant_prices = '{"7":"6.50"}';
    checkMerchantPricing(MerchantPricing::basePrice($commodity, 5) === 8.0, '缺少一级代理价时应回退默认价格');
    checkMerchantPricing(MerchantPricing::memberPriceHint(new Commodity(['owner' => 0, 'maximum' => 1])) === '', '限购1件不应显示满5件提示');
    checkMerchantPricing(MerchantPricing::usesMemberPrice(new Commodity(['owner' => 99]), 5), '自有商品未遵守批量门槛');
    $disabled = new Commodity(['owner' => 0, 'bulk_agent_price_enabled' => 0]);
    $disabled->merchant_prices = '{"6":"7.50"}';
    checkMerchantPricing(!MerchantPricing::bulkAgentPriceEnabled($disabled), '商品开关关闭状态不正确');
    checkMerchantPricing(!MerchantPricing::usesMemberPrice($disabled, 5), '关闭开关后不应触发5件代理价');
    checkMerchantPricing((float)MerchantPricing::basePrice($disabled, 5) === 10.0, '关闭开关后不应使用代理价');
    checkMerchantPricing(MerchantPricing::memberPriceHint($disabled) === '', '关闭开关后不应展示满5件提示');

    echo "Merchant pricing bulk threshold checks passed.\n";
}
