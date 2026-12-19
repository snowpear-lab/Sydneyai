<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Order;
use App\Util\SharedCurrency;
use App\Util\SharedTradeFailure;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

final class HeroSmsFulfillment
{
    public static function run(int $orderId, ?HeroSms $client = null): string
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new JSONException('号码交付不能在付款事务中执行');
        }
        $order = Order::query()->find($orderId);
        if (!$order || (int)$order->status !== 1 || (int)$order->refund_status !== 0) {
            throw new JSONException('号码订单不存在或未支付');
        }
        if ((int)$order->delivery_status === 1) {
            return (string)$order->secret;
        }
        $commodity = $order->commodity;
        $shared = $commodity?->shared;
        if (!$shared || (int)$shared->type !== \App\Service\Bind\Shared::TYPE_HERO_SMS
            || !preg_match('/(?:^| )(\d+)$/D', (string)$order->race, $match)) {
            throw new JSONException('号码订单的货源或国家无效');
        }
        $service = (string)$commodity->shared_code;
        $country = (int)$match[1];
        $factor = SharedCurrency::factor($shared);
        if (bccomp($factor, '0', 6) <= 0) {
            throw new JSONException('号码订单汇率无效');
        }
        $maxPrice = bcdiv(sprintf('%.6F', (float)$order->rent), $factor, 6);
        if (HeroSmsAttempt::claim($orderId, $service, $country, $maxPrice)) {
            try {
                $number = ($client ?? new HeroSms((string)$shared->app_key))->buy($service, $country, $maxPrice);
            } catch (SharedTradeFailure $exception) {
                HeroSmsAttempt::recordFailure($orderId, $exception->kind() === SharedTradeFailure::REJECTED);
                throw $exception;
            } catch (\Throwable $exception) {
                HeroSmsAttempt::recordFailure($orderId, false);
                throw new JSONException('号码订单结果待人工确认');
            }
            HeroSmsAttempt::recordNumber($orderId, (string)$number['activationId'], (string)$number['phoneNumber']);
        }
        return DB::transaction(static function () use ($orderId): string {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            $attempt = DB::table('hero_sms_attempt')->where('order_id', $orderId)->lockForUpdate()->first();
            if (!$order || (int)$order->status !== 1 || (int)$order->refund_status !== 0) {
                throw new JSONException('号码订单状态已改变，请联系商家');
            }
            if ((int)$order->delivery_status === 1) {
                return (string)$order->secret;
            }
            if (!$attempt || $attempt->state !== 'purchased' || !is_string($attempt->phone)) {
                throw new JSONException('号码订单结果待人工确认');
            }
            $order->secret = '号码：' . $attempt->phone;
            $order->delivery_status = 1;
            $order->shared_error = null;
            if (!$order->save()) {
                throw new JSONException('号码交付保存失败，请稍后查询');
            }
            return (string)$order->secret;
        });
    }
}
