<?php
declare(strict_types=1);

namespace App\Controller\Shared;

use App\Model\Shared;
use App\Service\Order;
use Kernel\Annotation\Inject;
use Kernel\Context\Interface\Request;

/** 接收 Dujiao Next API 的订单交付回调。 */
class Callback
{
    #[Inject]
    private Request $request;

    #[Inject]
    private Order $order;

    public function index(): string
    {
        $raw = $this->request->raw();
        if ((string)$this->request->header('DujiaoNextNonce') !== '') {
            return $this->ccai($raw);
        }
        $apiKey = (string)$this->request->header('DujiaoNextApiKey');
        $timestamp = (string)$this->request->header('DujiaoNextTimestamp');
        $signature = (string)$this->request->header('DujiaoNextSignature');
        if ($raw === '' || !preg_match('/^\d+$/D', $timestamp) || abs(time() - (int)$timestamp) > 60 || $apiKey === '' || $signature === '') {
            return $this->response(false, 401);
        }

        $shared = Shared::query()->where('type', \App\Service\Bind\Shared::TYPE_DUJIAO_NEXT)
            ->where('app_id', $apiKey)->get();
        $matched = null;
        $expectedMessage = "POST\n/api/v1/upstream/callback\n{$timestamp}\n" . md5($raw);
        foreach ($shared as $candidate) {
            $expected = hash_hmac('sha256', $expectedMessage, (string)$candidate->app_key);
            if (hash_equals($expected, $signature)) {
                $matched = $candidate;
                break;
            }
        }
        if (!$matched) {
            return $this->response(false, 401);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload) || !isset($payload['downstream_order_no'])) {
            return $this->response(false, 400);
        }
        $status = (string)($payload['status'] ?? '');
        $fulfillment = $payload['fulfillment'] ?? null;
        if (!is_array($fulfillment) || !is_string($fulfillment['payload'] ?? null) || trim($fulfillment['payload']) === '') {
            return $this->response(true);
        }

        $order = \App\Model\Order::query()->where('trade_no', trim((string)$payload['downstream_order_no']))
            ->where('status', 1)->first();
        if (!$order || !$order->commodity || (int)$order->commodity->shared_id !== (int)$matched->id) {
            return $this->response(false, 404);
        }
        try {
            $this->order->completeSharedDelivery($order, $fulfillment['payload'], (string)($payload['order_id'] ?? ''));
        } catch (\Throwable) {
            return $this->response(false, 500);
        }
        return $this->response(true);
    }

    private function ccai(string $raw): string
    {
        $key = (string)$this->request->header('DujiaoNextApiKey');
        $timestamp = (string)$this->request->header('DujiaoNextTimestamp');
        $nonce = (string)$this->request->header('DujiaoNextNonce');
        $signature = (string)$this->request->header('DujiaoNextSignature');
        $target = (string)($_SERVER['REQUEST_URI'] ?? '');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $raw === '' || $target === ''
            || !preg_match('/^\d+$/D', $timestamp) || abs(time() - (int)$timestamp) > 60
            || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $nonce)
            || !preg_match('/^[a-f0-9]{64}$/D', $signature) || $key === '') {
            return $this->response(false, 401);
        }
        $message = implode("\n", ['v1.1', 'POST', $target, $timestamp, $nonce, hash('sha256', $raw)]);
        $matched = null;
        foreach (Shared::query()->where('type', \App\Service\Bind\Shared::TYPE_CCAI)->where('app_id', $key)->get() as $candidate) {
            if (hash_equals(hash_hmac('sha256', $message, (string)$candidate->app_key), $signature)) {
                $matched = $candidate;
                break;
            }
        }
        if (!$matched) return $this->response(false, 401);
        $payload = json_decode($raw, true);
        if (!is_array($payload) || ($payload['timestamp'] ?? null) !== (int)$timestamp
            || !is_string($payload['downstream_order_no'] ?? null)
            || !ctype_digit((string)($payload['order_id'] ?? '')) || (int)$payload['order_id'] < 1) {
            return $this->response(false, 400);
        }
        $purchase = \App\Service\CcaiPurchase::find($payload['downstream_order_no']);
        if (!$purchase || (int)$purchase->shared_id !== (int)$matched->id
            || ($purchase->remote_id !== null && (string)$purchase->remote_id !== (string)$payload['order_id'])) {
            return $this->response(false, 404);
        }
        try {
            $event = \App\Service\CcaiPurchase::recordCallback((int)$matched->id, $nonce, $raw);
            if ($event->processed) return $this->response(true);
            if (!\App\Service\CcaiPurchase::rememberRemoteId($payload['downstream_order_no'], (string)$payload['order_id'])) {
                return $this->response(false, 409);
            }
            $order = \App\Model\Order::query()->where('trade_no', $payload['downstream_order_no'])->where('status', 1)->first();
            if (!$order || !$order->commodity || (int)$order->commodity->shared_id !== (int)$matched->id) {
                return $this->response(false, 503);
            }
            $fulfillment = $payload['fulfillment'] ?? null;
            if (is_array($fulfillment) && ($fulfillment['status'] ?? '') === 'delivered'
                && in_array((string)($payload['status'] ?? ''), ['paid', 'fulfilling', 'delivered', 'completed'], true)
                && is_string($fulfillment['payload'] ?? null) && trim($fulfillment['payload']) !== '') {
                $this->order->completeSharedDelivery($order, $fulfillment['payload'], (string)$payload['order_id']);
            }
            \App\Service\CcaiPurchase::callbackProcessed((int)$event->id);
        } catch (\Throwable) {
            return $this->response(false, 503);
        }
        return $this->response(true);
    }

    private function response(bool $ok, int $status = 200): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        return json_encode(['ok' => $ok], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
