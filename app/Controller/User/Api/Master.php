<?php
declare (strict_types=1);

namespace App\Controller\User\Api;

use App\Controller\Base\API\User;
use App\Entity\Query\Get;
use App\Entity\Query\Save;
use App\Interceptor\Store;
use App\Interceptor\UserSession;
use App\Interceptor\Waf;
use App\Model\Business;
use App\Model\Category;
use App\Model\Commodity;
use App\Model\PriceTemplate;
use App\Model\UserCategory;
use App\Model\UserCommodity;
use App\Service\MapleUpgrade;
use App\Service\Query;
use App\Util\MerchantPricing;
use App\Util\Schema;
use App\Util\Throttle;
use Illuminate\Database\Eloquent\Builder;
use Kernel\Annotation\Inject;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;
use Kernel\Waf\Filter;
use Illuminate\Database\Capsule\Manager as DB;

//Master 是分站主(转售主站商品)配置售价/展示的接口，此前漏了店铺门禁：任何登录用户都能写
//user_commodity/user_category 并触发 setCommodityAll* 全表遍历写。补 Store（=已开通店铺，与
//Business::saveConfig 的 businessValidation 同口径；不用 Business 是因它还要 supplier，会误伤分站主）。
#[Interceptor([Waf::class, UserSession::class, Store::class], Interceptor::TYPE_API)]
class Master extends User
{
    #[Inject]
    private Query $query;

    #[Inject]
    private \App\Service\Order $order;

    /**
     * 获取主站分类
     * @return array
     */
    public function category(): array
    {
        \App\Util\Schema::ensureSubstationPremiumRules();
        $map = [];
        $map['equal-status'] = 1;
        $map['equal-owner'] = 0;
        //不过滤 hide：隐藏分类只是对游客不可见，配好会员等级后分站的会员照样能看到，分站主必须能配置它(#922)
        $get = new Get(\App\Model\Category::class);
        //树形表格靠 pid 拼父子关系，必须一次返回全部；分页会把父分类不在同一页的子分类整行丢掉(#922)
        $get->setWhere($map);
        $get->setOrderBy('sort', 'asc');
        $get->setColumn('id', 'icon', 'name', 'pid', 'sort');
        $data = $this->query->get($get);

        $ids = array_map('intval', array_column($data['list'], 'id'));
        $userCategories = UserCategory::query()->where("user_id", $this->getUser()->id)->get()->keyBy("category_id");

        foreach ($data['list'] as &$item) {
            //上级不在列表里(被停用)的分类按顶级渲染，否则前端 treegrid 找不到父节点会把它丢掉
            if ($item['pid'] !== null && !in_array((int)$item['pid'], $ids, true)) {
                $item['pid'] = null;
            }
            $item['user_category'] = $userCategories->get((int)$item['id'])?->toArray();
        }

        return $this->json(data: $data);
    }

    /**
     * @throws JSONException
     */
    public function setCategory(): array
    {
        $map = $this->request->post(flags: Filter::NORMAL);
        $userId = $this->getUser()->id;
        $id = (int)($map['id'] ?? 0);
        $categoryId = (int)($map['category_id'] ?? 0);

        //分站主自定义分类名会展示给其分站访客：入库前走 HTMLPurifier 净化（同 setCommodity）。
        if (isset($map['name']) && is_string($map['name']) && trim($map['name']) !== '') {
            $map['name'] = \App\Util\RichHtml::sanitize($map['name'], false);
        }

        if ($id != 0) {
            if (!UserCategory::query()->where("user_id", $userId)->find($id)) {
                throw new JSONException("设置错误，请刷新网页");
            }
        } else {
            //首次设置时还没有 user_category 记录：确认是主站分类后按 (user_id, category_id) 复用已有记录，没有才新建(#922)
            if ($categoryId <= 0 || !\App\Model\Category::query()->where("owner", 0)->where("id", $categoryId)->exists()) {
                throw new JSONException("分类不存在，请刷新网页");
            }
            $id = (int)(UserCategory::query()->where("user_id", $userId)->where("category_id", $categoryId)->value("id") ?? 0);
        }

        //分类加价规则（#975）：0 = 沿用全店默认；只作用于直接归属这个分类、且没单独设置加价的商品
        $fields = ['name', 'status'];
        if (array_key_exists('premium', $map)) {
            \App\Util\Schema::ensureSubstationPremiumRules();
            $map = array_merge($map, $this->normalizePremiumRule($map));
            $map['rounding'] = $this->premiumRounding($map['rounding'] ?? UserCommodity::ROUNDING_NONE);
            $fields[] = 'premium';
            $fields[] = 'premium_type';
            $fields[] = 'premium_fixed';
            $fields[] = 'rounding';
        }

        $save = new Save(UserCategory::class);
        $save->setId($id);
        $save->setMap($map, $fields);
        if ($id == 0) {
            //白名单会把 user_id/category_id 一起滤掉，新建记录必须强制写入，否则 NOT NULL 列让 INSERT 直接报错(#922)
            $save->addForceMap("user_id", $userId);
            $save->addForceMap("category_id", $categoryId);
        }
        $save = $this->query->save($save);

        if (!$save) {
            throw new JSONException("保存失败");
        }
        return $this->json(200, '（＾∀＾）配置已生效');
    }

    /**
     * @return array
     */
    public function setCategoryStatus(): array
    {
        $id = (int)$_POST['id'];
        $categoryId = (int)$_POST['category_id'];
        $userId = $this->getUser()->id;

        if ($id == 0 || !($userCategory = UserCategory::query()->where("user_id", $userId)->find($id))) {
            //按 (user_id, category_id) 复用已有记录，避免 id=0 但记录已存在时 new+save 撞唯一键→500
            $userCategory = UserCategory::query()->where("user_id", $userId)->where("category_id", $categoryId)->first();
            if (!$userCategory) {
                $userCategory = new UserCategory();
                $userCategory->user_id = $userId;
                $userCategory->category_id = $categoryId;
                $userCategory->status = 0;
                $userCategory->save();
                return $this->json(200, "已生效");
            }
        }

        $userCategory->status = $userCategory->status == 0 ? 1 : 0;
        $userCategory->save();
        return $this->json(200, "已生效");
    }

    /**
     * @return array
     */
    public function setCategoryAllStatus(): array
    {
        //全表遍历写：限流防止被反复调用堆大 user_category 表 / 压 DB（写放大 DoS）
        if (Throttle::tooMany("master:bulk:" . $this->getUser()->id, 20, 60)) {
            throw new JSONException("操作过于频繁，请稍后再试");
        }
        $status = (int)$_POST['status'] == 0 ? 0 : 1;
        $category = \App\Model\Category::query()->where("owner", 0)->where("status", 1)->get();

        $userId = $this->getUser()->id;
        foreach ($category as $item) {
            $userCategory = UserCategory::query()->where("user_id", $userId)->where("category_id", $item['id'])->first();
            if (!$userCategory) {
                $userCategory = new UserCategory();
                $userCategory->category_id = $item['id'];
                $userCategory->user_id = $userId;
            }
            $userCategory->status = $status;
            $userCategory->save();
        }
        return $this->json(200, "已生效");
    }

    /** 默认对齐主站公开清单。单独选择分类时保留会员专属分类的管理入口（#922）。 */
    private function listedCommodities(Builder $query, int $categoryId): Builder
    {
        Schema::ensureCommodityControl();
        $categories = Category::query()->select('id')->where('owner', 0)->where('status', 1);
        if ($categoryId) {
            $categories->whereKey($categoryId);
        } else {
            $categories->where('hide', 0);
        }
        return $query->where('owner', 0)->where('status', 1)->where('hide', 0)
            ->where('ban', 0)->where('substation_disable', 0)
            ->whereIn('category_id', $categories);
    }

    public function commodity(): array
    {
        $user = $this->getUser();
        $categoryId = (int)($this->request->post('category_id') ?? 0);
        $get = new Get(Commodity::class);
        $get->setPaginate((int)$this->request->post("page"), (int)$this->request->post("limit"));
        $get->setOrderBy('sort', 'asc');
        $get->addOrderBy('id', 'asc');
        $page = $this->query->get($get, function (Builder $query) use ($categoryId) {
            $this->listedCommodities($query, $categoryId)->select([
                'id', 'name', 'cover', 'price', 'user_price', 'merchant_prices', 'sort', 'category_id',
                'owner', 'config', 'shared_id', 'shared_code'
            ]);
            MapleUpgrade::selectStorefrontMarker($query);
            return $query;
        }, Query::RESULT_TYPE_RAW);
        $items = $page->getCollection();
        $items->filter(static fn(Commodity $item) => str_starts_with((string)$item->shared_code, MapleUpgrade::PREFIX))
            ->load('shared:id,type');
        $business = Business::query()->where('user_id', $user->id)->first();
        $rules = $business ? UserCommodity::rulesOf($business) : ['shop' => null, 'category' => []];
        $overrides = UserCommodity::query()->where('user_id', $user->id)
            ->whereIn('commodity_id', $items->modelKeys())->get()->keyBy('commodity_id');
        $list = [];
        foreach ($items as $commodity) {
            // 只返回展示字段，规格配置、货源信息和其他等级的拿货价留在服务端。
            $item = $commodity->only(['id', 'name', 'cover', 'price', 'sort', 'category_id']);
            $override = $overrides->get($commodity->id);
            $custom = $override?->toArray() ?? [];
            if ($custom) {
                $type = (int)($custom['premium_type'] ?? UserCommodity::TYPE_PERCENT) === UserCommodity::TYPE_FIXED
                    ? UserCommodity::TYPE_FIXED
                    : UserCommodity::TYPE_PERCENT;
                $custom['premium'] = $type === UserCommodity::TYPE_FIXED
                    ? (float)($custom['premium_fixed'] ?? 0)
                    : (float)($custom['premium'] ?? 0);
            }
            $item['user_commodity'] = $custom ?: null;
            $item['premium_rule'] = UserCommodity::pick($rules, 0, (int)$commodity->category_id, $override);
            $item['user_price'] = MerchantPricing::priceForUser($commodity, $user);
            $item['marked_price'] = null;
            $item['price_from'] = false;
            if (!MapleUpgrade::marked($commodity)) {
                try {
                    [$base, $highest] = $this->order->listingPrice($commodity, 1, merchant: $user);
                    $item['user_price'] = (float)$base;
                    $markup = UserCommodity::fromRule($item['premium_rule']);
                    $item['marked_price'] = $markup?->markup($base) ?? $base;
                    $item['price_from'] = $base !== $highest && $item['marked_price'] !== ($markup?->markup($highest) ?? $highest);
                } catch (\Throwable $e) {
                    // 单件商品配置异常时保留该行，不能用错误的报价代替实际售价。
                    \Kernel\Util\Log::inst()->error("商品[{$commodity->id}]分站预览价计算失败：" . $e->getMessage());
                }
            }
            $list[] = $item;
        }

        return $this->json(data: ['list' => $list, 'total' => $page->total()]);
    }


    /**
     * @throws JSONException
     */
    public function setCommodity(): array
    {
        $map = $this->request->post(flags: Filter::NORMAL);
        $userId = $this->getUser()->id;
        $id = (int)($map['id'] ?? 0);
        $commodityId = (int)($map['commodity_id'] ?? 0);

        //分站主(owner!=0 的商户)自定义的商品名/详情会展示给其分站访客：入库前走 HTMLPurifier 净化，
        //保留安全 DIY 样式、剥掉 XSS 向量。站长自营内容走后台 admin 控制器、不经此处。
        foreach (['name', 'description'] as $richField) {
            if (isset($map[$richField]) && is_string($map[$richField]) && trim($map[$richField]) !== '') {
                $map[$richField] = \App\Util\RichHtml::sanitize($map[$richField], false);
            }
        }

        if ($id != 0) {
            if (!UserCommodity::query()->where("user_id", $userId)->find($id)) {
                throw new JSONException("设置错误，请刷新网页");
            }
        } else {
            //首次设置时还没有 user_commodity 记录：确认是主站商品后按 (user_id, commodity_id) 复用已有记录，没有才新建(#922)
            if ($commodityId <= 0 || !\App\Model\Commodity::query()->where("owner", 0)->where("id", $commodityId)->exists()) {
                throw new JSONException("商品不存在，请刷新网页");
            }
            $id = (int)(UserCommodity::query()->where("user_id", $userId)->where("commodity_id", $commodityId)->value("id") ?? 0);
        }

        if (array_key_exists('premium', $map)) {
            \App\Util\Schema::ensureSubstationPremiumRules();
            $map = array_merge($map, $this->normalizePremiumRule($map));
        }

        if (isset($map['rounding'])) {
            $map['rounding'] = (int)$map['rounding'];
            if (!in_array($map['rounding'], [UserCommodity::ROUNDING_NONE, UserCommodity::ROUNDING_ROUND, UserCommodity::ROUNDING_CEIL], true)) {
                throw new JSONException("价格取整方式不正确");
            }
        }

        $save = new Save(UserCommodity::class);
        $save->setId($id);
        //description 走的是普通 post()，WAF 已经用 HTMLPurifier 过滤过一遍，
        //分站主是普通用户不是管理员，这里刻意不像后台那样取 unsafePost 原文(#805)
        $save->setMap($map, ['name', 'description', 'premium', 'premium_type', 'premium_fixed', 'status', 'rounding']);
        if ($id == 0) {
            //白名单会把 user_id/commodity_id 一起滤掉，新建记录必须强制写入，否则 NOT NULL 列让 INSERT 直接报错(#922)
            $save->addForceMap("user_id", $userId);
            $save->addForceMap("commodity_id", $commodityId);
        }

        $save = $this->query->save($save);
        if (!$save) {
            throw new JSONException("保存失败");
        }
        return $this->json(200, '（＾∀＾）配置已生效');
    }

    /**
     * @return array
     */
    public function setCommodityStatus(): array
    {
        $id = (int)$_POST['id'];
        $commodityId = (int)$_POST['commodity_id'];
        $userId = $this->getUser()->id;

        if ($id == 0 || !($userCommodity = UserCommodity::query()->where("user_id", $userId)->find($id))) {
            //按 (user_id, commodity_id) 复用已有记录：id=0 但该商品已配置过时，盲目 new+save 会撞唯一键→500
            $userCommodity = UserCommodity::query()->where("user_id", $userId)->where("commodity_id", $commodityId)->first();
            if (!$userCommodity) {
                $userCommodity = new UserCommodity();
                $userCommodity->user_id = $userId;
                $userCommodity->commodity_id = $commodityId;
                $userCommodity->status = 0;
                $userCommodity->save();
                return $this->json(200, "已生效");
            }
        }

        $userCommodity->status = $userCommodity->status == 0 ? 1 : 0;
        $userCommodity->save();
        return $this->json(200, "已生效");
    }


    /**
     * @return array
     */
    public function setCommodityAllStatus(): array
    {
        //全表遍历写：限流防止被反复调用堆大 user_commodity 表 / 压 DB（写放大 DoS）
        if (Throttle::tooMany("master:bulk:" . $this->getUser()->id, 20, 60)) {
            throw new JSONException("操作过于频繁，请稍后再试");
        }
        $status = (int)$_POST['status'] == 0 ? 0 : 1;
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $commodity = $this->listedCommodities(Commodity::query(), $categoryId)->get(['id']);

        $userId = $this->getUser()->id;
        foreach ($commodity as $item) {
            $userCommodity = UserCommodity::query()->where("user_id", $userId)->where("commodity_id", $item['id'])->first();
            if (!$userCommodity) {
                $userCommodity = new UserCommodity();
                $userCommodity->commodity_id = $item['id'];
                $userCommodity->user_id = $userId;
            }
            $userCommodity->status = $status;
            $userCommodity->save();
        }

        return $this->json(200, "已生效");
    }

    /**
     * @return array
     * @throws JSONException
     */
    public function setCommodityAllPremium(): array
    {
        //全表批量写：限流防止被反复调用压 DB（写放大 DoS）
        if (Throttle::tooMany("master:bulk:" . $this->getUser()->id, 20, 60)) {
            throw new JSONException("操作过于频繁，请稍后再试");
        }
        \App\Util\Schema::ensureSubstationPremiumRules();
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $rule = $this->normalizePremiumRule($_POST);
        $rounding = $this->premiumRounding($_POST['rounding'] ?? UserCommodity::ROUNDING_NONE);
        //旧版页面不带 override：保持原来「范围内的商品统一改成这个加价」的效果
        $override = !array_key_exists('override', $_POST) || (string)$_POST['override'] === '1';
        $userId = $this->getUser()->id;

        $business = Business::query()->where('user_id', $userId)->first();
        if (!$business) {
            throw new JSONException("无权限");
        }
        if ($categoryId !== 0 && !\App\Model\Category::query()->where("owner", 0)->where("id", $categoryId)->exists()) {
            throw new JSONException("分类不存在，请刷新网页");
        }

        //#975 以前是给「当下已有」的每件商品写一条加价，之后新上架的商品不加价；现在存成规则：
        //不选分类 = 全店默认，选了分类 = 分类规则，新商品自动套用。覆盖 = 清掉范围内商品各自的加价，让规则统一生效
        DB::transaction(function () use ($business, $categoryId, $rule, $rounding, $override, $userId): void {
            if ($categoryId === 0) {
                $business->premium = $rule['premium'];
                $business->premium_type = $rule['premium_type'];
                $business->premium_fixed = $rule['premium_fixed'];
                $business->premium_rounding = $rounding;
                $business->save();
                if ($override) {
                    UserCommodity::query()->where("user_id", $userId)->update(['premium' => 0, 'premium_fixed' => 0, 'premium_type' => PriceTemplate::TYPE_PERCENT, 'rounding' => 0]);
                    UserCategory::query()->where("user_id", $userId)->update(['premium' => 0, 'premium_fixed' => 0, 'premium_type' => PriceTemplate::TYPE_PERCENT, 'rounding' => 0]);
                }
                return;
            }

            $userCategory = UserCategory::query()->where("user_id", $userId)->where("category_id", $categoryId)->first();
            if (!$userCategory) {
                $userCategory = new UserCategory();
                $userCategory->user_id = $userId;
                $userCategory->category_id = $categoryId;
                //user_category.status 默认 0=隐藏：只为存加价规则新建的记录必须显式置为显示，否则设个加价分类就被藏了
                $userCategory->status = 1;
            }
            $userCategory->premium = $rule['premium'];
            $userCategory->premium_type = $rule['premium_type'];
            $userCategory->premium_fixed = $rule['premium_fixed'];
            $userCategory->rounding = $rounding;
            $userCategory->save();

            if ($override) {
                UserCommodity::query()
                    ->where("user_id", $userId)
                    ->whereIn("commodity_id", \App\Model\Commodity::query()->where("owner", 0)->where("category_id", $categoryId)->pluck("id")->all())
                    ->update(['premium' => 0, 'premium_fixed' => 0, 'premium_type' => PriceTemplate::TYPE_PERCENT, 'rounding' => 0]);
            }
        });

        return $this->json(200, "加价规则已保存，之后新上架的商品也会自动加价");
    }

    /**
     * 全店默认加价（批量加价弹窗回填用）
     * @return array
     */
    public function premiumRule(): array
    {
        \App\Util\Schema::ensureSubstationPremiumRules();
        $business = Business::query()->where('user_id', $this->getUser()->id)->first();
        $type = (int)($business?->premium_type ?? PriceTemplate::TYPE_PERCENT) === PriceTemplate::TYPE_FIXED
            ? PriceTemplate::TYPE_FIXED
            : PriceTemplate::TYPE_PERCENT;
        return $this->json(data: [
            'premium' => $type === PriceTemplate::TYPE_FIXED
                ? (float)($business?->premium_fixed ?? 0)
                : (int)($business?->premium ?? 0),
            'premium_type' => $type,
            'premium_fixed' => $type === PriceTemplate::TYPE_FIXED
                ? (float)($business?->premium_fixed ?? 0)
                : 0.0,
            'rounding' => (int)($business?->premium_rounding ?? 0),
        ]);
    }

    /** @return array{premium:int|float, premium_type:int, premium_fixed:float} */
    private function normalizePremiumRule(array $map): array
    {
        if (isset($map['premium_type']) && (!is_scalar($map['premium_type']) || !in_array((string)$map['premium_type'], ['0', '1'], true))) {
            throw new JSONException("加价方式不正确");
        }
        $type = (int)($map['premium_type'] ?? PriceTemplate::TYPE_PERCENT) === PriceTemplate::TYPE_FIXED
            ? PriceTemplate::TYPE_FIXED
            : PriceTemplate::TYPE_PERCENT;
        $raw = $map['premium'] ?? 0;
        if ($raw === '' || $raw === null) {
            $raw = 0;
        }
        if (!is_scalar($raw) || !is_numeric((string)$raw) || !is_finite((float)$raw) || (float)$raw < 0) {
            throw new JSONException($type === PriceTemplate::TYPE_FIXED ? "固定加价金额必须是不小于 0 的数字" : "加价百分比必须是数字");
        }
        if ($type === PriceTemplate::TYPE_PERCENT) {
            $premium = $this->premiumPercent($raw);
            return ['premium' => $premium, 'premium_type' => PriceTemplate::TYPE_PERCENT, 'premium_fixed' => 0.0];
        }
        $fixed = round((float)$raw, 2);
        if ($fixed > 99999999.99) {
            throw new JSONException("固定加价金额不能超过 99999999.99");
        }
        return ['premium' => 0, 'premium_type' => PriceTemplate::TYPE_FIXED, 'premium_fixed' => $fixed];
    }

    /** @throws JSONException */
    private function premiumPercent(mixed $value): int
    {
        if ($value === '' || $value === null) {
            return 0;
        }
        if (!is_scalar($value) || !preg_match('/^\d{1,6}$/', trim((string)$value))) {
            throw new JSONException("加价百分比只能填写 0–100000 的整数");
        }
        $premium = (int)trim((string)$value);
        if ($premium > 100000) {
            throw new JSONException("加价百分比只能填写 0–100000 的整数");
        }
        return $premium;
    }

    /** @throws JSONException */
    private function premiumRounding(mixed $value): int
    {
        $rounding = is_scalar($value) ? (int)$value : -1;
        if (!in_array($rounding, [UserCommodity::ROUNDING_NONE, UserCommodity::ROUNDING_ROUND, UserCommodity::ROUNDING_CEIL], true)) {
            throw new JSONException("价格取整方式不正确");
        }
        return $rounding;
    }


}
