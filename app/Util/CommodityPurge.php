<?php
declare(strict_types=1);

namespace App\Util;

use App\Model\Order;
use Kernel\Exception\JSONException;

/**
 * 商品的连带清理。
 *
 * 原来只长在 Admin\Api\Commodity 里（private），于是「删分类」想连商品一起删时
 * 没得复用——两处各写一套的结果必然是口径分叉。抽出来，谁删商品都走这一份。
 */
final class CommodityPurge
{
    /**
     * 调用方先在事务中锁定商品行，与下单的锁顺序一致。
     * 使用锁定读复查最新订单，覆盖预览后才下单的情况，包括未付、退款订单。
     */
    public static function assertNoOrders(array $commodityIds): void
    {
        if ($commodityIds && Order::query()->whereIn('commodity_id', $commodityIds)->lockForUpdate()->first(['id'])) {
            throw new JSONException('所选商品已有订单，本次未删除任何数据。请下架商品或停用分类。');
        }
    }

    /** 只有整批商品都没有订单时才清理关联数据。 */
    public static function cascade(array $commodityIds): void
    {
        self::assertNoOrders($commodityIds);
        if (Schema::tableExists('ticket')) {
            $ticketIds = \App\Model\Ticket::query()
                ->whereIn('commodity_id', $commodityIds)
                ->pluck('id')
                ->map(static fn($id): int => (int)$id)
                ->all();
            if ($ticketIds !== [] && \App\Util\Schema::tableExists('ticket_message')) {
                \App\Model\TicketMessage::query()->whereIn('ticket_id', $ticketIds)->delete();
            }
            \App\Model\Ticket::query()->whereIn('commodity_id', $commodityIds)->delete();
        }
        \App\Model\Card::query()->whereIn('commodity_id', $commodityIds)->delete();
        \App\Model\Coupon::query()->whereIn('commodity_id', $commodityIds)->delete();
        if (\App\Util\Schema::tableExists('user_commodity')) {
            \App\Model\UserCommodity::query()->whereIn('commodity_id', $commodityIds)->delete();
        }

        if (\App\Util\Schema::tableExists('commodity_group')) {
            self::detachFromCommodityGroups($commodityIds);
        }
    }

    /**
     * 商品分组把成员存成 JSON 数组，没有外键，只能逐个读出来重写。
     * 删的是「成员引用」不是分组本身 —— 分组里通常还挂着别的商品。
     */
    private static function detachFromCommodityGroups(array $commodityIds): void
    {
        $lookup = array_fill_keys($commodityIds, true);

        foreach (\App\Model\CommodityGroup::query()->orderBy('id')->lockForUpdate()->get() as $group) {
            $references = $group->commodity_list;
            if (!is_array($references)) {
                $references = [$references];
            }

            $kept = [];
            $changed = false;
            foreach ($references as $reference) {
                if (is_int($reference)) {
                    $referenceId = $reference;
                } elseif (is_string($reference) && ctype_digit(trim($reference))) {
                    $referenceId = (int)trim($reference);
                } else {
                    $kept[] = $reference;
                    continue;
                }
                if (isset($lookup[$referenceId])) {
                    $changed = true;
                    continue;
                }
                $kept[] = $reference;
            }

            if ($changed) {
                $group->commodity_list = array_values($kept);
                $group->save();
            }
        }
    }
}
