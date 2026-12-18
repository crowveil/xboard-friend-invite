<?php

namespace Plugin\FriendInvite\Services;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Bot
{
    private const STATES = ['pending' => '待领取', 'used' => '已领取', 'expired' => '已过期', 'revoked' => '已撤销'];

    private const MENU_NOTE_WARNING = '这个备注和菜单名称相同，请换一个备注。';

    private const EMAIL_IN_NOTE = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    public static function receive(array $u): void
    {
        $s = Store::read('bot');
        if (empty($s['connected']) || !isset($u['update_id']) || !is_int($u['update_id'])) {
            return;
        }
        $cb = $u['callback_query'] ?? null;
        $msg = $cb['message'] ?? $u['message'] ?? [];
        $from = $cb['from'] ?? $msg['from'] ?? [];
        $id = (string) ($from['id'] ?? '');
        if (!ctype_digit($id) || $id === '0' || !empty($from['is_bot']) || ($msg['chat']['type'] ?? '') !== 'private' || (string) ($msg['chat']['id'] ?? '') !== $id) {
            return;
        }
        $epoch = $s['epoch'];
        Store::locked('bot', function ($s) use ($u, $cb, $msg, $id, $epoch) {
            if (empty($s['connected']) || $s['epoch'] !== $epoch) {
                return;
            }
            $text = BotMenu::trimText((string) ($msg['text'] ?? ''));
            $key = $s['epoch'].':'.$u['update_id'];
            if (str_starts_with($text, '/bind ') && !$cb && empty($s['owner_id'])) {
                Store::locked('pair', function ($pair) use ($s, $id, $text, $key) {
                    $code = substr($text, 6);
                    if (empty($pair['hash']) || ($pair['expires_at'] ?? 0) <= now()->timestamp || ($pair['epoch'] ?? '') !== $s['epoch'] || !hash_equals($pair['hash'], hash('sha256', $code))) {
                        return;
                    }
                    if (!User::where('id', $pair['admin_id'])->where('is_admin', true)->where('banned', false)->exists()) {
                        return;
                    }
                    $s = array_replace($s, ['owner_id' => $id, 'admin_id' => (int) $pair['admin_id']]);
                    Store::put('bot', $s);
                    Store::put('pair', []);
                    self::dedupe($key);
                    BotUi::ensureKeyboard($s);
                    self::menu($key, $s, '绑定成功。只有此 Telegram 账号可以管理邀请。');
                });

                return;
            }
            if (($s['owner_id'] ?? null) !== $id || !User::where('id', $s['admin_id'])->where('is_admin', true)->where('banned', false)->exists() || !self::dedupe($key)) {
                return;
            }
            $action = $cb !== null ? (string) ($cb['data'] ?? '') : $text;
            $stale = $cb !== null;
            $refreshing = false;
            if ($cb !== null && preg_match('/^(v[a-z0-9]{7}):(.*)$/D', $action, $matches)) {
                $prefix = $matches[1].':';
                $messageId = $msg['message_id'] ?? null;
                $refreshing = BotUi::retryPending($s, $prefix, $messageId);
                $stale = !BotUi::current($s, $prefix, $messageId);
                $action = $matches[2];
            }
            if ($cb && isset($cb['id']) && is_string($cb['id'])) {
                $ack = ['callback_query_id' => $cb['id']];
                if ($refreshing) {
                    $ack['text'] = '正在重试显示最新步骤，旧按钮不会重复执行。';
                } elseif ($stale) {
                    $ack['text'] = '按钮已过时，请使用最新消息，或点「'.BotMenu::LABELS['recent'].'」刷新。';
                } elseif ($action === 'forward_help') {
                    $ack['text'] = '可直接转发正文。领取后链接失效，再次操作会替换正文。可从「'.BotMenu::LABELS['recent'].'」的「'.BotMenu::LABELS['pending'].'」重新打开待领取的链接。';
                    $ack['show_alert'] = true;
                }
                Outbox::enqueue($key.':ack', 'answerCallbackQuery', $ack);
            }
            if ($cb === null && $text === '/start') {
                BotUi::refreshKeyboard($s);
            } else {
                BotUi::ensureKeyboard($s);
            }
            if ($stale || $refreshing || ($cb !== null && $action === 'forward_help')) {
                return;
            }
            try {
                self::action($key, $s, $action, $cb !== null);
            } catch (Failure $e) {
                self::menu($key, $s, $e->reason, true);
            }
        });
    }

    private static function dedupe(string $key): bool
    {
        return DB::table('friend_invite_updates')->insertOrIgnore(['id' => $key, 'created_at' => now()->timestamp]) === 1;
    }

    private static function button(string $text, string $action): array
    {
        return ['text' => $text, 'callback_data' => $action];
    }

    private static function action(string $key, array $s, string $action, bool $callback): void
    {
        $new = !$callback && $action === BotMenu::LABELS['new'];
        $recent = !$callback && $action === BotMenu::LABELS['recent'];
        if ($new || $recent) {
            $id = self::activeId($s);
            $draft = $id !== '' ? Store::read('draft:'.$id) : [];
            if (self::validDraft($s, $draft) && (($draft['note'] ?? '') === '' || self::needsEmail($draft))) {
                self::saveText($key, $s, $action);

                return;
            }
        }
        if ((!$callback && $action === '/cancel') || ($callback && preg_match('/^cancel:([a-f0-9]{32})$/D', $action, $cancel))) {
            if ($callback) {
                self::draft($s, $cancel[1], true);
            }
            self::cancelDraft($s);
            self::menu($key, $s, '已取消当前邀请操作。');
        } elseif ((!$callback && in_array($action, ['/start', '/help'], true)) || ($callback && $action === 'home')) {
            $fields = Settings::requiresEmail() ? '备注和受邀邮箱' : '备注';
            self::menu($key, $s, '好友邀请：填写'.$fields.'、选择套餐和期限，即可生成一次性注册链接。', true);
        } elseif ($new || ($callback && $action === 'new') || (!$callback && ($action === '/new' || str_starts_with($action, '/new ')))) {
            self::startDraft($key, $s, str_starts_with($action, '/new ') ? self::note(substr($action, 5)) : '');
        } elseif ($callback && $action === 'repeat') {
            $last = BotUi::last($s);
            if (!$last) {
                throw new Failure('没有可重复的 Telegram 邀请，请新建邀请。');
            }
            self::startDraft($key, $s, '', $last);
        } elseif ($recent || ($callback && $action === 'recent') || (!$callback && $action === '/list')) {
            self::listing($key, $s, 'pending', 1);
        } elseif ($callback && preg_match('/^list:(pending|used|expired|revoked):([1-9][0-9]{0,8})$/D', $action, $m)) {
            self::listing($key, $s, $m[1], (int) $m[2]);
        } elseif ($callback && preg_match('/^(view|revoke):([a-f0-9]{32})$/D', $action, $m)) {
            if ($m[1] === 'revoke') {
                Invitations::revoke($m[2], (int) $s['admin_id']);
            }
            self::show($key, $s, self::invitation($s, $m[2]));
        } elseif ($callback && preg_match('/^(resume|email|pg|p|t|make):([a-f0-9]{32})(?::([a-z0-9_]+))?$/D', $action, $m)) {
            self::draftAction($key, $s, $m[2], $m[1], $m[3] ?? '');
        } elseif (!$callback && !str_starts_with($action, '/')) {
            self::saveText($key, $s, $action);
        } else {
            self::menu($key, $s, '点「'.BotMenu::LABELS['new'].'」或「'.BotMenu::LABELS['recent'].'」开始，发送 /cancel 可取消。', true);
        }
    }

    private static function needsEmail(array $draft): bool
    {
        return empty($draft['email']) && Settings::requiresEmail();
    }

    private static function emailHint(): string
    {
        $config = Settings::get();
        $actions = [];
        if ($config['access_enabled']) {
            $actions[] = '同步访问白名单';
        }
        if ($config['mail_enabled']) {
            $actions[] = '发送邀请邮件';
        }

        return $actions ? '创建时将自动'.implode('并', $actions).'。' : '';
    }

    private static function saveText(string $key, array $s, string $text): void
    {
        $id = self::activeId($s);
        $draft = self::draft($s, $id, true);
        if (($draft['note'] ?? '') === '') {
            if (BotMenu::reserved($text, (int) $s['admin_id'])) {
                self::prompt($key, $s, $id, self::MENU_NOTE_WARNING);

                return;
            }
            $draft['note'] = self::note($text);
        } elseif (self::needsEmail($draft)) {
            try {
                $draft['email'] = Invitations::validateEmail($text);
            } catch (Failure $e) {
                self::prompt($key, $s, $id, $e->reason.'。请重新发送受邀邮箱，或取消本次邀请。');

                return;
            }
        } else {
            throw new Failure('备注已填写，请继续选择套餐和期限，或发送 /cancel 取消。');
        }
        if (($draft['mode'] ?? 'new') === 'repeat' && !self::needsEmail($draft)) {
            self::create($key, $s, $id, $draft);
        } else {
            Store::put('draft:'.$id, $draft);
            self::resume($key, $s, $id, $draft);
        }
    }

    private static function menu(string $key, array $s, string $text, bool $resume = false): void
    {
        $buttons = [[self::button(BotMenu::LABELS['new'], 'new'), self::button(BotMenu::LABELS['recent'], 'recent')]];
        if (BotUi::last($s) !== null) {
            $buttons[] = [self::button(BotMenu::LABELS['repeat'], 'repeat')];
        }
        if ($resume && ($id = self::activeId($s)) !== '' && self::validDraft($s, Store::read('draft:'.$id))) {
            $buttons[] = [self::button(BotMenu::LABELS['resume'], 'resume:'.$id)];
        }
        BotUi::render($s, $key, $text, $buttons);
    }

    private static function startDraft(string $key, array $s, string $note, ?array $last = null): void
    {
        $collision = $note !== '' && BotMenu::reserved($note, (int) $s['admin_id']);
        if ($collision) {
            $id = self::activeId($s);
            $active = $id !== '' ? Store::read('draft:'.$id) : [];
            if (self::validDraft($s, $active)) {
                if (($active['note'] ?? '') !== '') {
                    self::menu($key, $s, self::MENU_NOTE_WARNING.' 发送 /new 新备注可重新开始。', true);
                } else {
                    self::prompt($key, $s, $id, self::MENU_NOTE_WARNING);
                }

                return;
            }
            $note = '';
        }
        self::cancelDraft($s);
        $id = bin2hex(random_bytes(16));
        $draft = ['owner_id' => $s['owner_id'], 'epoch' => $s['epoch'], 'expires_at' => now()->timestamp + 1200, 'note' => $note, 'mode' => $last === null ? 'new' : 'repeat'] + ($last ?? []);
        Store::put('draft:'.$id, $draft);
        Store::put('draft:active:'.$s['owner_id'], ['draft_id' => $id]);
        if ($collision) {
            self::prompt($key, $s, $id, self::MENU_NOTE_WARNING);
        } else {
            self::resume($key, $s, $id, $draft);
        }
    }

    private static function prompt(string $key, array $s, string $id, string $text): void
    {
        BotUi::render($s, $key, $text, [[self::button(BotMenu::LABELS['cancel'], 'cancel:'.$id)]]);
    }

    private static function resume(string $key, array $s, string $id, array $draft): void
    {
        $repeat = ($draft['mode'] ?? 'new') === 'repeat';
        if ((string) ($draft['note'] ?? '') === '') {
            $hint = $repeat ? '将沿用上次的套餐和使用期限，收到新备注后即尝试生成。' : '填写后请选择赠送套餐。';
            if (Settings::requiresEmail()) {
                $hint = ($repeat ? '只沿用上次的套餐和使用期限。' : '').'下一步将单独填写受邀邮箱。';
            }
            self::prompt($key, $s, $id, "请发送朋友的姓名／备注（必填，1–120 个字符）。\n{$hint}\n备注会写入 XBoard 用户管理，请在 20 分钟内完成。");
        } elseif (self::needsEmail($draft)) {
            $hint = $repeat ? '收到有效邮箱后立即尝试生成邀请，请先核对地址。' : '请核对地址后单独发送。';
            self::prompt($key, $s, $id, "请发送本次受邀邮箱（必填）。好友须使用该邮箱注册。\n".self::emailHint().$hint);
        } elseif ($repeat) {
            self::cancelDraft($s);
            throw new Failure('邮箱设置已变化，请重新开始本次邀请。');
        } elseif (!empty($draft['duration'])) {
            self::confirm($key, $s, $id, $draft);
        } elseif (!empty($draft['plan_id'])) {
            self::terms($key, $s, $id);
        } else {
            self::catalog($key, $s, $id, 0);
        }
    }

    private static function draftAction(string $key, array $s, string $id, string $action, string $value): void
    {
        $d = self::draft($s, $id);
        if (!empty($d['invitation_id'])) {
            self::show($key, $s, self::invitation($s, $d['invitation_id']));

            return;
        }
        if ($action === 'email') {
            unset($d['email']);
            Store::put('draft:'.$id, $d);
        }
        if ($action === 'resume' || $action === 'email' || self::needsEmail($d)) {
            self::resume($key, $s, $id, $d);

            return;
        }
        if (($d['mode'] ?? 'new') === 'repeat') {
            throw new Failure('请发送新备注以继续，或发送 /cancel 取消。');
        }
        self::note((string) ($d['note'] ?? ''));
        if ($action === 'pg') {
            self::catalog($key, $s, $id, (int) $value);
        } elseif ($action === 'p') {
            $planId = (int) $value;
            if (!in_array($planId, Settings::get()['plan_ids'], true) || !Plan::find($planId)) {
                throw new Failure('套餐已不可用，请重新选择。');
            }
            $d['plan_id'] = $planId;
            unset($d['duration']);
            Store::put('draft:'.$id, $d);
            self::terms($key, $s, $id);
        } elseif ($action === 't') {
            Duration::expires($value);
            if (empty($d['plan_id'])) {
                throw new Failure('请先选择套餐');
            }
            $d['duration'] = $value;
            Store::put('draft:'.$id, $d);
            self::confirm($key, $s, $id, $d);
        } elseif ($action === 'make') {
            if (empty($d['plan_id']) || empty($d['duration'])) {
                throw new Failure('请先选择套餐和期限');
            }
            self::create($key, $s, $id, $d);
        }
    }

    private static function create(string $key, array $s, string $id, array $draft): void
    {
        // Commit the update ID and consume the draft before any external request.
        // Replaying the bot transaction must never replay an Access write or email.
        $binding = ['epoch' => $s['epoch'], 'owner_id' => $s['owner_id'], 'admin_id' => (int) $s['admin_id']];
        Store::put('draft:active:'.$s['owner_id'], []);
        Store::put('draft:'.$id, []);
        BotUi::render($s, $key.':creating', '正在创建邀请，请稍候。若未收到结果，请先查看最近邀请。', []);
        DB::afterCommit(fn () => self::submit($key, $binding, $id, $draft));
    }

    private static function sameBinding(array $s, array $binding): bool
    {
        return !empty($s['connected']) && empty($s['pending']) && $s['epoch'] === $binding['epoch']
            && $s['owner_id'] === $binding['owner_id'] && (int) $s['admin_id'] === $binding['admin_id'];
    }

    /** Called inside the final invitation transaction after external checks. */
    public static function assertBinding(array $binding): void
    {
        $value = DB::table('friend_invite_state')->where('key', 'bot')->lockForUpdate()->value('value');
        if (!self::sameBinding(Store::unpack($value), $binding)) {
            throw new Failure('机器人绑定已变化，请重新创建邀请。', 409);
        }
    }

    private static function submit(string $key, array $binding, string $id, array $draft): void
    {
        $error = null;
        try {
            $invite = Invitations::create($binding['admin_id'], [
                'plan_id' => $draft['plan_id'], 'duration' => $draft['duration'], 'note' => $draft['note'],
                'email' => $draft['email'] ?? '', 'telegram_binding' => $binding,
            ], 'tg:'.$id);
            $draft['invitation_id'] = $invite['id'];
        } catch (Failure $e) {
            $error = str_contains($e->reason, '创建失败') ? $e->reason : '邀请创建失败。'.$e->reason;
        } catch (\Throwable $e) {
            Diagnostics::failure('TELEGRAM_INVITE_FAILED', $e);
            $error = '邀请结果未确认，请先查看最近邀请。';
        }
        unset($draft['email']);
        Store::locked('bot', function ($s) use ($key, $binding, $id, $draft, $error) {
            if (!self::sameBinding($s, $binding) || !Settings::enabled()
                || !User::where('id', $binding['admin_id'])->where('is_admin', true)->where('banned', false)->exists()) {
                return;
            }
            if ($error === null) {
                Store::put('draft:'.$id, $draft);
            }
            // The administrator may already have moved to another screen.
            if (!BotUi::showing($s, $key.':creating')) {
                Outbox::enqueue($key, 'sendMessage', ['chat_id' => $s['owner_id'], 'text' => $error ?? '邀请已生成，请在最近邀请中查看。']);
            } elseif ($error !== null) {
                self::menu($key, $s, $error);
            } else {
                BotUi::remember($s, (int) $draft['plan_id'], $draft['duration']);
                self::show($key, $s, self::invitation($s, $draft['invitation_id']), true);
            }
        });
    }

    private static function note(string $value): string
    {
        $note = BotMenu::trimText($value);
        if ($note === '' || mb_strlen($note) > 120 || preg_match('/[\x00-\x1f\x7f]/', $note)) {
            throw new Failure('请发送 1–120 个字符的单行姓名／备注，不能留空；发送 /cancel 可取消。');
        }
        if (preg_match(self::EMAIL_IN_NOTE, $note) && Settings::requiresEmail()) {
            throw new Failure('请先单独发送姓名／备注，下一步再发受邀邮箱。');
        }

        return $note;
    }

    private static function activeId(array $s): string
    {
        return Store::read('draft:active:'.$s['owner_id'])['draft_id'] ?? '';
    }

    private static function validDraft(array $s, array $d): bool
    {
        return ($d['owner_id'] ?? null) === $s['owner_id'] && ($d['epoch'] ?? null) === $s['epoch'] && ($d['expires_at'] ?? 0) > now()->timestamp;
    }

    private static function draft(array $s, string $id, bool $activeOnly = false): array
    {
        $draft = $id !== '' ? Store::read('draft:'.$id) : [];
        $completed = !empty($draft['invitation_id']);
        if (!self::validDraft($s, $draft) || ($completed ? $activeOnly : self::activeId($s) !== $id)) {
            throw new Failure('邀请草稿已过期或不再是当前操作，请点「'.BotMenu::LABELS['new'].'」开始。');
        }

        return $draft;
    }

    private static function cancelDraft(array $s): void
    {
        $id = self::activeId($s);
        if ($id !== '') {
            $draft = Store::read('draft:'.$id);
            if (self::validDraft($s, $draft) && empty($draft['invitation_id'])) {
                $draft['expires_at'] = 0;
                unset($draft['email']);
                Store::put('draft:'.$id, $draft);
            }
        }
        Store::put('draft:active:'.$s['owner_id'], []);
    }

    private static function catalog(string $key, array $s, string $id, int $page): void
    {
        $plans = Plan::whereIn('id', Settings::get()['plan_ids'])->orderBy('sort')->orderBy('id')->get();
        if ($plans->isEmpty()) {
            throw new Failure('请先在管理后台选择允许赠送的套餐');
        }
        $page = max(0, min($page, intdiv($plans->count() - 1, 12)));
        $buttons = [];
        foreach ($plans->slice($page * 12, 12) as $p) {
            $buttons[] = [self::button(BotMenu::plan($p->name), 'p:'.$id.':'.$p->id)];
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = self::button(BotMenu::LABELS['previous'], 'pg:'.$id.':'.($page - 1));
        }
        if ($plans->count() > ($page + 1) * 12) {
            $nav[] = self::button(BotMenu::LABELS['next'], 'pg:'.$id.':'.($page + 1));
        }
        if ($nav) {
            $buttons[] = $nav;
        }
        $buttons[] = [self::button(BotMenu::LABELS['cancel'], 'cancel:'.$id)];
        BotUi::render($s, $key, '请选择赠送套餐', $buttons);
    }

    private static function terms(string $key, array $s, string $id): void
    {
        $buttons = [];
        foreach (array_keys(Duration::OPTIONS) as $term) {
            $buttons[] = [self::button(BotMenu::term($term), 't:'.$id.':'.$term)];
        }
        BotUi::render($s, $key, '请选择使用期限；从好友注册成功时开始计算。永久沿用 XBoard 不自动重置流量的行为。', $buttons);
    }

    private static function confirm(string $key, array $s, string $id, array $draft): void
    {
        $plan = Plan::find($draft['plan_id'])?->name ?? '已删除';
        $text = '姓名／备注：'.$draft['note']."\n套餐：".$plan.'；期限：'.Duration::OPTIONS[$draft['duration']].'。邀请 '.Settings::get()['invite_days'].' 天内有效，仅限一个新账号。';
        $buttons = [[self::button(BotMenu::LABELS['confirm'], 'make:'.$id)]];
        if (!empty($draft['email'])) {
            $text .= "\n已填写受邀邮箱，请核对你发送的地址。".self::emailHint();
            $buttons[] = [self::button(BotMenu::LABELS['edit_email'], 'email:'.$id)];
        }
        $buttons[] = [self::button(BotMenu::LABELS['reselect'], 'pg:'.$id.':0'), self::button(BotMenu::LABELS['cancel'], 'cancel:'.$id)];
        BotUi::render($s, $key, $text, $buttons);
    }

    private static function listing(string $key, array $s, string $status, int $page): void
    {
        $now = now()->timestamp;
        $adminId = (int) $s['admin_id'];
        $list = Invitations::page($adminId, $status, $page, 8, $now);
        $last = max(1, intdiv($list['total'] + 7, 8));
        if ($page > $last) {
            $page = $last;
            $list = Invitations::page($adminId, $status, $page, 8, $now);
        }
        $buttons = [[self::button(BotMenu::LABELS['pending'], 'list:pending:1'), self::button(BotMenu::LABELS['used'], 'list:used:1'), self::button(BotMenu::LABELS['expired'], 'list:expired:1')]];
        if ($status === 'expired') {
            $buttons[] = [self::button(BotMenu::LABELS['revoked'], 'list:revoked:1')];
        }
        foreach ($list['rows'] as $row) {
            $p = Invitations::present($row, $now);
            $label = BotMenu::invite($p['id'], $p['note'] ?: $p['plan_name'], $p['duration']);
            $line = [self::button($label, 'view:'.$p['id'])];
            if (in_array($p['state'], ['pending', 'expired'], true)) {
                $line[] = self::button(BotMenu::LABELS['revoke'], 'revoke:'.$p['id']);
            }
            $buttons[] = $line;
        }
        $nav = [];
        if ($page > 1) {
            $nav[] = self::button(BotMenu::LABELS['previous'], 'list:'.$status.':'.($page - 1));
        }
        if ($page < $last) {
            $nav[] = self::button(BotMenu::LABELS['next'], 'list:'.$status.':'.($page + 1));
        }
        if ($nav) {
            $buttons[] = $nav;
        }
        $buttons[] = [self::button(BotMenu::LABELS['home'], 'home')];
        BotUi::render($s, $key, '最近邀请 · '.self::STATES[$status]."\n共 {$list['total']} 条 · 第 {$page}/{$last} 页", $buttons);
    }

    private static function invitation(array $s, string $id): array
    {
        $row = Invitations::table()->where('id', $id)->where('created_by', $s['admin_id'])->first();
        if (!$row) {
            throw new Failure('邀请不存在', 404);
        }

        return Invitations::present($row);
    }

    private static function show(string $key, array $s, array $p, bool $created = false): void
    {
        $buttons = [];
        $text = '套餐：'.$p['plan_name']."\n使用期限：".$p['duration_label'].'（领取起算）';
        if ($p['url']) {
            if (!empty($p['email'])) {
                $text .= "\n请使用受邀邮箱注册。";
            }
            $text .= "\n邀请有效至：".gmdate('Y-m-d H:i:s', (int) $p['expires_at'])." UTC\n一次性注册链接：\n".$p['url'];
            if (mb_strlen($p['url']) <= 256) {
                $buttons[] = [['text' => BotMenu::LABELS['copy'], 'copy_text' => ['text' => $p['url']]]];
            }
            // Keep the notice in button text, leaving the body ready to forward.
            $buttons[] = [self::button(BotMenu::LABELS['forward_help'], 'forward_help')];
            $mail = BotMenu::LABELS['mail_'.($p['mail_status'] ?? 'off')] ?? null;
            if ($mail !== null) {
                $buttons[] = [self::button($mail, 'view:'.$p['id'])];
            }
        } else {
            $text .= "\n状态：".self::STATES[$p['state']];
        }
        if (in_array($p['state'], ['pending', 'expired'], true)) {
            $buttons[] = [self::button(BotMenu::LABELS['revoke'], 'revoke:'.$p['id'])];
        }
        if ($created) {
            $buttons[] = [self::button(BotMenu::LABELS['repeat'], 'repeat')];
        }
        $status = $p['state'] === 'revoked' ? 'expired' : $p['state'];
        $buttons[] = [self::button(BotMenu::LABELS['recent'], 'list:'.$status.':1'), self::button(BotMenu::LABELS['home'], 'home')];
        BotUi::render($s, $key, $text, $buttons, $p['url'] ? $p['id'] : null);
    }

    public static function notifyClaim(object $invite, User $user): void
    {
        $s = Store::read('bot');
        if (empty($s['owner_id']) || (int) ($s['admin_id'] ?? 0) !== (int) $invite->created_by) {
            return;
        }
        $d = Store::unpack($invite->details);
        $note = preg_match(self::EMAIL_IN_NOTE, $d['note']) ? '备注含邮箱，已隐藏' : $d['note'];
        $text = '好友邀请已领取：'.($note ?: '未填写备注').'；套餐 '.(Plan::find($invite->plan_id)?->name ?? '').'；期限 '.Duration::OPTIONS[$invite->duration].'。领取账号可在后台查看。';
        Outbox::enqueue('claim:'.$invite->id, 'sendMessage', ['chat_id' => $s['owner_id'], 'text' => $text, 'link_preview_options' => ['is_disabled' => true]]);
    }
}
