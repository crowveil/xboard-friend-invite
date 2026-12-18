<?php

use App\Models\User;
use Illuminate\Support\Facades\{DB, File, Http, Schema};
use Plugin\FriendInvite\Services\{Assets, ConsoleAccess, Diagnostics, Failure, Outbox, Runtime, Settings, Store, Telegram};

final class RecoveryTest extends InviteTestCase
{
    public function testBootRepairsMissingPublicDirectoryAndExplicitRepairUpdatesPartialDirectory(): void
    {
        $plugin = new Plugin\FriendInvite\Plugin('friend_invite');
        File::deleteDirectory(public_path('plugins/friend_invite'));
        $plugin->boot();
        self::assertNotContains(false, Assets::inspect());
        unlink(public_path('plugins/friend_invite/kit.js'));
        $plugin->boot();
        self::assertFalse(Assets::inspect()['kit.js']);
        Assets::publish(true);
        self::assertNotContains(false, Assets::inspect());
        self::assertSame(1, count(Settings::get()['plan_ids']));
    }
    public function testStaleSettingsCannotOverwriteAnotherSaveOrDebug(): void
    {
        $c = Settings::get();
        $revision = Settings::revision();
        Settings::debug(true);
        $r = $this->route('admin/settings', $c + ['revision' => $revision]);
        self::assertSame(409, $r->getStatusCode());
        self::assertGreaterThan(time(), Settings::get()['debug_until']);
        $r = $this->route('admin/settings', array_replace($c, ['invite_days' => 12, 'revision' => Settings::revision()]));
        self::assertSame(200, $r->getStatusCode());
        self::assertSame(12, Settings::get()['invite_days']);
        self::assertGreaterThan(time(), Settings::get()['debug_until']);
    }
    public function testFailedDatabaseDiagnosticsStillWriteSafeFileAndReport(): void
    {
        Schema::drop('friend_invite_events');
        $data = Diagnostics::failure('TEST_FAILURE', new RuntimeException('SECRET-TOKEN'));
        $log = file_get_contents(storage_path('app/friend-invite/diagnostics.jsonl'));
        self::assertStringContainsString($data['trace'], $log);
        self::assertStringNotContainsString('SECRET-TOKEN', $log);
        self::assertNull(Diagnostics::report()['events']);
        self::assertFalse(Runtime::check()['tables']['events']);
    }
    public function testAdminErrorIncludesTraceWithoutExceptionText(): void
    {
        DB::table('friend_invite_state')->where('key', 'settings')->update(['value' => 'bad-encrypted-secret']);
        $r = $this->route('admin/state');
        self::assertSame(500, $r->getStatusCode());
        $body = json_decode($r->getContent(), true);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $body['trace']);
        self::assertArrayHasKey('error_file', $body);
        self::assertStringNotContainsString('bad-encrypted-secret', $r->getContent());
        self::assertStringContainsString($body['trace'], file_get_contents(storage_path('app/friend-invite/diagnostics.jsonl')));
    }
    public function testFailedWebhookChangePersistsIntentThroughAdminEndpointAndRecoversSameSecret(): void
    {
        $attempts = 0;
        $secrets = [];
        Http::fake(function ($request) use (&$attempts, &$secrets) {
            if (str_ends_with($request->url(), '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'synthetic_bot']]);
            }
            if (str_ends_with($request->url(), '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            $secrets[] = $request['secret_token'];
            return ++$attempts === 1 ? Http::response(['ok' => false], 500) : Http::response(['ok' => true, 'result' => true]);
        });
        $r = $this->route('admin/telegram/connect', ['token' => '123456:'.str_repeat('X', 32), 'expected_url' => Telegram::defaultWebhook()]);
        self::assertSame(422, $r->getStatusCode());
        self::assertSame('connect', Store::read('bot')['pending']);
        self::assertFalse(Telegram::summary()['connected']);
        self::assertSame(200, $this->route('admin/telegram/recover', [])->getStatusCode());
        self::assertTrue(Telegram::summary()['connected']);
        self::assertSame($secrets[0], $secrets[1]);
    }
    public function testDisconnectFailureSuspendsBotUntilRecovered(): void
    {
        $this->bot();
        $fail = true;
        Http::fake(function ($r) use (&$fail) {
            if (str_ends_with($r->url(), '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            return $fail ? Http::response(['ok' => false], 500) : Http::response(['ok' => true, 'result' => true]);
        });
        self::assertSame(422, $this->route('admin/telegram/disconnect', [])->getStatusCode());
        self::assertSame('disconnect', Telegram::summary()['pending']);
        $this->update(101, '/new');
        self::assertSame(0, DB::table('friend_invite_outbox')->count());
        $fail = false;
        self::assertSame(200, $this->route('admin/telegram/recover', [])->getStatusCode());
        self::assertSame([], Store::read('bot'));
    }
    public function testOutboxRetryRejectsOldBindingAndDoesNotCreateInvites(): void
    {
        $this->bot();
        $this->update(100, '/new');
        $row = DB::table('friend_invite_outbox')->first();
        DB::table('friend_invite_outbox')->where('id', $row->id)->update(['attempts' => 6]);
        Outbox::manage('retry', $row->id);
        self::assertSame(0, DB::table('friend_invite_outbox')->first()->attempts);
        self::assertSame(0, DB::table('friend_invite_invitations')->count());
        DB::table('friend_invite_outbox')->where('id', $row->id)->update(['attempts' => 6]);
        Telegram::unpair();
        try {
            Outbox::manage('retry', $row->id);
            self::fail();
        } catch (Failure $e) {
            self::assertSame(409, $e->status);
        }
        Outbox::manage('discard', $row->id);
        self::assertSame([], Outbox::manage('list')['messages']);
    }
    public function testForgetRequiresPendingOperationAndNeverCallsTelegram(): void
    {
        $this->bot();
        try {
            Telegram::forget();
            self::fail();
        } catch (Failure $e) {
            self::assertSame(409, $e->status);
        }
        $s = Store::read('bot');
        $s['pending'] = 'connect';
        $s['connected'] = false;
        Store::put('bot', $s);
        Telegram::forget();
        self::assertSame([], Store::read('bot'));
        Http::assertNothingSent();
    }
    public function testPendingBotOperationRetainsQueuedMessagesWithoutConsumingAttempts(): void
    {
        $this->bot();
        $this->update(108, '/new');
        $state = Store::read('bot');
        $state['pending'] = 'connect';
        $state['connected'] = false;
        Store::put('bot', $state);
        Outbox::flush();
        $row = DB::table('friend_invite_outbox')->first();
        self::assertNull($row->sent_at);
        self::assertSame(0, $row->attempts);
        Http::assertNothingSent();
    }
    public function testScreenDeliveryRetriesWithoutReplacingAnchorUnlessTelegramConfirmsItIsLost(): void
    {
        $this->bot();
        $answers = [429, 'unchanged', 'lost'];
        $edits = [];
        $screens = [];
        Http::fake(function ($request) use (&$answers, &$edits, &$screens) {
            if (str_ends_with($request->url(), '/editMessageText')) {
                $edits[] = $request['message_id'];
                return match (array_shift($answers)) {
                    429 => Http::response(['ok' => false], 429),
                    'unchanged' => Http::response(['ok' => false, 'description' => 'Bad Request: message is not modified'], 400),
                    'lost' => Http::response(['ok' => false, 'description' => 'Bad Request: message to edit not found'], 400),
                    default => Http::response(['ok' => true, 'result' => []]),
                };
            }
            if (isset($request['reply_markup']['inline_keyboard'])) {
                $screens[] = $request['text'];
            }
            return Http::response(['ok' => true, 'result' => ['message_id' => 40 + count($screens)]]);
        });
        $this->update(1, '/help');
        Outbox::flush(10);
        $this->update(2, '/new');
        Outbox::flush(10);
        self::assertCount(1, $screens);
        self::assertSame(41, Store::read('tg:ui')['message_id']);
        $pending = DB::table('friend_invite_outbox')->whereNull('sent_at');
        self::assertSame(1, $pending->count());
        self::assertSame(1, $pending->value('attempts'));
        $pending->update(['available_at' => now()->timestamp]);
        Outbox::flush(10);
        self::assertSame(0, $pending->count());
        self::assertCount(1, $screens);
        self::assertSame(41, Store::read('tg:ui')['message_id']);

        $this->update(3, '/help');
        Outbox::flush(10);
        self::assertCount(2, $screens);
        self::assertSame(42, Store::read('tg:ui')['message_id']);
        $this->update(4, '/new');
        Outbox::flush(10);
        self::assertSame([41, 41, 41, 42], $edits);
        self::assertSame(0, $pending->count());
    }

    public function testDisplayedButtonRequeuesFailedScreenWithoutReplayingAction(): void
    {
        $this->bot();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 41]]));
        $this->update(1, '/new 朋友');
        Outbox::flush(10);
        $select = Http::recorded(fn ($request) => isset($request['reply_markup']['inline_keyboard']))->sole()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->update(2, $select, true);
        $ui = Store::read('tg:ui');
        self::assertGreaterThan($ui['delivered_revision'], $ui['revision']);
        $screen = DB::table('friend_invite_outbox')->where('id', hash('sha256', 'testepoch:'.$ui['screen_key']));
        $screen->update(['attempts' => 6, 'available_at' => now()->timestamp + 3600]);
        $this->update(3, $select, true);
        self::assertSame($ui, Store::read('tg:ui'));
        self::assertSame(0, (int) $screen->value('attempts'));
        Outbox::flush(10);
        self::assertSame($ui['revision'], Store::read('tg:ui')['delivered_revision']);
        $this->update(4, $select, true);
        self::assertSame($ui['revision'], Store::read('tg:ui')['revision']);
    }

    public function testOutboxRetryForBannedOwnerPreservesCurrentAdminAccess(): void
    {
        $this->bot();
        $this->update(1, '/new');
        $row = DB::table('friend_invite_outbox')->first();
        DB::table('friend_invite_outbox')->where('id', $row->id)->update(['attempts' => 6]);
        User::whereKey(1)->update(['banned' => true]);
        app('auth')->admin = User::create(['email' => 'second-admin@example.test', 'is_admin' => true]);
        $response = $this->route('admin/messages', ['action' => 'retry', 'id' => $row->id]);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('请丢弃此消息', json_decode($response->getContent(), true)['error']);
        self::assertSame(200, $this->route('admin/messages', ['action' => 'discard', 'id' => $row->id])->getStatusCode());
    }

    public function testOlderScreenCannotOverwriteNewerScreenWhenDeliveredOutOfOrder(): void
    {
        $this->bot();
        $this->update(1, '/help');
        $this->update(2, '/new');
        $queue = fn () => DB::table('friend_invite_outbox');
        $screens = $queue()->get()->filter(fn ($row) => (Store::unpack($row->payload)['ui']['kind'] ?? null) === 'screen')
            ->sortBy(fn ($row) => Store::unpack($row->payload)['ui']['revision']);
        self::assertCount(2, $screens);
        $older = $queue()->where('id', $screens->first()->id);
        $older->update(['available_at' => now()->timestamp + 60]);

        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 41]]));
        Outbox::flush(10);
        self::assertNull($older->value('sent_at'));
        $sent = Http::recorded(fn ($request) => isset($request['reply_markup']['inline_keyboard']))->sole()[0];
        self::assertSame(Store::unpack($screens->last()->payload)['data']['text'], $sent['text']);
        $count = Http::recorded()->count();
        $older->update(['available_at' => now()->timestamp]);
        Outbox::flush(10);
        self::assertNotNull($older->value('sent_at'));
        self::assertCount($count, Http::recorded());
        self::assertSame(41, Store::read('tg:ui')['message_id']);
    }

    public function testManagementGateDoesNotWrapRemoteOperationsInDatabaseTransaction(): void
    {
        ConsoleAccess::serialize(function () {
            self::assertSame(0, DB::transactionLevel());
        });
    }
    public function testUnpairInvalidatesOldDraftEvenWhenSameOwnerPairsAgain(): void
    {
        $this->bot();
        $this->update(100, '/new');
        $oldEpoch = Store::read('bot')['epoch'];
        Telegram::unpair();
        self::assertNotSame($oldEpoch, Store::read('bot')['epoch']);
    }
}
