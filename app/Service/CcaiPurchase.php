<?php
declare(strict_types=1);

namespace App\Service;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Kernel\Exception\JSONException;

final class CcaiPurchase
{
    private static function connection(): \Illuminate\Database\Connection
    {
        static $connection = null;
        if ($connection === null) {
            $factory = new \Illuminate\Database\Connectors\ConnectionFactory(new \Illuminate\Container\Container());
            $connection = $factory->make(DB::connection()->getConfig(), 'ccai_purchase');
        }
        return $connection;
    }

    private static function initialize(): void
    {
        $schema = self::connection()->getSchemaBuilder();
        foreach (['ccai_purchase', 'ccai_callback'] as $name) {
            if ($schema->hasTable($name)) continue;
            try {
                $schema->create($name, static function (Blueprint $table) use ($name): void {
                    $table->bigIncrements('id');
                    if ($name === 'ccai_purchase') {
                        $table->string('local_order', 64)->unique();
                        $table->unsignedInteger('shared_id');
                        $table->longText('request_context');
                        $table->string('remote_id', 64)->nullable();
                        $table->string('state', 20);
                    } else {
                        $table->unsignedInteger('shared_id');
                        $table->string('nonce', 128);
                        $table->string('body_hash', 64);
                        $table->longText('body');
                        $table->boolean('processed')->default(false);
                        $table->unique(['shared_id', 'nonce']);
                    }
                    $table->dateTime('created_at');
                    $table->dateTime('updated_at');
                });
            } catch (\Throwable $exception) {
                if (!$schema->hasTable($name)) throw $exception;
            }
        }
    }

    public static function claim(string $localOrder, int $sharedId, array $payload): void
    {
        self::initialize();
        if ($localOrder === '' || strlen($localOrder) > 64 || $sharedId < 1) throw new JSONException('采购订单信息不正确');
        $now = date('Y-m-d H:i:s');
        try {
            self::connection()->table('ccai_purchase')->insert([
                'local_order' => $localOrder,
                'shared_id' => $sharedId,
                'request_context' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'state' => 'submitted',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Illuminate\Database\QueryException $exception) {
            if (!self::find($localOrder)) throw $exception;
            throw new \App\Util\SharedTradeFailure('该订单已有采购记录，请重新取货', \App\Util\SharedTradeFailure::UNCERTAIN, 'CCAI 采购记录已存在');
        }
    }

    public static function find(string $localOrder): ?object
    {
        self::initialize();
        return self::connection()->table('ccai_purchase')->where('local_order', $localOrder)->first();
    }

    public static function update(string $localOrder, array $values): void
    {
        self::initialize();
        $values['updated_at'] = date('Y-m-d H:i:s');
        self::connection()->table('ccai_purchase')->where('local_order', $localOrder)->update($values);
    }

    public static function rememberRemoteId(string $localOrder, string $remoteId): bool
    {
        self::initialize();
        self::connection()->table('ccai_purchase')->where('local_order', $localOrder)
            ->whereNull('remote_id')->update(['remote_id' => $remoteId, 'updated_at' => date('Y-m-d H:i:s')]);
        $purchase = self::find($localOrder);
        return $purchase !== null && (string)$purchase->remote_id === $remoteId;
    }

    public static function recordCallback(int $sharedId, string $nonce, string $body): object
    {
        self::initialize();
        $table = self::connection()->table('ccai_callback');
        $hash = hash('sha256', $body);
        $now = date('Y-m-d H:i:s');
        try {
            $table->insert(['shared_id' => $sharedId, 'nonce' => $nonce, 'body_hash' => $hash, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]);
        } catch (\Illuminate\Database\QueryException $exception) {
            $existing = self::connection()->table('ccai_callback')->where('shared_id', $sharedId)->where('nonce', $nonce)->first();
            if (!$existing || !hash_equals($existing->body_hash, $hash)) throw $exception;
            return $existing;
        }
        return self::connection()->table('ccai_callback')->where('shared_id', $sharedId)->where('nonce', $nonce)->first();
    }

    public static function callbackProcessed(int $id): void
    {
        self::connection()->table('ccai_callback')->where('id', $id)->update(['processed' => true, 'updated_at' => date('Y-m-d H:i:s')]);
    }
}
