<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Base\View\Manage;
use App\Interceptor\ManageSession;
use App\Interceptor\Owner;
use Kernel\Annotation\Interceptor;

#[Interceptor([ManageSession::class, Owner::class])]
class Maple extends Manage
{
    public function index(): string
    {
        return $this->render('MaplePass 卡台', 'Shared/Maple.html');
    }
}
