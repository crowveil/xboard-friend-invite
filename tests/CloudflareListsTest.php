<?php

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\FriendInvite\Services\{CloudflareLists, Failure};

final class CloudflareListsTest extends InviteTestCase
{
    private const ACCOUNT = '0123456789abcdef0123456789abcdef';
    private const ID = '11111111-2222-3333-4444-555555555555';
    private const LIST = ['id' => self::ID, 'type' => 'EMAIL', 'name' => '测试名单'];
    private const URL = 'https://api.cloudflare.com/client/v4/accounts/'.self::ACCOUNT.'/gateway/lists';

    private function client(): CloudflareLists
    {
        return new CloudflareLists(self::ACCOUNT, 'synthetic-test-value');
    }

    private static function ok(array $result): array
    {
        return ['success' => true, 'errors' => [], 'result' => $result];
    }

    private static function page(array $rows, int $page, int $total): array
    {
        return self::ok($rows) + ['result_info' => ['page' => $page, 'per_page' => 1, 'count' => count($rows), 'total_count' => $total]];
    }

    public function testOnlyExposesEmailListIdsAndNamesAcrossPages(): void
    {
        Http::fakeSequence()
            ->push(self::page([['type' => 'IP']], 1, 2))
            ->push(self::page([self::LIST + ['description' => 'hidden', 'items' => [['value' => 'not returned']]]], 2, 2));
        self::assertSame([['id' => self::ID, 'name' => '测试名单']], $this->client()->lists());
        $requests = Http::recorded();
        self::assertCount(2, $requests);
        foreach ($requests as $index => [$request]) {
            self::assertSame('GET', $request->method());
            self::assertStringStartsWith(self::URL.'?', $request->url());
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            self::assertSame('type:EMAIL', $query['filter']);
            self::assertSame($index + 1, (int) $query['page']);
            self::assertTrue($request->hasHeader('Authorization', 'Bearer synthetic-test-value'));
        }
    }

    public function testCreatesEmptyEmailListWithoutSendingAnyOtherData(): void
    {
        Http::fakeSequence()->push(self::ok(self::LIST))->push(self::ok(self::LIST));
        $client = $this->client();
        self::assertSame(['id' => self::ID, 'name' => '测试名单'], $client->create(' 测试名单 '));
        self::assertSame('测试名单', $client->name(self::ID));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === self::URL && $r->data() === ['name' => '测试名单', 'type' => 'EMAIL']);
    }

    public function testUnpaginatedItemsMustMatchIndependentCount(): void
    {
        $detail = self::ok(self::LIST + ['count' => 1]);
        Http::fakeSequence()->push($detail)->push(self::ok([['value' => 'sample@example.test']]))->push($detail)->push(self::ok([]));
        $client = $this->client();
        self::assertSame(['sample@example.test'], $client->items(self::ID));
        $this->expectException(Failure::class);
        $client->items(self::ID);
    }

    public function testOneSidedPatchOmitsUnusedFieldAndVerifiesAcknowledgement(): void
    {
        $detail = self::ok(self::LIST);
        Http::fakeSequence()->push($detail)->push($detail)->push($detail)->push(self::ok(['type' => 'URL'] + self::LIST));
        $client = $this->client();
        $client->edit(self::ID, [], ['old@example.test']);
        try {
            $client->edit(self::ID, ['new@example.test'], []);
            self::fail('Unexpected acknowledgement');
        } catch (Failure $e) {
            self::assertSame(422, $e->status);
        }
        $requests = Http::recorded();
        self::assertSame(['remove' => ['old@example.test']], $requests[1][0]->data());
        self::assertSame(['append' => [['value' => 'new@example.test']]], $requests[3][0]->data());
    }

    public function testFetchesEveryPageAndSendsOnlyTheSpecifiedDelta(): void
    {
        $detail = self::ok(self::LIST + ['count' => 2]);
        Http::fakeSequence()->push($detail)
            ->push(self::page([['value' => 'First@example.test']], 1, 2))
            ->push(self::page([['value' => 'other@example.test']], 2, 2))
            ->push($detail)->push($detail);
        $client = $this->client();
        self::assertSame(['First@example.test', 'other@example.test'], $client->items(self::ID));
        $client->edit(self::ID, [2 => 'added@example.test'], [5 => 'First@example.test']);
        $requests = Http::recorded();
        self::assertCount(5, $requests);
        self::assertSame(self::URL.'/'.self::ID, $requests[0][0]->url());
        self::assertStringContainsString('/'.self::ID.'/items?page=2', $requests[2][0]->url());
        $patch = $requests[4][0];
        self::assertSame(self::URL.'/'.self::ID, $patch->url());
        self::assertSame('PATCH', $patch->method());
        self::assertSame(['append' => [['value' => 'added@example.test']], 'remove' => ['First@example.test']], $patch->data());
    }

    public function testEmptyListAndNoChangeDoNotTriggerPatch(): void
    {
        Http::fakeSequence()->push(self::ok(self::LIST + ['count' => 0]))->push(self::page([], 1, 0));
        $client = $this->client();
        self::assertSame([], $client->items(self::ID));
        $client->edit(self::ID, [], []);
        Http::assertSentCount(2);
    }

    public static function confirmedEmptyPages(): iterable
    {
        $zero = self::LIST + ['count' => 0];
        yield 'null result' => [$zero, ['result' => null]];
        yield 'missing result' => [$zero, []];
        yield 'empty object' => [$zero, ['result' => (object) []]];
        yield 'empty metadata array' => [$zero, ['result' => [], 'result_info' => []]];
        yield 'string zero in detail' => [self::LIST + ['count' => '0'], ['result' => null]];
        yield 'only paginated total' => [self::LIST, ['result_info' => ['total_count' => 0, 'total_pages' => 0]]];
    }

    #[DataProvider('confirmedEmptyPages')]
    public function testEmptyRepresentationsRequireAnIndependentZero(array $detail, array $page): void
    {
        Http::fakeSequence()->push(self::ok($detail))->push($page + ['success' => true, 'errors' => []]);
        self::assertSame([], $this->client()->items(self::ID));
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public static function ambiguousEmptyPages(): iterable
    {
        $zero = self::LIST + ['count' => 0];
        $null = ['success' => true, 'errors' => [], 'result' => null];
        yield 'unknown total' => [self::LIST, $null];
        yield 'page count alone' => [self::LIST, $null + ['result_info' => ['count' => 0]]];
        yield 'wrong page number' => [$zero, $null + ['result_info' => ['page' => 2]]];
        yield 'rows conflict with zero' => [$zero, ['result' => [['value' => 'unexpected']]] + $null];
        yield 'nonzero total' => [self::LIST + ['count' => 1], $null];
        yield 'contradictory total' => [$zero, $null + ['result_info' => ['total_count' => 1]]];
        yield 'contradictory page count' => [$zero, $null + ['result_info' => ['count' => 1]]];
        yield 'unsuccessful response' => [$zero, ['success' => false] + $null];
        yield 'provider errors' => [$zero, ['errors' => [['code' => 1001]]] + $null];
        yield 'unexpected object' => [$zero, ['result' => (object) ['unexpected' => true]] + $null];
        yield 'wrong list type' => [['type' => 'IP'] + $zero, $null];
        yield 'detail contains items' => [$zero + ['items' => [['value' => 'unexpected']]], $null];
        yield 'second page claims zero' => [self::LIST, self::page([['value' => 'sample@example.test']], 1, 2),
            $null + ['result_info' => ['page' => 2, 'per_page' => 1, 'total_count' => 0]]];
    }

    #[DataProvider('ambiguousEmptyPages')]
    public function testUnconfirmedEmptyPagesAreRejected(array $detail, array $page, ?array $next = null): void
    {
        $sequence = Http::fakeSequence()->push(self::ok($detail))->push($page);
        if ($next !== null) {
            $sequence->push($next);
        }
        $this->expectException(Failure::class);
        $this->client()->items(self::ID);
    }

    public function testMissingResultIsStillRejectedOutsideTheItemsEndpoint(): void
    {
        $missing = ['success' => true, 'errors' => [], 'result_info' => ['total_count' => 0]];
        Http::fakeSequence()->push($missing)->push($missing)->push($missing);
        $client = $this->client();
        foreach ([fn () => $client->lists(), fn () => $client->name(self::ID), fn () => $client->create('测试名单')] as $call) {
            try {
                $call();
                self::fail('Unexpected success');
            } catch (Failure $e) {
                self::assertSame(422, $e->status);
            }
        }
        Http::assertSentCount(3);
    }

    public static function badPages(): iterable
    {
        $first = self::page([['value' => 'one@example.test']], 1, 2);
        $second = self::page([['value' => 'two@example.test']], 2, 2);
        yield 'missing totals' => [self::LIST, self::ok([]), null];
        yield 'wrong list count' => [self::LIST + ['count' => 3], $first, $second];
        yield 'premature end' => [self::LIST, $first, self::page([], 2, 2)];
        yield 'repeated page' => [self::LIST, $first, $first];
        yield 'invalid address' => [self::LIST, $first, self::page([['value' => 'invalid']], 2, 2)];
        yield 'duplicate' => [self::LIST, $first, self::page([['value' => 'One@example.test']], 2, 2)];
        yield 'changing total' => [self::LIST, $first, self::page([['value' => 'two@example.test']], 2, 3)];
        yield 'wrong total pages' => [self::LIST, array_replace_recursive($first, ['result_info' => ['total_pages' => 1]]), null];
        yield 'non-numeric page number' => [self::LIST, array_replace_recursive($first, ['result_info' => ['page' => '1']]), null];
    }

    #[DataProvider('badPages')]
    public function testPartialResultsCannotBeUsedForSync(array $list, array $first, ?array $second): void
    {
        $sequence = Http::fakeSequence()->push(self::ok($list))->push($first);
        if ($second !== null) {
            $sequence->push($second);
        }
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('读取不完整');
        $this->client()->items(self::ID);
    }

    public function testWrongTypeOrIdStopsBeforeEditing(): void
    {
        Http::fakeSequence()
            ->push(self::ok(['type' => 'DOMAIN'] + self::LIST))
            ->push(self::ok(['id' => str_replace('1', '6', self::ID)] + self::LIST));
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->client()->edit(self::ID, [], ['removed@example.test']);
                self::fail('Unexpected edit');
            } catch (Failure $e) {
                self::assertSame(422, $e->status);
            }
        }
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function testLocalValidationPreventsUnsafeRequests(): void
    {
        Http::fake();
        foreach ([
            fn () => new CloudflareLists('../accounts', 'test'),
            fn () => new CloudflareLists(self::ACCOUNT, "test\r\nbad"),
            fn () => $this->client()->create(str_repeat('名', 101)),
            fn () => $this->client()->items(self::ID.'/items'),
            fn () => $this->client()->edit(self::ID, ['invalid'], []),
            fn () => $this->client()->edit(self::ID, ['same@example.test'], ['Same@example.test']),
        ] as $call) {
            try {
                $call();
                self::fail('Unexpected request');
            } catch (Failure $e) {
                self::assertSame(422, $e->status);
            }
        }
        Http::assertNothingSent();
    }

    public function testRejectsRedirectsAndNeverExposesTransportOrProviderData(): void
    {
        $options = [];
        Http::fake(function ($request, $settings) use (&$options) {
            $options[] = $settings;
            return match (count($options)) {
                1 => Http::response('private', 302, ['Location' => 'https://other.example.test']),
                2 => Http::response(['success' => false, 'errors' => [['message' => 'private']]], 403),
                3 => Http::response(['success' => true, 'errors' => [['message' => 'private']], 'result' => []]),
                4 => Http::response('private'),
                default => throw new RuntimeException('private'),
            };
        });
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->client()->lists();
                self::fail('Unexpected success');
            } catch (Failure $e) {
                self::assertStringNotContainsString('private', $e->reason);
                self::assertNull($e->getPrevious());
            }
        }
        self::assertCount(5, $options);
        self::assertFalse($options[0]['allow_redirects']);
        self::assertGreaterThan(0, $options[0]['timeout']);
        self::assertLessThanOrEqual(8, $options[0]['timeout']);
    }
}
