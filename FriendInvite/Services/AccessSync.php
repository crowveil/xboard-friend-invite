<?php

namespace Plugin\FriendInvite\Services;

use App\Models\InviteCode;
use App\Models\User;

final class AccessSync
{
    public static function credentials(#[\SensitiveParameter] array $input): array
    {
        $account = strtolower(trim((string) ($input['account_id'] ?? '')));
        $token = trim((string) ($input['api_token'] ?? ''));
        if ($token === '') {
            $saved = Store::read('cloudflare');
            if ($account === '' || ($saved['account_id'] ?? '') !== $account || empty($saved['token'])) {
                throw new Failure('请填写此 Cloudflare 账户的专用 API 令牌');
            }
            $token = $saved['token'];
        }
        return ['account_id' => $account, 'token' => $token];
    }

    public static function client(#[\SensitiveParameter] array $credentials): CloudflareLists
    {
        return new CloudflareLists($credentials['account_id'], $credentials['token']);
    }

    public static function status(): array
    {
        return [
            'has_token' => !empty(Store::read('cloudflare')['token']),
            'email_verify' => (bool) admin_setting('email_verify', false),
        ] + Store::read('sync') + ['last_sync' => null, 'last_attempt' => null, 'count' => null,
            'added' => 0, 'removed' => 0, 'error' => ''];
    }

    private static function desired(array $config, ?string $candidate): array
    {
        $emails = [];
        $banned = [];
        // A concurrent claim moves an email from invitations to users in one transaction.
        // Read invitations first so it cannot fall between the two scans.
        $accepting = $config['accepting'] && !Settings::readiness() && admin_setting('email_verify', false);
        if ($accepting) {
            $pending = Invitations::table()->whereNull('used_by')->where('revoked', false)
                ->where('expires_at', '>', now()->timestamp)
                ->whereIn('plan_id', Invitations::eligiblePlans($config['plan_ids'])->select('id'))
                ->whereIn('native_id', InviteCode::query()->select('id')->where('status', InviteCode::STATUS_UNUSED));
            foreach ($pending->select(['id', 'details'])->lazyById(250) as $row) {
                $email = Store::unpack($row->details)['email'] ?? '';
                if ($email !== '') {
                    $emails[User::normalizeEmail($email)] = true;
                }
            }
        }
        // Include administrators and accounts with no plan, expired plans or exhausted traffic.
        foreach (User::query()->select(['id', 'email', 'banned'])->lazyById(500) as $user) {
            $email = User::normalizeEmail((string) $user->email);
            if ($user->banned) {
                $banned[$email] = true;
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[$email] = true;
            } else {
                throw new Failure('存在格式无效的账号邮箱，请检查用户列表后重新同步');
            }
        }
        if ($candidate !== null) {
            if (!$accepting || isset($banned[$candidate])) {
                throw new Failure('暂时无法授权该邮箱');
            }
            $emails[$candidate] = true;
        }
        return array_diff_key($emails, $banned);
    }

    private static function diff(array $desired, array $items): array
    {
        $current = [];
        foreach ($items as $item) {
            $current[User::normalizeEmail($item)] = $item;
        }
        $append = array_keys(array_diff_key($desired, $current));
        $remove = array_values(array_diff_key($current, $desired));
        $counts = ['count' => count($desired), 'kept' => count($desired) - count($append),
            'added' => count($append), 'removed' => count($remove)];
        return [$counts, $append, $remove];
    }

    public static function preview(CloudflareLists $client, string $id, array $config): array
    {
        return self::diff(self::desired($config, null), $client->items($id))[0];
    }

    /** Called only while holding the same lock as issuance and settings changes. */
    public static function apply(CloudflareLists $client, array $config, ?string $candidate = null): array
    {
        $id = $config['list_id'];
        $items = $client->items($id);
        $desired = self::desired($config, $candidate);
        [$counts, $append, $remove] = self::diff($desired, $items);
        if ($append || $remove) {
            if (!Settings::enabled()) {
                throw new Failure('插件已停用，已取消同步');
            }
            $client->edit($id, $append, $remove);
            [, $missing, $unexpected] = self::diff($desired, $client->items($id));
            if ($missing || $unexpected) {
                throw new Failure('名单更新后未能确认结果，请重新核对');
            }
        }
        $time = now()->timestamp;
        return $counts + ['last_sync' => $time, 'last_attempt' => $time, 'error' => ''];
    }

    /** A failed write might already be visible remotely. Reconcile it, never retry issuing a code. */
    public static function reconcile(array $config, ?string $candidate = null): void
    {
        if (!$config['access_enabled'] || !Settings::enabled()) {
            throw new Failure('Cloudflare Access 联动未开启');
        }
        try {
            $status = self::apply(self::client(self::credentials($config)), $config, $candidate);
        } catch (\Throwable $error) {
            $message = $error instanceof Failure ? $error->reason : '同步未完成，请检查配置和网络';
            Store::put('sync', array_replace(Store::read('sync'), ['last_attempt' => now()->timestamp, 'error' => $message]));
            Diagnostics::failure('ACCESS_SYNC_FAILED', $error);
            throw new Failure($message);
        }
        Store::put('sync', $status);
    }

    public static function run(bool $scheduled = false): array
    {
        return ConsoleAccess::synchronize(function () use ($scheduled) {
            $config = Settings::get();
            if ($scheduled && (!$config['access_enabled'] || (Store::read('sync')['last_attempt'] ?? 0)
                    + 60 * $config['sync_minutes'] > now()->timestamp)) {
                return [];
            }
            self::reconcile($config);
            return self::status();
        });
    }
}
