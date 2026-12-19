<?php
declare(strict_types=1);

namespace App\Service;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Kernel\Exception\JSONException;

final class PandaPurchase
{
    private static function connection(): \Illuminate\Database\Connection
    {
        static $connection = null;
        if ($connection === null) {
            $factory = new \Illuminate\Database\Connectors\ConnectionFactory(new \Illuminate\Container\Container());
            $connection = $factory->make(DB::connection()->getConfig(), 'panda_purchase');
        }
        return $connection;
    }

    private static function table(): \Illuminate\Database\Query\Builder
    {
        $connection = self::connection();
        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasTable('panda_purchase')) {
            try {
                $schema->create('panda_purchase', static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->string('local_order', 64)->unique();
                    $table->string('request_no', 16)->unique();
                    $table->unsignedInteger('shared_id');
                    $table->string('state', 16);
                    $table->longText('request_context')->nullable();
                    $table->string('trade_no', 128)->nullable();
                    $table->string('amount', 64)->nullable();
                    $table->longText('secret')->nullable();
                    $table->dateTime('created_at');
                    $table->dateTime('updated_at');
                });
            } catch (\Throwable $exception) {
                if (!$schema->hasTable('panda_purchase')) {
                    throw new JSONException('熊猫卡网采购记录表初始化失败');
                }
            }
        }
        if (!$schema->hasColumn('panda_purchase', 'request_context')) {
            try {
                $schema->table('panda_purchase', static function (Blueprint $table): void {
                    $table->longText('request_context')->nullable();
                });
            } catch (\Throwable $exception) {
                if (!$schema->hasColumn('panda_purchase', 'request_context')) {
                    throw new JSONException('熊猫卡网采购记录表更新失败');
                }
            }
        }
        return $connection->table('panda_purchase');
    }

    public static function claim(string $localOrder, int $sharedId, array $context): string
    {
        if ($localOrder === '' || strlen($localOrder) > 64 || $sharedId < 1) {
            throw new JSONException('采购订单信息不正确');
        }
        $requestNo = bin2hex(random_bytes(8));
        $now = date('Y-m-d H:i:s');
        try {
            self::table()->insert([
                'local_order' => $localOrder,
                'request_no' => $requestNo,
                'shared_id' => $sharedId,
                'state' => 'submitted',
                'request_context' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Illuminate\Database\QueryException $exception) {
            if (self::find($localOrder) === null) {
                throw $exception;
            }
            throw new \App\Util\SharedTradeFailure('该订单已有采购记录，请核查原订单', \App\Util\SharedTradeFailure::UNCERTAIN, '熊猫卡网采购请求已存在，请人工核查');
        }
        return $requestNo;
    }

    public static function find(string $localOrder): ?object
    {
        return self::table()->where('local_order', $localOrder)->first();
    }

    public static function update(string $localOrder, array $values): void
    {
        $values['updated_at'] = date('Y-m-d H:i:s');
        if (self::table()->where('local_order', $localOrder)->update($values) === 0 && self::find($localOrder) === null) {
            throw new JSONException('熊猫卡网采购记录保存失败，请人工核查');
        }
    }
}
