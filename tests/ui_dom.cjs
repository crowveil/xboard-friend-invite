'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');
const root = path.join(__dirname, '../FriendInvite/resources/assets');
const tokenKey = 'XBOARD_ACCESS_TOKEN';
const session = {
  version: '0.2.0',
  capabilities: { kit_console: true },
  summary: { accepting: true, invitations: 42, telegram_connected: false },
};
const config = {
  accepting: true,
  plan_ids: [1],
  invite_days: 7,
  register_url: 'https://panel.test/#/register?code={code}',
  debug_until: 0,
};
const unsafe = '<img src=x onerror=alert(1)>';
const invite = {
  id: 'a'.repeat(32),
  plan_id: 1,
  plan_name: '朋友套餐',
  duration: 'month',
  duration_label: '一个月',
  state: 'pending',
  note: unsafe,
  email: 'synthetic@example.test',
  used_email: null,
  created_at: 1700000000,
  expires_at: 1900000000,
  url: 'https://panel.test/#/register?code=synthetic',
};
const telegram = {
  connected: false,
  username: null,
  pending: null,
  owner_id: null,
  webhook_url: null,
};
function state(query, overrides) {
  const status = query.get('status') || 'all';
  return {
    config,
    revision: 'original',
    durations: { month: '一个月', forever: '永久' },
    plans: [
      {
        id: 1,
        name: '朋友套餐',
        group_id: 1,
        transfer_enable: 10,
        speed_limit: null,
        device_limit: null,
        reset_traffic_method: null,
      },
      { id: 2, name: '其他套餐' },
    ],
    readiness: [],
    telegram,
    page: Number(query.get('page') || 1),
    total: status === 'all' ? 42 : 24,
    invitations: [
      invite,
      { ...invite, id: 'b'.repeat(32), url: 'javascript:void(0)' },
      { ...invite, id: 'c'.repeat(32), state: 'expired' },
      { ...invite, id: 'd'.repeat(32), state: 'used' },
    ],
    page_size: 20,
    status,
    stats: { pending: 24, used: 12, expired: 4, revoked: 2 },
    ...overrides,
  };
}
const reply = (data, status = 200) => ({
  ok: status === 200,
  status,
  text: async () => JSON.stringify(data),
});
function fixture(handler, { signedIn = true, hash = '', setup } = {}) {
  const dom = new JSDOM(fs.readFileSync(path.join(root, 'console.html'), 'utf8'), {
    url: 'https://panel.test/sub/plugins/friend_invite/console.html' + hash,
    runScripts: 'outside-only',
  });
  const w = dom.window;
  const d = w.document;
  const calls = [];
  const copied = [];
  const downloads = [];
  w.matchMedia = () => ({ matches: false, addEventListener() {} });
  Object.defineProperty(w.navigator, 'clipboard', {
    value: { writeText: async (value) => copied.push(value) },
  });
  w.HTMLDialogElement.prototype.showModal = function () {
    this.open = true;
  };
  w.HTMLDialogElement.prototype.close = function () {
    this.open = false;
    this.dispatchEvent(new w.Event('close'));
  };
  if (signedIn) w.localStorage.setItem(tokenKey, JSON.stringify({ value: 'synthetic-admin' }));
  w.fetch = async (url, options) => {
    const { pathname, searchParams: query } = new URL(url, w.location.origin);
    const prefix = '/sub/api/v1/friend-invite/admin/';
    const action = pathname.slice(prefix.length);
    const body = options.body && JSON.parse(options.body);
    calls.push({ pathname, action, query, body, options });
    const custom = handler?.(action, query, body, options);
    if (custom) return custom;
    if (action === 'session') return reply(session);
    if (action === 'state') return reply(state(query));
    return reply({ error: 'Unexpected mock request' }, 500);
  };
  setup?.(w);
  for (const src of d.querySelectorAll('script[src]'))
    w.eval(fs.readFileSync(path.join(root, src.getAttribute('src').split('?')[0]), 'utf8'));
  w.Kit.download = (filename, value) => downloads.push({ filename, data: JSON.parse(value) });
  const button = (label, scope = d) => {
    const element = [...scope.querySelectorAll('button')].find(
      (item) => item.textContent.trim() === label,
    );
    assert.ok(element, `找不到按钮 ${label}`);
    return element;
  };
  const tick = () => new Promise((resolve) => setTimeout(resolve, 10));
  const goto = async (id) => {
    w.location.hash = id;
    await tick();
  };
  const set = (field, value) => {
    field.value = value;
    field.dispatchEvent(new w.Event('input', { bubbles: true }));
  };
  const submit = (scope = d) =>
    scope
      .querySelector('form')
      .dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
  return {
    w,
    d,
    calls,
    copied,
    downloads,
    tick,
    goto,
    button,
    set,
    submit,
    close: () => w.close(),
  };
}

async function run() {
  let creates = 0;
  const f = fixture((action) => {
    if (action === 'create')
      return ++creates < 3
        ? reply({ message: 'Invalid', errors: { note: ['请检查备注'] } }, 422)
        : reply({ invitation: invite });
    if (action === 'revoke') return reply({ ok: true });
  });
  const { d, w, calls, copied, tick, goto, button, set, submit } = f;
  try {
    await tick();
    assert.equal(calls[0].pathname, '/sub/api/v1/friend-invite/admin/session');
    assert.equal(calls[0].options.headers.Authorization, 'synthetic-admin');
    assert.equal(calls[0].options.cache, 'no-store');
    assert.equal(d.querySelector('.page-title').textContent, '邀请');
    assert.deepEqual(
      [...d.querySelectorAll('nav a')].map((link) => link.hash),
      ['#invites', '#settings', '#telegram', '#debug'],
    );
    assert.match(d.querySelector('.stat.lead').textContent, /待领取24/);
    assert.deepEqual(
      [...d.querySelectorAll('.stat strong')].map((node) => node.textContent),
      ['24', '12', '4', '2'],
    );
    assert.doesNotMatch(d.body.textContent, /访问窗口|续期/);
    assert.match(d.querySelector('tbody').textContent, /<img src=x onerror=alert\(1\)>/);
    assert.equal(d.querySelector('img'), null);
    assert.equal(d.querySelectorAll('tbody button').length, 4);
    button('复制链接').click();
    await tick();
    assert.deepEqual(copied, [invite.url]);
    const filter = d.querySelector('[name=status]');
    filter.value = 'pending';
    filter.dispatchEvent(new w.Event('change'));
    await tick();
    assert.equal(calls.at(-1).query.toString(), 'page=1&status=pending');
    button('下一页').click();
    await tick();
    assert.equal(calls.at(-1).query.toString(), 'page=2&status=pending');
    assert.equal(button('下一页').disabled, true);
    assert.match(d.querySelector('.friend-pagination').textContent, /第 2 \/ 2 页 · 共 24 条/);
    button('撤销').click();
    button('取消', d.querySelector('dialog')).click();
    assert.equal(
      calls.some(({ action }) => action === 'revoke'),
      false,
    );
    button('撤销').click();
    button('确认撤销', d.querySelector('dialog')).click();
    await tick();
    assert.deepEqual(calls.find(({ action }) => action === 'revoke').body, { id: invite.id });
    button('创建邀请').click();
    const dialog = d.querySelector('dialog');
    assert.equal(dialog.querySelectorAll('[name=plan_id] option').length, 1);
    const note = dialog.querySelector('[name=note]');
    set(note, '首份');
    set(dialog.querySelector('[name=email]'), 'new@example.test');
    submit(dialog);
    await tick();
    assert.match(dialog.textContent, /请检查备注/);
    submit(dialog);
    await tick();
    set(note, '改备注');
    submit(dialog);
    await tick();
    const [first, retry, edited] = calls
      .filter(({ action }) => action === 'create')
      .map(({ body }) => body);
    assert.match(
      first.request_id,
      /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/,
    );
    assert.deepEqual(first, retry);
    assert.notEqual(edited.request_id, first.request_id);
    assert.equal(edited.email, 'new@example.test');
    assert.equal(edited.invite_days, 7);
    assert.equal(note.value, '');
    assert.equal(dialog.querySelector('input').value, invite.url);
    button('复制链接', dialog).click();
    await tick();
    assert.deepEqual(copied, [invite.url, invite.url]);
    button('关闭', dialog).click();
    assert.equal(d.querySelector('dialog'), null);
    await goto('settings');
    assert.equal(d.querySelector('.page-title').textContent, '设置');
    await goto('telegram');
    assert.equal(d.querySelector('.page-title').textContent, 'Telegram');
    await goto('debug');
    assert.equal(d.querySelector('.page-title').textContent, '诊断');
    assert.equal(
      calls.some(({ action }) => ['close', 'renew'].includes(action)),
      false,
    );
  } finally {
    f.close();
  }
  console.log(
    'FriendInvite DOM: Kit pages, filtering, pagination, revocation, copy, and idempotent creation',
  );
}

if (require.main === module)
  run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
  });
module.exports = { fixture, reply, session, config, state, telegram, invite, tokenKey };
