<?php

namespace Plugin\FriendInvite\Services;

use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class Invitations
{
    public const STATUSES = ['pending', 'used', 'expired', 'revoked'];

    public static function table(): Builder
    {
        return DB::table('friend_invite_invitations');
    }

    private static function scoped(?int $adminId): Builder
    {
        return self::table()->when($adminId !== null, fn (Builder $q) => $q->where('created_by', $adminId));
    }

    private static function filtered(Builder $query, string $status, int $now): Builder
    {
        return match ($status) {
            'all' => $query,
            'used' => $query->whereNotNull('used_by'),
            'revoked' => $query->whereNull('used_by')->where('revoked', true),
            'expired' => $query->whereNull('used_by')->where('revoked', false)->where('expires_at', '<=', $now),
            'pending' => $query->whereNull('used_by')->where('revoked', false)->where('expires_at', '>', $now),
            default => throw new \InvalidArgumentException('Unknown invitation status'),
        };
    }

    public static function page(?int $adminId, string $status, int $page, int $perPage, int $now): array
    {
        $query = self::filtered(self::scoped($adminId), $status, $now);
        return ['total' => $query->count(), 'rows' => $query->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $perPage)->get()->all()];
    }

    public static function counts(?int $adminId, int $now): array
    {
        $counts = self::scoped($adminId)
            ->selectRaw("CASE WHEN used_by IS NOT NULL THEN 'used' WHEN revoked = ? THEN 'revoked' WHEN expires_at <= ? THEN 'expired' ELSE 'pending' END AS state, COUNT(*) AS total", [true, $now])
            ->groupBy('state')->pluck('total', 'state');
        $result = [];
        foreach (self::STATUSES as $status) {
            $result[$status] = (int) $counts->get($status, 0);
        }
        return $result;
    }

    public static function create(int $adminId, array $input, string $operation): array
    {
        return DB::transaction(function () use ($adminId, $input, $operation) {
            // XBoard changes this row before cleanup. Keep it locked through the outer
            // commit (also when issuance is nested in a Telegram update transaction).
            if (!self::lockPlugin()?->is_enabled) {
                throw new Failure('请先启用好友邀请并完成注册设置');
            }

            return self::issue($adminId, $input, $operation);
        }, 3);
    }

    private static function lockPlugin(): ?Plugin
    {
        return Plugin::where('code', Settings::CODE)->lockForUpdate()->first();
    }

    private static function issue(int $adminId, array $input, string $operation): array
    {
        if (!User::where('id', $adminId)->where('is_admin', true)->where('banned', false)->exists()) {
            throw new Failure('需要管理员权限', 403);
        }
        $key = hash('sha256', $adminId.':'.$operation);
        $operationQuery = self::scoped($adminId)->where('operation_key', $key);
        if ($existing = $operationQuery->first()) {
            return self::present($existing);
        }

        $c = Settings::get();
        if (!$c['accepting'] || Settings::readiness()) {
            throw new Failure('请先启用好友邀请并完成注册设置');
        }
        $planId = (int) ($input['plan_id'] ?? 0);
        $duration = (string) ($input['duration'] ?? '');
        Duration::expires($duration);
        if (!in_array($planId, $c['plan_ids'], true)) {
            throw new Failure('该套餐未允许赠送');
        }
        $plan = Plan::find($planId);
        if (!$plan || !$plan->group_id || !$plan->transfer_enable) {
            throw new Failure('套餐必须设置权限组和非零额度');
        }
        $email = trim((string) ($input['email'] ?? ''));
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || !admin_setting('email_verify', false))) {
            throw new Failure('绑定邮箱需要有效地址并开启 XBoard 邮箱验证');
        }
        $days = (int) ($input['invite_days'] ?? $c['invite_days']);
        if ($days < 1 || $days > 90) {
            throw new Failure('邀请有效期应为 1 至 90 天');
        }
        try {
            return DB::transaction(function () use ($adminId, $input, $key, $planId, $duration, $email, $days, $c) {
                $code = bin2hex(random_bytes(16));
                $native = new InviteCode();
                $native->user_id = $adminId;
                $native->code = $code;
                $native->status = InviteCode::STATUS_UNUSED;
                $native->saveOrFail();
                $id = bin2hex(random_bytes(16));
                $now = now()->timestamp;
                self::table()->insert(['id' => $id, 'native_id' => $native->id, 'code_hash' => hash('sha256', $code), 'code_cipher' => Store::pack(['code' => $code]),
                    'plan_id' => $planId, 'duration' => $duration, 'expires_at' => $now + $days * 86400,
                    'created_by' => $adminId, 'created_at' => $now, 'operation_key' => $key,
                    'details' => Store::pack(['note' => mb_substr((string) ($input['note'] ?? ''), 0, 120), 'email' => $email, 'register_url' => $c['register_url']])]);
                Diagnostics::record('INVITATION_CREATED', ['plan_id' => $planId, 'duration' => $duration]);
                return self::present(self::table()->where('id', $id)->first(), $now);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // The native code has rolled back. A current read also works inside a TG transaction with an older snapshot.
            if ($existing = $operationQuery->sharedLock()->first()) {
                return self::present($existing);
            }
            throw $e;
        }
    }

    public static function present(object $row, ?int $now = null): array
    {
        $now ??= now()->timestamp;
        $d = Store::unpack($row->details);
        $used = $row->used_by !== null;
        $state = $used ? 'used' : ($row->revoked ? 'revoked' : ($row->expires_at <= $now ? 'expired' : 'pending'));
        return ['id' => $row->id, 'plan_id' => (int) $row->plan_id, 'plan_name' => Plan::where('id', $row->plan_id)->value('name') ?? '套餐已删除',
            'duration' => $row->duration, 'duration_label' => Duration::OPTIONS[$row->duration], 'state' => $state,
            'note' => $d['note'], 'email' => $d['email'], 'created_at' => (int) $row->created_at, 'expires_at' => (int) $row->expires_at,
            'used_email' => $used ? User::where('id', $row->used_by)->value('email') : null,
            'url' => $state === 'pending' ? str_replace('{code}', rawurlencode(Store::unpack($row->code_cipher)['code']), $d['register_url']) : null];
    }

    public static function revoke(string $id, ?int $adminId = null): void
    {
        DB::transaction(function () use ($id, $adminId) {
            $row = self::scoped($adminId)->where('id', $id)->lockForUpdate()->first();
            if (!$row) {
                throw new Failure('邀请不存在', 404);
            }
            if ($row->used_by !== null) {
                throw new Failure('已领取邀请不能撤销；请在 XBoard 用户管理调整账号');
            }
            if ($row->revoked) {
                return;
            }
            self::table()->where('id', $id)->update(['revoked' => true]);
            InviteCode::where('id', $row->native_id)->update(['status' => InviteCode::STATUS_USED]);
            Diagnostics::record('INVITATION_REVOKED');
        }, 3);
    }

    public static function revokePending(): void
    {
        DB::transaction(function () {
            self::lockPlugin();
            foreach (self::table()->whereNull('used_by')->where('revoked', false)->lockForUpdate()->pluck('id') as $id) {
                self::revoke($id);
            }
        }, 3);
    }
}
