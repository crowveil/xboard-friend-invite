<?php

namespace Plugin\FriendInvite\Services;

final class ConsoleAccess
{
    /** Serialize management across Web workers without an open DB transaction during HTTP calls. */
    public static function serialize(callable $fn): mixed
    {
        return self::locked('console', $fn);
    }

    /** Keep list changes and invitation commits in order without holding a SQL lock over HTTP. */
    public static function synchronize(callable $fn): mixed
    {
        return self::locked('invitations', $fn);
    }

    private static function locked(string $name, callable $fn): mixed
    {
        $directory = storage_path('app/friend-invite');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new Failure('管理锁目录不可写，请检查 storage 权限', 503);
        }
        $file = @fopen($directory.'/'.$name.'.lock', 'c');
        if (!$file) {
            throw new Failure('无法创建管理锁，请检查 storage 权限', 503);
        }
        try {
            $deadline = microtime(true) + 35;
            while (!flock($file, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new Failure('管理操作正在执行，请稍后重试', 409);
                }
                usleep(20000);
            }
            return $fn();
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
