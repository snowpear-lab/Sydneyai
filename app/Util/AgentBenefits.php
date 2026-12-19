<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Config;

class AgentBenefits
{
    public static function groups(): array
    {
        return [
            '弹窗公告' => [
                'agent_benefits_notice' => ['公告内容', '', 5000],
            ],
            '开通与套餐' => [
                'agent_page_open_title' => ['开通标题', '开通店铺', 100],
                'agent_page_upgrade_title' => ['升级标题', '升级店铺', 100],
                'agent_page_open_intro' => ['开通说明', '您还没有开通店铺，选择下面的套餐即可立即开通。', 1500],
                'agent_page_requirement' => ['开通条件提示', '开通最低级商户前，请先登录并在主站购买任意商品并完成支付。', 1500],
                'agent_page_upgrade_intro' => ['升级说明', '升级您的店铺，享受更多权益。', 1500],
                'agent_page_plan_title' => ['套餐区标题', '选择套餐', 100],
                'agent_page_plan_hint' => ['套餐区提示', '点击卡片选择，一次性开通、永久有效', 1500],
                'agent_page_plan_duration' => ['套餐有效期说明', '一次性开通 · 永久有效', 100],
                'agent_page_payment_hint' => ['支付说明', '使用账户余额支付，支付手续费为 0。', 1500],
            ],
            '权益介绍' => [
                'agent_page_price_title' => ['代理拿货价格标题', '代理拿货价格', 100],
                'agent_page_price_text' => ['代理拿货价格说明', '开通代理后，在主站购买主站商品时，单笔购买满 5 件可享对应代理等级的基础价格；未满 5 件不触发代理价，不设最低购买量。开通分站后，转售主站商品以对应等级的代理价为拿货基础，您可自行设置售价。规格、优惠及其他商品规则可能影响最终金额，具体以结算为准。', 1500],
                'agent_page_commission_title' => ['分站返佣标题', '分站返佣', 100],
                'agent_page_commission_text' => ['分站返佣说明', '开通分站后，您在分站售出的主站商品，将按差价返还佣金（实际成交金额 − 您的拿货价 = 您的佣金）。', 1500],
                'agent_page_domain_title' => ['独立域名标题', '独立域名', 100],
                'agent_page_domain_text' => ['独立域名说明', '开通分站后，您可绑定自己的顶级域名，无需使用系统默认分配的子域名。', 1500],
                'agent_page_supplier_title' => ['自有商品标题', '发布自有商品', 100],
                'agent_page_supplier_text' => ['自有商品说明', '仅限已开启此权限的商户等级。开启后可管理自己的商品分类、商品、卡密、优惠券和订单；未开启时仍可按分站权限转售主站商品。', 1500],
                'agent_page_fee_title' => ['交易手续费标题', '自有商品交易手续费', 100],
                'agent_page_fee_text' => ['交易手续费说明', '发布商品不收费。自有商品在主站或自己的分站售出后，平台按商品成交金额和对应等级费率收取手续费，结算时扣除；提现手续费另行计算。', 1500],
            ],
            '商品价格示例' => [
                'agent_page_examples_title' => ['价格示例标题', '代理商品价格示例', 100],
                'agent_page_examples_text' => ['价格示例说明', '展示部分主站商品的基础单价，价格随商品设置更新。主站购买满 5 件适用对应等级代理价；规格、优惠、库存及其他规则可能影响最终成交，请以商品详情和结算为准。', 1500],
            ],
            '预备代理群' => [
                'agent_page_qq_title' => ['群卡片标题', '更多代理权益，加入预备代理群了解', 100],
                'agent_page_qq_label' => ['群号标签', 'QQ 群号', 100],
                'agent_page_qq_number' => ['QQ群号（留空隐藏群卡片）', '1136307604', 12],
            ],
        ];
    }

    public static function fields(): array
    {
        $fields = [];
        foreach (self::groups() as $group) {
            $fields += $group;
        }
        return $fields;
    }

    public static function values(): array
    {
        $config = Config::list();
        $values = [];
        foreach (self::fields() as $key => $field) {
            $values[$key] = array_key_exists($key, $config) ? (string)$config[$key] : $field[1];
        }
        return $values;
    }
}
