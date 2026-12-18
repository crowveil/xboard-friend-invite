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

async function telegramWebhook() {
  const path = '/api/v1/friend-invite/telegram';
  const original = 'https://main.example.test' + path;
  const target = 'https://app.main.example.test/team/panel' + path;
  const helpSelector = '[aria-label="主站回调设置帮助"]';
  const defaults = { ...telegram, default_webhook_url: original };
  const bound = {
    ...connected,
    webhook_url: original,
    default_webhook_url: target,
    owner_id: 'synthetic-owner',
    webhook_revision: 'before',
  };
  let bot = defaults;
  let fail = false;
  const f = fixture(
    (action, query) => {
      if (action === 'state') return reply(state(query, { telegram: bot }));
      if (action === 'telegram/connect') {
        bot = { ...bound, default_webhook_url: original };
      } else if (action === 'telegram/webhook') {
        if (fail) {
          bot = {
            ...bound,
            pending: 'webhook',
            pending_webhook_url: target,
            webhook_revision: 'pending',
          };
          return reply({ error: '未确认修改' }, 422);
        }
        bot = { ...bound, webhook_url: target };
      } else if (action === 'telegram/webhook/restore') {
        bot = { ...bot, pending: 'webhook_restore', webhook_revision: 'restoring' };
      } else if (action === 'telegram/recover') {
        bot = { ...bound, webhook_url: bot.pending === 'webhook' ? target : original };
      } else return;
      return reply({ telegram: bot });
    },
    { hash: '#telegram' },
  );
  const { d, calls, button, submit, set, tick } = f;
  const dialog = () => d.querySelector('dialog');
  const writes = () => calls.filter(({ action }) => action.startsWith('telegram/'));
  const hasButton = (label) =>
    [...d.querySelectorAll('button')].some((b) => b.textContent.trim() === label);
  async function checkHelp(url) {
    assert.equal(dialog(), null);
    assert.equal(d.querySelector('[name=webhook_domain], [name=token]'), null);
    assert.match(d.body.textContent, /配置目标/);
    assert.ok(d.body.textContent.includes(url));
    const before = calls.length;
    button('复制回调 URL').click();
    await tick();
    assert.deepEqual(f.copied.splice(0), [url]);
    const toggle = d.querySelector(helpSelector);
    assert.ok(toggle, '缺少主站回调设置帮助');
    assert.equal(toggle.type, 'button');
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
    const panel = d.getElementById(toggle.getAttribute('aria-controls'));
    assert.ok(panel.hidden);
    toggle.click();
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(panel.hidden, false);
    assert.match(panel.textContent, /Access/);
    assert.match(panel.textContent, /网段/);
    assert.match(panel.textContent, /更新|变化|变更|变动|核对|维护/);
    assert.doesNotMatch(panel.textContent, /1Panel|OpenResty|bot\.example\.com/);
    for (const label of ['复制路径', '复制 WAF 规则']) {
      const copy = button(label, panel);
      assert.equal(copy.type, 'button');
      copy.click();
      await tick();
    }
    const copied = f.copied.splice(0);
    assert.equal(copied.length, 2);
    const { hostname, pathname } = new URL(url);
    assert.equal(copied[0], pathname);
    const rule = copied[1].replace(/\s+/g, ' ');
    for (const part of [
      `http.host eq "${hostname}"`,
      `http.request.uri.path eq "${pathname}"`,
      'not ssl',
      'http.request.method ne "POST"',
      'http.request.uri.query ne ""',
      'not ip.src in {149.154.160.0/20 91.108.4.0/22}',
    ])
      assert.ok(rule.includes(part), part);
    assert.doesNotMatch(rule, /panel\.test|synthetic-token|\*|\/admin/);
    toggle.click();
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(panel.hidden, true);
    assert.equal(calls.length, before);
    assert.equal(dialog(), null);
  }
  function openSync() {
    const before = calls.length;
    button('切换到主站回调地址').click();
    assert.equal(calls.length, before);
    assert.equal(dialog().querySelector('[name=token], [name=webhook_domain]'), null);
    assert.ok(dialog().textContent.includes(original));
    assert.ok(dialog().textContent.includes(target));
    assert.match(dialog().textContent, /保留.*绑定/);
  }
  const refresh = async () => {
    const before = calls.length;
    button('刷新状态').click();
    await tick();
    const refreshed = calls.slice(before);
    assert.ok(refreshed.some(({ action }) => action === 'state'));
    assert.ok(refreshed.every(({ action }) => action === 'state' || action === 'session'));
  };
  try {
    await tick();
    assert.match(d.body.textContent, /未连接/);
    await checkHelp(original);
    button('连接机器人').click();
    assert.ok(dialog().textContent.includes(original));
    assert.equal(dialog().querySelector('[name=webhook_domain]'), null);
    set(dialog().querySelector('[name=token]'), 'synthetic-token');
    assert.equal(writes().length, 0);
    submit(dialog());
    await tick();
    assert.equal(writes().at(-1).action, 'telegram/connect');
    assert.deepEqual(writes().at(-1).body, {
      token: 'synthetic-token',
      expected_url: original,
    });
    assert.match(d.body.textContent, /已同步/);
    assert.equal(button('切换到主站回调地址').disabled, true);
    for (const invalid of [
      {},
      { default_webhook_url: null },
      { default_webhook_url: 'http://main.example.test' + path },
      { default_webhook_url: 'not-a-url' },
    ]) {
      for (const edit of [false, true]) {
        bot = edit
          ? { ...connected, webhook_revision: 'before', ...invalid }
          : { ...telegram, ...invalid };
        await refresh();
        assert.match(d.body.textContent, /HTTPS/);
        for (const label of ['复制回调 URL', '复制路径', '复制 WAF 规则'])
          assert.equal(hasButton(label), false);
        const action = button(edit ? '切换到主站回调地址' : '连接机器人');
        assert.equal(action.disabled, true);
        action.click();
        assert.equal(dialog(), null);
      }
    }
    bot = bound;
    await refresh();
    assert.match(d.body.textContent, /待同步/);
    assert.ok(d.body.textContent.includes(original));
    await checkHelp(target);
    openSync();
    button('取消', dialog()).click();
    await tick();
    assert.equal(dialog(), null);
    assert.equal(writes().length, 1);
    assert.match(d.body.textContent, /待同步/);
    openSync();
    button('确认切换', dialog()).click();
    await tick();
    assert.equal(writes().at(-1).action, 'telegram/webhook');
    assert.deepEqual(writes().at(-1).body, {
      expected_url: target,
      revision: 'before',
      confirm: true,
    });
    assert.match(d.body.textContent, /已绑定/);
    assert.match(d.body.textContent, /已同步/);
    assert.equal(button('切换到主站回调地址').disabled, true);
    assert.ok(d.body.textContent.includes(target));
    assert.ok(!d.body.textContent.includes(original));
    fail = true;
    for (const restore of [true, false]) {
      bot = bound;
      await refresh();
      openSync();
      button('确认切换', dialog()).click();
      await tick();
      assert.deepEqual(writes().at(-1).body, {
        expected_url: target,
        revision: 'before',
        confirm: true,
      });
      button('检查连接状态').click();
      await tick();
      assert.match(d.body.textContent, /待确认地址/);
      assert.equal(hasButton('切换到主站回调地址'), false);
      assert.ok(d.body.textContent.includes(target));
      assert.doesNotMatch(d.body.textContent, /清除本地连接|解除绑定|断开机器人/);
      if (restore) {
        button('恢复原地址').click();
        button('恢复原地址', dialog()).click();
        await tick();
        assert.equal(writes().at(-1).action, 'telegram/webhook/restore');
        assert.deepEqual(writes().at(-1).body, { confirm: true, revision: 'pending' });
        assert.doesNotMatch(d.body.textContent, /重试修改|清除本地连接|断开机器人/);
        assert.equal(hasButton('切换到主站回调地址'), false);
      }
      const retry = restore ? '重试恢复' : '重试修改';
      button(retry).click();
      button(retry, dialog()).click();
      await tick();
      assert.equal(writes().at(-1).action, 'telegram/recover');
      assert.deepEqual(writes().at(-1).body, { revision: restore ? 'restoring' : 'pending' });
      assert.ok(d.body.textContent.includes(restore ? original : target));
      assert.match(d.body.textContent, /已绑定/);
      assert.match(d.body.textContent, restore ? /待同步/ : /已同步/);
      assert.equal(button('切换到主站回调地址').disabled, !restore);
    }
    bot = { ...connected, default_webhook_url: target };
    await refresh();
    assert.equal(hasButton('切换到主站回调地址'), false);
  } finally {
    f.close();
  }
}

async function telegramDiagnosticsAndNavigation() {
  let bot = { ...telegram, default_webhook_url: connected.webhook_url };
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
        assert.deepEqual(body, { token: 'synthetic-token', expected_url: connected.webhook_url });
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
          version: '0.3.0',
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

const account = 'c'.repeat(32);
const savedList = { id: '00000000-0000-4000-8000-000000000001', name: '原名单' };
const newList = { id: '00000000-0000-4000-8000-000000000002', name: '新名单' };
const diff = { count: 21, added: 4, removed: 3, kept: 17 };

async function deliverySettings() {
  const token = 'synthetic-access-credential';
  let saved = { ...config, mail_enabled: false, access_enabled: false, sync_minutes: 5 };
  let cloudflare = { has_token: false, email_verify: true };
  let failSync = true;
  let failSave = false;
  let preview = diff;
  const f = fixture(
    (action, query, body) => {
      if (action === 'state') return reply(state(query, { config: saved, cloudflare }));
      if (action === 'cloudflare/lists') return reply({ lists: [savedList] });
      if (action === 'cloudflare/create') return reply({ list: newList });
      if (action === 'cloudflare/preview') return reply(preview);
      if (action === 'settings') {
        if (failSave) return reply({ error: '设置保存失败' }, 422);
        const { api_token, revision, ...values } = body;
        saved = { ...saved, ...values, list_name: newList.name };
        if (api_token) cloudflare = { ...cloudflare, has_token: true };
        return reply({ ok: true });
      }
      if (action === 'cloudflare/sync') {
        if (failSync) return reply({ error: '同步未完成，请检查连接' }, 422);
        cloudflare = { ...cloudflare, ...diff, last_sync: 1700000000 };
        return reply({ cloudflare });
      }
    },
    { hash: '#settings' },
  );
  const { d, w, calls, tick, goto, button, set, submit } = f;
  const field = (name) => d.querySelector('[name="' + name + '"]');
  const settingsCalls = () => calls.filter(({ action }) => action === 'settings');
  const dialog = () => d.querySelector('dialog');
  try {
    await tick();
    assert.equal(field('api_token').matches(':disabled'), true);
    field('mail_enabled').click();
    submit();
    await tick();
    assert.equal(saved.mail_enabled, true);
    assert.equal(saved.access_enabled, false);
    assert.equal('api_token' in settingsCalls()[0].body, false);
    field('access_enabled').click();
    assert.equal(field('api_token').type, 'password');
    assert.equal(field('api_token').required, true);
    button('测试连接').click();
    await tick();
    assert.equal(
      calls.some(({ action }) => action === 'cloudflare/lists'),
      false,
    );
    set(field('account_id'), account);
    set(field('api_token'), token);
    set(field('sync_minutes'), '15');
    button('测试连接').click();
    await tick();
    assert.deepEqual(calls.at(-1).body, { account_id: account, api_token: token });
    field('list_id').value = savedList.id;
    field('list_id').dispatchEvent(new w.Event('change'));
    const secret = field('api_token');
    assert.equal(d.body.innerHTML.includes(token), false);
    assert.equal(JSON.stringify(w.localStorage).includes(token), false);
    await goto('invites');
    assert.equal(secret.value, '');
    assert.equal(button('创建邀请').disabled, true);
    await goto('settings');
    assert.equal(field('api_token').value, '');
    assert.equal(field('list_id').value, savedList.id);
    assert.equal(field('sync_minutes').value, '15');
    set(field('api_token'), token);
    button('预览同步').click();
    await tick();
    assert.deepEqual(calls.at(-1).body, {
      account_id: account,
      api_token: token,
      list_id: savedList.id,
      accepting: true,
      plan_ids: [1],
    });
    assert.match(dialog().textContent, /保留17新增4移除3同步后21/);
    button('关闭预览').click();
    await tick();
    assert.equal(settingsCalls().length, 1);
    button('新建名单').click();
    set(field('name'), newList.name);
    submit(dialog());
    await tick();
    assert.deepEqual(calls.at(-1).body, {
      account_id: account,
      api_token: token,
      name: newList.name,
    });
    assert.equal(field('list_id').value, newList.id);
    preview = {};
    submit();
    await tick();
    assert.equal(settingsCalls().length, 1);
    assert.equal(dialog(), null);
    assert.match(d.body.textContent, /未能获取完整的同步预览/);
    preview = diff;
    button('预览同步').click();
    await tick();
    button('关闭预览').click();
    await tick();
    assert.doesNotMatch(d.body.textContent, /未能获取完整的同步预览/);
    assert.equal(settingsCalls().length, 1);
    assert.equal(field('api_token').value, token);
    submit();
    await tick();
    assert.match(dialog().textContent, /移除这份名单中不符合条件的邮箱/);
    button('取消', dialog()).click();
    await tick();
    assert.equal(settingsCalls().length, 1);
    const typed = field('api_token');
    submit();
    await tick();
    button('确认保存并同步').click();
    await tick();
    assert.equal(typed.value, '');
    assert.equal(field('api_token').required, false);
    assert.equal(field('api_token').value, '');
    assert.equal(settingsCalls().length, 2);
    assert.deepEqual(settingsCalls().at(-1).body, {
      accepting: true,
      invite_days: 7,
      register_url: config.register_url,
      plan_ids: [1],
      revision: 'original',
      mail_enabled: true,
      access_enabled: true,
      sync_minutes: 15,
      account_id: account,
      api_token: token,
      list_id: newList.id,
    });
    button('立即同步').click();
    await tick();
    assert.match(d.body.textContent, /同步未完成，请检查连接/);
    assert.deepEqual(calls.at(-1).body, {});
    failSync = false;
    button('立即同步').click();
    await tick();
    assert.match(d.body.textContent, /共 21 个邮箱 · 新增 4 · 移除 3/);
    assert.doesNotMatch(d.body.textContent, /同步未完成/);
    field('accepting').click();
    assert.equal(button('立即同步').disabled, true);
    assert.match(d.body.textContent, /下次同步只保留未封禁账号/);
    failSave = true;
    submit();
    await tick();
    assert.match(d.body.textContent, /设置保存失败/);
    button('预览同步').click();
    await tick();
    button('关闭预览').click();
    await tick();
    assert.match(d.body.textContent, /设置保存失败/);
    failSave = false;
    const before = calls.length;
    submit();
    await tick();
    assert.equal(calls[before].action, 'settings');
    assert.equal('api_token' in calls[before].body, false);
    assert.equal(saved.accepting, false);
    set(field('account_id'), 'd'.repeat(32));
    assert.equal(field('api_token').required, true);
    assert.equal(field('list_id').value, '');
    field('access_enabled').click();
    assert.match(d.body.textContent, /保存后停止同步/);
    submit();
    await tick();
    assert.equal(saved.access_enabled, false);
    assert.equal(saved.mail_enabled, true);
    assert.equal('account_id' in settingsCalls().at(-1).body, false);
    assert.equal('api_token' in settingsCalls().at(-1).body, false);
    field('access_enabled').click();
    const replacement = field('api_token');
    set(replacement, token);
    submit();
    await tick();
    assert.match(dialog().textContent, /同步预览/);
    w.localStorage.removeItem(tokenKey);
    w.dispatchEvent(new w.StorageEvent('storage', { key: tokenKey }));
    await tick();
    assert.equal(replacement.value, '');
    assert.equal(dialog(), null);
    assert.equal(settingsCalls().length, 5);
  } finally {
    f.close();
  }
}

async function deliveryInvitations() {
  for (const access_enabled of [false, true]) {
    for (const mail_enabled of [false, true]) {
      let fail = access_enabled;
      const f = fixture((action, query) => {
        if (action === 'state')
          return reply(
            state(query, {
              config: { ...config, access_enabled, mail_enabled },
              cloudflare: { email_verify: true },
              invitations: [
                { ...invite, email: '', mail_status: 'off' },
                { ...invite, mail_status: 'sent' },
              ],
            }),
          );
        if (action === 'create') {
          if (fail) {
            fail = false;
            return reply({ error: '邀请创建失败，名单同步失败' }, 422);
          }
          return reply({ invitation: { ...invite, mail_status: mail_enabled ? 'failed' : 'off' } });
        }
      });
      const { d, tick, button, submit, set, calls } = f;
      const creates = () => calls.filter(({ action }) => action === 'create');
      try {
        await tick();
        assert.equal(d.body.textContent.includes('旧邀请未绑定邮箱'), access_enabled);
        assert.match(d.querySelector('tbody').textContent, /邮件已提交/);
        button('创建邀请').click();
        const dialog = d.querySelector('dialog');
        const email = dialog.querySelector('[name=email]');
        assert.equal(email.required, access_enabled || mail_enabled);
        if (email.required) {
          submit(dialog);
          await tick();
          assert.equal(creates().length, 0);
          set(email, invite.email);
        }
        submit(dialog);
        await tick();
        if (access_enabled) {
          assert.match(dialog.textContent, /邀请创建失败/);
          assert.equal(dialog.querySelector('[readonly]'), null);
          submit(dialog);
          await tick();
          assert.notEqual(creates()[0].body.request_id, creates()[1].body.request_id);
        }
        assert.equal(creates().at(-1).body.email, email.required ? invite.email : null);
        assert.equal(dialog.querySelector('[readonly]').value, invite.url);
        assert.equal(dialog.textContent.includes('邮件发送失败，请手动分享'), mail_enabled);
      } finally {
        f.close();
      }
    }
  }
  const f = fixture((action, query) => {
    if (action === 'state')
      return reply(
        state(query, {
          config: { ...config, mail_enabled: true },
          cloudflare: { email_verify: false },
        }),
      );
    if (action === 'settings') return reply({ ok: true });
  });
  try {
    await f.tick();
    assert.equal(f.button('创建邀请').disabled, true);
    assert.match(f.d.body.textContent, /XBoard 开启邮箱验证/);
    await f.goto('settings');
    f.submit();
    await f.tick();
    assert.equal(
      f.calls.some(({ action }) => action === 'settings'),
      false,
    );
    assert.match(f.d.body.textContent, /请先在 XBoard 开启邮箱验证/);
    f.d.querySelector('[name=accepting]').click();
    f.submit();
    await f.tick();
    assert.equal(f.calls.find(({ action }) => action === 'settings').body.accepting, false);
  } finally {
    f.close();
  }
}

(async () => {
  await sessionRecovery();
  await timeoutAndSessionProbe();
  await settingsSnapshotAndRemovedPlan();
  await inviteRecoveryAndListFallbacks();
  await deliverySettings();
  await deliveryInvitations();
  await settingsAndAuth();
  await telegramWebhook();
  await telegramDiagnosticsAndNavigation();
  console.log(
    'FriendInvite recovery: Access, mail, old API, draft conflicts, logout races, Telegram, and diagnostics',
  );
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
