<?php

namespace Plugin\FriendInvite\Services;

use App\Models\Plugin;
use App\Models\Plan;

final class Settings
{
    public const CODE = 'friend_invite';

    public static function defaults(): array
    {
        return ['accepting' => false, 'plan_ids' => [], 'invite_days' => 7, 'register_url' => '', 'debug_until' => 0,
            'access_enabled' => false, 'mail_enabled' => false, 'sync_minutes' => 5,
            'account_id' => '', 'list_id' => '', 'list_name' => ''];
    }

    public static function requiresEmail(?array $config = null): bool
    {
        $config ??= self::get();
        return $config['access_enabled'] || $config['mail_enabled'];
    }

    public static function get(): array
    {
        return array_replace(self::defaults(), Store::read('settings'));
    }

    public static function enabled(): bool
    {
        return Plugin::where('code', self::CODE)->where('is_enabled', true)->exists();
    }

    public static function readiness(): array
    {
        $issues = [];
        if ((bool) admin_setting('stop_register', false)) {
            $issues[] = '请在 XBoard 开放注册';
        }
        if (!(bool) admin_setting('invite_force', false)) {
            $issues[] = '请在 XBoard 开启强制邀请码注册';
        }
        if ((int) admin_setting('try_out_plan_id', 0)) {
            $issues[] = '请关闭全站注册试用套餐';
        }
        return $issues;
    }

    public static function revision(?array $config = null): string
    {
        return hash('sha256', json_encode($config ?? self::get(), JSON_THROW_ON_ERROR));
    }
    public static function debug(bool $enabled): array
    {
        return Store::locked('settings', function () use ($enabled) {
            $c = self::get();
            $c['debug_until'] = $enabled ? now()->timestamp + 3600 : 0;
            Store::put('settings', $c);
            return $c;
        });
    }
    public static function save(array $input, ?string $revision = null): array
    {
        return ConsoleAccess::synchronize(function () use ($input, $revision) {
            $current = self::get();
            if ($revision !== null && !hash_equals(self::revision($current), $revision)) {
                throw new Failure('设置已被其他操作修改，请重新加载后保存', 409);
            }
            $next = self::validated($current, $input);
            $auth = null;
            $status = null;
            if ($next['access_enabled']) {
                $auth = AccessSync::credentials($input + $current);
                $next['account_id'] = $auth['account_id'];
                $next['list_id'] = trim((string) ($input['list_id'] ?? $current['list_id']));
                if (!$current['access_enabled'] || $next['account_id'] !== $current['account_id']
                    || $next['list_id'] !== $current['list_id'] || !empty($input['api_token'])) {
                    $client = AccessSync::client($auth);
                    $next['list_name'] = $client->name($next['list_id']);
                    $status = AccessSync::apply($client, $next);
                    $next['binding_revision'] = bin2hex(random_bytes(8));
                } elseif ($next['accepting'] !== $current['accepting'] || $next['plan_ids'] !== $current['plan_ids']) {
                    // Pausing registration must still work during a provider outage.
                    $status = array_replace(Store::read('sync'), ['last_attempt' => null]);
                }
            }
            return Store::locked('settings', function () use ($next, $auth, $status) {
                $next['debug_until'] = self::get()['debug_until'];
                if ($auth !== null) {
                    Store::put('cloudflare', $auth);
                }
                if ($status !== null) {
                    Store::put('sync', $status);
                }
                Store::put('settings', $next);
                Diagnostics::record('SETTINGS_SAVED');
                return $next;
            });
        });
    }
    private static function validated(array $c, array $input): array
    {
        $ids = array_values(array_unique(array_map('intval', $input['plan_ids'] ?? [])));
        if (count($ids) !== Plan::whereIn('id', $ids)->count()) {
            throw new Failure('套餐不存在，请刷新页面');
        }
        $days = (int) ($input['invite_days'] ?? 7);
        if ($days < 1 || $days > 90) {
            throw new Failure('邀请有效期应为 1 至 90 天');
        }
        $url = trim((string) ($input['register_url'] ?? ''));
        $parts = parse_url(str_replace('{code}', 'sample', $url));
        if (preg_match('/[\x00-\x20\x7f]/', $url) || !is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || substr_count($url, '{code}') !== 1) {
            throw new Failure('注册链接应为完整 HTTP(S) 地址，并包含一个 {code} 占位符');
        }
        $accepting = filter_var($input['accepting'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($accepting && (self::readiness() || !$ids)) {
            throw new Failure('请先完成注册设置并选择允许赠送的套餐');
        }
        $c = array_replace($c, ['accepting' => $accepting, 'plan_ids' => $ids, 'invite_days' => $days, 'register_url' => $url]);
        $enabling = false;
        foreach (['access_enabled', 'mail_enabled'] as $switch) {
            $enabling = $enabling || (!$c[$switch] && !empty($input[$switch]));
            $c[$switch] = (bool) ($input[$switch] ?? $c[$switch]);
        }
        $c['sync_minutes'] = (int) ($input['sync_minutes'] ?? $c['sync_minutes']);
        if ($c['sync_minutes'] < 1 || $c['sync_minutes'] > 1440) {
            throw new Failure('同步间隔应为 1 至 1440 分钟');
        }
        if (($accepting || $enabling) && self::requiresEmail($c) && !admin_setting('email_verify', false)) {
            throw new Failure('使用名单联动或邀请邮件前，请在 XBoard 开启邮箱验证');
        }
        return $c;
    }

    public static function plans(): array
    {
        return Plan::query()->orderBy('sort')->orderBy('id')->get(['id', 'name', 'group_id', 'transfer_enable', 'speed_limit', 'device_limit', 'reset_traffic_method'])->toArray();
    }

    public static function version(): string
    {
        return json_decode(file_get_contents(dirname(__DIR__).'/config.json'), true)['version'];
    }
}
