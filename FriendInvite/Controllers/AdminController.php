<?php

namespace Plugin\FriendInvite\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Plugin\FriendInvite\Services\{ConsoleAccess, Diagnostics, Duration, Failure, Invitations, NativeConfig, Outbox, Runtime, Settings, Telegram};

final class AdminController
{
    private function action(callable $fn, bool $serialize = false)
    {
        try {
            $admin = Auth::guard('sanctum')->user();
            if (!$admin || !$admin->is_admin || $admin->banned) {
                throw new Failure('需要有效的 XBoard 管理员登录', 403);
            }
            if (!Settings::enabled()) {
                throw new Failure('插件未启用', 403);
            }
            Runtime::requireSupported();
            $data = $serialize ? ConsoleAccess::serialize($fn) : $fn();
            return response()->json($data)->header('Cache-Control', 'private, no-store');
        } catch (Failure $e) {
            return response()->json(['error' => $e->reason], $e->status)->header('Cache-Control', 'no-store');
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status)->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            $diagnostic = Diagnostics::failure('ADMIN_OPERATION_FAILED', $e);
            return response()->json(['error' => '管理操作失败，请按诊断编号检查日志'] + $diagnostic, 500)->header('Cache-Control', 'no-store');
        }
    }

    public function session(Request $request)
    {
        if ($request->boolean('probe')) {
            return $this->action(fn () => ['ok' => true]);
        }

        return $this->action(fn () => [
            'version' => Settings::version(),
            'summary' => [
                'accepting' => Settings::get()['accepting'],
                'invitations' => Invitations::table()->count(),
                'telegram_connected' => Telegram::summary()['connected'],
            ],
            'capabilities' => ['kit_console' => true],
        ]);
    }

    public function state(Request $request)
    {
        return $this->action(function () use ($request) {
            $input = $request->validate(['page' => 'sometimes|required|integer|min:1|max:10000', 'status' => 'sometimes|required|in:all,'.implode(',', Invitations::STATUSES)]);
            $c = Settings::get();
            $revision = Settings::revision($c);
            if (!$c['register_url']) {
                $root = rtrim((string) admin_setting('app_url', ''), '/') ?: NativeConfig::origin($request);
                $c['register_url'] = $root.'/#/register?code={code}';
            }
            $page = (int) ($input['page'] ?? 1);
            $status = $input['status'] ?? 'all';
            $size = 20;
            $now = now()->timestamp;
            $result = Invitations::page(null, $status, $page, $size, $now);
            return ['config' => $c, 'revision' => $revision, 'durations' => Duration::OPTIONS, 'plans' => Settings::plans(),
                'readiness' => Settings::readiness(), 'telegram' => Telegram::summary(), 'page' => $page, 'total' => $result['total'],
                'invitations' => array_map(fn ($row) => Invitations::present($row, $now), $result['rows']),
                'page_size' => $size, 'status' => $status, 'stats' => Invitations::counts(null, $now)];
        });
    }

    public function save(Request $request)
    {
        return $this->action(function () use ($request) {
            $data = $request->validate(['accepting' => 'required|boolean', 'plan_ids' => 'present|array', 'plan_ids.*' => 'integer|min:1', 'invite_days' => 'required|integer|min:1|max:90', 'register_url' => 'required|string|max:1000', 'revision' => 'required|string|size:64']);
            $saved = Settings::save($data, $data['revision']);
            return ['ok' => true, 'revision' => Settings::revision($saved)];
        });
    }

    public function create(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['plan_id' => 'required|integer', 'duration' => 'required|in:'.implode(',', array_keys(Duration::OPTIONS)), 'note' => 'nullable|string|max:120', 'email' => 'nullable|email|max:254', 'invite_days' => 'required|integer|min:1|max:90', 'request_id' => 'required|uuid']);
            return ['invitation' => Invitations::create((int) Auth::guard('sanctum')->user()->id, $v, 'web:'.$v['request_id'])];
        });
    }

    public function revoke(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['id' => 'required|string|regex:/\A[a-f0-9]{32}\z/']);
            Invitations::revoke($v['id']);
            return ['ok' => true];
        });
    }

    public function debug(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['enabled' => 'required|boolean']);
            $c = Settings::debug($v['enabled']);
            return ['ok' => true, 'until' => $c['debug_until']];
        });
    }

    public function preflight()
    {
        return $this->action(fn () => Runtime::check());
    }

    public function recover()
    {
        return $this->action(fn () => ['telegram' => Telegram::recover()], true);
    }

    public function forget(Request $request)
    {
        return $this->action(function () use ($request) {
            $request->validate(['confirm' => 'required|accepted']);
            Telegram::forget();
            return ['ok' => true];
        }, true);
    }

    public function messages(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['action' => 'required|in:list,retry,discard', 'id' => 'required_unless:action,list|string|size:64']);
            return Outbox::manage($v['action'], $v['id'] ?? null);
        });
    }

    public function export()
    {
        return $this->action(fn () => Diagnostics::report());
    }

    public function connect(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['token' => 'required|string|max:240']);
            return ['telegram' => Telegram::connect(trim($v['token']), NativeConfig::origin($request))];
        }, true);
    }

    public function pair()
    {
        return $this->action(fn () => ['command' => Telegram::pair((int) Auth::guard('sanctum')->user()->id)], true);
    }

    public function unpair()
    {
        return $this->action(function () {
            Telegram::unpair();
            return ['ok' => true];
        }, true);
    }

    public function disconnect()
    {
        return $this->action(function () {
            Telegram::disconnect();
            return ['ok' => true];
        }, true);
    }
}
