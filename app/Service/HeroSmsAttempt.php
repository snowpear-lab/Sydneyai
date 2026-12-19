<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Order;
use App\Util\Schema;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

final class HeroSmsAttempt
{
    public static function claim(int $orderId, string $service, int $country, string $maxPrice): bool
    {
        if ($orderId < 1 || !preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $service)
            || $country < 0 || !preg_match('/^(?:0|[1-9]\d{0,8})(?:\.\d{1,6})?$/D', $maxPrice)
            || (float)$maxPrice <= 0) {
            throw new JSONException('号码订单参数不正确');
        }
        Schema::ensureHeroSmsAttemptTable();
        return DB::transaction(static function () use ($orderId, $service, $country, $maxPrice): bool {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if (!$order || (int)$order->status !== 1 || (int)$order->delivery_status === 1
                || (int)$order->card_num !== 1 || (int)$order->refund_status !== 0) {
                throw new JSONException('订单状态不允许购买号码');
            }
            $commodity = $order->commodity;
            if (!$commodity || (int)($commodity->shared?->type ?? -1) !== \App\Service\Bind\Shared::TYPE_HERO_SMS) {
                throw new JSONException('该订单不是号码服务订单');
            }
            if (!hash_equals((string)$commodity->shared_code, $service)
                || !preg_match('/(?:^| )(\d+)$/D', (string)$order->race, $match)
                || (int)$match[1] !== $country) {
                throw new JSONException('号码服务或国家与订单不一致');
            }
            $factor = \App\Util\SharedCurrency::factor($commodity->shared);
            $budget = sprintf('%.6F', (float)$order->rent);
            if (bccomp($budget, '0', 6) <= 0
                || bccomp(bcmul($maxPrice, $factor, 6), $budget, 6) > 0) {
                throw new JSONException('号码最高成本超过订单预算');
            }
            if (DB::table('hero_sms_attempt')->where('order_id', $orderId)->exists()) {
                return false;
            }
            $time = date('Y-m-d H:i:s');
            DB::table('hero_sms_attempt')->insert([
                'order_id' => $orderId,
                'service' => $service,
                'country' => $country,
                'max_price' => $maxPrice,
                'state' => 'submitted',
                'created_at' => $time,
                'updated_at' => $time,
            ]);
            return true;
        });
    }

    public static function recordNumber(int $orderId, string $activationId, string $phone): void
    {
        self::assertOutsideTransaction();
        if ($orderId < 1 || !preg_match('/^\d{1,32}$/D', $activationId)
            || !preg_match('/^\+?\d{5,20}$/D', $phone)) {
            throw new JSONException('上游号码结果不正确');
        }
        $count = DB::table('hero_sms_attempt')
            ->where('order_id', $orderId)
            ->where('state', 'submitted')
            ->update([
                'state' => 'purchased',
                'activation_id' => $activationId,
                'phone' => $phone,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        if ($count !== 1) {
            throw new JSONException('号码订单状态异常，请人工核对');
        }
    }

    public static function recordFailure(int $orderId, bool $definitelyRejected): void
    {
        self::assertOutsideTransaction();
        $count = DB::table('hero_sms_attempt')
            ->where('order_id', $orderId)
            ->where('state', 'submitted')
            ->update([
                'state' => $definitelyRejected ? 'rejected' : 'uncertain',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        if ($count !== 1) {
            throw new JSONException('号码订单状态异常，请人工核对');
        }
    }

    private static function assertOutsideTransaction(): void
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new JSONException('号码订单操作不能嵌套在交易中');
        }
    }
}
