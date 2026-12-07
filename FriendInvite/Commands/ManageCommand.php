<?php

namespace Plugin\FriendInvite\Commands;

use Illuminate\Console\Command;
use Plugin\FriendInvite\Services\{Assets, Diagnostics, Failure, Runtime};

final class ManageCommand extends Command
{
    protected $signature = 'friend-invite:manage {action : selfcheck, repair-assets or diagnose}';
    protected $description = 'Inspect FriendInvite deployment and repair assets';

    public function handle(): int
    {
        try {
            $action = $this->argument('action');
            if ($action === 'repair-assets') {
                Assets::publish(true);
                $result = Assets::inspect();
            } elseif ($action === 'selfcheck') {
                $result = Runtime::check();
            } elseif ($action === 'diagnose') {
                $result = Diagnostics::report();
            } else {
                $this->error('请选择 selfcheck、repair-assets 或 diagnose');
                return self::FAILURE;
            }
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return $action === 'selfcheck' && !self::healthy($result) ? self::FAILURE : self::SUCCESS;
        } catch (Failure $error) {
            $this->error($error->reason);
            return self::FAILURE;
        } catch (\Throwable $error) {
            $this->error(json_encode(Diagnostics::failure('CLI_FAILED', $error), JSON_UNESCAPED_UNICODE));
            return self::FAILURE;
        }
    }

    private static function healthy(array $check): bool
    {
        return $check['runtime']['compatible'] && $check['storage_writable'] && $check['asset_lock_accessible'] && $check['app_key_configured'] &&
            !in_array(false, $check['tables'], true) && !in_array(false, $check['assets'], true);
    }
}
