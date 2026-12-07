<?php

namespace Plugin\FriendInvite\Services;

use App\Services\Plugin\PluginConfigService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

final class NativeConfig extends PluginConfigService
{
    public function __construct(private readonly PluginConfigService $inner)
    {
    }

    public static function origin(Request $request): string
    {
        $root = $request->getSchemeAndHttpHost();
        if ((bool) admin_setting('force_https', false)) {
            $root = preg_replace('/^http:/', 'https:', $root);
        }
        return $root.rtrim($request->getBasePath(), '/');
    }

    public function getConfig(string $code): array
    {
        $config = $this->inner->getConfig($code);
        if ($code !== Settings::CODE || !isset($config['console_url'])) {
            return $config;
        }

        $config['console_url']['value'] = '';
        $request = app()->bound('request') ? app('request') : null;
        if ($request instanceof Request && Settings::enabled()) {
            try {
                $config['console_url']['value'] = self::origin($request).'/plugins/'.Settings::CODE.'/console.html';
            } catch (SuspiciousOperationException) {
                // An invalid request host should not break the config form.
            }
        }
        return $config;
    }

    public function updateConfig(string $code, array $config): bool
    {
        if ($code === Settings::CODE) {
            unset($config['console_url']);
            if (!$config) {
                return true;
            }
        }
        return $this->inner->updateConfig($code, $config);
    }

    public function getDbConfig(string $code): array
    {
        return $this->inner->getDbConfig($code);
    }
}
