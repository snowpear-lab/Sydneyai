<?php
declare(strict_types=1);

namespace App\Controller\User\Api;

use App\Controller\Base\API\User;
use App\Interceptor\UserVisitor;
use App\Interceptor\Waf;
use App\Service\MapleUpgrade;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor([Waf::class, UserVisitor::class], Interceptor::TYPE_API)]
class Maple extends User
{
    /** 兼容旧页面。卡台尚无单笔授权入口，不能接收、缓存或转发买家登录信息。 */
    public function upgradeQuote(): array
    {
        header('Cache-Control: no-store');
        throw new JSONException(MapleUpgrade::UNAVAILABLE);
    }
}
