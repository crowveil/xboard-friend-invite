<?php

namespace Plugin\FriendInvite\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Plugin\FriendInvite\Services\{AccessSync, ConsoleAccess, Diagnostics, Duration, Failure, Invitations, NativeConfig, Outbox, Runtime, Settings, Telegram};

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
            return ['config' => $c, 'cloudflare' => AccessSync::status(), 'revision' => $revision, 'durations' => Duration::OPTIONS, 'plans' => Settings::plans(),
                'readiness' => Settings::readiness(), 'telegram' => Telegram::summary() + [
                    'default_webhook_url' => Telegram::defaultWebhook(),
                ], 'page' => $page, 'total' => $result['total'],
                'invitations' => array_map(fn ($row) => Invitations::present($row, $now), $result['rows']),
                'page_size' => $size, 'status' => $status, 'stats' => Invitations::counts(null, $now)];
        });
    }

    public function save(Request $request)
    {
        return $this->action(function () use ($request) {
            $data = $request->validate(['accepting' => 'required|boolean', 'plan_ids' => 'present|array', 'plan_ids.*' => 'integer|min:1', 'invite_days' => 'required|integer|min:1|max:90', 'register_url' => 'required|string|max:1000', 'revision' => 'required|string|size:64',
                'access_enabled' => 'sometimes|required|boolean', 'mail_enabled' => 'sometimes|required|boolean',
                'sync_minutes' => 'sometimes|required|integer|min:1|max:1440', 'account_id' => 'nullable|string|max:32',
                'api_token' => 'nullable|string|max:512', 'list_id' => 'nullable|string|max:36']);
            $saved = Settings::save($data, $data['revision']);
            return ['ok' => true, 'revision' => Settings::revision($saved)];
        });
    }

    private function cloudflare(Request $request, string $operation)
    {
        return $this->action(function () use ($request, $operation) {
            $rules = ['account_id' => 'required|string|size:32', 'api_token' => 'nullable|string|max:512'];
            if ($operation === 'create') {
                $rules['name'] = 'required|string|max:100';
            } elseif ($operation === 'preview') {
                $rules += ['list_id' => 'required|string|size:36', 'accepting' => 'required|boolean',
                    'plan_ids' => 'sometimes|array', 'plan_ids.*' => 'integer|min:1'];
            }
            $input = $request->validate($rules);
            $client = AccessSync::client(AccessSync::credentials($input));
            return match ($operation) {
                'lists' => ['lists' => $client->lists()],
                'create' => ['list' => $client->create($input['name'])],
                'preview' => AccessSync::preview($client, $input['list_id'], [
                    'accepting' => (bool) $input['accepting'], 'plan_ids' => $input['plan_ids'] ?? Settings::get()['plan_ids'],
                ]),
            };
        });
    }

    public function cloudflareLists(Request $request)
    {
        return $this->cloudflare($request, 'lists');
    }

    public function cloudflareCreate(Request $request)
    {
        return $this->cloudflare($request, 'create');
    }

    public function cloudflarePreview(Request $request)
    {
        return $this->cloudflare($request, 'preview');
    }

    public function cloudflareSync()
    {
        return $this->action(fn () => ['cloudflare' => AccessSync::run()]);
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

    public function recover(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['revision' => 'sometimes|required|string|size:64']);
            return ['telegram' => Telegram::recover($v['revision'] ?? null)];
        }, true);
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
            $v = $request->validate(['token' => 'required|string|max:240', 'expected_url' => 'required|string|max:320', 'webhook_domain' => 'missing']);
            return ['telegram' => Telegram::connect(trim($v['token']), $v['expected_url'])];
        }, true);
    }

    public function changeWebhook(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['expected_url' => 'required|string|max:320', 'webhook_domain' => 'missing',
                'revision' => 'required|string|size:64', 'confirm' => 'required|accepted']);
            return ['telegram' => Telegram::changeWebhook($v['expected_url'], $v['revision'])];
        }, true);
    }

    public function restoreWebhook(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['revision' => 'required|string|size:64', 'confirm' => 'required|accepted']);
            return ['telegram' => Telegram::restoreWebhook($v['revision'])];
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
