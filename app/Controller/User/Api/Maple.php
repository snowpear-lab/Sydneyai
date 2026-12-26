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
use Kernel\Annotation\Inject;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;
use Kernel\Waf\Filter;

#[Interceptor([Waf::class, UserVisitor::class], Interceptor::TYPE_API)]
class Maple extends User
{
    #[Inject]
    private \App\Service\Order $order;

    /** 只向当前买家返回报价状态、地区、套餐和应付金额。 */
    public function upgradeQuote(): array
    {
        $poll = isset($_POST['maple_quote_token']);
        $commodity = $this->product();
        if (Throttle::tooMany('maple:quote:' . (int)$poll . ':' . Client::getAddress(), $poll ? 60 : 6, 60)) {
            throw new JSONException('查询过于频繁，请稍后重试');
        }
        $input = $_POST;
        if (!$poll) {
            // 框架会转义 $_POST 里的引号。会话 JSON 取原始值，提交前再校验格式，不输出到页面。
            $input['secret_payload'] = $this->request->unsafePost('secret_payload');
        }
        return $this->json(data: MapleUpgradeQuote::query($commodity, $this->owner(), $input));
    }

    /** 已付款但没有提交成功的订单，重新授权后继续，不再收款。 */
    public function upgradeResume(): array
    {
        $commodity = $this->product();
        $tradeNo = is_string($_POST['trade_no'] ?? null) ? $_POST['trade_no'] : '';
        // 与查单密码同口径限流，防止枚举订单和密码。
        if (Throttle::tooMany('maple:resume:ip:' . Client::getAddress(), 20, 600)
            || Throttle::tooMany('maple:resume:no:' . hash('sha256', $tradeNo), 10, 600)) {
            throw new JSONException('请求过于频繁，请稍后再试');
        }
        $map = $_POST;
        // 与下单时同一条取参管线，保证查询密码能对上。
        $map['password'] = $this->request->post('password', flags: Filter::NORMAL);
        $order = $this->order->resumeUpgrade($commodity, $this->owner(), $map);
        return $this->json(data: [
            'tradeNo' => $order->trade_no, 'secret' => (string)$order->secret,
            'resumable' => MapleUpgrade::resumable($order),
        ]);
    }

    private function owner(): int
    {
        return (int)($this->getUser()?->id ?? 0);
    }

    private function product(): Commodity
    {
        header('Cache-Control: no-store');
        $id = is_scalar($_POST['item_id'] ?? null) ? (int)$_POST['item_id'] : 0;
        if ($id < 1 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            throw new JSONException('请从商品页查询升级报价');
        }
        $commodity = Commodity::with('shared')->find($id);
        $business = Business::get();
        if (!$commodity || ($business && !$business->sells($commodity)) || !MapleUpgrade::available($commodity, $this->owner())) {
            throw new JSONException(MapleUpgrade::UNAVAILABLE);
        }
        if (!$this->owner() && (Config::get('force_login') == 1 || $commodity->only_user == 1 || $commodity->purchase_count > 0)) {
            throw new JSONException('请登录后查询升级报价');
        }
        return $commodity;
    }
}
