<?php
declare(strict_types=1);

namespace App\Controller\User\Api;

use App\Controller\Base\API\User;
use App\Interceptor\UserVisitor;
use App\Interceptor\Waf;
use App\Model\Business;
use App\Model\Commodity;
use App\Model\Config;
use App\Service\MapleUpgrade;
use App\Service\MapleUpgradeQuote;
use App\Util\Client;
use App\Util\Throttle;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor([Waf::class, UserVisitor::class], Interceptor::TYPE_API)]
class Maple extends User
{
    /** 只向当前买家返回报价状态、地区、套餐和应付金额。 */
    public function upgradeQuote(): array
    {
        $id = is_scalar($_POST['item_id'] ?? null) ? (int)$_POST['item_id'] : 0;
        if ($id < 1 || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            throw new JSONException('请从商品页查询升级报价');
        }
        $poll = isset($_POST['maple_quote_token']);
        if (Throttle::tooMany('maple:quote:' . (int)$poll . ':' . Client::getAddress(), $poll ? 60 : 6, 60)) {
            throw new JSONException('查询过于频繁，请稍后重试');
        }
        $commodity = Commodity::with('shared')->whereKey($id)->first();
        $business = Business::get();
        if (!$commodity || (int)$commodity->status !== 1 || !MapleUpgrade::isProduct($commodity)
            || ($business && !$business->sells($commodity))) {
            throw new JSONException('该升级商品暂不可用');
        }
        $owner = (int)($this->getUser()?->id ?? 0);
        if (!$owner && (Config::get('force_login') == 1 || $commodity->only_user == 1 || $commodity->purchase_count > 0)) {
            throw new JSONException('请登录后查询升级报价');
        }
        return $this->json(data: MapleUpgradeQuote::query($commodity, $owner, $_POST));
    }
}
