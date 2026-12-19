<?php
declare(strict_types=1);

namespace App\Controller\User;


use App\Controller\Base\View\User;
use App\Interceptor\UserVisitor;
use App\Interceptor\Waf;
use App\Model\BusinessLevel;
use App\Model\Config;
use Kernel\Annotation\Interceptor;

#[Interceptor([Waf::class, UserVisitor::class])]
class Business extends User
{
    /**
     * @return string
     * @throws \Kernel\Exception\ViewException|\Kernel\Exception\JSONException
     */
    public function index(): string
    {

        $user = $this->getUser();
        $businessLevel = $user?->businessLevel;
        $level = BusinessLevel::query()->orderBy("price", "asc");
        if ($businessLevel) {
            $level = $level->where("price", ">", $businessLevel->price)->where("id", "!=", $businessLevel->id);
        }
        $level = $level->get()->toArray();

        $configDomain = (array)explode(",", Config::get("domain"));
        $business = $user?->business;
        $agentPriceExamples = [];
        if (!$business) {
            \App\Util\Schema::ensureCommodityControl();
            $categoryIds = \App\Model\Category::query()
                ->where('owner', 0)
                ->where('status', 1)
                ->where('hide', 0)
                ->pluck('id');
            $commodities = \App\Model\Commodity::query()
                ->where('owner', 0)
                ->where('status', 1)
                ->where('hide', 0)
                ->where('ban', 0)
                ->where('price', '>', 0)
                ->whereIn('category_id', $categoryIds)
                ->orderBy('recommend', 'desc')
                ->orderBy('sort')
                ->orderBy('id')
                ->limit(10)
                ->get(['id', 'name', 'price', 'user_price', 'merchant_prices']);
            foreach ($commodities as $commodity) {
                $prices = \App\Util\MerchantPricing::displayPrices($commodity);
                $agentPriceExamples[] = [
                    'id' => $commodity->id,
                    'name' => $commodity->name,
                    'retail' => number_format((float)$commodity->price, 2, '.', ''),
                    'first' => $prices[0]['price'] ?? null,
                    'second' => $prices[1]['price'] ?? null,
                    'third' => $prices[2]['price'] ?? null,
                ];
            }
        }
        $cnameDcv = trim(Config::get('cname_dcv'));
        $topdomain = trim((string)($business?->topdomain ?? ''));
        $topdomainLabel = $topdomain !== '' ? explode('.', $topdomain, 2)[0] : '';

        if ($business instanceof \App\Model\Business) {
            foreach ($configDomain as $item) {
                $business->subdomain = str_replace("." . $item, "", (string)$business->subdomain);
            }
        }

        return $this->theme("我的店铺", "BUSINESS", "User/Business.html", [
            "user" => $user,
            "me" => $user?->toArray() ?? [],
            "level" => $level,
            "business" => $business,
            "agent_price_examples" => $agentPriceExamples,
            "agent_benefits" => \App\Util\AgentBenefits::values(),
            "purchase" => (int)($_GET['purchase'] ?? 0),
            "domain" => $configDomain,
            "cname_dcv" => $cnameDcv,
            "domain_verify_token" => $user ? \App\Util\BusinessDomain::ownershipToken((int)$user->id) : '',
            "cname_dcv_host" => $topdomainLabel !== '' ? '_acme-challenge.' . $topdomainLabel : '_acme-challenge.{主机名}',
            "cname_dcv_target" => $topdomain !== '' && $cnameDcv !== '' ? $topdomain . '.' . $cnameDcv : '{完整主机名}.' . $cnameDcv
        ]);
    }
}
