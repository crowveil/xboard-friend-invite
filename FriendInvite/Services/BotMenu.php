<?php

namespace Plugin\FriendInvite\Services;

use App\Models\Plan;

final class BotMenu
{
    public const LABELS = [
        'new' => '🆕 新建邀请',
        'recent' => '📋 最近邀请',
        'resume' => '▶️ 继续当前邀请',
        'repeat' => '🔁 再发一个同样的',
        'cancel' => '❌ 取消本次邀请',
        'home' => '🏠 返回主菜单',
        'confirm' => '✅ 确认生成邀请',
        'edit_email' => '✉️ 修改受邀邮箱',
        'mail_pending' => '⏳ 邮件待发送 · 刷新',
        'mail_sent' => '📨 邮件已提交 · 刷新',
        'mail_failed' => '⚠️ 邮件发送失败 · 刷新',
        'mail_unknown' => '❔ 邮件结果待核对 · 刷新',
        'mail_skipped' => '📭 邮件已跳过 · 刷新',
        'reselect' => '🔄 重选套餐',
        'previous' => '⬅️ 上一页',
        'next' => '➡️ 下一页',
        'pending' => '⏳ 待领取',
        'used' => '✅ 已领取',
        'expired' => '⌛ 已过期',
        'revoked' => '🚫 已撤销记录',
        'revoke' => '🚫 撤销此邀请',
        'copy' => '📋 复制邀请链接',
        'forward_help' => 'ℹ️ 正文会替换 · 如何找回？',
    ];

    private const PLAN_PREFIX = '📦 ';

    private const INVITE_PREFIX = '🎟️ #';

    public static function trimText(string $text): string
    {
        return preg_replace('/^\s+|\s+$/u', '', $text) ?? trim($text);
    }

    public static function plan(string $name): string
    {
        return self::trimText(self::PLAN_PREFIX.mb_substr($name, 0, 50));
    }

    public static function term(string $duration): string
    {
        return '🗓️ '.Duration::OPTIONS[$duration];
    }

    public static function invite(string $id, string $name, string $term): string
    {
        return self::trimText(self::INVITE_PREFIX.substr($id, 0, 8).' '.mb_substr($name.' · '.Duration::OPTIONS[$term], 0, 48));
    }

    public static function reserved(string $note, int $adminId): bool
    {
        if (in_array($note, self::LABELS, true)) {
            return true;
        }
        foreach (array_keys(Duration::OPTIONS) as $term) {
            if ($note === self::term($term)) {
                return true;
            }
        }
        if (str_starts_with($note, rtrim(self::PLAN_PREFIX))) {
            foreach (Plan::whereIn('id', Settings::get()['plan_ids'])->pluck('name') as $name) {
                if ($note === self::plan($name)) {
                    return true;
                }
            }
        }
        if (str_starts_with($note, self::INVITE_PREFIX)
            && preg_match('/^([0-9a-f]{8}) /', substr($note, strlen(self::INVITE_PREFIX)), $match)) {
            $rows = Invitations::table()->where('created_by', $adminId)->where('id', 'like', $match[1].'%')->get();
            foreach ($rows as $row) {
                $invite = Invitations::present($row);
                if ($note === self::invite($invite['id'], $invite['note'] ?: $invite['plan_name'], $invite['duration'])) {
                    return true;
                }
            }
        }

        return false;
    }
}
