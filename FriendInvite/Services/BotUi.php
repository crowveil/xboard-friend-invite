<?php

namespace Plugin\FriendInvite\Services;

final class BotUi
{
    private const KEYBOARD_VERSION = 2;

    // The longest action is p:<32 hex digits>:<19 decimal digits>.
    private const REVISION_WIDTH = 7;

    private const KEY = 'tg:ui';

    /** UI state is read and written under the bot lock, alongside its outbox entries. */
    private static function state(array $binding): array
    {
        $ui = Store::read(self::KEY);
        $identity = ['epoch' => $binding['epoch'], 'owner_id' => $binding['owner_id'], 'admin_id' => (int) $binding['admin_id']];
        foreach ($identity as $field => $value) {
            if (($ui[$field] ?? null) !== $value) {
                return $identity + ['keyboard_ready' => false, 'message_id' => null, 'revision' => 0, 'delivered_revision' => 0, 'last' => null];
            }
        }

        return $ui;
    }

    public static function ensureKeyboard(array $binding): void
    {
        $ui = self::state($binding);
        if (!$ui['keyboard_ready'] || ($ui['keyboard_version'] ?? null) !== self::KEYBOARD_VERSION) {
            Store::put(self::KEY, $ui);
            self::queueKeyboard($binding, $ui['revision']);
        }
    }

    public static function refreshKeyboard(array $binding): void
    {
        $ui = self::state($binding);
        $ui['keyboard_ready'] = false;
        Store::put(self::KEY, $ui);
        self::queueKeyboard($binding, $ui['revision']);
    }

    private static function keyboard(): array
    {
        return [[['text' => BotMenu::LABELS['new']], ['text' => BotMenu::LABELS['recent']]]];
    }

    private static function queueKeyboard(array $binding, int $revision): void
    {
        $key = 'ui:keyboard:'.$binding['owner_id'].':'.$binding['admin_id'];
        Outbox::enqueue($key, 'sendMessage', [
            'chat_id' => $binding['owner_id'],
            'text' => '已准备好好友邀请菜单。可使用下方常驻键盘。',
            'reply_markup' => [
                'keyboard' => self::keyboard(),
                'resize_keyboard' => true,
                'is_persistent' => true,
            ],
        ], ['kind' => 'keyboard', 'revision' => $revision]);
    }

    public static function render(array $binding, string $key, string $text, array $buttons, ?string $linkId = null): void
    {
        $ui = self::state($binding);
        $ui['revision']++;
        $ui['screen_key'] = $key;
        $prefix = self::prefix($ui['revision']);
        foreach ($buttons as &$row) {
            foreach ($row as &$button) {
                if (isset($button['callback_data'])) {
                    $button['callback_data'] = $prefix.$button['callback_data'];
                    if (strlen($button['callback_data']) > 64) {
                        throw new \LogicException('Telegram callback data exceeds 64 bytes');
                    }
                }
            }
            unset($button);
        }
        unset($row);
        Store::put(self::KEY, $ui);
        Outbox::enqueue($key, 'sendMessage', [
            'chat_id' => $binding['owner_id'],
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $buttons],
        ], ['kind' => 'screen', 'revision' => $ui['revision'], 'link_id' => $linkId]);
    }

    private static function prefix(int $revision): string
    {
        return 'v'.str_pad(base_convert((string) $revision, 10, 36), self::REVISION_WIDTH, '0', STR_PAD_LEFT).':';
    }

    public static function current(array $binding, string $prefix, ?int $messageId): bool
    {
        $ui = self::state($binding);

        return $ui['delivered_revision'] > 0 && $prefix === self::prefix($ui['delivered_revision'])
            && ($messageId === null || $messageId === $ui['message_id']);
    }

    public static function retryPending(array $binding, string $prefix, ?int $messageId): bool
    {
        $ui = self::state($binding);
        if ($ui['revision'] <= $ui['delivered_revision'] || empty($ui['screen_key'])
            || ($messageId !== null && $messageId !== $ui['message_id'])
            || (!self::current($binding, $prefix, $messageId) && $prefix !== self::prefix($ui['revision']))) {
            return false;
        }

        Outbox::wakeScreen($ui['screen_key'], $binding['epoch']);

        return true;
    }

    public static function last(array $binding): ?array
    {
        return self::state($binding)['last'];
    }

    public static function showing(array $binding, string $key): bool
    {
        return (self::state($binding)['screen_key'] ?? null) === $key;
    }

    public static function remember(array $binding, int $planId, string $duration): void
    {
        $ui = self::state($binding);
        $ui['last'] = ['plan_id' => $planId, 'duration' => $duration];
        Store::put(self::KEY, $ui);
    }

    /** Called by Outbox only after checking the binding and while holding its lock. */
    public static function deliver(array $binding, array $payload): void
    {
        $ui = self::state($binding);
        $task = $payload['ui'];
        $data = $payload['data'];
        if ($task['kind'] === 'keyboard') {
            if (!$ui['keyboard_ready'] || ($ui['keyboard_version'] ?? null) !== self::KEYBOARD_VERSION) {
                // An entry queued before a menu update may still carry the previous labels.
                $data['reply_markup']['keyboard'] = self::keyboard();
                Telegram::call($binding['token'], 'sendMessage', $data);
                $ui['keyboard_ready'] = true;
                $ui['keyboard_version'] = self::KEYBOARD_VERSION;
                Store::put(self::KEY, $ui);
            }

            return;
        }
        if ($task['kind'] !== 'screen' || $task['revision'] !== $ui['revision'] || $task['revision'] <= $ui['delivered_revision']) {
            return;
        }
        // An email recipient may have claimed the link while Telegram delivery was delayed.
        if (isset($task['link_id']) && !Invitations::table()->where('id', $task['link_id'])->where('created_by', $binding['admin_id'])
            ->whereNull('used_by')->where('revoked', false)->where('expires_at', '>', now()->timestamp)->exists()) {
            $data['text'] = '此邀请已不可领取，请查看最近邀请。';
            $data['reply_markup']['inline_keyboard'] = [[['text' => BotMenu::LABELS['recent'], 'callback_data' => self::prefix($ui['revision']).'recent']]];
        }

        if ($ui['message_id'] !== null) {
            $result = Telegram::call($binding['token'], 'editMessageText', $data + ['message_id' => $ui['message_id']]);
            if (($result['edit_status'] ?? null) === Telegram::EDIT_ANCHOR_LOST) {
                $ui['message_id'] = null;
            }
        }
        if ($ui['message_id'] === null) {
            $result = Telegram::call($binding['token'], 'sendMessage', $data);
            if (!is_int($result['message_id'] ?? null) || $result['message_id'] <= 0) {
                throw new Failure('Telegram 未返回有效的消息编号');
            }
            $ui['message_id'] = $result['message_id'];
        }
        $ui['delivered_revision'] = $task['revision'];
        Store::put(self::KEY, $ui);
    }
}
