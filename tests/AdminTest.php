<?php

use App\Models\{InviteCode, Plugin, User};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Services\Plugin\{PluginConfigService, PluginManager};
use Plugin\FriendInvite\Services\{Diagnostics, Failure, Invitations, Settings, Store};

final class AdminTest extends InviteTestCase
{
    public function testNativeConfigUsesProxyOriginAndNeverPersistsConsoleFields(): void
    {
        $service = app(PluginConfigService::class);
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PREFIX);
        try {
            $request = Request::create('http://panel.example.test/', 'GET', [], [], [], [
                'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_X_FORWARDED_PORT' => '8443', 'HTTP_X_FORWARDED_PREFIX' => '/panel',
            ]);
            $this->app->instance('request', $request);
            $config = $service->getConfig('friend_invite');
            self::assertSame('https://panel.example.test:8443/panel/plugins/friend_invite/console.html', $config['console_url']['value']);
            $this->app->instance('request', Request::create('http://panel.example.test:8080/'));
            $GLOBALS['test_settings']['force_https'] = true;
            self::assertSame('https://panel.example.test:8080/plugins/friend_invite/console.html', $service->getConfig('friend_invite')['console_url']['value']);
        } finally {
            Request::setTrustedProxies([], 0);
        }
        $before = Plugin::where('code', 'friend_invite')->firstOrFail()->getRawOriginal();
        self::assertTrue($service->updateConfig('friend_invite', ['console_url' => 'https://other.example.test']));
        self::assertSame($before, Plugin::where('code', 'friend_invite')->firstOrFail()->getRawOriginal());
    }

    public function testAllAdminRoutesRejectUnauthorizedAndDisabledRequests(): void
    {
        $admin = User::findOrFail(1);
        $regular = User::create(['email' => 'ordinary@example.test']);
        $banned = User::create(['email' => 'banned@example.test', 'is_admin' => true, 'banned' => true]);
        foreach ([null, $regular, $banned, $admin] as $user) {
            app('auth')->admin = $user;
            Plugin::where('code', 'friend_invite')->update(['is_enabled' => $user !== $admin]);
            foreach (['session', 'session?probe=1', 'state', 'export', 'preflight'] as $path) {
                self::assertSame(403, $this->route('admin/'.$path)->getStatusCode(), $path);
            }
            foreach (['settings', 'create', 'revoke', 'debug', 'telegram/connect', 'telegram/webhook', 'telegram/webhook/restore', 'telegram/pair', 'telegram/unpair', 'telegram/disconnect', 'telegram/recover', 'telegram/forget', 'messages'] as $path) {
                self::assertSame(403, $this->route('admin/'.$path, [])->getStatusCode(), $path);
            }
        }
    }

    public function testAdminSessionAndStateUseTheAuthenticatedPanelSession(): void
    {
        self::assertSame(['ok' => true], $this->adminData('session?probe=1'));
        $session = $this->adminData('session');
        self::assertTrue($session['capabilities']['kit_console']);
        self::assertArrayNotHasKey('config', $session);
        self::assertArrayNotHasKey('access', $session);
        self::assertArrayNotHasKey('access', $this->adminData('state'));
        $routes = app('router')->getRoutes();
        foreach (['renew', 'close'] as $action) {
            $request = Request::create('/api/v1/friend-invite/admin/'.$action, 'POST');
            self::assertFalse(collect($routes)->contains(fn ($route) => $route->matches($request)));
        }
    }

    public function testStatusFilteringCountsAndStablePagination(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $now = now()->timestamp;
        $pending = [];
        for ($i = 0; $i < 21; $i++) {
            $pending[] = $this->invite()['id'];
        }
        // Every row has the same created_at, so the second sort key defines the page boundary.
        rsort($pending, SORT_STRING);
        $used = $this->invite()['id'];
        $revoked = $this->invite()['id'];
        $expired = $this->invite()['id'];
        Invitations::table()->whereIn('id', [$used, $revoked, $expired])->update(['expires_at' => $now]);
        Invitations::table()->whereIn('id', [$used, $revoked])->update(['revoked' => true]);
        Invitations::table()->where('id', $used)->update(['used_by' => 1]);
        $stats = ['pending' => 21, 'used' => 1, 'expired' => 1, 'revoked' => 1];
        $all = $this->adminData('state');
        self::assertSame('all', $all['status']);
        self::assertSame(24, $all['total']);
        self::assertSame(20, $all['page_size']);
        self::assertEquals($all, $this->adminData('state?status=all'));
        foreach ([1, 2, 3] as $page) {
            $state = $this->adminData('state?status=pending&page='.$page);
            self::assertSame($stats, $state['stats']);
            self::assertSame(21, $state['total']);
            self::assertSame($page, $state['page']);
            self::assertSame(array_slice($pending, ($page - 1) * 20, 20), array_column($state['invitations'], 'id'));
            foreach ($state['invitations'] as $row) {
                self::assertSame('pending', $row['state']);
                self::assertNotNull($row['url']);
            }
        }
        foreach (compact('used', 'expired', 'revoked') as $status => $id) {
            $state = $this->adminData('state?status='.$status);
            self::assertSame($stats, $state['stats']);
            self::assertSame(1, $state['total']);
            self::assertSame($id, $state['invitations'][0]['id']);
            self::assertSame($status, $state['invitations'][0]['state']);
            self::assertNull($state['invitations'][0]['url']);
        }
    }

    public function testExpiredCanBeRevokedButClaimedCannot(): void
    {
        $used = $this->invite('year', ['note' => '原始备注']);
        $register = $this->register($used);
        self::assertTrue($register[0]);
        $account = $register[1]->fresh()->getAttributes();
        self::assertSame(422, $this->route('admin/revoke', ['id' => $used['id']])->getStatusCode());
        self::assertSame($account, $register[1]->fresh()->getAttributes());
        $expired = $this->invite();
        Invitations::table()->where('id', $expired['id'])->update(['expires_at' => now()->timestamp]);
        $this->adminData('revoke', ['id' => $expired['id']]);
        $this->adminData('revoke', ['id' => $expired['id']]);
        $row = Invitations::table()->where('id', $expired['id'])->first();
        self::assertSame('revoked', Invitations::present($row)['state']);
        self::assertEquals(InviteCode::STATUS_USED, InviteCode::findOrFail($row->native_id)->status);
        self::assertFalse($this->register($expired, 'other@example.test')[0]);
        self::assertSame(404, $this->route('admin/revoke', ['id' => str_repeat('0', 32)])->getStatusCode());
    }

    private function adminData(string $path, ?array $body = null): array
    {
        $response = $this->route('admin/'.$path, $body);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testBrowserCreateAndRevokeUseOriginalAdminAuthentication(): void
    {
        $v = ['plan_id' => 1,'duration' => 'three_years','note' => '朋友','invite_days' => 7,'request_id' => 'e985d540-e1d2-4b20-9f53-1fa8d660a258'];
        $r = $this->route('admin/create', $v);
        self::assertSame(200, $r->getStatusCode(), $r->getContent());
        $p = json_decode($r->getContent(), true)['invitation'];
        self::assertSame('3 年', $p['duration_label']);
        $v['invite_days'] = 30;
        $v['note'] = '重试不应覆盖';
        self::assertSame($p, $this->adminData('create', $v)['invitation']);
        self::assertSame(1, Invitations::table()->count());
        self::assertSame(1, InviteCode::count());
        self::assertSame(200, $this->route('admin/revoke', ['id' => $p['id']])->getStatusCode());
        self::assertFalse($this->register($p)[0]);
    }
    public function testDisableRevokesCommittedCodesAndRejectsLateIssuance(): void
    {
        $this->invite();
        self::assertTrue(app(PluginManager::class)->disable(Settings::CODE));
        self::assertTrue((bool) Invitations::table()->value('revoked'));
        self::assertSame((int) InviteCode::STATUS_USED, (int) InviteCode::query()->value('status'));

        try {
            $this->invite();
            self::fail('Issuance must check the plugin registration even after the caller passed its gate.');
        } catch (Failure $failure) {
            self::assertSame(422, $failure->status);
        }
        self::assertSame(1, InviteCode::count());
    }

    public function testSettingsCannotOpenUnsafeRegistrationAndDoesNotModifyNativeConfig(): void
    {
        $GLOBALS['test_settings']['invite_force'] = false;
        $r = $this->route('admin/settings', ['revision' => Settings::revision(), 'accepting' => true,'plan_ids' => [1],'invite_days' => 7,'register_url' => 'https://panel.example.test/#/register?code={code}']);
        self::assertSame(422, $r->getStatusCode());
        self::assertFalse(admin_setting('invite_force'));
    }
    public function testDiagnosticsRedactAndDebugExpires(): void
    {
        Store::put('settings', array_replace(Settings::get(), ['debug_until' => time() + 600]));
        Diagnostics::record('TEST', ['token' => 'SECRET','url' => 'SECRET','email' => 'SECRET','plan_id' => 1]);
        $report = Diagnostics::report();
        self::assertCount(1, $report['events']);
        self::assertStringNotContainsString('SECRET', json_encode($report));
        Store::put('settings', array_replace(Settings::get(), ['debug_until' => time() - 1]));
        Diagnostics::record('IGNORED');
        self::assertCount(1, Diagnostics::report()['events']);
    }
    public function testReinstallMigrationRetainsExistingInvitationData(): void
    {
        $p = $this->invite();
        $migration = require dirname(__DIR__).'/FriendInvite/database/migrations/2026_09_17_000001_create_friend_invite_tables.php';
        $migration->down();
        $migration->up();
        self::assertSame(1, Invitations::table()->count());
        self::assertSame($p['id'], Invitations::table()->first()->id);
    }
    public function testPausedInvitesAllowEmptyPlanSelection(): void
    {
        $r = $this->route('admin/settings', ['revision' => Settings::revision(), 'accepting' => false,'plan_ids' => [],'invite_days' => 7,'register_url' => 'https://panel.example.test/#/register?code={code}']);
        self::assertSame(200, $r->getStatusCode(), $r->getContent());
        self::assertSame([], Settings::get()['plan_ids']);
    }
}
