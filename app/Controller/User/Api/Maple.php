<?php
declare(strict_types=1);

namespace App\Controller\User\Api;

use App\Controller\Base\API\User;
use App\Interceptor\Business;
use App\Interceptor\UserVisitor;
use App\Interceptor\Waf;
use App\Model\Commodity;
use App\Service\MapleCardRequest;
use App\Service\MaplePass;
use App\Service\MapleUpgrade;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor([Waf::class, UserVisitor::class, Business::class], Interceptor::TYPE_API)]
class Maple extends User
{
    /** 查询升级所需金额。只返回脱敏结果，不保存客户会话。 */
    public function upgradeQuote(): array
    {
        $id = is_scalar($_POST['item_id'] ?? null) ? (int)$_POST['item_id'] : 0;
        $session = $_POST['authSessionJson'] ?? null;
        $target = $_POST['targetPlan'] ?? null;
        if ($id < 1 || !is_string($session) || !is_string($target)) {
            throw new JSONException('请填写商品和已授权账号会话');
        }
        $commodity = Commodity::with('shared')->whereKey($id)->first();
        if (!$commodity || !MapleUpgrade::isProduct($commodity)) {
            throw new JSONException('该商品不是 MaplePass 会员升级商品');
        }
        $config = MapleUpgrade::config($commodity);
        if ($config['targetPlan'] !== $target) {
            throw new JSONException('升级目标与商品不匹配，请刷新商品后重试');
        }
        [, , $payload] = MapleCardRequest::build('quote', [
            'targetPlan' => $target, 'authSessionJson' => $session,
        ]);
        $result = MaplePass::forStore($commodity->shared)->card('quote', [
            'targetPlan' => $target, 'authSessionJson' => $session,
        ]);
        return $this->json(data: MaplePass::forStore($commodity->shared)->displayResult($result, $payload));
    }
}
