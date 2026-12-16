<?php
declare(strict_types=1);

namespace App\Controller\Shared;

use App\Service\FeishuOrder;
use Kernel\Annotation\Inject;
use Kernel\Context\Interface\Request;
use Kernel\Exception\JSONException;

final class Feishu
{
    #[Inject]
    private Request $request;

    public function callback(): string
    {
        if ($this->request->method() !== 'POST') {
            return $this->response(['error' => 'Method not allowed'], 405);
        }

        $settings = FeishuOrder::settings();
        $payload = FeishuOrder::decodeCallback(
            $settings,
            $this->request->raw(),
            (string)$this->request->header('XLarkRequestTimestamp'),
            (string)$this->request->header('XLarkRequestNonce'),
            (string)$this->request->header('XLarkSignature')
        );
        if ($payload === null) {
            return $this->response(['error' => 'Authentication failed'], 401);
        }
        if (($payload['type'] ?? null) === 'url_verification' && is_string($payload['challenge'] ?? null)) {
            return $this->response(['challenge' => $payload['challenge']]);
        }
        $header = $payload['header'] ?? null;
        if (!is_array($header) || ($header['app_id'] ?? null) !== $settings['app_id'] || !is_array($payload['event'] ?? null)) {
            return $this->response(['error' => 'Unexpected callback'], 403);
        }

        if (($header['event_type'] ?? null) === 'im.message.receive_v1') {
            if ($settings['enabled']) {
                try {
                    FeishuOrder::replyToMessage($settings, $payload['event']);
                } catch (\Throwable) {
                    FeishuOrder::log('处理飞书订单查询消息失败');
                }
            }
            return $this->response(['code' => 0]);
        }

        if (($header['event_type'] ?? null) !== 'card.action.trigger') {
            return $this->response(['error' => 'Unexpected callback'], 403);
        }

        try {
            if (!$settings['enabled']) {
                throw new JSONException('飞书发货已停用，请到网站后台处理');
            }
            return $this->response(FeishuOrder::confirm($settings, $payload['event']));
        } catch (JSONException $exception) {
            return $this->response(['toast' => ['type' => 'error', 'content' => $exception->getMessage()]]);
        } catch (\Throwable) {
            FeishuOrder::log('处理飞书发货回调失败');
            return $this->response(['toast' => ['type' => 'error', 'content' => '发货处理失败，请重试或到网站后台处理']]);
        }
    }

    private function response(array $payload, int $status = 200): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
