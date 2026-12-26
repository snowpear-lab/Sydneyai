<?php
declare(strict_types=1);

namespace App\Service;

use Kernel\Exception\JSONException;

/** 卡台动作只映射到文档里的固定接口，不允许从浏览器传 URL 或任意上游参数。 */
final class MapleCardRequest
{
    public const MAX_CDK_BATCH = 1000;

    /** @return array{0:string,1:string,2:?array} */
    public static function build(string $action, array $input): array
    {
        return match ($action) {
            'config' => ['GET', '/upgrades/config', null],
            'accountCheck' => ['POST', '/upgrades/account-check', self::session($input)],
            'quote' => ['POST', '/upgrades/quote', self::session($input) + self::quote($input)],
            'upgrade' => ['POST', '/upgrades', self::upgrade($input)],
            'task' => ['GET', '/upgrades/' . self::jobKind($input) . self::id($input, 'taskId'), null],
            'cancel' => ['POST', '/upgrades/' . self::id($input, 'taskId') . '/cancel', null],
            'subscriptionCancel' => ['POST', '/upgrades/subscription-cancel', self::session($input) + ['confirm' => true]],
            'subscriptionRenew' => ['POST', '/upgrades/subscription-renew', self::session($input) + self::payment($input, false)],
            'invoice' => ['GET', '/upgrades/' . self::id($input, 'taskId') . '/invoice', null],
            'cardProducts' => ['GET', '/cards/products', null],
            'wallet' => ['GET', '/cards/wallet', null],
            'ledger' => ['GET', '/cards/wallet/ledger?' . self::ledger($input), null],
            'open' => ['POST', '/cards/open', self::opening($input)],
            'batchOpen' => ['POST', '/cards/batch-open', self::opening($input) + ['quantity' => self::quantity($input, 20)]],
            'recharge' => ['POST', '/cards/' . self::id($input, 'cardId') . '/recharge', [
                'amountUsd' => self::amount($input['amountUsd'] ?? null),
                'idempotencyKey' => self::id($input, 'idempotencyKey'),
            ]],
            'transactions' => ['GET', '/cards/' . self::id($input, 'cardId') . '/transactions', null],
            'cdks' => ['GET', '/cdks', null],
            'createCdks' => ['POST', '/cdks', self::plan($input) + ['quantity' => self::quantity($input, self::MAX_CDK_BATCH)]],
            'voidCdk' => ['POST', '/cdks/void', ['code' => self::code($input['code'] ?? null)]],
            default => throw new JSONException('不支持的 MaplePass 操作'),
        };
    }

    public static function code(mixed $code): string
    {
        if (!is_string($code) || !preg_match('/^MPC-[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D', $code) || strlen($code) > 128) {
            throw new JSONException('自助兑换卡密格式异常');
        }
        return $code;
    }

    public static function plan(array $input): array
    {
        $id = self::id($input, 'planId');
        if (strcasecmp($id, MapleUpgrade::PLAN_ID) === 0) {
            throw new JSONException('会员升级只能由已付款订单提交，暂未开放自动发码或手动直接提交');
        }
        return ['planId' => $id, 'checkoutCountry' => self::country($input['checkoutCountry'] ?? null)];
    }

    public static function country(mixed $country): string
    {
        if (!is_string($country) || !preg_match('/^[a-zA-Z]{2}$/D', $country)) {
            throw new JSONException('结算国家请填两位国家代码');
        }
        return strtoupper($country);
    }

    private static function session(array $input): array
    {
        $json = $input['authSessionJson'] ?? null;
        if (!is_string($json) || strlen($json) > 131072 || !is_object($session = json_decode($json))
            || !is_string($session->accessToken ?? null) || trim($session->accessToken) === '') {
            throw new JSONException('请填写有效的已授权账号会话 JSON');
        }
        return ['authSessionJson' => $json];
    }

    private static function quote(array $input): array
    {
        $plan = $input['targetPlan'] ?? '';
        if (!in_array($plan, ['plus', 'pro5x', 'pro20x', 'promax'], true)) {
            throw new JSONException('请选择有效的目标套餐');
        }
        return ['targetPlan' => $plan];
    }

    private static function upgrade(array $input): array
    {
        return self::plan($input) + self::session($input) + self::payment($input, true) + [
            'clientOrderId' => self::id($input, 'clientOrderId'),
            'cancelAutoRenew' => self::flag($input, 'cancelAutoRenew'),
        ];
    }

    /** 仅由已付款订单在服务端调用，不开放给后台通用卡台操作。字段与对接文档的提交示例一致。 */
    public static function subscriptionUpgrade(array $input): array
    {
        return [
            'clientOrderId' => self::id($input, 'clientOrderId'),
            'planId' => MapleUpgrade::PLAN_ID,
            'checkoutCountry' => self::country($input['checkoutCountry'] ?? null),
            'cancelAutoRenew' => true,
            'deletePaymentCard' => true,
            'upgradePath' => self::id($input, 'upgradePath'),
        ] + self::payment(['paymentMode' => 'virtual'] + $input, true) + self::session($input);
    }

    private static function payment(array $input, bool $upgrade): array
    {
        $mode = $input['paymentMode'] ?? 'virtual';
        if ($upgrade && $mode === 'original_card') {
            return ['paymentMode' => $mode];
        }
        if ($mode === 'card') {
            $card = $input['card'] ?? null;
            if (!is_array($card) || !is_string($card['number'] ?? null)
                || !preg_match('/^[0-9]{12,19}$/D', $card['number'])
                || !is_string($card['cvc'] ?? null) || !preg_match('/^[0-9]{3,4}$/D', $card['cvc'])
                || !is_string($card['expMonth'] ?? null) || !preg_match('/^(0[1-9]|1[0-2])$/D', $card['expMonth'])
                || !is_string($card['expYear'] ?? null) || !preg_match('/^20[0-9]{2}$/D', $card['expYear'])
                || $card['expYear'] . $card['expMonth'] < date('Ym')) {
                throw new JSONException('请检查银行卡信息和有效期');
            }
            return ['card' => array_intersect_key($card, array_flip(['number', 'cvc', 'expMonth', 'expYear']))];
        }
        if ($mode !== 'virtual') {
            throw new JSONException('请选择有效的付款方式');
        }
        $fields = [];
        if ($upgrade) {
            $fields['autoOpenCard'] = self::flag($input, 'autoOpenCard');
            $fields['autoRechargeCard'] = self::flag($input, 'autoRechargeCard');
            if (array_key_exists('autoRechargeCapUsd', $input)) {
                $fields['autoRechargeCapUsd'] = self::amount($input['autoRechargeCapUsd']);
            }
        }
        if (($input['cardId'] ?? '') !== '' || empty($fields['autoOpenCard'])) {
            $id = self::id($input, 'cardId');
            $fields['cardId'] = ctype_digit($id) && (string)(int)$id === $id ? (int)$id : $id;
        }
        return $fields;
    }

    private static function opening(array $input): array
    {
        return [
            'productCode' => self::id($input, 'productCode'),
            'initialAmount' => self::amount($input['initialAmount'] ?? null),
            'idempotencyKey' => self::id($input, 'idempotencyKey'),
        ];
    }

    private static function ledger(array $input): string
    {
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($input['pageSize'] ?? 20, FILTER_VALIDATE_INT);
        if ($page < 1 || $size < 1 || $size > 50) {
            throw new JSONException('流水页码从 1 开始，每页最多 50 条');
        }
        $params = ['page' => $page, 'pageSize' => $size];
        foreach (['kind', 'orderId'] as $key) {
            if (($input[$key] ?? '') !== '') {
                $params[$key] = self::id($input, $key);
            }
        }
        foreach (['startAt', 'endAt'] as $key) {
            $value = $input[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $value)
                || strtotime($value) === false || date_parse($value)['warning_count']) {
                throw new JSONException('流水时间范围格式错误');
            }
            $params[$key] = $value;
        }
        if (isset($params['startAt'], $params['endAt']) && strtotime($params['startAt']) > strtotime($params['endAt'])) {
            throw new JSONException('开始时间不能晚于结束时间');
        }
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** 直充任务直接用编号查询，检测、报价和续费操作的任务各有独立地址，与卡台返回的 pollPath 一致。 */
    private static function jobKind(array $input): string
    {
        $kind = $input['kind'] ?? null;
        if ($kind === null) {
            return '';
        }
        if (!in_array($kind, ['account-check', 'quote', 'subscription-cancel', 'subscription-renew'], true)) {
            throw new JSONException('不支持的任务类型');
        }
        return $kind . '/';
    }

    private static function quantity(array $input, int $max): int
    {
        $value = $input['quantity'] ?? null;
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value) || $value < 1 || $value > $max) {
            throw new JSONException("数量必须是 1 至 {$max} 的整数");
        }
        return (int)$value;
    }

    private static function amount(mixed $value): float
    {
        if (!is_numeric($value) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$value)
            || (float)$value <= 0 || !is_finite((float)$value)) {
            throw new JSONException('美元金额必须大于零，最多两位小数');
        }
        return (float)$value;
    }

    private static function flag(array $input, string $key): bool
    {
        if (!is_bool($input[$key] ?? false)) {
            throw new JSONException('开关参数格式错误');
        }
        return $input[$key] ?? false;
    }

    private static function id(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', (string)$value)) {
            throw new JSONException("请检查 {$key} 参数");
        }
        return (string)$value;
    }
}
