<?php
declare(strict_types=1);

namespace App\Service;

use Kernel\Exception\JSONException;

/** 检测、报价和付款后的升级共用任务协议。轮询只接受服务端保存的任务编号。 */
final class MapleUpgradeTask
{
    public static function read(array $response, ?string $expectedId = null, bool $delivery = false): array
    {
        $data = $response['data'] ?? $response;
        $job = $data['job'] ?? $data['task'] ?? $data;
        if (!is_array($job)) {
            throw new JSONException('卡台未返回有效的任务结果');
        }
        $id = $job['id'] ?? $job['jobId'] ?? $job['taskId'] ?? null;
        if ($id !== null && ((!is_string($id) && !is_int($id)) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', (string)$id))) {
            throw new JSONException('卡台返回的任务编号无效');
        }
        if ($expectedId !== null && $id !== null && (string)$id !== $expectedId) {
            throw new JSONException('卡台返回的任务编号不一致');
        }
        $id = $id === null ? $expectedId : (string)$id;
        $status = $job['status'] ?? $job['state'] ?? null;
        if ($status === null && $id !== null) {
            $status = 'queued';
        }
        if (!$delivery && $status === null && $expectedId === null && !isset($data['job']) && !isset($data['task'])) {
            // 同步的账号或报价响应仍须在对应的字段校验通过后才能使用。
            return ['id' => null, 'status' => 'direct', 'result' => $job];
        }
        $status = is_string($status) ? strtolower($status) : '';
        if (in_array($status, ['failed', 'cancelled'], true)) {
            if ($delivery) {
                return ['id' => $id, 'status' => $status, 'result' => null];
            }
            throw new JSONException('卡台任务失败或已取消，请核对订阅状态');
        }
        if ($status === 'succeeded') {
            $result = $job['result'] ?? $job;
            if (!is_array($result)) {
                throw new JSONException('卡台未返回有效的任务结果');
            }
            return compact('id', 'status', 'result');
        }
        if ($id === null || !in_array($status, ['queued', 'running', 'pending_verify'], true)) {
            throw new JSONException('卡台任务状态无法确认，请稍后重试');
        }
        return ['id' => $id, 'status' => $status, 'result' => null];
    }
}
