<?php

namespace Plugin\FriendInvite\Services;

use Illuminate\Support\Facades\File;

final class Assets
{
    private const FILES = ['console.html', 'console.css', 'console.js', 'kit.js', 'kit.css'];

    public static function inspect(): array
    {
        return self::inspectDirectory(self::destination());
    }

    private static function destination(): string
    {
        return public_path('plugins/'.Settings::CODE);
    }

    private static function source(): string
    {
        return dirname(__DIR__).'/resources/assets';
    }

    private static function inspectDirectory(string $directory): array
    {
        $result = [];
        foreach (self::FILES as $name) {
            $source = self::source().'/'.$name;
            $path = $directory.'/'.$name;
            $hash = is_file($source) ? @hash_file('sha256', $source) : false;
            $result[$name] = $hash !== false && is_file($path) && @hash_file('sha256', $path) === $hash;
        }
        return $result;
    }

    private static function lockDirectory(): string
    {
        return storage_path('app/friend-invite');
    }

    public static function lockAccessible(): bool
    {
        $directory = self::lockDirectory();
        $path = $directory.'/assets.lock';
        if (!is_dir($directory) || !is_writable($directory) || !is_executable($directory) || !is_file($path)) {
            return false;
        }
        $lock = @fopen($path, 'r+');
        if (!$lock) {
            return false;
        }

        return fclose($lock);
    }

    private static function locked(callable $operation): void
    {
        $directory = self::lockDirectory();
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create asset lock directory');
        }
        $lock = @fopen($directory.'/assets.lock', 'c');
        if (!$lock) {
            throw new \RuntimeException('Cannot open asset lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot acquire asset lock');
            }
            $operation($directory.'/assets-pending');
        } finally {
            fclose($lock);
        }
    }

    public static function publish(bool $force = false): void
    {
        try {
            self::locked(function (string $marker) use ($force) {
                $destination = self::destination();
                $backup = dirname($destination).'/.'.Settings::CODE.'-assets-previous';
                if (!$force && (!Settings::enabled() || (is_dir($destination) && !is_file($marker)))) {
                    return;
                }
                if (file_put_contents($marker, 'pending', LOCK_EX) === false) {
                    throw new \RuntimeException('Cannot mark asset publication');
                }
                // Recover the previous set if a worker stopped between the two renames.
                if (is_dir($backup) && !file_exists($destination) && !@rename($backup, $destination)) {
                    throw new \RuntimeException('Cannot restore previous assets');
                }
                $stage = dirname($destination).'/.'.Settings::CODE.'-assets-'.bin2hex(random_bytes(8));
                File::ensureDirectoryExists($stage);
                try {
                    foreach (self::FILES as $name) {
                        if (!@copy(self::source().'/'.$name, $stage.'/'.$name)) {
                            throw new \RuntimeException('Cannot stage public assets');
                        }
                    }
                    if (in_array(false, self::inspectDirectory($stage), true)) {
                        throw new \RuntimeException('Staged public assets failed integrity check');
                    }
                    if (is_dir($backup) && !File::deleteDirectory($backup)) {
                        throw new \RuntimeException('Cannot clear previous asset backup');
                    }
                    $hadPrevious = file_exists($destination);
                    if ($hadPrevious && (!is_dir($destination) || !@rename($destination, $backup))) {
                        throw new \RuntimeException('Cannot back up public assets');
                    }
                    if (!@rename($stage, $destination)) {
                        if ($hadPrevious) {
                            @rename($backup, $destination);
                        }
                        throw new \RuntimeException('Cannot publish staged assets');
                    }
                    File::deleteDirectory($backup);
                    @unlink($marker);
                } finally {
                    File::deleteDirectory($stage);
                }
            });
        } catch (\Throwable $e) {
            Diagnostics::failure('ASSET_LIFECYCLE_FAILED', $e);
            if ($force) {
                throw new Failure('控制台资源发布失败，请检查目录权限', 500);
            }
        }
    }

    public static function remove(): void
    {
        self::locked(function (string $marker) {
            $destination = self::destination();
            $backup = dirname($destination).'/.'.Settings::CODE.'-assets-previous';
            foreach ([$destination, $backup] as $directory) {
                if (is_dir($directory) && !File::deleteDirectory($directory)) {
                    throw new Failure('控制台资源清理失败，请检查目录权限', 500);
                }
            }
            @unlink($marker);
        });
    }
}
