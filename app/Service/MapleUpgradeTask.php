<?php
declare(strict_types=1);

namespace App\Service;

use Kernel\Exception\JSONException;

/** 历史任务只接受与已存编号匹配的状态，不保留上游结果正文。 */
final class MapleUpgradeTask
{
    public static function read(array $response, string $expectedId): array
    {
        $data = $response['data'] ?? $response;
        $job = $data['job'] ?? $data['task'] ?? $data;
        if (!is_array($job)) {
            throw new JSONException('卡台未返回有效的任务结果');
        }
        $id = $job['id'] ?? $job['jobId'] ?? $job['taskId'] ?? null;
        if ((!is_string($id) && !is_int($id)) || (string)$id !== $expectedId) {
            throw new JSONException('卡台返回的任务编号不一致');
        }
        $status = $job['status'] ?? $job['state'] ?? 'queued';
        $status = is_string($status) ? strtolower($status) : '';
        if (!in_array($status, ['queued', 'running', 'pending_verify', 'failed', 'cancelled', 'succeeded'], true)) {
            throw new JSONException('卡台任务状态无法确认，请稍后重试');
        }
        return ['id' => $expectedId, 'status' => $status];
    }
}
