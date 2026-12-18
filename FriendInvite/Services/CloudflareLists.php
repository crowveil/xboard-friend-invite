<?php

namespace Plugin\FriendInvite\Services;

use Illuminate\Support\Facades\Http;

/** One short-lived client per sync. All pages and writes share the same time budget. */
final class CloudflareLists
{
    private const UUID = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i';
    private const INVALID = 'Cloudflare 名单响应异常，请重新核对名单';
    private const INCOMPLETE = 'Cloudflare 名单读取不完整或内容已变化，请重新同步';
    private readonly string $url;
    private readonly float $deadline;

    public function __construct(string $account, #[\SensitiveParameter] private readonly string $token)
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/i', $account) || !preg_match('/\A[A-Za-z0-9._~+\/=-]{1,512}\z/', $token)) {
            throw new Failure('请检查 Cloudflare 账户 ID 和 API 令牌格式');
        }
        $this->url = 'https://api.cloudflare.com/client/v4/accounts/'.$account.'/gateway/lists';
        $this->deadline = hrtime(true) / 1e9 + 15;
    }

    public function lists(): array
    {
        $lists = [];
        foreach ($this->pages('', 100) as $entry) {
            if (!is_string($entry->type ?? null)) {
                throw new Failure(self::INVALID);
            }
            if ($entry->type === 'EMAIL') {
                $item = $this->summary($entry);
                if (isset($lists[$item['id']])) {
                    throw new Failure(self::INCOMPLETE);
                }
                $lists[$item['id']] = $item;
            }
        }
        return array_values($lists);
    }

    public function create(string $name): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new Failure('请输入有效的邮箱名单名称');
        }
        $result = $this->request('POST', '', ['name' => $name, 'type' => 'EMAIL'])->result ?? null;
        $list = $this->summary($result);
        if ($list['name'] !== $name) {
            throw new Failure(self::INVALID);
        }
        return $list;
    }

    public function name(string $listId): string
    {
        return $this->detail($listId)->name;
    }

    public function items(string $listId): array
    {
        $list = $this->detail($listId);
        $values = [];
        foreach ($this->pages('/'.$listId.'/items', 1000, $list->count ?? null) as $item) {
            $value = $item->value ?? null;
            if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_EMAIL) || isset($values[strtolower($value)])) {
                throw new Failure(self::INCOMPLETE);
            }
            $values[strtolower($value)] = $value;
        }
        if (!$values && isset($list->items) && $list->items !== []) {
            throw new Failure(self::INCOMPLETE);
        }
        return array_values($values);
    }

    public function edit(string $listId, array $append, array $remove): void
    {
        if (!$append && !$remove) {
            return;
        }
        $seen = [];
        foreach (array_merge(array_values($append), array_values($remove)) as $value) {
            if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_EMAIL) || isset($seen[strtolower($value)])) {
                throw new Failure('邮箱名单含无效或重复的条目');
            }
            $seen[strtolower($value)] = true;
        }
        $this->detail($listId);
        // Cloudflare expects item objects for additions but plain strings for removals.
        $changes = array_filter([
            'append' => array_map(fn ($email) => ['value' => $email], array_values($append)),
            'remove' => array_values($remove),
        ]);
        $result = $this->request('PATCH', '/'.$listId, $changes)->result ?? null;
        $this->summary($result, $listId);
    }

    private function detail(string $listId): object
    {
        if (!preg_match(self::UUID, $listId)) {
            throw new Failure('Cloudflare 名单 ID 格式无效');
        }
        $result = $this->request('GET', '/'.$listId)->result ?? null;
        if (($result->count ?? null) === '0') {
            $result->count = 0;
        }
        $this->summary($result, $listId);
        return $result;
    }

    private function summary(mixed $item, ?string $expectedId = null): array
    {
        if (($item->type ?? null) !== 'EMAIL' || !is_string($item->id ?? null) || !preg_match(self::UUID, $item->id)
            || ($expectedId !== null && $item->id !== $expectedId) || !is_string($item->name ?? null) || trim($item->name) === ''
            || (isset($item->count) && (!is_int($item->count) || $item->count < 0))) {
            throw new Failure(self::INVALID);
        }
        return ['id' => $item->id, 'name' => $item->name];
    }

    private function pages(string $path, int $size, ?int $total = null): \Generator
    {
        $read = 0;
        for ($page = 1; $page <= 100; $page++) {
            $params = ['page' => $page, 'per_page' => $size];
            if ($path === '') {
                $params['filter'] = 'type:EMAIL';
            }
            $data = $this->request('GET', $path, $params);
            $rows = $data->result ?? null;
            $info = $data->result_info ?? null;
            // Only the first items page can represent an empty list. Require a
            // separate zero total and still validate all pagination fields below.
            if ($path !== '' && $page === 1 && ($total ?? $info->total_count ?? null) === 0) {
                if ($rows === null || ($rows instanceof \stdClass && get_object_vars($rows) === [])) {
                    $rows = [];
                }
                if ($info === []) {
                    $info = null;
                }
            }
            if (!is_array($rows) || ($info !== null && !is_object($info))) {
                throw new Failure(self::INVALID);
            }
            $count = count($rows);
            // Some account list responses are unpaginated. For actual email entries
            // we must always have an independent count before computing removals.
            $total ??= $info->total_count ?? ($path === '' && $info === null ? $count : null);
            $perPage = $info->per_page ?? $size;
            if (!is_int($total) || $total < 0 || !is_int($perPage) || $perPage < 1) {
                throw new Failure(self::INCOMPLETE);
            }
            // Empty lists may be reported as either zero pages or a single empty page.
            $validPages = $total === 0 ? [0, 1] : [(int) ceil($total / $perPage)];
            if (($page > 1 && $perPage !== $size) || ($info->page ?? $page) !== $page
                || ($info->total_count ?? $total) !== $total || ($info->count ?? $count) !== $count
                || (isset($info->total_pages) && !in_array($info->total_pages, $validPages, true))
                || $count !== min($perPage, $total - $read)) {
                throw new Failure(self::INCOMPLETE);
            }
            yield from $rows;
            $read += $count;
            if ($read === $total) {
                return;
            }
            $size = $perPage;
        }
        throw new Failure(self::INCOMPLETE);
    }

    private function request(string $method, string $path, array $params = []): object
    {
        $remaining = $this->deadline - hrtime(true) / 1e9;
        if ($remaining < 0.1) {
            throw new Failure('Cloudflare 请求超时，请核对名单状态', 504);
        }
        try {
            $options = $method === 'GET' ? ['query' => $params] : ['json' => $params];
            $response = Http::acceptJson()->withToken($this->token)->withoutRedirecting()
                ->withOptions(['connect_timeout' => min(3, $remaining), 'timeout' => min(8, $remaining)])
                ->send($method, $this->url.$path, $options);
        } catch (\Throwable) {
            // Never propagate a transport exception containing request data.
            throw new Failure('无法确认 Cloudflare 请求结果，请检查网络和名单状态', 502);
        }
        if (!$response->successful()) {
            throw new Failure(match ($response->status()) {
                401, 403 => 'Cloudflare 拒绝访问，请检查账户、令牌和 Zero Trust 权限',
                404 => '未找到 Cloudflare 账户或名单，请检查配置',
                429 => 'Cloudflare 请求过于频繁，请稍后重试',
                default => 'Cloudflare 请求未成功，请核对名单配置与状态',
            }, 502);
        }
        $data = json_decode($response->body());
        if (($data->success ?? null) !== true || ($data->errors ?? []) !== []) {
            throw new Failure(self::INVALID);
        }
        return $data;
    }
}
