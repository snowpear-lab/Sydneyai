<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Commodity;
use App\Model\Manage;
use App\Model\ManageLog;
use App\Model\Ticket;
use App\Model\TicketMessage;
use App\Model\User;
use App\Util\Date;
use App\Util\Schema;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Kernel\Exception\JSONException;

final class CommodityReview
{
    public static function ready(): void
    {
        Schema::ensureColumn('commodity', 'review_status', static function (Blueprint $table): void {
            $table->unsignedTinyInteger('review_status')->default(2);
        });
        Schema::ensureColumn('commodity', 'review_ticket_id', static function (Blueprint $table): void {
            $table->unsignedBigInteger('review_ticket_id')->nullable();
        });
    }

    private static function message(Ticket $ticket, string $content, ?Manage $manage = null): void
    {
        $message = new TicketMessage();
        $message->ticket_id = $ticket->id;
        $message->sender_type = $manage ? TicketMessage::SENDER_MANAGE : TicketMessage::SENDER_SYSTEM;
        $message->sender_id = $manage?->id;
        $message->sender_name = $manage ? mb_substr((string)($manage->nickname ?: '管理员'), 0, 32) : '商品审核';
        $message->kind = TicketMessage::KIND_CONTENT;
        $message->content = $content;
        $message->create_ip = '127.0.0.1';
        $message->create_time = Date::current();
        $message->save();
        $ticket->last_message_id = $message->id;
        $ticket->last_sender_type = $message->sender_type;
        $ticket->last_message_excerpt = mb_substr(strip_tags($content), 0, 255);
        $ticket->last_message_time = $message->create_time;
        $ticket->update_time = $message->create_time;
    }

    public static function submit(Commodity $commodity, User $user, bool $requested): void
    {
        if ($requested && (!Schema::tableExists('ticket') || !Schema::tableExists('ticket_message'))) {
            throw new JSONException('工单系统未就绪，不能提交商品审核');
        }
        if ($commodity->review_ticket_id) {
            $previous = Ticket::query()->lockForUpdate()->find($commodity->review_ticket_id);
            if ($previous && (int)$previous->type === Ticket::TYPE_COMMODITY_REVIEW && (int)$previous->status < 2) {
                self::message($previous, '<p>商户已修改或撤回商品，本次审核已失效，请以最新审核工单为准。</p>');
                $previous->status = Ticket::STATUS_CLOSED;
                $previous->closed_time = Date::current();
                $previous->user_unread = 1;
                $previous->manage_unread = 0;
                $previous->save();
            }
        }
        $commodity->status = 0;
        $commodity->review_status = $requested ? 1 : 0;
        $commodity->review_ticket_id = null;
        if ($requested) {
            $ticket = new Ticket();
            $ticket->ticket_no = 'RV' . date('ymdHis') . strtoupper(bin2hex(random_bytes(4)));
            $ticket->user_id = $user->id;
            $ticket->type = Ticket::TYPE_COMMODITY_REVIEW;
            $ticket->priority = Ticket::PRIORITY_MEDIUM;
            $ticket->status = Ticket::STATUS_PENDING_ADMIN;
            $ticket->title = mb_substr('商品发布审核：' . strip_tags((string)$commodity->name), 0, 120);
            $ticket->commodity_id = $commodity->id;
            $ticket->commodity_name = mb_substr(strip_tags((string)$commodity->name), 0, 255);
            $ticket->order_source = Ticket::ORDER_SOURCE_NONE;
            $ticket->user_unread = 0;
            $ticket->manage_unread = 1;
            $ticket->create_time = Date::current();
            $ticket->update_time = Date::current();
            $ticket->save();
            $summary = '商品 ID：' . $commodity->id . "\n名称：" . strip_tags((string)$commodity->name)
                . "\n零售价：" . $commodity->price . "\n会员价：" . $commodity->user_price
                . "\n发货方式：" . ((int)$commodity->delivery_way === 0 ? '自动发货' : '手动/插件发货')
                . "\n描述：" . mb_substr(strip_tags((string)$commodity->description), 0, 12000);
            self::message($ticket, '<p>商户提交了自有商品发布申请。审核通过前商品不可购买；修改内容后需要重新审核。</p><pre>'
                . htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>');
            $ticket->save();
            $commodity->review_ticket_id = $ticket->id;
        }
        $commodity->save();
    }

    public static function decide(Manage $manage, int $ticketId, bool $approve, string $reason): void
    {
        self::ready();
        if (!in_array((int)$manage->type, [0, 1], true) || (int)$manage->status !== 1) {
            throw new JSONException('只有启用的超级管理员可以审核商品');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) > 500 || (!$approve && $reason === '')) {
            throw new JSONException('驳回时请填写原因，原因不能超过 500 字');
        }
        $commodityId = (int)Ticket::query()->whereKey($ticketId)->where('type', Ticket::TYPE_COMMODITY_REVIEW)->value('commodity_id');
        DB::transaction(function () use ($manage, $ticketId, $commodityId, $approve, $reason): void {
            $commodity = Commodity::query()->lockForUpdate()->find($commodityId);
            $ticket = Ticket::query()->lockForUpdate()->find($ticketId);
            if (!$commodity || !$ticket || (int)$ticket->type !== Ticket::TYPE_COMMODITY_REVIEW
                || (int)$commodity->owner <= 0 || (int)$commodity->owner !== (int)$ticket->user_id
                || (int)$commodity->review_ticket_id !== $ticketId || (int)$commodity->review_status !== 1
                || (int)$ticket->status >= 2) {
                throw new JSONException('审核申请已失效或已处理，请刷新后重试');
            }
            $user = User::query()->find($commodity->owner);
            if ($approve && ((int)$commodity->ban === 1 || !$user || (int)$user->status !== 1
                || (int)($user->businessLevel?->supplier ?? 0) !== 1)) {
                throw new JSONException('商品被平台下架或商户已无发布权限，不能通过审核');
            }
            $commodity->review_status = $approve ? 2 : 3;
            $commodity->status = $approve ? 1 : 0;
            $commodity->save();
            $content = ($approve ? '审核通过，商品已上架。' : '审核驳回，商品未上架。') . ($reason !== '' ? ' 原因：' . $reason : '');
            self::message($ticket, '<p>' . htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>', $manage);
            $ticket->status = Ticket::STATUS_RESOLVED;
            $ticket->closed_by = $manage->id;
            $ticket->closed_time = Date::current();
            $ticket->manage_unread = 0;
            $ticket->user_unread = 1;
            $ticket->save();
            ManageLog::log($manage, ($approve ? '[通过]' : '[驳回]') . '商品发布审核，商品 ID：' . $commodityId . ' 工单：' . $ticket->ticket_no);
        });
        $ids = [$commodityId];
        $action = 'status';
        $before = null;
        hook(\App\Consts\Hook::COMMODITY_CHANGE_AFTER, $ids, $action, $before);
    }
}
