<?php

namespace Plugin\FriendInvite\Services;

use App\Models\InviteCode;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Support\Facades\DB;

/** Queue only an invitation reference. Never put the recipient or one-time URL in a job log. */
final class InvitationMail
{
    public static function flush(): void
    {
        $keys = DB::table('friend_invite_state')->where('key', 'like', 'mail:%')
            ->orderBy('updated_at')->limit(5)->pluck('key');
        foreach ($keys as $key) {
            self::deliver(substr($key, 5));
        }
    }

    public static function deliver(string $id): void
    {
        try {
            $invite = DB::transaction(fn () => self::claim($id), 3);
            if (!$invite) {
                return;
            }
            $name = (string) admin_setting('app_name', 'XBoard');
            $zone = (string) config('app.timezone', 'UTC');
            $deadline = (new \DateTimeImmutable('@'.$invite['expires_at']))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i T');
            $body = implode("\n", [
                '你收到了来自「'.$name.'」的好友邀请。',
                '赠送套餐：'.$invite['plan_name'],
                '使用期限：'.$invite['duration_label'].'（领取时开始计算）',
                '请在 '.$deadline.' 前使用收件邮箱注册。此链接仅可领取一次，请勿转发。',
                $invite['url'],
            ]);
            $log = MailService::sendEmail([
                'email' => $invite['email'],
                'subject' => '好友邀请 · '.$name,
                'template_name' => 'notify',
                'template_value' => ['name' => $name, 'url' => $invite['url'], 'content_mode' => 'text', 'content' => $body],
            ]);
            // A transport error may occur after submission. Never auto-resend.
            $status = !is_array($log) || !array_key_exists('error', $log) ? 'unknown' : ($log['error'] ? 'failed' : 'sent');
            if ($status !== 'sent') {
                Diagnostics::record('INVITATION_MAIL_FAILED', [], true);
            }
            DB::transaction(function () use ($id, $status) {
                $row = Invitations::table()->where('id', $id)->lockForUpdate()->first();
                if ($row) {
                    self::status($row, $status);
                }
            }, 3);
        } catch (\Throwable $error) {
            // The invite was committed before delivery. Keep it available for manual sharing.
            Diagnostics::failure('INVITATION_MAIL_UNKNOWN', $error);
        }
    }

    private static function claim(string $id): ?array
    {
        $row = Invitations::table()->where('id', $id)->lockForUpdate()->first();
        $key = 'mail:'.$id;
        $task = Store::read($key);
        if (!$task) {
            return null;
        }
        DB::table('friend_invite_state')->where('key', $key)->delete();
        if (!$row) {
            return null;
        }
        $invite = Invitations::present($row);
        if ($invite['mail_status'] !== 'pending') {
            return null;
        }
        $config = Settings::get();
        $binding = $config['access_enabled'] ? ($config['binding_revision'] ?? '') : null;
        if (!Settings::enabled() || !$config['mail_enabled'] || !$config['accepting'] || Settings::readiness()
            || $task['binding'] !== $binding || !$invite['url'] || !$invite['email'] || !admin_setting('email_verify', false)
            || !Invitations::eligiblePlans($config['plan_ids'])->whereKey($row->plan_id)->exists()
            || !User::whereKey($row->created_by)->where('is_admin', true)->where('banned', false)->exists()
            || User::byEmail($invite['email'])->exists()
            || !InviteCode::whereKey($row->native_id)->where('status', InviteCode::STATUS_UNUSED)->exists()) {
            self::status($row, 'skipped');
            return null;
        }
        // Persist before calling SMTP so a crash or concurrent worker cannot send twice.
        self::status($row, 'unknown');
        return $invite;
    }

    private static function status(object $row, string $status): void
    {
        $details = Store::unpack($row->details);
        $details['mail_status'] = $status;
        Invitations::table()->where('id', $row->id)->update(['details' => Store::pack($details)]);
    }
}
