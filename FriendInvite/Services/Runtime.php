<?php

namespace Plugin\FriendInvite\Services;

use Illuminate\Support\Facades\Schema;

final class Runtime
{
    public static function inspect(): array
    {
        $interfaces = [];
        $expected = [
            Settings::class => ['revision' => 1, 'debug' => 1],
            Assets::class => ['publish' => 1, 'inspect' => 0],
            ConsoleAccess::class => ['serialize' => 1],
            Invitations::class => ['page' => 5, 'counts' => 2, 'present' => 2, 'revoke' => 2, 'create' => 3],
            Bot::class => ['receive' => 1, 'notifyClaim' => 2],
            BotUi::class => ['ensureKeyboard' => 1, 'render' => 4, 'deliver' => 2],
            Outbox::class => ['enqueue' => 4],
            Telegram::class => ['call' => 3, 'recover' => 0],
            Diagnostics::class => ['failure' => 2],
        ];
        foreach ($expected as $class => $methods) {
            foreach ($methods as $method => $parameters) {
                $interfaces[class_basename($class).'::'.$method] = is_callable([$class, $method]) &&
                    (new \ReflectionMethod($class, $method))->getNumberOfParameters() === $parameters;
            }
        }
        return ['compatible' => !in_array(false, $interfaces, true), 'interfaces' => $interfaces, 'process_id' => getmypid()];
    }

    public static function requireSupported(): void
    {
        if (!self::inspect()['compatible']) {
            throw new Failure('PLUGIN_RESTART_REQUIRED：请更新完整插件并重启常驻 PHP 进程', 503);
        }
    }

    public static function check(): array
    {
        $tables = [];
        foreach (['state', 'invitations', 'updates', 'outbox', 'events'] as $name) {
            try {
                $tables[$name] = Schema::hasTable('friend_invite_'.$name);
            } catch (\Throwable) {
                $tables[$name] = false;
            }
        }
        $assets = array_replace(array_fill_keys(['console.html', 'console.css', 'console.js', 'kit.js', 'kit.css'], false), Assets::inspect());
        return ['runtime' => self::inspect(), 'tables' => $tables, 'assets' => $assets,
            'storage_writable' => is_writable(storage_path()), 'asset_lock_accessible' => Assets::lockAccessible(), 'app_key_configured' => (bool) config('app.key')];
    }
}
