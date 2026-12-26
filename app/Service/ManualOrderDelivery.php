<?php
declare(strict_types=1);

namespace App\Service;

use App\Consts\Hook;
use App\Model\Commodity;
use App\Model\Order;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

final class ManualOrderDelivery
{
    public static function deliver(int $id, string $secret, bool $overwriteConfirmed = false, ?callable $authorize = null): bool
    {
        $normalized = trim($secret);
        if ($normalized === '' || $normalized === '0') {
            throw new JSONException('请填写有效的发货内容，不能仅为空白或“0”');
        }

        [$order, $overwrote, $changed] = DB::transaction(static function () use ($id, $secret, $overwriteConfirmed, $authorize): array {
            $order = Order::query()->where('id', $id)->lockForUpdate()->first();
            if (!$order) {
                throw new JSONException('订单不存在，请刷新后重试');
            }
            if ((int)$order->status !== 1) {
                throw new JSONException('仅已支付订单可以手动发货');
            }
            if (($order->maple_cdk_target || $order->maple_upgrade_target) && (int)$order->refund_status !== Order::REFUND_NONE) {
                throw new JSONException('该兑换或升级订单已退款，不能发货');
            }

            $commodity = Commodity::query()->where('id', (int)$order->commodity_id)->lockForUpdate()->first();
            if (!$commodity) {
                throw new JSONException('订单对应商品不存在，无法手动发货');
            }
            if ((int)$commodity->delivery_way !== 1
                && (int)$commodity->shared_id < 1
                && trim((string)$order->shared_error) === '') {
                throw new JSONException('该订单不是手动发货商品，不能修改发货内容');
            }

            $delivered = (int)$order->delivery_status === 1;
            if ($authorize !== null) {
                $authorize($order, $commodity);
                if ($delivered && !$overwriteConfirmed) {
                    return [$order, false, false];
                }
            }
            $overwrote = $delivered || ($authorize === null && trim((string)$order->secret) !== '');
            if ($overwrote && !$overwriteConfirmed) {
                throw new JSONException('此订单已有发货记录，请明确确认覆盖后重试');
            }

            $order->secret = $secret;
            $order->delivery_status = 1;
            $order->recordSupplySource($commodity, true);
            if ((int)$commodity->shared_id > 0 || trim((string)$order->shared_error) !== '') {
                $order->shared_error = null;
            }
            if (!$order->save()) {
                throw new JSONException('发货失败，请重试');
            }
            return [$order, $overwrote, true];
        });

        if ($changed) {
            try {
                hook(Hook::ORDER_MANUAL_DELIVERY_AFTER, $order, $overwrote);
            } catch (\Throwable) {
            }
        }
        return $changed;
    }
}
