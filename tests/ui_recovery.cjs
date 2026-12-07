'use strict';
const assert = require('node:assert/strict');
const {
  fixture,
  reply,
  session,
  config,
  state,
  telegram,
  invite,
  tokenKey,
} = require('./ui_dom.cjs');
const messageId = 'ab'.repeat(32);
const secretCommand = '/bind synthetic-one-use';
const connected = {
  ...telegram,
  connected: true,
  username: 'synthetic_bot',
  webhook_url: 'https://panel.test/api/v1/friend-invite/telegram',
};

async function sessionRecovery() {
  let version = 'old';
  const f = fixture(
    (action) => {
      if (action !== 'session') return;
      if (version === 'old')
        return reply({ ...session, version: '0.1.2', capabilities: undefined });
      if (version === 'busy') return reply({ error: 'PLUGIN_RESTART_REQUIRED' }, 503);
      if (version === 'error')
        return reply({ error: 'failed', trace: 'synthetic-trace', error_file: 'Private.php' }, 500);
    },
    { signedIn: false },
  );
  const { d, w, calls, button, tick } = f;
  try {
    await tick();
    assert.match(d.body.textContent, /同一域名登录 XBoard/);
    assert.equal(calls.length, 0);
    w.localStorage.setItem(tokenKey, JSON.stringify('synthetic-admin'));
    button('重新检查').click();
    await tick();
    assert.match(d.body.textContent, /版本不匹配.*重载常驻 PHP/);
    assert.equal(calls.length, 1);
    version = 'busy';
    button('重新检查').click();
    await tick();
    assert.match(d.body.textContent, /repair-assets/);
    version = 'error';
    button('重新检查').click();
    await tick();
    assert.match(d.body.textContent, /synthetic-trace/);
    assert.doesNotMatch(d.body.textContent, /Private.php/);
    version = 'new';
    button('重新检查').click();
    await tick();
    assert.equal(d.querySelector('.page-title').textContent, '邀请');
  } finally {
    f.close();
  }
}

async function timeoutAndSessionProbe() {
  let stall = 'headers';
  let denial = 0;
  let probe;
  const f = fixture(
    (action, query, body, options) => {
      if (action !== 'session') return;
      if (query.has('probe') && denial) return reply({}, denial);
      const hang = () =>
        new Promise((resolve, reject) => {
          options.signal.addEventListener('abort', () => reject(options.signal.reason));
        });
      if (stall === 'headers') return hang();
      if (stall === 'body') return { ...reply(session), text: hang };
    },
    {
      setup(w) {
        const timer = w.setTimeout.bind(w);
        const interval = w.setInterval.bind(w);
        w.setTimeout = (callback, delay) => timer(callback, delay === 45000 ? 1 : delay);
        w.setInterval = (callback, delay) => {
          if (delay === 30000) probe = callback;
          return interval(callback, delay);
        };
      },
    },
  );
  try {
    for (const stage of ['body', 'none']) {
      await f.tick();
      assert.match(f.d.body.textContent, /请求超时/);
      stall = stage;
      f.button('重新检查').click();
    }
    await f.tick();
    assert.match(f.d.body.textContent, /synthetic@example.test/);
    f.d.querySelector('[name=status]').value = 'pending';
    denial = 403;
    await probe();
    assert.match(f.d.body.textContent, /需要管理员登录/);
    assert.doesNotMatch(f.d.body.textContent, /synthetic@example.test/);
    assert.ok(f.w.localStorage.getItem(tokenKey), 'local token did not change');
  } finally {
    f.close();
  }
}

async function settingsSnapshotAndRemovedPlan() {
  let overrides;
  const f = fixture((action, query) => {
    if (action === 'state') return reply(state(query, overrides));
    if (action === 'settings') return reply({ ok: true });
  });
  try {
    await f.goto('settings');
    await f.goto('invites');
    const register_url = 'https://new.example.test/{code}';
    overrides = { revision: 'new', config: { ...config, register_url, plan_ids: [1, 999] } };
    await f.goto('settings');
    assert.equal(f.d.querySelector('[name=register_url]').value, register_url);
    f.set(f.d.querySelector('[name=invite_days]'), '12');
    f.submit();
    await f.tick();
    assert.deepEqual(f.calls.find(({ action }) => action === 'settings').body, {
      accepting: true,
      plan_ids: [1],
      invite_days: 12,
      register_url,
      revision: 'new',
    });
  } finally {
    f.close();
  }
}

async function inviteRecoveryAndListFallbacks() {
  let finishCreate;
  let revoked = false;
  const f = fixture((action, query) => {
    if (action === 'state' && revoked) return reply(state(query, { total: 20 }));
    if (action === 'revoke') {
      revoked = true;
      return reply({ ok: true });
    }
    if (action === 'create') {
      if (finishCreate) return reply({ invitation: invite });
      return new Promise((resolve) => {
        finishCreate = resolve;
      });
    }
  });
  try {
    await f.tick();
    f.w.navigator.clipboard.writeText = async () => {
      throw new Error('blocked');
    };
    f.button('复制链接').click();
    await f.tick();
    const link = f.d.querySelector('dialog input');
    assert.ok(link.readOnly);
    assert.equal(link.value, invite.url);
    f.d.querySelector('dialog [aria-label=关闭]').click();
    const filter = f.d.querySelector('[name=status]');
    filter.value = 'pending';
    filter.dispatchEvent(new f.w.Event('change'));
    await f.tick();
    f.button('下一页').click();
    await f.tick();
    f.button('撤销').click();
    f.button('确认撤销').click();
    await f.tick();
    assert.equal(f.calls.at(-1).query.toString(), 'page=1&status=pending');
    assert.match(f.d.querySelector('.friend-pagination').textContent, /第 1 \/ 1 页/);
    f.button('创建邀请').click();
    f.set(f.d.querySelector('[name=note]'), '待恢复');
    f.submit();
    f.button('取消').click();
    f.button('创建邀请').click();
    f.button('恢复上次创建').click();
    await f.tick();
    const [first, duplicate] = f.calls.filter(({ action }) => action === 'create');
    assert.deepEqual(first.body, duplicate.body);
    assert.equal(f.d.querySelector('dialog input').value, invite.url);
    finishCreate(reply({ invitation: invite }));
    await f.tick();
  } finally {
    f.close();
  }
}

async function settingsAndAuth() {
  let serverConfig = config;
  let revision = 'original';
  let reject = false;
  let denial = 0;
  let finishCreate;
  let finishSave;
  const f = fixture((action, query, body) => {
    if (action === 'state')
      return denial
        ? reply({ error: 'not authorized' }, denial)
        : reply(
            state(query, { config: serverConfig, revision, readiness: ['请在 XBoard 开放注册'] }),
          );
    if (action === 'settings') {
      if (reject) return reply({ error: '设置已被修改' }, 409);
      assert.equal(body.revision, revision);
      serverConfig = { ...serverConfig, ...body };
      revision = 'saved';
      return new Promise((resolve) => {
        finishSave = () => resolve(reply({ ok: true, revision }));
      });
    }
    if (action === 'create')
      return new Promise((resolve) => {
        finishCreate = resolve;
      });
  });
  const { d, w, calls, goto, button, set, submit, tick } = f;
  const get = (name) => d.querySelector(`[name="${name}"]`);
  try {
    await goto('settings');
    assert.match(d.body.textContent, /好友注册开放/);
    assert.match(d.body.textContent, /请在 XBoard 开放注册/);
    set(get('invite_days'), '12');
    set(get('register_url'), 'https://synthetic.test/{code}');
    d.querySelector('[name=plan_ids][value="2"]').click();
    await goto('telegram');
    await goto('settings');
    assert.equal(get('invite_days').value, '12');
    assert.equal(get('register_url').value, 'https://synthetic.test/{code}');
    assert.equal(d.querySelector('[name=plan_ids][value="2"]').checked, true);
    await goto('invites');
    assert.equal(button('创建邀请').disabled, true);
    assert.match(d.body.textContent, /有未保存的设置/);
    await goto('settings');
    revision = 'concurrent';
    reject = true;
    submit();
    await tick();
    assert.deepEqual(calls.find(({ action }) => action === 'settings').body, {
      accepting: true,
      plan_ids: [1, 2],
      invite_days: 12,
      register_url: 'https://synthetic.test/{code}',
      revision: 'original',
    });
    assert.match(d.body.textContent, /设置已被修改.*重载/);
    assert.equal(get('invite_days').value, '12');
    button('重载设置').click();
    button('取消', d.querySelector('dialog')).click();
    assert.equal(get('invite_days').value, '12');
    button('重载设置').click();
    button('丢弃草稿并重载', d.querySelector('dialog')).click();
    await tick();
    assert.equal(get('invite_days').value, '7');
    reject = false;
    set(get('invite_days'), '13');
    submit();
    await goto('invites');
    assert.equal(button('创建邀请').disabled, true);
    assert.match(d.body.textContent, /正在保存设置/);
    finishSave();
    await tick();
    assert.equal(button('创建邀请').disabled, false);
    await goto('settings');
    assert.equal(get('invite_days').value, '13');
    assert.equal(
      calls.filter(({ action }) => action === 'settings').at(-1).body.revision,
      'concurrent',
    );
    // Sign-out while an invite creation is in flight.
    await goto('invites');
    button('创建邀请').click();
    const dialog = d.querySelector('dialog');
    const note = get('note');
    set(note, 'discard-this-note');
    submit(dialog);
    w.localStorage.removeItem(tokenKey);
    w.dispatchEvent(new w.StorageEvent('storage', { key: tokenKey }));
    assert.equal(note.value, '');
    assert.equal(d.querySelector('dialog, .page-title'), null);
    assert.doesNotMatch(d.body.textContent, /example.test|discard-this-note/);
    finishCreate(reply({ invitation: invite }));
    await tick();
    assert.equal(d.querySelector('dialog'), null);
    assert.match(d.body.textContent, /需要管理员登录/);
    w.localStorage.setItem(tokenKey, JSON.stringify('synthetic-admin'));
    button('重新检查').click();
    await tick();
    await goto('settings');
    assert.equal(get('register_url').value, config.register_url);
    for (const status of [401, 403]) {
      denial = status;
      await goto('invites');
      assert.equal(d.querySelector('.page-title'), null);
      assert.match(d.body.textContent, /需要管理员登录/);
      denial = 0;
      button('重新检查').click();
      await tick();
      await goto('settings');
    }
  } finally {
    f.close();
  }
}

async function telegramDiagnosticsAndNavigation() {
  let bot = telegram;
  let holdState;
  let delayed;
  let debug = false;
  let messages = [
    { id: messageId, attempts: 6, created_at: 1710000000, payload: 'private-payload' },
  ];
  const preflight = {
    runtime: { compatible: true, interfaces: { 'Telegram::recover': true }, process_id: 123 },
    tables: { state: true, invitations: true, updates: true, outbox: true, events: true },
    assets: {
      'console.html': true,
      'console.css': true,
      'console.js': true,
      'kit.css': false,
      'kit.js': true,
    },
    storage_writable: true,
    asset_lock_accessible: true,
    app_key_configured: true,
  };
  const f = fixture(
    (action, query, body) => {
      if (action === 'state') {
        if (holdState) {
          holdState = false;
          return new Promise((resolve) => {
            delayed = resolve;
          });
        }
        return reply(state(query, { telegram: bot }));
      }
      if (action === 'telegram/connect') {
        assert.equal(body.token, 'synthetic-token');
        bot = { ...connected, connected: false, pending: 'connect' };
        return reply({ error: 'TG 请求失败' }, 422);
      }
      if (action === 'telegram/recover') {
        bot = connected;
        return reply({ telegram: bot });
      }
      if (action === 'telegram/pair') return reply({ command: secretCommand });
      if (action === 'telegram/unpair') {
        bot = connected;
        return reply({ ok: true });
      }
      if (action === 'telegram/disconnect') {
        bot = { ...connected, pending: 'disconnect' };
        return reply({ error: 'TG 请求失败' }, 422);
      }
      if (action === 'telegram/forget') {
        assert.deepEqual(body, { confirm: true });
        bot = telegram;
        return reply({ ok: true });
      }
      if (action === 'preflight') return reply(preflight);
      if (action === 'export')
        return reply({
          version: '0.2.0',
          deployment: preflight,
          debug_active: debug,
          failed_messages: messages.length ? 51 : 0,
        });
      if (action === 'debug') {
        debug = body.enabled;
        return reply({ ok: true, until: debug ? 1900000000 : 0 });
      }
      if (action === 'messages') {
        if (body.action === 'retry')
          return reply({ error: '消息所属管理员已失效，请丢弃此消息' }, 409);
        if (body.action === 'discard') {
          assert.equal(body.id, messageId);
          messages = [];
        }
        return reply({ messages });
      }
    },
    { hash: '#telegram' },
  );
  const { d, w, goto, button, submit, set, tick, copied, downloads } = f;
  const dialog = () => d.querySelector('dialog');
  try {
    await tick();
    button('连接机器人').click();
    const token = dialog().querySelector('[name=token]');
    set(token, 'not-to-be-retained');
    dialog().dispatchEvent(new w.Event('cancel', { cancelable: true }));
    assert.equal(token.value, '');
    button('连接机器人').click();
    set(dialog().querySelector('[name=token]'), 'synthetic-token');
    submit(dialog());
    await tick();
    assert.match(dialog().textContent, /TG 请求失败/);
    assert.equal(dialog().querySelector('[name=token]').value, '');
    button('检查连接状态', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /待恢复的连接/);
    button('恢复连接操作').click();
    button('恢复连接操作', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /已连接/);
    button('绑定管理员').click();
    await tick();
    const command = dialog().querySelector('input');
    assert.equal(command.value, secretCommand);
    button('复制命令', dialog()).click();
    await tick();
    assert.deepEqual(copied, [secretCommand]);
    let rejectCopy;
    w.navigator.clipboard.writeText = () =>
      new Promise((resolve, reject) => {
        rejectCopy = reject;
      });
    button('复制命令', dialog()).click();
    await goto('invites');
    rejectCopy(new Error('clipboard permission revoked'));
    await tick();
    assert.equal(command.value, '');
    assert.equal(dialog(), null);
    assert.equal(d.querySelector('textarea'), null);
    assert.doesNotMatch(d.body.textContent, /手动复制选中的文字/);
    bot = { ...connected, owner_id: 'synthetic-owner' };
    await goto('telegram');
    assert.match(d.body.textContent, /已绑定/);
    button('解除绑定').click();
    button('解除绑定', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /未绑定/);
    button('断开机器人').click();
    button('断开机器人', dialog()).click();
    await tick();
    button('取消', dialog()).click();
    button('刷新状态').click();
    await tick();
    assert.match(d.body.textContent, /待恢复的断开/);
    button('清除本地连接').click();
    button('清除本地连接', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /未连接/);
    holdState = true;
    await goto('settings');
    await goto('debug');
    delayed(reply(state(new URLSearchParams())));
    await tick();
    assert.equal(d.querySelector('.page-title').textContent, '诊断');
    assert.equal(d.querySelectorAll('.page-title').length, 1);
    assert.match(d.body.textContent, /kit.css异常/);
    assert.match(d.body.textContent, /friend_invite_events正常/);
    assert.match(d.querySelector('.stat.lead').textContent, /失败消息51/);
    assert.match(d.body.textContent, new RegExp(messageId));
    assert.doesNotMatch(d.body.textContent, /private-payload|一次性绑定命令/);
    button('开启一小时调试').click();
    button('开启调试', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /已开启/);
    button('重试').click();
    button('重试失败消息', dialog()).click();
    await tick();
    assert.match(dialog().textContent, /消息所属管理员已失效/);
    button('取消', dialog()).click();
    button('丢弃').click();
    button('丢弃失败消息', dialog()).click();
    await tick();
    assert.match(d.body.textContent, /暂无失败通知/);
    button('导出脱敏报告').click();
    await tick();
    assert.equal(downloads[0].filename, 'friend-invite-diagnostics.json');
    assert.equal(downloads[0].data.failed_messages, 0);
  } finally {
    f.close();
  }
}

(async () => {
  await sessionRecovery();
  await timeoutAndSessionProbe();
  await settingsSnapshotAndRemovedPlan();
  await inviteRecoveryAndListFallbacks();
  await settingsAndAuth();
  await telegramDiagnosticsAndNavigation();
  console.log(
    'FriendInvite recovery: old API, draft conflicts, logout races, Telegram, and diagnostics',
  );
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
