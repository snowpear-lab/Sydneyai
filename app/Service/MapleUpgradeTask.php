<?php
declare(strict_types=1);

namespace App\Service;

use Kernel\Exception\JSONException;
use Kernel\Util\Log;

/** 检测、报价和付款后的升级共用任务协议。轮询只接受服务端保存的任务编号。 */
final class MapleUpgradeTask
{
    private const ACTIVE = ['queued', 'running', 'pending_verify'];

    /** 查询已受理的升级任务，不保留上游结果正文。 */
    public static function read(array $response, string $expectedId): array
    {
        $job = self::job($response);
        if (self::id($job) !== $expectedId) {
            throw new JSONException('卡台返回的任务编号不一致');
        }
        return ['id' => $expectedId, 'status' => self::status($job, true)];
    }

    /** 升级提交后的回执。没有任务编号时结果不明，不能当作失败重提。 */
    public static function accepted(array $response): array
    {
        $job = self::job($response);
        $id = self::id($job);
        if ($id === null) {
            throw new JSONException('卡台未返回升级任务编号');
        }
        return ['id' => $id, 'status' => self::status($job, true)];
    }

    /**
     * 免费的账号检测和报价。可能立即返回结果，也可能返回任务编号供轮询。
     * @return array{id:?string,result:?array}
     */
    public static function lookup(array $response, ?string $expectedId = null): array
    {
        $data = $response['data'] ?? $response;
        $job = self::job($response);
        $id = self::id($job);
        if ($expectedId !== null && $id !== $expectedId) {
            throw new JSONException('卡台返回的任务编号不一致');
        }
        if ($expectedId === null && !isset($data['job']) && !isset($data['task']) && !isset($job['status']) && !isset($job['state'])
            && $id === null) {
            // 同步响应仍须通过账号或报价的字段校验才能使用。
            return ['id' => null, 'result' => $job];
        }
        // 只读查询没有扣款风险，兼容步骤里使用的 success 等完成标记。
        if (in_array($job['status'] ?? null, ['success', 'completed'], true)) {
            $job['status'] = 'succeeded';
        }
        $status = self::status($job, $id !== null);
        if (in_array($status, ['failed', 'cancelled'], true)) {
            $code = is_string($job['errorCode'] ?? null) ? $job['errorCode'] : '';
            if (preg_match('/401|oauth|session|token/i', $code)) {
                throw new JSONException('账号会话已失效，请重新登录 ChatGPT，复制最新的全部内容后再检测');
            }
            $reason = self::reason($job['message'] ?? null);
            self::log('failed', $reason, ['type' => $job['type'] ?? null, 'errorCode' => $code]);
            throw new JSONException('卡台查询失败' . ($reason === '' ? '，请稍后重新检测，或联系商家' : '：' . $reason));
        }
        if ($status === 'succeeded') {
            $result = $job['result'] ?? $job;
            if (!is_array($result)) {
                throw new JSONException('卡台未返回有效的任务结果');
            }
            return ['id' => $id, 'result' => $result];
        }
        if ($id === null) {
            throw new JSONException('卡台未返回任务编号，请重新查询');
        }
        return ['id' => $id, 'result' => null];
    }

    /** 卡台的失败说明可以帮助买家处理，去掉邮箱、编号和链接后再使用。 */
    private static function reason(mixed $message): string
    {
        $text = is_string($message) ? trim(strip_tags($message)) : '';
        $text = preg_replace(['~https?://\S+~i', '/\S+@\S+/u', '/[A-Za-z0-9_.-]{24,}/'], '***', $text);
        return mb_substr((string)$text, 0, 120);
    }

    public static function log(string $stage, string $reason, array $fields): void
    {
        try {
            Log::inst()->write(json_encode(['stage' => $stage, 'reason' => $reason, 'fields' => self::shape($fields)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'maple-upgrade');
        } catch (\Throwable) {
            // 日志不可写不影响买家查询。
        }
    }

    /** 联调用的字段结构。只保留套餐、地区、金额类字段的值，其余只记类型，不含账号和授权。 */
    public static function shape(mixed $value, string $key = '', int $depth = 0): mixed
    {
        if (is_array($value)) {
            if ($depth > 5) {
                return 'array';
            }
            $result = [];
            foreach (array_slice($value, 0, 40, true) as $name => $item) {
                $name = is_int($name) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/D', $name) ? $name : '?';
                $result[$name] = self::shape($item, (string)$name, $depth + 1);
            }
            return $result;
        }
        $public = preg_match('/plan|country|currency|amount|price|status|region|tier|platform|upgradePath|errorCode|^type$|Eligible$|hasActive/i', $key)
            && (is_int($value) || is_float($value) || is_bool($value)
                || (is_string($value) && preg_match('/^[A-Za-z0-9_. :-]{1,48}$/D', $value)));
        return $public ? $value : get_debug_type($value);
    }

    private static function job(array $response): array
    {
        $data = $response['data'] ?? $response;
        $job = is_array($data) ? ($data['job'] ?? $data['task'] ?? $data) : null;
        if (!is_array($job)) {
            throw new JSONException('卡台未返回有效的任务结果');
        }
        return $job;
    }

    private static function id(array $job): ?string
    {
        $id = $job['id'] ?? $job['jobId'] ?? $job['taskId'] ?? null;
        if ($id === null) {
            return null;
        }
        if ((!is_string($id) && !is_int($id)) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', (string)$id)) {
            throw new JSONException('卡台返回的任务编号无效');
        }
        return (string)$id;
    }

    private static function status(array $job, bool $queued): string
    {
        $status = $job['status'] ?? $job['state'] ?? ($queued ? 'queued' : null);
        $status = is_string($status) ? strtolower($status) : '';
        if (!in_array($status, [...self::ACTIVE, 'failed', 'cancelled', 'succeeded'], true)) {
            throw new JSONException('卡台任务状态无法确认，请稍后重试');
        }
        return $status;
    }
}
