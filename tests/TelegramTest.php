<?php

use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\{DB,Http};
use Plugin\FriendInvite\Services\{Bot, BotMenu, BotUi, Failure, Invitations, Outbox, Settings, Store, Telegram};

final class TelegramTest extends InviteTestCase
{
    public function testConnectUsesDedicatedBotAndSecretWebhookWithoutEchoingToken(): void
    {
        Http::fake(['*getMe' => Http::response(['ok' => true,'result' => ['is_bot' => true,'username' => 'friend_test_bot']]), '*getWebhookInfo' => Http::response(['ok' => true,'result' => ['url' => '']]), '*setWebhook' => Http::response(['ok' => true,'result' => true])]);
        $token = '123456:'.str_repeat('T', 32);
        $s = Telegram::connect($token, 'https://panel.example.test');
        self::assertTrue($s['connected']);
        self::assertStringNotContainsString($token, json_encode($s));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/setWebhook') && strlen($r['secret_token']) === 64 && $r['allowed_updates'] === ['message','callback_query']);
        self::assertStringNotContainsString($token, DB::table('friend_invite_state')->where('key', 'bot')->value('value'));
    }
    public function testExistingUnrelatedWebhookIsNotOverwritten(): void
    {
        Http::fake(['*getMe' => Http::response(['ok' => true,'result' => ['is_bot' => true,'username' => 'bot']]), '*getWebhookInfo' => Http::response(['ok' => true,'result' => ['url' => 'https://other.example.test/hook']])]);
        try {
            Telegram::connect('123456:'.str_repeat('T', 32), 'https://panel.example.test');
            self::fail('must reject');
        } catch (Failure $e) {
            self::assertStringContainsString('其他 Webhook', $e->reason);
        }
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/setWebhook'));
    }
    public function testNativeBotCannotBeReusedAndHttpIsRejected(): void
    {
        $token = '123456:'.str_repeat('T', 32);
        $GLOBALS['test_settings']['telegram_bot_token'] = $token;
        try {
            Telegram::connect($token, 'https://panel.example.test');
            self::fail();
        } catch (Failure $e) {
            self::assertStringContainsString('独立机器人', $e->reason);
        }
        $GLOBALS['test_settings']['telegram_bot_token'] = '';
        try {
            Telegram::connect($token, 'http://panel.example.test');
            self::fail();
        } catch (Failure $e) {
            self::assertStringContainsString('HTTPS', $e->reason);
        }
        Http::assertNothingSent();
    }
    public function testPairingIsOneUseBoundToAdminAndPrivateSender(): void
    {
        $this->bot(false);
        $command = Telegram::pair(1);
        $this->update(1, '/bind wrong');
        self::assertNull(Telegram::summary()['owner_id']);
        $this->update(2, $command);
        self::assertSame('12345', Telegram::summary()['owner_id']);
        $this->update(3, $command, false, '22222');
        self::assertSame('12345', Telegram::summary()['owner_id']);
        $before = DB::table('friend_invite_outbox')->count();
        $this->update(4, '/new', false, '22222');
        self::assertSame($before, DB::table('friend_invite_outbox')->count());
        Bot::receive(['update_id' => 5,'message' => ['from' => ['id' => 12345],'chat' => ['id' => 12345,'type' => 'group'],'text' => '/new']]);
        Bot::receive(['update_id' => 6,'message' => ['from' => ['id' => 12345],'chat' => ['id' => 22222,'type' => 'private'],'text' => '/new']]);
        self::assertSame($before, DB::table('friend_invite_outbox')->count());
    }
    public function testExpiredPairAndRevokedAdminCannotControlBot(): void
    {
        $this->bot(false);
        $command = Telegram::pair(1);
        $pair = Store::read('pair');
        $pair['expires_at'] = time() - 1;
        Store::put('pair', $pair);
        $this->update(1, $command);
        self::assertNull(Telegram::summary()['owner_id']);
        $this->bot();
        User::where('id', 1)->update(['is_admin' => false]);
        $this->update(2, '/new');
        self::assertSame(0, DB::table('friend_invite_outbox')->count());
    }
    public function testFullButtonFlowFiveTermsAndDoublePressCreatesOneInvitation(): void
    {
        $this->bot();
        $this->update(0, '🆕 新建邀请');
        $draft = $this->activeDraft();
        $this->update(1, '小林');
        $this->update(2, $this->deliveredButton('📦 朋友套餐'), true);
        $forever = $this->button('🗓️ 永久');
        $terms = ['🗓️ 1 天', '🗓️ 1 个月', '🗓️ 1 年', '🗓️ 3 年', '🗓️ 永久'];
        self::assertSame($terms, array_values(array_intersect(array_column($this->buttons(), 'text'), $terms)));
        $this->update(3, $this->deliveredButton('🗓️ 1 年'), true);
        $confirm = $this->deliveredButton('✅ 确认生成邀请');
        $this->update(4, $confirm, true);
        $this->update(4, $confirm, true);
        $this->update(5, $confirm, true);
        self::assertSame(1, Invitations::table()->count());
        self::assertSame('小林', Invitations::present(Invitations::table()->first())['note']);
        $registered = $this->register(Invitations::present(Invitations::table()->first()));
        self::assertTrue($registered[0]);
        self::assertSame('小林', $registered[1]->fresh()->remarks);
        self::assertSame('year', Invitations::table()->first()->duration);
        $this->update(6, $forever, true);
        self::assertSame('year', Invitations::table()->first()->duration);
        self::assertStringNotContainsString('小林', $this->screen()['data']['text']);
    }
    public function testKeyboardAndMainMessageAreSeparateAndLatestScreenEditsInPlace(): void
    {
        $this->bot(false);
        Http::fake(fn ($request) => Http::response(['ok' => true, 'result' => ['message_id' => isset($request['reply_markup']['keyboard']) ? 10 : 42]]));
        $this->update(1, Telegram::pair(1));
        Outbox::flush(10);
        $this->update(2, '🆕 新建邀请');
        Outbox::flush(10);
        $this->update(3, '草稿备注');
        Outbox::flush(10);
        $this->update(4, $this->button('📦 朋友套餐'), true);
        Outbox::flush(10);
        $requests = Http::recorded()->map(fn ($pair) => $pair[0]);
        $keyboard = $requests->filter(fn ($r) => isset($r['reply_markup']['keyboard']))->sole();
        self::assertTrue($keyboard['reply_markup']['is_persistent']);
        $labels = array_map(fn ($b) => is_array($b) ? $b['text'] : $b, array_merge(...$keyboard['reply_markup']['keyboard']));
        self::assertSame(['🆕 新建邀请', '📋 最近邀请'], $labels);
        self::assertArrayNotHasKey('inline_keyboard', $keyboard['reply_markup']);
        $edits = $requests->filter(fn ($r) => str_ends_with($r->url(), '/editMessageText'));
        self::assertCount(3, $edits);
        foreach ($edits as $edit) {
            self::assertSame(42, $edit['message_id']);
        }
        self::assertStringContainsString('期限', $edits->last()['text']);
    }

    public function testKeyboardRecoveryRequeuesTerminalTaskButNotActiveTask(): void
    {
        $this->bot();
        $this->update(1, '/list');
        $queue = DB::table('friend_invite_outbox');
        $keyboard = $queue->get()->first(fn ($row) => (Store::unpack($row->payload)['ui']['kind'] ?? null) === 'keyboard');
        self::assertNotNull($keyboard);
        $task = fn () => DB::table('friend_invite_outbox')->where('id', $keyboard->id);
        $task()->update(['attempts' => 6, 'lease' => 'active', 'available_at' => now()->timestamp + 60]);
        $this->update(2, '/list');
        self::assertSame(6, (int) $task()->value('attempts'));
        $task()->update(['lease' => null]);
        $this->update(3, '/list');
        self::assertSame(0, (int) $task()->value('attempts'));
        $this->update(4, '/list');
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 42]]));
        Outbox::flush(10);
        $this->update(5, '/list');
        Outbox::flush(10);
        self::assertCount(1, Http::recorded(fn ($request) => isset($request['reply_markup']['keyboard'])));
    }

    public function testRepeatUsesCurrentDefaultAndRejectsRemovedPlan(): void
    {
        $this->bot();
        $this->update(1, '/new 首次');
        $draft = $this->activeDraft();
        $this->update(2, $this->deliveredButton('📦 朋友套餐'), true);
        $this->update(3, $this->deliveredButton('🗓️ 1 年'), true);
        $this->update(4, $this->deliveredButton('✅ 确认生成邀请'), true);
        $stale = $this->deliveredButton('再发一个同样的');
        $other = $this->invite('month');
        $this->update(20, '/list');
        $this->update(21, $this->deliveredButton('#'.substr($other['id'], 0, 8)), true);
        self::assertNotContains('🔁 再发一个同样的', array_column($this->buttons(), 'text'));
        $this->update(5, '/help');
        $this->update(6, $stale, true);
        self::assertSame([], Store::read('draft:active:12345'));
        $this->update(7, $this->deliveredButton('再发一个同样的'), true);
        self::assertNotSame($draft, $this->activeDraft());
        Settings::save(array_replace(Settings::get(), ['invite_days' => 3]));
        $this->update(8, '第二位');
        self::assertSame(3, Invitations::table()->count());
        $row = Invitations::table()->whereNotIn('id', [$other['id'], Store::read('draft:'.$draft)['invitation_id']])->first();
        self::assertSame('year', $row->duration);
        self::assertSame(3 * 86400, $row->expires_at - $row->created_at);
        self::assertStringNotContainsString('第二位', $this->screen()['data']['text']);
        $this->update(9, $this->deliveredButton('再发一个同样的'), true);
        Settings::save(array_replace(Settings::get(), ['accepting' => false, 'plan_ids' => []]));
        $this->update(10, '不能创建');
        self::assertSame(3, Invitations::table()->count());
    }

    public function testRecentInvitesPageAndRevokeAreOwnerScoped(): void
    {
        $this->bot();
        $foreignAdmin = User::create(['email' => 'other-admin@example.test', 'is_admin' => true]);
        $foreign = Invitations::create($foreignAdmin->id, ['plan_id' => 1, 'duration' => 'month', 'note' => '其他管理员的邀请'], 'foreign');
        $mine = [];
        for ($i = 0; $i < 9; $i++) {
            $mine[] = $this->invite('month', ['note' => '测试邀请'.$i])['id'];
        }
        $this->update(1, '📋 最近邀请');
        $visible = implode(' ', array_column($this->buttons(), 'callback_data'));
        self::assertStringNotContainsString($foreign['id'], $visible);
        self::assertSame(8, count(array_filter($mine, fn ($id) => str_contains($visible, $id))));
        $this->update(2, $this->deliveredButton('下一页'), true);
        $visible = implode(' ', array_column($this->buttons(), 'callback_data'));
        self::assertSame(1, count(array_filter($mine, fn ($id) => str_contains($visible, $id))));
        $this->update(3, $this->deliveredButton('撤销'), true);
        self::assertSame(1, Invitations::table()->where('revoked', true)->count());
        $prefix = explode(':', $this->deliveredButton('🏠 返回主菜单'), 2)[0];
        $this->update(4, $prefix.':revoke:'.$foreign['id'], true);
        self::assertFalse((bool) Invitations::table()->where('id', $foreign['id'])->value('revoked'));
    }

    public function testRecentGroupsSeparateExpiredFromRevokedAndKeepUsedReadOnly(): void
    {
        $this->bot();
        $used = $this->invite('year', ['note' => '已领取样例']);
        self::assertTrue($this->register($used)[0]);
        $expired = $this->invite('month', ['note' => '过期样例']);
        Invitations::table()->where('id', $expired['id'])->update(['expires_at' => now()->timestamp]);
        $revoked = $this->invite('month', ['note' => '已撤销样例']);
        Invitations::revoke($revoked['id']);

        $this->update(1, '📋 最近邀请');
        $this->update(2, $this->deliveredButton('已领取'), true);
        self::assertStringContainsString($used['id'], $this->button('已领取样例'));
        self::assertNotContains('🚫 撤销此邀请', array_column($this->buttons(), 'text'));
        $prefix = explode(':', $this->deliveredButton('🏠 返回主菜单'), 2)[0];
        $this->update(3, $prefix.':revoke:'.$used['id'], true);
        self::assertFalse((bool) Invitations::table()->where('id', $used['id'])->value('revoked'));

        $this->update(4, '📋 最近邀请');
        $this->update(5, $this->deliveredButton('已过期'), true);
        self::assertStringContainsString('共 1 条', $this->screen()['data']['text']);
        self::assertStringContainsString($expired['id'], $this->button('过期样例'));
        self::assertStringNotContainsString('已撤销样例', implode(' ', array_column($this->buttons(), 'text')));
        $this->update(6, $this->deliveredButton('🚫 撤销此邀请', true), true);
        self::assertTrue((bool) Invitations::table()->where('id', $expired['id'])->value('revoked'));
        $this->update(7, '📋 最近邀请');
        $this->update(8, $this->deliveredButton('已过期'), true);
        self::assertStringContainsString('共 0 条', $this->screen()['data']['text']);
        $this->update(9, $this->deliveredButton('已撤销记录'), true);
        self::assertStringContainsString('共 2 条', $this->screen()['data']['text']);
        self::assertStringContainsString($revoked['id'], $this->button('已撤销样例'));
        self::assertNotContains('🚫 撤销此邀请', array_column($this->buttons(), 'text'));
    }

    private function screen(): array
    {
        $screens = array_values(array_filter($this->messages(), fn ($message) => ($message['ui']['kind'] ?? '') === 'screen'));
        usort($screens, fn ($a, $b) => $b['ui']['revision'] <=> $a['ui']['revision']);
        self::assertNotEmpty($screens);
        return $screens[0];
    }

    private function buttons(): array
    {
        $buttons = array_merge([], ...($this->screen()['data']['reply_markup']['inline_keyboard'] ?? []));
        foreach ($buttons as $button) {
            self::assertMatchesRegularExpression('/^\p{Extended_Pictographic}/u', $button['text']);
            self::assertTrue(BotMenu::reserved($button['text'], 1), $button['text']);
            if (isset($button['callback_data'])) {
                self::assertLessThanOrEqual(64, strlen($button['callback_data']));
            }
        }
        return $buttons;
    }

    private function button(string $label, bool $exact = false): string
    {
        foreach ($this->buttons() as $button) {
            if (($exact ? $button['text'] === $label : str_contains($button['text'], $label)) && isset($button['callback_data'])) {
                return $button['callback_data'];
            }
        }
        self::fail('Missing callback button: '.$label);
    }

    private function deliveredButton(string $label, bool $exact = false): string
    {
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 42]]));
        Outbox::flush(50);

        return $this->button($label, $exact);
    }

    public function testUnversionedCallbackCannotReplaceDraftAndCurrentMenuCanResumeIt(): void
    {
        $this->bot();
        $this->update(1, '/new 保留这份草稿');
        $id = $this->activeDraft();
        $this->update(2, 'new', true);
        self::assertSame($id, $this->activeDraft());
        $this->update(3, '/help');
        $this->update(4, $this->deliveredButton('继续当前邀请'), true);
        self::assertSame($id, $this->activeDraft());
        self::assertSame('保留这份草稿', Store::read('draft:'.$id)['note']);
    }

    public function testAllMenuLabelsPreservePendingNoteAndOnlyMatchingFullTextIsReserved(): void
    {
        $this->bot();
        $this->invite('month', ['note' => '列表样例']);
        $this->update(1, '/list');
        $entry = array_values(array_filter(array_column($this->buttons(), 'text'), fn ($text) => str_contains($text, '列表样例')))[0];
        $this->update(2, '🆕 新建邀请');
        $draft = $this->activeDraft();
        $before = Store::read('draft:'.$draft);
        $update = 3;
        $labels = array_merge(array_values(BotMenu::LABELS), [$entry, '📦 朋友套餐', '🗓️ 1 天', '🗓️ 1 个月', '🗓️ 1 年', '🗓️ 3 年', '🗓️ 永久']);
        foreach ($labels as $text) {
            $this->update($update++, '　'.$text.'  ');
            self::assertSame($draft, $this->activeDraft());
            self::assertSame($before, Store::read('draft:'.$draft));
            self::assertSame('这个备注和菜单名称相同，请换一个备注。', $this->screen()['data']['text']);
        }
        $this->update($update++, $this->deliveredButton('❌ 取消本次邀请', true), true);
        self::assertSame([], Store::read('draft:active:12345'));
        self::assertSame(1, Invitations::table()->count());

        BotUi::remember(Store::read('bot'), 1, 'month');
        $this->update($update++, '/help');
        foreach (['最近邀请', '新建邀请', '📋 最近邀请的小王', '小王 🎮', '备注：小王', '📦 自定义套餐', $entry.'！'] as $note) {
            $this->update($update++, $this->deliveredButton('🔁 再发一个同样的', true), true);
            $id = $this->activeDraft();
            $this->update($update++, '🆕 新建邀请');
            self::assertSame($id, $this->activeDraft());
            $this->update($update++, $note);
            $completed = Store::read('draft:'.$id);
            self::assertSame($note, Invitations::present(Invitations::table()->where('id', $completed['invitation_id'])->first())['note']);
        }
    }

    public function testReservedShortcutStartsNotePromptWithoutReplacingWaitingDraft(): void
    {
        $this->bot();
        $this->update(1, '/new 📋 最近邀请');
        $draft = $this->activeDraft();
        $this->update(2, '/new 🏠 返回主菜单');
        self::assertSame($draft, $this->activeDraft());
        self::assertSame('这个备注和菜单名称相同，请换一个备注。', $this->screen()['data']['text']);
        $this->update(3, '最近邀请');
        self::assertSame('最近邀请', Store::read('draft:'.$draft)['note']);
    }

    public function testExistingBindingReceivesNewKeyboardOnNextCallbackOnlyOnce(): void
    {
        $this->bot();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 42]]));
        $this->update(1, '/help');
        Outbox::flush(10);
        $ui = Store::read('tg:ui');
        unset($ui['keyboard_version']);
        Store::put('tg:ui', $ui);
        $this->update(2, $this->button('新建邀请'), true);
        Outbox::flush(10);
        $this->update(3, '📋 最近邀请');
        Outbox::flush(10);
        $sent = Http::recorded(fn ($request) => isset($request['reply_markup']['keyboard']));
        self::assertCount(2, $sent);
        $labels = array_column($sent->last()[0]['reply_markup']['keyboard'][0], 'text');
        self::assertSame(['🆕 新建邀请', '📋 最近邀请'], $labels);
        self::assertSame('12345', Store::read('bot')['owner_id']);
    }

    public function testPagedPlanLabelsReserveExactlyTheDisplayedName(): void
    {
        $this->bot();
        $long = str_repeat('名', 55);
        $plans = [1];
        for ($i = 2; $i <= 13; $i++) {
            $plan = Plan::find(1)->replicate();
            $plan->name = $i === 13 ? $long : '选项'.$i;
            $plan->sort = $i;
            $plan->save();
            $plans[] = $plan->id;
        }
        Settings::save(array_replace(Settings::get(), ['plan_ids' => $plans]));
        $this->update(1, '/new 小王');
        $this->update(2, $this->deliveredButton('➡️ 下一页', true), true);
        $displayed = '📦 '.mb_substr($long, 0, 50);
        $this->button($displayed, true);
        $this->button('⬅️ 上一页', true);
        $this->update(3, '/new');
        $draft = $this->activeDraft();
        $this->update(4, $displayed);
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        $this->update(5, '📦 '.$long);
        self::assertSame('📦 '.$long, Store::read('draft:'.$draft)['note']);
    }

    public function testUnicodeWhitespaceAtDynamicLabelCutoffUsesTheSameTrimAsNoteInput(): void
    {
        $this->bot();
        $planName = str_repeat('名', 49).'　尾';
        Plan::where('id', 1)->update(['name' => $planName]);
        $invite = $this->invite('month', ['note' => str_repeat('王', 47)."\u{00A0}尾"]);
        $this->update(1, '/list');
        $entry = '🎟️ #'.substr($invite['id'], 0, 8).' '.str_repeat('王', 47);
        $this->button($entry, true);
        $this->update(2, '/new 示例');
        $plan = '📦 '.str_repeat('名', 49);
        $this->button($plan, true);
        $this->update(3, '/new');
        $draft = $this->activeDraft();
        foreach ([$plan, $entry] as $index => $button) {
            $this->update(4 + $index, "　".$button."\u{00A0}");
            self::assertSame('这个备注和菜单名称相同，请换一个备注。', $this->screen()['data']['text']);
            self::assertSame('', Store::read('draft:'.$draft)['note']);
        }
    }

    public function testQueuedOldKeyboardSendsCurrentLabelsWhenDelivered(): void
    {
        $this->bot();
        $this->update(1, '/list');
        $queue = DB::table('friend_invite_outbox');
        $row = $queue->get()->first(fn ($item) => (Store::unpack($item->payload)['ui']['kind'] ?? '') === 'keyboard');
        $queued = Store::unpack($row->payload);
        $queued['data']['reply_markup']['keyboard'] = [[['text' => '新建邀请'], ['text' => '最近邀请']]];
        $queue->where('id', $row->id)->update(['payload' => Store::pack($queued)]);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 42]]));
        $this->update(2, '/help');
        Outbox::flush(10);
        $sent = Http::recorded(fn ($request) => isset($request['reply_markup']['keyboard']))->sole()[0];
        self::assertSame(['🆕 新建邀请', '📋 最近邀请'], array_column($sent['reply_markup']['keyboard'][0], 'text'));
    }

    private function activeDraft(): string
    {
        return Store::read('draft:active:12345')['draft_id'];
    }
    public function testNewPromptsForRequiredNoteAndInvalidInputCannotAdvance(): void
    {
        $this->bot();
        $this->update(1, '/new');
        $draft = $this->activeDraft();
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        self::assertStringContainsString('必填', $this->screen()['data']['text']);
        $this->update(2, 'p:'.$draft.':1', true);
        self::assertArrayNotHasKey('plan_id', Store::read('draft:'.$draft));
        $this->update(3, '   ');
        $this->update(4, str_repeat('林', 121));
        $this->update(5, "小林\n同学");
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        $this->update(6, 'new');
        self::assertSame('new', Store::read('draft:'.$draft)['note']);
        $this->update(6, 'new');
        $this->update(7, '修改备注');
        self::assertSame('new', Store::read('draft:'.$draft)['note']);
        self::assertSame(0, Invitations::table()->count());
    }
    public function testCancelRestartAndOldCancelButtonCannotAffectNewDraft(): void
    {
        $this->bot();
        $this->update(1, '🆕 新建邀请');
        $first = $this->activeDraft();
        $cancel = $this->deliveredButton('❌ 取消本次邀请');
        $this->update(2, '/new');
        $second = $this->activeDraft();
        self::assertNotSame($first, $second);
        self::assertSame(0, Store::read('draft:'.$first)['expires_at']);
        $this->update(3, $cancel, true);
        self::assertSame($second, $this->activeDraft());
        $this->update(4, '/cancel');
        self::assertSame([], Store::read('draft:active:12345'));
        $this->update(5, '小林');
        self::assertSame('', Store::read('draft:'.$second)['note']);
        self::assertSame(0, Invitations::table()->count());
    }
    public function testWaitingNoteIsOwnerScopedAndExpires(): void
    {
        $this->bot();
        $this->update(1, '/new');
        $draft = $this->activeDraft();
        $this->update(2, '入侵备注', false, '99999');
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        $d = Store::read('draft:'.$draft);
        $d['expires_at'] = time() - 1;
        Store::put('draft:'.$draft, $d);
        $this->update(3, '迟到备注');
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        $this->update(4, '/new');
        $new = $this->activeDraft();
        Telegram::unpair();
        $state = Store::read('bot');
        Store::put('bot', array_replace($state, ['owner_id' => '12345', 'admin_id' => 1]));
        $this->update(5, '重新绑定后输入');
        self::assertSame('', Store::read('draft:'.$new)['note']);
    }
    public function testCommandsAreNotStoredAsNameAndCancelWorksAfterPlanSelection(): void
    {
        $this->bot();
        $this->update(1, '/new');
        $draft = $this->activeDraft();
        $this->update(2, '/help');
        $this->update(3, '/list');
        self::assertSame('', Store::read('draft:'.$draft)['note']);
        $this->update(4, '小林');
        $this->update(5, $this->deliveredButton('📦 朋友套餐'), true);
        $this->update(6, $this->deliveredButton('🗓️ 1 个月'), true);
        $confirm = $this->deliveredButton('✅ 确认生成邀请');
        $this->update(7, '/cancel');
        $this->update(8, $confirm, true);
        self::assertSame(0, Invitations::table()->count());
    }
    public function testNonemptyShortcutRemainsSupported(): void
    {
        $this->bot();
        $this->update(1, '/new 小林');
        $draft = $this->activeDraft();
        self::assertSame('小林', Store::read('draft:'.$draft)['note']);
        self::assertStringContainsString('请选择赠送套餐', $this->screen()['data']['text']);
    }
    public function testWrongWebhookSecretNeverCreatesAnything(): void
    {
        $this->bot();
        $r = $this->route('telegram', ['update_id' => 1,'message' => []], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong']);
        self::assertSame(403, $r->getStatusCode());
        self::assertSame(0, Invitations::table()->count());
        $r = $this->route('telegram', ['update_id' => 1,'message' => []], ['X-Telegram-Bot-Api-Secret-Token' => 'private-secret']);
        self::assertSame(200, $r->getStatusCode());
    }
    public function testNotificationIsQueuedAfterSuccessfulClaimAndRetriesWithoutNewGrants(): void
    {
        $this->bot();
        $p = $this->invite();
        self::assertTrue($this->register($p)[0]);
        self::assertSame(1, DB::table('friend_invite_outbox')->count());
        Http::fake(['*' => Http::sequence()->push(['ok' => false], 500)->push(['ok' => true,'result' => ['message_id' => 1]], 200)]);
        Outbox::flush(1);
        $row = DB::table('friend_invite_outbox')->first();
        self::assertSame(1, $row->attempts);
        self::assertNull($row->sent_at);
        DB::table('friend_invite_outbox')->update(['available_at' => time() - 1]);
        Outbox::flush(1);
        self::assertNotNull(DB::table('friend_invite_outbox')->first()->sent_at);
        self::assertSame(2, User::count());
        self::assertFalse($this->register($p, 'another@example.test')[0]);
    }
    public function testUnpairedOwnerDropsPendingMessagesWithoutSending(): void
    {
        $this->bot();
        $this->update(1, '/new');
        self::assertGreaterThan(0, DB::table('friend_invite_outbox')->count());
        Telegram::unpair();
        Outbox::flush(10);
        Http::assertNothingSent();
        self::assertSame(0, DB::table('friend_invite_outbox')->whereNull('sent_at')->count());
    }
    public function testRealJsonWebhookDispatchesAuthorizedCommand(): void
    {
        $this->bot();
        Http::fake(['*' => Http::response(['ok' => true,'result' => ['message_id' => 1]])]);
        $u = ['update_id' => 900,'message' => ['from' => ['id' => 12345],'chat' => ['id' => 12345,'type' => 'private'],'text' => '/new']];
        $request = Illuminate\Http\Request::create('https://panel.example.test/api/v1/friend-invite/telegram', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json','HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'private-secret'], json_encode($u));
        $this->app->instance('request', $request);
        self::assertSame(200, app('router')->dispatch($request)->getStatusCode());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '12345' && isset($r['reply_markup']['inline_keyboard']));
        self::assertSame(1, DB::table('friend_invite_updates')->count());
    }

    public function testChangingBotRequiresDisconnectFirst(): void
    {
        $this->bot();
        try {
            Telegram::connect('987654:'.str_repeat('X', 32), 'https://panel.example.test');
            self::fail();
        } catch (Failure $e) {
            self::assertStringContainsString('先断开', $e->reason);
        }
        Http::assertNothingSent();
    }
}
