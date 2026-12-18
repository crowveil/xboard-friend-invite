<?php

use App\Models\{InviteCode, Plugin, User};
use App\Services\Plugin\PluginManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, DB, Http};
use Plugin\FriendInvite\Services\{AccessSync, Diagnostics, InvitationMail, Invitations, Maintenance, Settings, Store};

final class AccessIntegrationTest extends InviteTestCase
{
    private const AUTH = ['account_id' => '0123456789abcdef0123456789abcdef', 'api_token' => 'synthetic-access-credential'];
    private const LIST = ['id' => '11111111-2222-4333-8444-555555555555', 'name' => 'Invitations', 'type' => 'EMAIL'];
    private const INPUT = ['plan_id' => 1, 'duration' => 'month', 'invite_days' => 2, 'email' => 'friend@example.test',
        'note' => 'Private note', 'request_id' => 'f8133192-1f67-40bb-9889-e450af607002'];
    private array $items = [];
    private array $mail = [];
    private int $writes = 0;
    private string $mode = 'ok';
    private ?Closure $onWrite = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-04-03 10:00:00');
        $GLOBALS['test_settings']['email_verify'] = true;
        $this->app->instance('test.invitation-mail', function ($message) {
            $this->mail[] = $message;
            return ['error' => null, 'config' => ['password' => 'not-for-export']];
        });
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $data = self::LIST;
            $status = 200;
            if ($request->method() === 'PATCH') {
                $this->writes++;
                if ($this->mode === 'rejected') {
                    return Http::response(['errors' => [['message' => 'private-provider-response']]], 403);
                }
                $payload = $request->data();
                if ($this->mode !== 'ignore') {
                    $this->items = array_values(array_diff(array_merge($this->items, array_column($payload['append'] ?? [], 'value')), $payload['remove'] ?? []));
                }
                if ($this->onWrite) {
                    ($this->onWrite)();
                }
                if ($this->mode === 'lost') {
                    $status = 504;
                }
            } elseif (str_ends_with($path, '/items')) {
                $data = array_map(fn ($email) => ['value' => $email], $this->items);
                if (!$data && $this->mode === 'null-empty') {
                    $data = null;
                }
            } elseif (str_ends_with($path, '/lists') && $request->method() === 'GET') {
                $data = [self::LIST];
            } else {
                $data['count'] = count($this->items);
            }
            return Http::response(['success' => true, 'result' => $data], $status);
        });
    }

    private function api(string $action, ?array $input = null, int $status = 200): array
    {
        $response = $this->route('admin/'.$action, $input);
        self::assertSame($status, $response->getStatusCode(), $action.' '.$response->getContent());
        self::assertStringNotContainsString(self::AUTH['api_token'], $response->getContent());
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(array $changes = [], int $status = 200): void
    {
        $this->api('settings', $changes + ['revision' => Settings::revision()] + Settings::get(), $status);
    }

    private function enable(bool $mail = false): void
    {
        $this->save(self::AUTH + ['access_enabled' => true, 'list_id' => self::LIST['id'], 'mail_enabled' => $mail]);
    }

    private function assertList(string ...$expected): void
    {
        self::assertEqualsCanonicalizing(array_merge(['admin@example.test'], $expected), $this->items);
    }

    public function testAdminEndpointsAndPreviewAreSeparateFromBindingAndSync(): void
    {
        $this->items = ['old@example.test'];
        $params = self::AUTH + ['list_id' => self::LIST['id'], 'accepting' => true];
        $list = $this->api('cloudflare/create', self::AUTH + ['name' => self::LIST['name']])['list'];
        self::assertSame([$list], $this->api('cloudflare/lists', self::AUTH)['lists']);
        self::assertSame(['count' => 1, 'kept' => 0, 'added' => 1, 'removed' => 1], $this->api('cloudflare/preview', $params));
        self::assertSame(0, $this->writes);
        self::assertSame([], Store::read('cloudflare'));
        $this->enable();
        $this->assertList();
        $state = $this->api('state');
        self::assertTrue($state['cloudflare']['has_token']);
        self::assertSame(self::LIST['name'], $state['config']['list_name']);
        self::assertSame(1, $state['cloudflare']['removed']);
        self::assertStringNotContainsString(self::AUTH['api_token'], DB::table('friend_invite_state')->where('key', 'cloudflare')->value('value'));
        self::assertStringNotContainsString(self::AUTH['api_token'], json_encode(Diagnostics::report()));
        $this->api('cloudflare/lists', ['account_id' => str_repeat('b', 32)], 422);
        $this->api('cloudflare/lists', ['account_id' => self::AUTH['account_id']]);
        $this->api('cloudflare/sync', []);
        self::assertSame(1, $this->writes);
        app('auth')->admin = null;
        foreach (['lists', 'create', 'preview', 'sync'] as $path) {
            $this->api('cloudflare/'.$path, [], 403);
        }
    }

    public function testEmptyPreviewDoesNotBindOrWriteAndTheFirstSyncVerifiesItsChanges(): void
    {
        $this->mode = 'null-empty';
        $params = self::AUTH + ['list_id' => self::LIST['id'], 'accepting' => true];
        $preview = $this->api('cloudflare/preview', $params);
        self::assertSame(['count' => 1, 'kept' => 0, 'added' => 1, 'removed' => 0], $preview);
        self::assertSame(0, $this->writes);
        self::assertSame([], Store::read('cloudflare'));
        self::assertFalse(Settings::get()['access_enabled']);

        $this->enable();
        self::assertSame(1, $this->writes);
        $this->assertList();
        self::assertSame(['count' => 1, 'kept' => 1, 'added' => 0, 'removed' => 0], $this->api('cloudflare/preview', $params));
        self::assertSame([], $this->mail);
    }

    public function testUnbannedAccountsOldInvitesAndRepeatChecksUseExactlyTheSameRules(): void
    {
        $user = User::create(['email' => 'expired@example.test', 'expired_at' => 1, 'transfer_enable' => 0]);
        $banned = User::create(['email' => 'banned@example.test', 'banned' => true]);
        $this->invite();
        $legacy = $this->invite('month', ['email' => 'old@example.test']);
        $this->invite('month', ['email' => $banned->email]);
        $this->items = ['banned@example.test'];
        $this->enable(true);
        $this->assertList('expired@example.test', 'old@example.test');
        self::assertSame([], $this->mail);
        $user->update(['email' => 'changed@example.test']);
        User::whereKey($banned->id)->update(['banned' => false]);
        Maintenance::run();
        self::assertSame(1, $this->writes);
        Carbon::setTestNow(now()->addMinutes(5));
        Maintenance::run();
        $this->assertList('changed@example.test', 'old@example.test', 'banned@example.test');
        User::whereKey($banned->id)->update(['banned' => true]);
        $user->delete();
        Invitations::revoke($legacy['id']);
        $this->api('cloudflare/sync', []);
        $this->assertList();
        $this->api('create', ['email' => $banned->email] + self::INPUT, 422);
        self::assertSame([], $this->mail);
    }

    public function testNativeEmailPolicyRunsBeforeGrantAndDebugChangesDoNotInvalidateGrant(): void
    {
        $this->enable(true);
        $writes = $this->writes;
        $GLOBALS['test_settings']['email_whitelist_enable'] = true;
        $GLOBALS['test_settings']['email_gmail_limit_enable'] = true;
        foreach (['friend@other.test', 'first.last@example.test', 'friend+alias@example.test'] as $email) {
            $this->api('create', ['email' => $email] + self::INPUT, 422);
        }
        self::assertSame($writes, $this->writes);
        self::assertSame([], $this->mail);
        $this->onWrite = fn () => Settings::debug(true);
        $this->api('create', self::INPUT);
        $this->assertList(self::INPUT['email']);
        self::assertCount(1, $this->mail);
    }

    public function testOnlyClaimablePlansCanGrantAccessAndPreviewUsesTheDraft(): void
    {
        $this->enable();
        $this->api('create', self::INPUT);
        $this->assertList(self::INPUT['email']);
        $preview = $this->api('cloudflare/preview', self::AUTH + ['list_id' => self::LIST['id'], 'accepting' => true, 'plan_ids' => []]);
        self::assertSame(1, $preview['removed']);
        $this->assertList(self::INPUT['email']);
        DB::table('v2_plan')->where('id', 1)->update(['transfer_enable' => 0]);
        AccessSync::run();
        $this->assertList();
        DB::table('v2_plan')->where('id', 1)->update(['transfer_enable' => 10]);
        AccessSync::run();
        $this->assertList(self::INPUT['email']);
    }

    public function testPauseResumeExpirationAndDisablingDoNotClearTheExternalList(): void
    {
        $this->enable();
        $this->api('create', self::INPUT);
        $this->assertList(self::INPUT['email']);
        $this->save(['accepting' => false]);
        Maintenance::run();
        $this->assertList();
        $this->save(['accepting' => true]);
        Maintenance::run();
        $this->assertList(self::INPUT['email']);
        Carbon::setTestNow(now()->addDays(2));
        Maintenance::run();
        $this->assertList();
        $p = $this->invite('month', ['email' => 'second@example.test']);
        $count = count(Http::recorded());
        $this->save(['access_enabled' => false]);
        Invitations::revoke($p['id']);
        Maintenance::run();
        $this->assertList('second@example.test');
        self::assertCount($count, Http::recorded());
        $this->save(['access_enabled' => true]);
        $this->assertList();
        $this->invite('month', ['email' => 'last@example.test']);
        self::assertTrue(app(PluginManager::class)->disable(Settings::CODE));
        Maintenance::run();
        $this->assertList('last@example.test');
        self::assertSame(0, Invitations::table()->where('revoked', false)->count());
    }

    public function testOverlappingInvitationsAndClaimCarryForwardWithoutASecondEmail(): void
    {
        $this->enable(true);
        $first = $this->api('create', self::INPUT)['invitation'];
        $second = $this->invite('year', ['email' => 'Friend@example.test']);
        Invitations::revoke($first['id']);
        AccessSync::run();
        $this->assertList(self::INPUT['email']);
        Cache::put(App\Utils\CacheKey::get('EMAIL_VERIFY_CODE', self::INPUT['email']), '123456', 600);
        self::assertTrue($this->register($second, self::INPUT['email'], ['email_code' => '123456'])[0]);
        Carbon::setTestNow(now()->addDays(9));
        Maintenance::run();
        $this->assertList(self::INPUT['email']);
        self::assertCount(2, $this->mail);
        self::assertSame(2, $this->writes);
    }

    public function testBothSwitchesGateMailOnVerifiedSyncAndDoNotRepeatSideEffects(): void
    {
        $this->enable(true);
        $this->api('create', ['email' => ''] + self::INPUT, 422);
        $this->api('create', ['email' => str_repeat('t', 55).'@example.test'] + self::INPUT, 422);
        $this->api('create', ['email' => 'admin@example.test'] + self::INPUT, 422);
        $this->assertList();
        $this->onWrite = function () {
            if (DB::transactionLevel() !== 0 || Invitations::table()->count() || InviteCode::count() || $this->mail) {
                throw new RuntimeException('Unexpected order');
            }
        };
        $p = $this->api('create', self::INPUT)['invitation'];
        self::assertSame('sent', $p['mail_status']);
        self::assertSame($p, $this->api('create', self::INPUT)['invitation']);
        InvitationMail::deliver($p['id']);
        Maintenance::run();
        $this->assertList(self::INPUT['email']);
        self::assertCount(1, $this->mail);
        self::assertSame(2, $this->writes);
        $message = $this->mail[0];
        self::assertSame($p['email'], $message['email']);
        self::assertSame($p['url'], $message['template_value']['url']);
        self::assertStringContainsString($p['url'], $message['template_value']['content']);
        self::assertStringNotContainsString(self::INPUT['note'], json_encode($message));
        $export = json_encode($this->api('export'));
        foreach ([$p['email'], $this->code($p), 'not-for-export'] as $secret) {
            self::assertStringNotContainsString($secret, $export);
        }
    }

    #[PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testUnconfirmedAccessNeverIssuesAndReconciliationDoesNotResurrect(string $mode): void
    {
        $this->enable(true);
        $this->mode = $mode;
        $reply = $this->api('create', self::INPUT, 422);
        self::assertStringContainsString('邀请创建失败', $reply['error']);
        self::assertStringNotContainsString('private-provider-response', $reply['error']);
        self::assertNotEmpty($this->api('state')['cloudflare']['error']);
        if ($mode === 'lost') {
            $this->assertList(self::INPUT['email']);
        }
        $this->mode = 'ok';
        $this->api('create', self::INPUT, 422);
        Carbon::setTestNow(now()->addMinutes(5));
        Maintenance::run();
        $this->assertList();
        self::assertSame(0, Invitations::table()->count());
        self::assertSame(0, InviteCode::count());
        self::assertSame([], $this->mail);
        $this->api('create', ['request_id' => 'e582d1f7-4357-4c20-b4f4-123456789021'] + self::INPUT);
        self::assertCount(1, $this->mail);
    }

    public static function failures(): array
    {
        return [['rejected'], ['lost'], ['ignore']];
    }

    public function testLocalDisableBetweenSyncAndIssueCannotLeaveAValidCode(): void
    {
        $this->enable(true);
        $this->onWrite = fn () => Plugin::where('code', Settings::CODE)->update(['is_enabled' => false]);
        $this->api('create', self::INPUT, 422);
        self::assertSame(0, InviteCode::count());
        self::assertSame([], $this->mail);
    }

    public function testRecoveryOnlySubmitsUnattemptedMailForStillEligibleInvitations(): void
    {
        // Reproduce a process stopping after the invitation commit and before the first claim.
        $valid = $this->invite('month', ['email' => 'valid@example.test']);
        $revoked = $this->invite('month', ['email' => 'revoked@example.test']);
        $changed = $this->invite('month', ['email' => 'changed@example.test']);
        $this->save(['mail_enabled' => true]);
        foreach ([$valid, $revoked, $changed] as $invite) {
            $row = Invitations::table()->where('id', $invite['id']);
            $details = Store::unpack($row->value('details'));
            $details['mail_status'] = 'pending';
            $row->update(['details' => Store::pack($details)]);
            Store::put('mail:'.$invite['id'], ['binding' => $invite === $changed ? 'old-binding' : null]);
        }
        Invitations::revoke($revoked['id']);
        Maintenance::run();
        Maintenance::run();
        self::assertSame([$valid['email']], array_column($this->mail, 'email'));
        self::assertSame(0, DB::table('friend_invite_state')->where('key', 'like', 'mail:%')->count());
        foreach ([$revoked, $changed] as $invite) {
            self::assertSame('skipped', Invitations::present(Invitations::table()->where('id', $invite['id'])->first())['mail_status']);
        }
    }

    public function testEmailOnlyNoAccessAndFailedDeliveryKeepsInvite(): void
    {
        $GLOBALS['test_settings']['email_verify'] = false;
        $this->save(['mail_enabled' => true], 422);
        $GLOBALS['test_settings']['email_verify'] = true;
        $this->save(['mail_enabled' => true]);
        $this->api('create', ['email' => ''] + self::INPUT, 422);
        $this->app->instance('test.invitation-mail', fn () => ['error' => 'private-mail-failure']);
        $p = $this->api('create', self::INPUT)['invitation'];
        self::assertSame('failed', $p['mail_status']);
        self::assertNotEmpty($p['url']);
        $this->app->instance('test.invitation-mail', fn () => throw new RuntimeException('private-mail-timeout'));
        $q = $this->invite('month', ['email' => 'second@example.test']);
        self::assertSame('unknown', $q['mail_status']);
        $this->app->instance('test.invitation-mail', function ($message) {
            $this->mail[] = $message;
            return ['error' => null];
        });
        Maintenance::run();
        self::assertSame([], $this->mail);
        $this->save(['mail_enabled' => false]);
        self::assertSame('off', $this->invite()['mail_status']);
        Http::assertNothingSent();
        self::assertStringNotContainsString('private-mail', json_encode(Diagnostics::report()));
    }
}
