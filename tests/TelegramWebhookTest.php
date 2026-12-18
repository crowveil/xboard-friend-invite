<?php

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\FriendInvite\Services\{Store, Telegram};

final class TelegramWebhookTest extends InviteTestCase
{
    private const PANEL = 'https://panel.example.test/api/v1/friend-invite/telegram';
    private const MAIN = 'https://main.example.test/api/v1/friend-invite/telegram';
    private string $remote = self::PANEL;
    private array $writes = [];
    private array $reads = [];
    private string $mode = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        // 模拟从旧域名进入控制台，机器人仍绑定旧地址。
        $GLOBALS['test_settings']['app_url'] = 'https://main.example.test/';
        Http::fake(['https://api.telegram.org/bot*' => function ($request) {
            if (str_ends_with($request->url(), '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'test_bot']]);
            }
            if (str_ends_with($request->url(), '/getWebhookInfo')) {
                $this->reads[] = $this->remote;
                if ($this->mode === 'malformed') {
                    return Http::response(['ok' => true, 'result' => []]);
                }
                return Http::response(['ok' => true, 'result' => ['url' => $this->remote]]);
            }
            if (!str_ends_with($request->url(), '/setWebhook')) {
                throw new LogicException('Unexpected Telegram operation');
            }
            $this->writes[] = $request->data();
            if ($this->mode !== 'ignore') {
                $this->remote = $request['url'];
            }
            if ($this->mode === 'lost') {
                return Http::response(['ok' => false], 504);
            }
            return Http::response(['ok' => true, 'result' => true]);
        }]);
    }

    private function change(string $expected = self::MAIN): array
    {
        return ['expected_url' => $expected, 'revision' => Telegram::summary()['webhook_revision'], 'confirm' => true];
    }

    private function connectInput(): array
    {
        return ['expected_url' => self::MAIN, 'token' => '123456:'.str_repeat('X', 32)];
    }

    private function assertBinding(array $original, string $url): void
    {
        $bot = Store::read('bot');
        foreach (['owner_id', 'admin_id', 'epoch', 'token'] as $key) {
            self::assertTrue($bot[$key] === $original[$key], $key);
        }
        self::assertTrue($bot['connected']);
        self::assertSame($url, $bot['webhook_url']);
    }

    public function testConnectUsesMainSiteInsteadOfConsoleHostOrForwardedHost(): void
    {
        $this->remote = '';
        self::assertSame(self::MAIN, Telegram::defaultWebhook());
        $response = $this->route('admin/telegram/connect', $this->connectInput(), ['X-Forwarded-Host' => 'other.example.test']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::MAIN, $this->remote);
        self::assertSame(self::MAIN, Telegram::summary()['webhook_url']);
        self::assertCount(1, $this->writes);
    }

    public function testMainSiteNormalizesHostAndKeepsSupportedNonDefaultPort(): void
    {
        $GLOBALS['test_settings']['app_url'] = 'https://MAIN.example.test:443/';
        self::assertSame(self::MAIN, Telegram::defaultWebhook());
        $GLOBALS['test_settings']['app_url'] = 'https://MAIN.example.test:8443/';
        self::assertSame('https://main.example.test:8443/api/v1/friend-invite/telegram', Telegram::defaultWebhook());
        Http::assertNothingSent();
    }

    public static function mainSites(): iterable
    {
        foreach (['https://example.test', 'https://app.team.example.test', 'https://main.example.test:8443/team/Panel-2.0'] as $site) {
            yield [$site, $site];
            yield [$site.'/', $site];
            yield [$site.'///', $site];
        }
    }

    #[DataProvider('mainSites')]
    public function testVisibleTargetMatchesRegisteredCallbackExactly(string $site, string $expectedBase): void
    {
        $GLOBALS['test_settings']['app_url'] = $site;
        $this->remote = '';
        $preview = json_decode($this->route('admin/state')->getContent(), true, flags: JSON_THROW_ON_ERROR)['telegram'];
        $target = $preview['default_webhook_url'];
        self::assertSame($expectedBase.'/api/v1/friend-invite/telegram', $target);
        Http::assertNothingSent();
        $response = $this->route('admin/telegram/connect', ['expected_url' => $target] + $this->connectInput());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($target, $this->writes[0]['url']);
        self::assertSame($target, Telegram::summary()['webhook_url']);
    }

    public function testSitePrefixChangeRequiresExplicitSyncToTheNewPreview(): void
    {
        $this->bot();
        $before = Store::read('bot');
        $GLOBALS['test_settings']['app_url'] = 'https://new.panel.example.test/xboard///';
        $preview = json_decode($this->route('admin/state')->getContent(), true, flags: JSON_THROW_ON_ERROR)['telegram'];
        self::assertSame(self::PANEL, $preview['webhook_url']);
        $target = $preview['default_webhook_url'];
        self::assertSame('https://new.panel.example.test/xboard/api/v1/friend-invite/telegram', $target);
        self::assertSame(409, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        Http::assertNothingSent();
        self::assertTrue($before === Store::read('bot'));
        self::assertSame(200, $this->route('admin/telegram/webhook', $this->change($target))->getStatusCode());
        self::assertSame($target, $this->writes[0]['url']);
        $this->assertBinding($before, $target);
    }

    public static function invalidMainSites(): iterable
    {
        foreach ([null, '', 'http://main.example.test', 'main.example.test', 'https://user'.'@main.example.test',
            'https://main.example.test/path/../folder', 'https://main.example.test/a/./b', 'https://main.example.test/other//path',
            'https://main.example.test/path%2fadmin', self::MAIN, 'https://main.example.test/'.str_repeat('p', 300),
            'https://main.example.test/*', 'https://main.example.test?q=1', 'https://main.example.test#tag',
            'https://127.0.0.1', 'https://[::1]', 'https://localhost', 'https://main.local', 'https://*.example.test',
            'https://main.example.test:7001', 'https://main..example.test', "https://main.example\n.test"] as $origin) {
            yield [$origin];
        }
    }

    #[DataProvider('invalidMainSites')]
    public function testInvalidSiteNeverFallsBackToRequestHost(?string $origin): void
    {
        $GLOBALS['test_settings']['app_url'] = $origin;
        self::assertNull(Telegram::defaultWebhook());
        $state = json_decode($this->route('admin/state')->getContent(), true, flags: JSON_THROW_ON_ERROR)['telegram'];
        self::assertArrayHasKey('default_webhook_url', $state);
        self::assertNull($state['default_webhook_url']);
        self::assertSame(422, $this->route('admin/telegram/connect', $this->connectInput())->getStatusCode());
        $this->bot();
        $before = Store::read('bot');
        self::assertSame(422, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        self::assertTrue($before === Store::read('bot'));
        Http::assertNothingSent();
    }

    public function testLegacyDomainAndMissingConfirmationOrPreviewAreRejected(): void
    {
        $input = $this->connectInput();
        unset($input['expected_url']);
        self::assertSame(422, $this->route('admin/telegram/connect', $input)->getStatusCode());
        $legacy = ['bot.example.test', 'https://main.example.test/', '', null];
        foreach ($legacy as $domain) {
            $input = $this->connectInput() + ['webhook_domain' => $domain];
            self::assertSame(422, $this->route('admin/telegram/connect', $input)->getStatusCode());
        }
        $this->bot();
        $before = Store::read('bot');
        foreach ($legacy as $domain) {
            $input = $this->change() + ['webhook_domain' => $domain];
            self::assertSame(422, $this->route('admin/telegram/webhook', $input)->getStatusCode());
        }
        foreach (['confirm', 'revision', 'expected_url'] as $key) {
            $input = $this->change();
            unset($input[$key]);
            self::assertSame(422, $this->route('admin/telegram/webhook', $input)->getStatusCode(), $key);
        }
        $stale = ['revision' => str_repeat('0', 64)] + $this->change();
        self::assertSame(409, $this->route('admin/telegram/webhook', $stale)->getStatusCode());
        self::assertTrue($before === Store::read('bot'));
        Http::assertNothingSent();
    }

    public function testStalePreviewCannotRedirectBotOrSilentlySyncANewTarget(): void
    {
        $connect = $this->connectInput();
        $GLOBALS['test_settings']['app_url'] = 'https://changed.example.test';
        self::assertSame(409, $this->route('admin/telegram/connect', $connect)->getStatusCode());
        $this->bot();
        $before = Store::read('bot');
        self::assertSame(409, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        $GLOBALS['test_settings']['app_url'] = 'https://main.example.test';
        self::assertSame(409, $this->route('admin/telegram/webhook', $this->change(self::PANEL))->getStatusCode());
        self::assertSame(409, $this->route('admin/telegram/webhook', $this->change(self::MAIN.'/other'))->getStatusCode());
        self::assertTrue($before === Store::read('bot'));
        Http::assertNothingSent();
    }

    public function testSyncPreservesBindingAndOnlyRotatesSecretWhenTargetChanges(): void
    {
        $this->bot();
        $old = Store::read('bot');
        $response = $this->route('admin/telegram/webhook', $this->change());
        self::assertSame(200, $response->getStatusCode());
        $this->assertBinding($old, self::MAIN);
        self::assertSame(self::PANEL, $this->reads[0]);
        self::assertSame(self::MAIN, end($this->reads));
        $secret = Store::read('bot')['secret'];
        self::assertTrue(strlen($secret) === 64 && $secret !== $old['secret'] && $secret === $this->writes[0]['secret_token']);
        self::assertFalse($this->writes[0]['drop_pending_updates']);
        foreach ([$old['token'], $old['secret'], $secret] as $value) {
            self::assertFalse(str_contains($response->getContent(), $value));
        }
        $header = 'X-Telegram-Bot-Api-Secret-Token';
        self::assertSame(403, $this->route('telegram', [], [$header => $old['secret']])->getStatusCode());
        self::assertSame(200, $this->route('telegram', [], [$header => $secret])->getStatusCode());
        $synced = Store::read('bot');
        $reads = $this->reads;
        self::assertSame(200, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        self::assertCount(1, $this->writes);
        self::assertSame($reads, $this->reads);
        self::assertTrue($synced === Store::read('bot'));
        $GLOBALS['test_settings']['app_url'] = 'https://panel.example.test';
        self::assertSame(200, $this->route('admin/telegram/webhook', $this->change(self::PANEL))->getStatusCode());
        $this->assertBinding($old, self::PANEL);
        self::assertSame(self::PANEL, $this->remote);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteWebhook'));
    }

    public function testOtherServicesWebhookCannotBeOverwritten(): void
    {
        $this->bot();
        $this->remote = 'https://other.example.com/service';
        self::assertSame(409, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        self::assertNull(Telegram::summary()['pending']);
        self::assertSame([], $this->writes);
    }

    public function testReadingSettingsDoesNotChangeExistingWebhookAndMalformedRemoteInfoBlocksChanges(): void
    {
        $this->bot();
        $original = Store::read('bot');
        $state = json_decode($this->route('admin/state')->getContent(), true, flags: JSON_THROW_ON_ERROR)['telegram'];
        self::assertSame(self::MAIN, $state['default_webhook_url']);
        self::assertSame(self::PANEL, $state['webhook_url']);
        self::assertSame(Telegram::summary()['webhook_revision'], $state['webhook_revision']);
        Http::assertNothingSent();
        $this->mode = 'malformed';
        self::assertSame(422, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        self::assertSame([], $this->writes);
        self::assertTrue($original === Store::read('bot'));
    }

    public function testLostAcknowledgementRetainsBindingAndRetryReusesThePendingSecret(): void
    {
        $this->bot();
        $old = Store::read('bot');
        $this->mode = 'lost';
        self::assertContains($this->route('admin/telegram/webhook', $this->change())->getStatusCode(), [409, 422, 502, 504]);
        $this->assertBinding($old, self::PANEL);
        self::assertSame(self::MAIN, $this->remote);
        self::assertSame('webhook', Telegram::summary()['pending']);
        self::assertSame(self::MAIN, Telegram::summary()['pending_webhook_url']);
        self::assertSame(503, $this->route('telegram', [], ['X-Telegram-Bot-Api-Secret-Token' => $old['secret']])->getStatusCode());
        self::assertSame(409, $this->route('admin/telegram/disconnect', [])->getStatusCode());
        self::assertSame(409, $this->route('admin/telegram/forget', ['confirm' => true])->getStatusCode());
        self::assertSame(409, $this->route('admin/telegram/unpair', [])->getStatusCode());
        $this->mode = 'ok';
        self::assertSame(409, $this->route('admin/telegram/recover', [])->getStatusCode());
        self::assertSame(409, $this->route('admin/telegram/recover', ['revision' => str_repeat('0', 64)])->getStatusCode());
        self::assertSame(200, $this->route('admin/telegram/recover', ['revision' => Telegram::summary()['webhook_revision']])->getStatusCode());
        self::assertTrue($this->writes[0]['secret_token'] === $this->writes[1]['secret_token']);
        $this->assertBinding($old, self::MAIN);
        self::assertNull(Telegram::summary()['pending']);
    }

    public function testChangedMainSiteBlocksPendingRetryButAllowsRestore(): void
    {
        $this->bot();
        $old = Store::read('bot');
        $this->mode = 'lost';
        self::assertSame(422, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        $GLOBALS['test_settings']['app_url'] = 'https://new.example.test';
        $this->mode = 'ok';
        $retry = ['revision' => Telegram::summary()['webhook_revision']];
        self::assertSame(409, $this->route('admin/telegram/recover', $retry)->getStatusCode());
        self::assertCount(1, $this->writes);
        self::assertSame(200, $this->route('admin/telegram/webhook/restore', ['confirm' => true] + $retry)->getStatusCode());
        $this->assertBinding($old, self::PANEL);
        self::assertSame(self::PANEL, $this->remote);
    }

    public function testRestoreAfterLostRepliesRechecksRemoteAndRejectsStaleRetry(): void
    {
        $this->bot();
        $old = Store::read('bot');
        $this->mode = 'lost';
        self::assertSame(422, $this->route('admin/telegram/webhook', $this->change())->getStatusCode());
        $input = ['confirm' => true, 'revision' => Telegram::summary()['webhook_revision']];
        self::assertSame(422, $this->route('admin/telegram/webhook/restore', $input)->getStatusCode());
        self::assertSame('webhook_restore', Telegram::summary()['pending']);
        self::assertSame(409, $this->route('admin/telegram/recover', $input)->getStatusCode());
        $retry = ['revision' => Telegram::summary()['webhook_revision']];
        $this->remote = 'https://other.example.com/service';
        $this->mode = 'ok';
        self::assertSame(409, $this->route('admin/telegram/recover', $retry)->getStatusCode());
        self::assertCount(2, $this->writes);
        $this->remote = self::PANEL;
        self::assertSame(200, $this->route('admin/telegram/recover', $retry)->getStatusCode());
        $this->assertBinding($old, self::PANEL);
        self::assertNull(Telegram::summary()['pending']);
        self::assertTrue($old['secret'] === $this->writes[2]['secret_token']);
    }

    public function testFailedVerificationCanRestoreTheOriginalAddressWithoutUnpairing(): void
    {
        $this->bot();
        $old = Store::read('bot');
        $this->mode = 'ignore';
        self::assertContains($this->route('admin/telegram/webhook', $this->change())->getStatusCode(), [409, 422, 502, 504]);
        $this->assertBinding($old, self::PANEL);
        self::assertSame('webhook', Telegram::summary()['pending']);
        $this->mode = 'ok';
        $input = ['confirm' => true, 'revision' => Telegram::summary()['webhook_revision']];
        self::assertSame(200, $this->route('admin/telegram/webhook/restore', $input)->getStatusCode());
        $this->assertBinding($old, self::PANEL);
        self::assertSame(self::PANEL, $this->remote);
        self::assertNull(Telegram::summary()['pending']);
    }
}
