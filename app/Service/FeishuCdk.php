<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Order;
use App\Model\Shared as Store;
use App\Service\Bind\Shared as Protocol;
use App\Util\Http;
use App\Util\Schema;
use App\Util\SharedTradeFailure;
use App\Util\Throttle;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Exception\JSONException;

/** 飞书只接受已授权群操作员的指令。卡片和回调都不携带可兑换的明文。 */
final class FeishuCdk
{
    public const USAGE = "按订单查：查CDK 订单号或订单ID\n按完整卡密查：查卡密 完整卡密，或直接发 MPC- 开头的兑换码\n作废一张：作废CDK 订单号 第2张（单张可省略序号）\n建议用订单号，避免在群里公开卡密。";
    private const PAGE_SIZE = 10;
    private const STATES = ['UNUSED' => '未使用', 'USED' => '已使用', 'VOIDED' => '已作废'];

    /** null 表示其他消息，空数组表示指令不完整。先于普通查单解析，避免将卡密中的数字当成订单号。 */
    public static function command(string $text, bool $mentioned = false): ?array
    {
        // 单发兑换码与「查卡密」只标识卡密，不能把其中的数字交给查单。
        if (preg_match('/^(?:查(?:询)?[\s:：]*)?(MPC-\S*)$/iuD', $text, $raw)) {
            $text = '查卡密 ' . $raw[1];
        } elseif (preg_match('/^(查(?:询)?[\s:：]+)?((?=[A-Z0-9_.-]*\d)(?=[A-Z0-9_.-]*[A-Z])[A-Z0-9][A-Z0-9_.-]{3,127})$/iuD', $text, $raw)
            && ($mentioned || $raw[1] !== '') && !preg_match('/^(?:query|status)\d+$/iD', $raw[2])) {
            $text = '查卡密 ' . $raw[2];
        }
        if (!preg_match('/^(作废\s*(?:CDK|卡密)|(?:CDK|卡密)\s*作废|(?:查(?:询)?\s*)?(?:CDK|卡密)(?:\s*状态)?(?:\s*查询)?)(?=$|[\s:：#\d]|MPC-|订单)[\s:：#]*(.*)$/iuD', $text, $parts)) {
            return null;
        }
        $void = str_contains($parts[1], '作废');
        if (!preg_match('/^(?:订单(?:号|ID)?[\s:：#]*)?([a-z0-9][a-z0-9_.-]{0,127})(?:\s+第?\s*([1-9]\d{0,3})\s*(张|页)?)?$/iuD', $parts[2], $match)) {
            return [];
        }
        $candidate = $match[1];
        $byCode = !ctype_digit($candidate) || (str_contains($parts[1], '卡密') && !str_starts_with($parts[2], '订单'));
        $page = ($match[3] ?? '') === '页';
        if (($page && $void) || (isset($match[2]) && $byCode)
            || (!$byCode && !preg_match('/^(?:\d{1,10}|\d{18})$/D', $candidate))) {
            return [];
        }
        if (stripos($candidate, 'MPC-') === 0) {
            $candidate = strtoupper($candidate);
            try {
                MapleCardRequest::code($candidate);
            } catch (JSONException) {
                return [];
            }
        }
        return [
            'void' => $void, 'candidate' => $candidate, 'byCode' => $byCode,
            'position' => $page ? 0 : (int)($match[2] ?? 0),
            'page' => $page ? (int)$match[2] : 1,
        ];
    }

    /** @return array{string,string,string,?array} 标题、正文、颜色和可选的确认按钮参数 */
    public static function query(array $settings, string $operator, string $messageId, array $command): array
    {
        if (!$command) {
            return ['CDK 操作帮助', self::USAGE, 'blue', null];
        }
        try {
            self::limit($settings['chat_id']);
            [$order, $store, $codes, $inventory] = self::resolve($command['candidate'], $command['byCode']);
            $lines = $order ? [
                "订单号：{$order->trade_no}（ID {$order->id}）", "商品：{$order->commodity->name}（共 {$order->card_num} 张）",
                '订单状态：' . ((int)$order->refund_status === Order::REFUND_DONE ? '已退款'
                    : ((int)$order->delivery_status === 1 ? '已发货，未退款' : '待发货，未退款')),
                ...FeishuOrder::financialLines($order),
            ] : [];
            if ($inventory !== null) {
                $lines[] = '本站卡库：' . match ($inventory) {
                    0 => '待售', 1 => '已售', 2 => '已锁定', default => '库存状态未知',
                };
            }
            if ($command['position'] > 0) {
                $position = $command['position'];
                if (!isset($codes[$position])) {
                    throw new JSONException('这笔订单共 ' . count($codes) . ' 张，请核对序号。');
                }
                $codes = [$position => $codes[$position]];
            }
            try {
                $live = self::live($store);
            } catch (JSONException $e) {
                $lines[] = 'CDK 状态：' . $e->getMessage();
                return ['暂时无法查询 CDK 状态', implode("\n", $lines), 'orange', null];
            }
            if (!$order) {
                if (!isset($live[strtoupper($command['candidate'])])) {
                    $lines[] = 'MaplePass 卡台未找到这张卡密，无法确认归属或状态。请核对完整卡密和卡台账号。';
                    return ['无法查询 CDK', implode("\n", $lines), 'orange', null];
                }
                $lines[] = "对接来源：MaplePass 卡台（店铺 #{$store->id}）";
                $lines[] = '未关联本站制码订单，无法核算成本、售价和利润。';
            }
            array_push($lines, ...self::statusLines($codes, $live, $command['page'], $order));
            $button = null;
            $title = 'CDK 状态';
            $color = 'blue';
            if ($command['void']) {
                $color = 'orange';
                if (count($codes) !== 1) {
                    $lines[] = "每次只能作废一张。请指定序号，例如“作废CDK {$order->trade_no} 第2张”。";
                } else {
                    $position = array_key_first($codes);
                    $item = $live[strtoupper($codes[$position])] ?? null;
                    if (($item['status'] ?? null) !== 'UNUSED') {
                        $lines[] = '仅可作废上游确认未使用的 CDK。';
                    } elseif (self::blocksVoid($item['code'])) {
                        $lines[] = '此码仍在本站待售或锁定库存中，请先从库存移除，再申请作废。';
                    } elseif ($order && !self::canVoid($order)) {
                        $lines[] = '订单仍在发货处理中，请先核对发货状态。';
                    } elseif (DB::schema()->hasTable('feishu_cdk_void')
                        && DB::table('feishu_cdk_void')->where('code_hash', self::codeHash($item['code']))
                            ->where('status', '!=', 'rejected')->exists()) {
                        $lines[] = '此码已有作废请求，请到卡台核对，勿重复提交。';
                    } else {
                        $button = self::button($settings, $operator, $messageId, $store, $order, $position, $item['code']);
                        $title = '请确认作废 CDK';
                        $lines[] = '作废后无法兑换，本站订单不会自动退款。请发起人在 5 分钟内确认。';
                    }
                }
            }
            return [$title, implode("\n", $lines), $color, $button];
        } catch (JSONException $e) {
            return ['无法查询 CDK', $e->getMessage(), 'orange', null];
        } catch (\Throwable) {
            FeishuOrder::log('飞书 CDK 查询失败');
            return ['无法查询 CDK', '请稍后重试或到 MaplePass 卡台核对。', 'orange', null];
        }
    }

    /** 普通查单即使上游不可用也要返回本地的订单和金额。 */
    public static function orderStatus(Order $order, string $chatId): array
    {
        try {
            self::limit($chatId);
            [$store, $codes] = self::receipt($order);
            return self::statusLines($codes, self::live($store), 1, $order);
        } catch (JSONException $e) {
            return ['CDK 状态：' . $e->getMessage()];
        } catch (\Throwable) {
            return ['CDK 状态：暂时无法查询，请稍后重试。'];
        }
    }

    private static function limit(string $chatId): void
    {
        if (Throttle::tooMany('feishu:cdk:' . $chatId, 15, 60)) {
            throw new JSONException('CDK 查询过于频繁，请稍后再试。');
        }
    }

    /** @return array{?Order,Store,array<int,string>,?int} 序号始终取自制码回执，从 1 开始。 */
    private static function resolve(string $candidate, bool $byCode): array
    {
        $reference = $candidate;
        if ($byCode) {
            $maple = str_starts_with($candidate, 'MPC-');
            // 仅在卡密反查时搜索回执，不从买家可编辑的字段或任意发货文案推断归属。
            $matches = $maple && Schema::tableExists('maple_cdk_issue')
                ? DB::table('maple_cdk_issue')->where('reference', 'like', 'order:%')
                    ->whereRaw('UPPER(receipt) LIKE ?', ['%"' . strtoupper($candidate) . '"%'])
                    ->limit(2)->pluck('reference')->all() : [];
            if (count($matches) > 1) {
                throw new JSONException('制码记录不唯一，请到卡台核对。');
            }
            if (!$matches) {
                // 上游制码后也可能手工录入本站卡库。库存状态和兑换状态分别核对。
                $inventory = self::inventoryStatus($candidate);
                if ($inventory !== null && !$maple) {
                    throw new JSONException('对接来源：本站卡库。该码不符合 MaplePass 卡台格式，无法查询或作废。');
                }
                if ($inventory === null) {
                    self::rejectOtherSource($candidate);
                }
                if (!$maple) {
                    throw new JSONException('无法确认卡密来源。该码不符合 MaplePass 卡台的 MPC- 格式，无法查询兑换状态。');
                }
                // 后台手动生成的码没有订单回执。只有唯一的卡台账户时才允许查询。
                $stores = Store::query()->where('type', Protocol::TYPE_MAPLE_PASS)
                    ->where('domain', MaplePass::DOMAIN)->limit(2)->get();
                if ($stores->count() !== 1) {
                    throw new JSONException('无法确定 MaplePass 卡台，请核对店铺配置或使用订单号查询。');
                }
                return [null, $stores->first(), [1 => $candidate], $inventory];
            }
            $reference = substr($matches[0], 6);
        }
        $order = FeishuOrder::findQueryOrder($reference);
        if (!$order) {
            throw new JSONException('未找到可查询的主站订单，请核对订单号或订单 ID。');
        }
        [$store, $codes] = self::receipt($order);
        if ($byCode) {
            $codes = array_filter($codes, static fn($code) => strcasecmp($candidate, $code) === 0);
            if (count($codes) !== 1) {
                throw new JSONException('无法确定 CDK 归属，请到卡台核对。');
            }
        }
        return [$order, $store, $codes, null];
    }

    private static function inventoryStatus(string $code): ?int
    {
        if (!DB::schema()->hasTable('card')) {
            return null;
        }
        $status = DB::table('card')->where('owner', 0)->where('secret', $code)
            ->orderByRaw('CASE WHEN status = 1 THEN 1 ELSE 0 END')->value('status');
        return $status === null ? null : (int)$status;
    }

    private static function blocksVoid(string $code): bool
    {
        $status = self::inventoryStatus($code);
        return $status !== null && $status !== 1;
    }

    /** 本地记录只能用来解释不支持的来源。绝不根据发货文案展示订单或授权作废。 */
    private static function rejectOtherSource(string $code): void
    {
        // 完整一行匹配，避免短码、通配符或卡密尾号碰到无关记录。
        $escaped = strtr(strtoupper($code), ['_' => '!_']);
        $rows = Order::query()->where('status', 1)->where('delivery_status', 1)
            ->where('user_id', 0)
            ->where(static fn($query) => $query->whereNull('substation_user_id')->orWhere('substation_user_id', 0))
            ->whereHas('commodity', static fn($query) => $query->where('owner', 0))
            ->where(static function ($query) use ($escaped) {
                foreach ([$escaped, $escaped . "\n%", "%\n" . $escaped, "%\n" . $escaped . "\n%"] as $pattern) {
                    $query->orWhereRaw("REPLACE(UPPER(secret), ?, '') LIKE ? ESCAPE '!'", ["\r", $pattern]);
                }
            })
            ->with('commodity')->limit(10)->get();
        $sources = [];
        foreach ($rows as $row) {
            foreach (preg_split('/\R/u', (string)$row->secret) ?: [] as $line) {
                if (strcasecmp(trim($line), $code) === 0) {
                    $sources[FeishuOrder::source($row)] = true;
                    break;
                }
            }
        }
        if (count($sources) > 1 || $rows->count() === 10) {
            throw new JSONException('无法唯一确认卡密来源，请按订单号核对。');
        }
        if ($sources) {
            throw new JSONException('对接来源：' . array_key_first($sources) . '。该发货记录没有对应的卡台制码回执，无法查询或作废。');
        }
    }

    private static function receipt(Order $order): array
    {
        if (!$order->maple_cdk_target || !empty(json_decode((string)$order->supply_source, true)['manual'])) {
            throw new JSONException('对接来源：' . FeishuOrder::source($order) . '。该订单没有可查询的 MaplePass 自助 CDK 制码记录。');
        }
        if ((int)$order->status !== 1) {
            throw new JSONException('订单未支付，尚未制码。');
        }
        $issue = DB::table('maple_cdk_issue')->where('reference', 'order:' . $order->trade_no)->first();
        if (!$issue || !$issue->receipt) {
            throw new JSONException('暂无已核验的制码回执，请稍后查询或到卡台核对。');
        }
        $values = json_decode($issue->receipt, true);
        if ($order->maple_cdk_target !== "{$issue->shared_id}|{$issue->product}|{$issue->quantity}"
            || !str_starts_with($issue->product, 'cdk:') || (int)$issue->quantity !== (int)$order->card_num
            || !is_array($values) || !$values || count($values) !== (int)$order->card_num || count($values) > 1000
            || array_values($values) !== $values) {
            throw new JSONException('订单和制码回执不一致，请到卡台核对。');
        }
        $codes = [];
        foreach ($values as $i => $value) {
            $codes[$i + 1] = MapleCardRequest::code($value);
        }
        if (count(array_unique(array_map('strtoupper', $codes))) !== count($codes)) {
            throw new JSONException('制码回执中存在重复卡密，请到卡台核对。');
        }
        $store = Store::query()->find($issue->shared_id);
        if (!$store || (int)$store->type !== Protocol::TYPE_MAPLE_PASS || $store->domain !== MaplePass::DOMAIN) {
            throw new JSONException('原 MaplePass 卡台不可用，请核对店铺配置。');
        }
        return [$store, $codes];
    }

    /** 上游只有列表接口。只保留码和匹配的状态，绝不把上游原文、兑换账号等发到群里。 */
    private static function live(Store $store): array
    {
        try {
            $response = Http::withTimeoutLimit(5, static fn() => MaplePass::forStore($store)->card('cdks'));
        } catch (\Throwable) {
            throw new JSONException('暂时无法读取 MaplePass 卡台状态，请稍后重试。');
        }
        $data = $response['data'] ?? $response;
        $items = $data['cdks'] ?? $data['codes'] ?? $data['items'] ?? $data['list'] ?? $data['records'] ?? $data;
        if (!is_array($items) || array_values($items) !== $items) {
            throw new JSONException('卡台未返回有效的 CDK 列表，请到卡台核对。');
        }
        $live = [];
        foreach ($items as $item) {
            $code = $item['code'] ?? $item['cdk'] ?? null;
            if (!is_string($code) || !str_starts_with($code, 'MPC-')) {
                continue;
            }
            $key = strtoupper($code);
            $status = $item['status'] ?? null;
            $live[$key] = [
                'code' => $code,
                'status' => !isset($live[$key]) && is_string($status) && isset(self::STATES[$status]) ? $status : 'UNKNOWN',
            ];
        }
        return $live;
    }

    private static function statusLines(array $codes, array $live, int $page, ?Order $order): array
    {
        $pages = (int)ceil(count($codes) / self::PAGE_SIZE);
        if ($page > $pages) {
            throw new JSONException("本单共 {$pages} 页，请核对页码。");
        }
        $lines = ['CDK 状态（实时）'];
        foreach (array_slice($codes, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE, true) as $position => $code) {
            $item = $live[strtoupper($code)] ?? null;
            $state = $item === null ? '上游列表未找到' : (self::STATES[$item['status']] ?? '状态未知');
            $label = $order ? "第{$position}张 " : '';
            $lines[] = $label . self::mask($code) . "　{$state}";
        }
        if ($pages > 1) {
            $lines[] = "第 {$page}/{$pages} 页" . ($page < $pages ? "，下一页：查CDK {$order->trade_no} 第" . ($page + 1) . '页' : '');
        }
        return $lines;
    }

    private static function mask(string $code): string
    {
        return 'MPC-****' . (strlen($code) > 8 ? substr($code, -4) : '');
    }

    private static function canVoid(Order $order): bool
    {
        // 不允许作废还可能由自动发货或补发流程交给买家的码。已退款订单仍需单独作废。
        return (int)$order->delivery_status === 1 || (int)$order->refund_status === Order::REFUND_DONE;
    }

    private static function button(
        array $settings, string $operator, string $messageId, Store $store, ?Order $order, int $position, string $code
    ): array {
        if (empty($settings['encrypt_key']) || empty($settings['app_id'])) {
            throw new JSONException('请先配置飞书卡片回调。');
        }
        $request = json_encode([
            'shared_id' => $store->id, 'trade_no' => $order?->trade_no, 'position' => $position,
            'target' => hash_hmac('sha256', $code, $store->app_key),
            'message_id' => $messageId, 'expires' => time() + 300,
        ], JSON_THROW_ON_ERROR);
        return ['action' => 'void_cdk', 'request' => $request, 'proof' => self::proof($settings, $operator, $request)];
    }

    private static function proof(array $settings, string $operator, string $request): string
    {
        return hash_hmac('sha256', implode('|', [
            'feishu-void-cdk', $settings['app_id'], $settings['chat_id'], $operator, $request,
        ]), $settings['encrypt_key']);
    }

    /** 校验通过才安排上游操作，避免飞书等待卡台的网络请求而超时重试。 */
    public static function confirm(array $settings, string $operator, array $value): array
    {
        $request = $value['request'] ?? null;
        $proof = $value['proof'] ?? null;
        if (empty($settings['enabled']) || empty($settings['encrypt_key']) || empty($settings['app_id'])
            || !is_string($request) || !is_string($proof)
            || !hash_equals(self::proof($settings, $operator, $request), $proof)) {
            throw new JSONException('作废卡片无效或非本人发起，请重新发送作废指令。');
        }
        $target = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
        if ($target['expires'] <= time()) {
            throw new JSONException('作废确认已过期，请重新发送作废指令。');
        }
        return [$target['message_id'], static fn() => self::executeVoid($target, $operator)];
    }

    private static function executeVoid(array $target, string $operator): array
    {
        try {
            $store = Store::query()->find($target['shared_id']);
            if (!$store || (int)$store->type !== Protocol::TYPE_MAPLE_PASS || $store->domain !== MaplePass::DOMAIN) {
                throw new JSONException('原卡台已失效，请核对店铺配置。');
            }
            $item = null;
            foreach (self::live($store) as $row) {
                if (hash_equals($target['target'], hash_hmac('sha256', $row['code'], $store->app_key))) {
                    $item = $row;
                    break;
                }
            }
            if (!$item || $item['status'] !== 'UNUSED') {
                $status = self::STATES[$item['status'] ?? ''] ?? '无法确认';
                return ['未提交作废', "CDK 最新状态：{$status}。仅可作废未使用的 CDK。", 'orange'];
            }
            $code = MapleCardRequest::code($item['code']);
            if (self::blocksVoid($code)) {
                throw new JSONException('此码仍在本站待售或锁定库存中，未提交作废。请先核对库存。');
            }
            [$order, $currentStore, $codes] = self::resolve($target['trade_no'] ?? $code, $target['trade_no'] === null);
            $position = $target['position'];
            if ($target['expires'] <= time() || $order?->trade_no !== $target['trade_no']
                || $store->id !== $currentStore->id || $currentStore->app_key !== $store->app_key
                || strcasecmp($codes[$position] ?? '', $code) !== 0 || ($order && !self::canVoid($order))) {
                throw new JSONException('卡片已过期或订单状态已变化，请重新核对。');
            }
            $summary = ($order ? "订单号：{$order->trade_no}　第{$position}张\n" : '')
                . "MaplePass 卡台 #{$store->id}　" . self::mask($code);
            $hash = self::codeHash($code);
            if (!self::claim($hash, $store, $order, $operator, $target['expires'])) {
                return ['请勿重复作废', $summary . "\n此码已有作废请求，请查询最新状态并核对卡台。", 'orange'];
            }
        } catch (JSONException $e) {
            return ['未提交作废', $e->getMessage(), 'orange'];
        } catch (\Throwable) {
            FeishuOrder::log('飞书 CDK 作废前核对失败');
            return ['未提交作废', '暂时无法核对卡台和订单，请稍后重试。', 'orange'];
        }

        $status = 'uncertain';
        try {
            $response = Http::withTimeoutLimit(6, static fn() => MaplePass::forStore($store)->card('voidCdk', ['code' => $code]));
            $data = $response['data'] ?? $response;
            $result = is_array($data['cdk'] ?? null) ? $data['cdk'] : $data;
            if (($result['code'] ?? $result['cdk'] ?? null) === $code && ($result['status'] ?? null) === 'VOIDED') {
                $status = 'voided';
            }
        } catch (SharedTradeFailure $e) {
            $status = $e->mayHaveSucceeded() ? 'uncertain' : 'rejected';
        } catch (\Throwable) {
            // 下方统一按结果未确认处理。
        }
        if ($status === 'uncertain') {
            // 超时、回包缺字段或只给出通用 success 时仅补查一次，不重发 POST。
            try {
                if ((self::live($store)[strtoupper($code)]['status'] ?? null) === 'VOIDED') {
                    $status = 'voided';
                }
            } catch (\Throwable) {
                // 保留占用，交由卡台人工核对。
            }
        }
        try {
            DB::table('feishu_cdk_void')->where('code_hash', $hash)->update(['status' => $status]);
        } catch (\Throwable) {
            FeishuOrder::log('飞书 CDK 作废结果写入失败，保留原请求记录');
        }
        FeishuOrder::log("飞书用户 {$operator} 作废 CDK，店铺 ID {$store->id}，订单 ID " . (int)$order?->id . "，结果 {$status}");
        return match ($status) {
            'voided' => ['CDK 已作废', $summary . "\n该码已无法兑换。本站订单退款状态未变更。", 'green'],
            'rejected' => ['卡台拒绝作废', $summary . "\n请检查卡台权限与状态后重新发送指令。", 'orange'],
            default => ['作废结果未确认', $summary . "\n请查 CDK 状态并到卡台核对，系统不会重复提交。", 'orange'],
        };
    }

    private static function codeHash(string $code): string
    {
        return hash('sha256', strtoupper($code));
    }

    /** 先持久化再请求上游。不同消息、订单号和明文指令按同一码防重。 */
    private static function claim(string $hash, Store $store, ?Order $order, string $operator, int $expires): bool
    {
        Schema::ensureFeishuCdkVoids();
        $record = [
            'shared_id' => $store->id, 'order_id' => $order?->id, 'operator_open_id' => $operator,
            'expires_at' => $expires, 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s'),
        ];
        if (DB::table('feishu_cdk_void')->insertOrIgnore(['code_hash' => $hash] + $record) === 1) {
            return true;
        }
        // 仅上次被明确拒绝时才允许用更新的确认卡重试。
        return DB::table('feishu_cdk_void')->where('code_hash', $hash)->where('status', 'rejected')
            ->where('expires_at', '<', $expires)->update($record) === 1;
    }
}
