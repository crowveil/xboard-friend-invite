<?php

namespace Plugin\FriendInvite\Services;

use Illuminate\Support\Facades\Http;

final class Telegram
{
    public const EDIT_UNCHANGED = 'unchanged';

    public const EDIT_ANCHOR_LOST = 'anchor_lost';
    private const WEBHOOK_PATH = '/api/v1/friend-invite/telegram';

    public static function call(string $token, string $method, array $data = []): array
    {
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->asJson()->post('https://api.telegram.org/bot'.$token.'/'.$method, $data);
            if (!$response->successful() || $response->json('ok') !== true) {
                if ($method === 'editMessageText' && $response->status() === 400 && $response->json('ok') === false && $response->json('error_code', 400) === 400) {
                    $description = strtolower((string) $response->json('description', ''));
                    if (str_starts_with($description, 'bad request: message is not modified')) {
                        return ['edit_status' => self::EDIT_UNCHANGED];
                    }
                    if (in_array($description, ["bad request: message can't be edited", 'bad request: message to edit not found', 'bad request: message_id_invalid'], true)) {
                        return ['edit_status' => self::EDIT_ANCHOR_LOST];
                    }
                }
                Diagnostics::record('TELEGRAM_API_FAILED', ['http_status' => $response->status()], true);
                throw new Failure('TG 请求失败，请检查 Token、服务器网络和机器人状态');
            }
            $result = $response->json('result');
            if (($method === 'setWebhook' && $result !== true) || ($method === 'getWebhookInfo' && !is_string($result['url'] ?? null))) {
                throw new Failure('无法确认 Telegram 回调状态，请检查连接后重试');
            }
            return is_array($result) ? $result : ['ok' => (bool) $result];
        } catch (Failure $e) {
            throw $e;
        } catch (\Throwable) {
            // HTTP exceptions include the token-bearing URL: never log them.
            Diagnostics::record('TELEGRAM_NETWORK_FAILED', [], true);
            throw new Failure('无法连接 Telegram，请检查服务器网络');
        }
    }

    public static function defaultWebhook(): ?string
    {
        $site = admin_setting('app_url', '');
        if (!is_string($site)) {
            return null;
        }
        // Preserve the public deployment prefix, without accepting a second callback URL.
        $origin = rtrim(trim($site), '/');
        if (!preg_match('~\Ahttps://([a-z0-9.-]+)(?::(443|8443|80|88))?((?:/[a-z0-9._\~-]+)*)\z~iD', $origin, $parts)) {
            return null;
        }
        $prefix = $parts[3];
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $prefix) || str_ends_with($prefix, self::WEBHOOK_PATH)) {
            return null;
        }
        $host = strtolower($parts[1]);
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]+\z/D', $host)
            || preg_match('/(?:^|\.)(?:localhost|local|internal|lan|home|localdomain|onion|invalid|home\.arpa)\z/D', $host)) {
            return null;
        }
        $port = $parts[2];
        $url = 'https://'.$host.($port === '' || $port === '443' ? '' : ':'.$port).$prefix.self::WEBHOOK_PATH;
        return strlen($url) <= 320 ? $url : null;
    }

    private static function confirmedWebhook(string $expectedUrl): string
    {
        // A browser may have been left open while the site URL was changed.
        $target = self::defaultWebhook() ?? throw new Failure('请先在 XBoard 设置有效的 HTTPS 主站地址');
        if ($target !== $expectedUrl) {
            throw new Failure('主站回调地址已变化，请刷新后重新确认', 409);
        }
        return $target;
    }

    public static function connect(string $token, string $expectedUrl): array
    {
        if (!preg_match('/^[0-9]{5,20}:[A-Za-z0-9_-]{20,200}$/D', $token)) {
            throw new Failure('机器人 Token 格式不正确');
        }
        if (hash_equals((string) admin_setting('telegram_bot_token', ''), $token)) {
            throw new Failure('请使用独立机器人，不要复用 XBoard 现有机器人的 Token');
        }
        $url = self::confirmedWebhook($expectedUrl);
        $old = Store::read('bot');
        if (!empty($old['pending'])) {
            throw new Failure('机器人操作等待恢复，请点击恢复连接操作', 409);
        }
        $same = !empty($old['token']) && hash_equals($old['token'], $token);
        if (!empty($old['connected']) && !$same) {
            throw new Failure('请先断开当前机器人，再连接另一只机器人');
        }
        if (!empty($old['connected']) && $old['webhook_url'] !== $url) {
            throw new Failure('机器人已连接，请使用「主站回调」同步地址并保留绑定', 409);
        }
        $me = self::call($token, 'getMe');
        if (empty($me['is_bot']) || empty($me['username'])) {
            throw new Failure('Token 未对应有效机器人');
        }
        $remote = self::call($token, 'getWebhookInfo');
        if (!empty($remote['url']) && $remote['url'] !== $url) {
            throw new Failure('此机器人已连接其他 Webhook；请使用新机器人或先在原服务解除连接');
        }
        Store::locked('bot', function ($current) use ($old, $same, $token, $me, $url) {
            if ($current !== $old) {
                throw new Failure('机器人状态已变化，请刷新后重试', 409);
            }
            $state = $same ? $old : ['epoch' => bin2hex(random_bytes(16)), 'owner_id' => null, 'admin_id' => null];
            $state = array_replace($state, ['token' => $token, 'secret' => bin2hex(random_bytes(32)), 'username' => $me['username'], 'webhook_url' => $url, 'connected' => false, 'pending' => 'connect']);
            Store::put('bot', $state);
        });
        return self::recover();
    }

    private static function webhookRevision(array $s): string
    {
        return hash('sha256', json_encode([$s['epoch'] ?? null, $s['webhook_url'] ?? null, $s['pending'] ?? null,
            $s['pending_webhook_url'] ?? null, $s['webhook_change'] ?? null], JSON_THROW_ON_ERROR));
    }

    public static function changeWebhook(string $expectedUrl, string $revision): array
    {
        $target = self::confirmedWebhook($expectedUrl);
        $old = Store::read('bot');
        if (empty($old['connected']) || !empty($old['pending']) || !hash_equals(self::webhookRevision($old), $revision)) {
            throw new Failure('机器人连接状态已变化，请刷新后重试', 409);
        }
        if ($target === $old['webhook_url']) {
            return self::summary();
        }
        // Check the existing webhook before saving a recoverable change.
        self::checkRemote($old, [$old['webhook_url']]);
        $pending = Store::locked('bot', function ($s) use ($old, $target) {
            if ($s !== $old) {
                throw new Failure('机器人状态已变化，请刷新后重试', 409);
            }
            $s['pending'] = 'webhook';
            $s['pending_webhook_url'] = $target;
            $s['pending_secret'] = bin2hex(random_bytes(32));
            $s['webhook_change'] = bin2hex(random_bytes(16));
            Store::put('bot', $s);
            return $s;
        });
        self::finishWebhook($pending);
        return self::summary();
    }

    public static function restoreWebhook(string $revision): array
    {
        $pending = Store::locked('bot', function ($s) use ($revision) {
            if (($s['pending'] ?? null) !== 'webhook' || !hash_equals(self::webhookRevision($s), $revision)) {
                throw new Failure('没有可撤回的回调修改，请刷新状态', 409);
            }
            $s['pending'] = 'webhook_restore';
            Store::put('bot', $s);
            return $s;
        });
        self::finishWebhook($pending);
        return self::summary();
    }

    private static function checkRemote(array $s, array $allowed): void
    {
        $url = self::call($s['token'], 'getWebhookInfo')['url'];
        if ($url !== '' && !in_array($url, $allowed, true)) {
            throw new Failure('机器人 Webhook 已由其他服务接管，请先核对远端设置', 409);
        }
    }

    private static function registerWebhook(string $token, string $url, string $secret): void
    {
        self::call($token, 'setWebhook', ['url' => $url, 'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => false]);
    }

    /** The console lock serializes requests. Keep network calls outside SQL transactions. */
    private static function finishWebhook(array $s): void
    {
        $restore = $s['pending'] === 'webhook_restore';
        $target = $restore ? $s['webhook_url'] : self::confirmedWebhook($s['pending_webhook_url']);
        $secret = $restore ? $s['secret'] : $s['pending_secret'];
        self::checkRemote($s, [$s['webhook_url'], $s['pending_webhook_url']]);
        // A lost reply leaves the remote secret unknown. Reapply the same pair
        // even when Telegram already reports the desired URL.
        self::registerWebhook($s['token'], $target, $secret);
        if (self::call($s['token'], 'getWebhookInfo')['url'] !== $target) {
            throw new Failure('Telegram 未确认回调地址，请刷新状态并恢复操作', 409);
        }
        Store::locked('bot', function ($current) use ($s, $target, $secret) {
            if ($current !== $s) {
                throw new Failure('机器人状态已变化，请刷新后重试', 409);
            }
            $current['webhook_url'] = $target;
            $current['secret'] = $secret;
            unset($current['pending'], $current['pending_webhook_url'], $current['pending_secret']);
            Store::put('bot', $current);
        });
        Diagnostics::record($restore ? 'TELEGRAM_WEBHOOK_RESTORED' : 'TELEGRAM_WEBHOOK_CHANGED');
    }

    /** Reapply the saved operation with the same secret; no new pairing is created. */
    public static function recover(?string $revision = null): array
    {
        $state = Store::read('bot');
        $changing = in_array($state['pending'] ?? null, ['webhook', 'webhook_restore'], true);
        if ($changing !== ($revision !== null) || ($changing && !hash_equals(self::webhookRevision($state), $revision))) {
            throw new Failure('回调操作已变化，请刷新后重试', 409);
        }
        if ($changing) {
            self::finishWebhook($state);
            return self::summary();
        }
        Store::locked('bot', function ($s) {
            $pending = $s['pending'] ?? null;
            if (!$pending) {
                return;
            }
            if ($pending === 'connect') {
                self::confirmedWebhook($s['webhook_url']);
            }
            self::checkRemote($s, [$s['webhook_url']]);
            if ($pending === 'connect') {
                self::registerWebhook($s['token'], $s['webhook_url'], $s['secret']);
                $s['connected'] = true;
                unset($s['pending']);
                Store::put('bot', $s);
                Diagnostics::record('TELEGRAM_CONNECTED');
            } elseif ($pending === 'disconnect') {
                self::call($s['token'], 'deleteWebhook', ['drop_pending_updates' => false]);
                Store::put('bot', []);
                Store::put('pair', []);
                Diagnostics::record('TELEGRAM_DISCONNECTED');
            } else {
                throw new Failure('机器人恢复状态无效，请检查诊断', 409);
            }
        });
        return self::summary();
    }

    public static function summary(): array
    {
        $s = Store::read('bot');
        return ['connected' => (bool) ($s['connected'] ?? false), 'username' => $s['username'] ?? null,
            'pending' => $s['pending'] ?? null, 'owner_id' => $s['owner_id'] ?? null, 'webhook_url' => $s['webhook_url'] ?? null,
            'pending_webhook_url' => $s['pending_webhook_url'] ?? null, 'webhook_revision' => self::webhookRevision($s)];
    }

    public static function pair(int $adminId): string
    {
        return Store::locked('bot', function ($s) use ($adminId) {
            if (empty($s['connected']) || !empty($s['pending'])) {
                throw new Failure('请先连接机器人');
            }
            if (!empty($s['owner_id'])) {
                throw new Failure('机器人已绑定，请先解除绑定');
            }
            $code = bin2hex(random_bytes(16));
            Store::put('pair', ['hash' => hash('sha256', $code), 'admin_id' => $adminId, 'expires_at' => now()->timestamp + 600, 'epoch' => $s['epoch']]);
            return '/bind '.$code;
        });
    }

    public static function unpair(): void
    {
        Store::locked('bot', function ($s) {
            if (!empty($s['pending'])) {
                throw new Failure('请先恢复待确认的机器人操作', 409);
            }
            $s['epoch'] = bin2hex(random_bytes(16));
            $s['owner_id'] = $s['admin_id'] = null;
            Store::put('bot', $s);
            Store::put('pair', []);
        });
    }

    public static function forget(): void
    {
        Store::locked('bot', function ($s) {
            if (!in_array($s['pending'] ?? null, ['connect', 'disconnect'], true)) {
                throw new Failure('仅待恢复操作可清除本地连接，请优先正常断开', 409);
            }
            Store::put('bot', []);
            Store::put('pair', []);
            Diagnostics::record('TELEGRAM_LOCAL_CONNECTION_CLEARED', [], true);
        });
    }
    public static function disconnect(): void
    {
        Store::locked('bot', function ($s) {
            if (empty($s['token'])) {
                return;
            }
            if (!empty($s['pending']) && $s['pending'] !== 'disconnect') {
                throw new Failure('请先恢复待确认的机器人连接', 409);
            }
            $s['connected'] = false;
            $s['pending'] = 'disconnect';
            Store::put('bot', $s);
        });
        self::recover();
    }
}
