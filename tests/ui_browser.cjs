'use strict';
// Real browser / responsive layout, synthetic administrator and API only.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

(async () => {
  const origin = 'https://panel.example.test';
  const url = `${origin}/#/register?code=synthetic`;
  const portable = process.env.FI_CHROMIUM_MODULE ? require(process.env.FI_CHROMIUM_MODULE) : null;
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.FI_CHROMIUM_EXECUTABLE || (await portable?.executablePath()),
    args: portable?.args,
  });
  try {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 960 } });
    await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
    const p = await ctx.newPage();
    const errors = [];
    const seen = [];
    let creates = 0;
    let firstRequest;
    p.on('pageerror', (e) => errors.push(e.message));
    await ctx.addInitScript(() =>
      localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: 'synthetic-admin' })),
    );
    const invitation = {
      id: 'a'.repeat(32),
      state: 'pending',
      url,
      plan_name: '亲友套餐',
      duration_label: '3 年',
      note: '移动端长备注'.repeat(20),
      created_at: 1786000000,
      expires_at: 1786600000,
    };
    await ctx.route(`${origin}/**`, async (route) => {
      const req = route.request();
      const target = new URL(req.url());
      const name = target.pathname.split('/').pop();
      if (target.pathname.startsWith('/api/')) {
        assert.equal(req.headers().authorization, 'synthetic-admin');
        seen.push(name);
        let data = { ok: true };
        if (name === 'session')
          data = { version: '0.2.0', capabilities: { kit_console: true }, summary: {} };
        if (name === 'state')
          data = {
            revision: 'a'.repeat(64),
            config: {
              accepting: true,
              plan_ids: [1],
              invite_days: 7,
              register_url: `${origin}/#/register?code={code}`,
              debug_until: 0,
            },
            durations: { month: '1 个月', three_years: '3 年' },
            plans: [{ id: 1, name: '亲友套餐', transfer_enable: 100, group_id: 1 }],
            readiness: [],
            telegram: { connected: false },
            page: Number(target.searchParams.get('page') || 1),
            status: target.searchParams.get('status') || 'all',
            page_size: 20,
            total: 1,
            stats: { pending: 1, used: 0, expired: 0, revoked: 0 },
            invitations: [invitation],
          };
        if (name === 'create') {
          const payload = req.postDataJSON();
          if (++creates === 1) {
            firstRequest = payload.request_id;
            return route.fulfill({ status: 422, json: { errors: { note: ['合成错误，请重试'] } } });
          }
          assert.equal(payload.request_id, firstRequest);
          data = { invitation };
        }
        if (name === 'preflight')
          data = { runtime: { compatible: true, process_id: 1 }, assets: { 'kit.js': true } };
        if (name === 'export') data = { failed_messages: 0, debug_active: false };
        if (name === 'messages') data = { messages: [] };
        return route.fulfill({ json: data });
      }
      if (!['console.html', 'console.js', 'console.css', 'kit.js', 'kit.css'].includes(name))
        return route.fulfill({ status: 404 });
      return route.fulfill({
        body: fs.readFileSync(path.join(__dirname, '../FriendInvite/resources/assets', name)),
        contentType: name.endsWith('.html')
          ? 'text/html'
          : name.endsWith('.css')
            ? 'text/css'
            : 'application/javascript',
      });
    });
    await p.goto(`${origin}/plugins/friend_invite/console.html`);
    const heading = (name) => p.getByRole('heading', { name, exact: true });
    const fit = async () =>
      assert.equal(
        await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        true,
      );
    await heading('邀请').waitFor();
    await p.getByText(invitation.note, { exact: true }).waitFor();
    assert.equal(await p.evaluate(() => Boolean(window.Kit)), true);
    assert.equal(await p.getByText(/延长访问|关闭控制台|访问窗口/).count(), 0);
    await fit();
    const runtime = path.join(__dirname, 'runtime');
    fs.mkdirSync(runtime, { recursive: true });
    await p.screenshot({ path: path.join(runtime, 'desktop.png'), fullPage: true });

    await p.setViewportSize({ width: 390, height: 844 });
    await fit();
    for (const [anchor, title] of [
      ['settings', '设置'],
      ['telegram', 'Telegram'],
      ['debug', '诊断'],
      ['invites', '邀请'],
    ]) {
      await p.locator(`a[href="#${anchor}"]`).click();
      await heading(title).waitFor();
      await p.getByText('正在载入…').waitFor({ state: 'hidden' });
      await fit();
    }
    assert.ok(seen.includes('preflight'));
    await p.getByRole('button', { name: '创建邀请', exact: true }).click();
    const dialog = p.getByRole('dialog');
    await dialog.locator('[name="duration"]').selectOption('three_years');
    await dialog.locator('[name="note"]').fill('小林');
    await fit();
    await dialog.getByRole('button', { name: '生成邀请' }).click();
    await dialog.getByText('合成错误，请重试').waitFor();
    await dialog.getByRole('button', { name: '生成邀请' }).click();
    await dialog.getByText('邀请已生成。').waitFor();
    assert.equal(await dialog.locator('input[readonly]').inputValue(), url);
    await dialog.getByRole('button', { name: '复制链接' }).click();
    assert.equal(await p.evaluate(() => navigator.clipboard.readText()), url);
    await p.screenshot({ path: path.join(runtime, 'mobile.png'), fullPage: true });
    await p.evaluate(() => localStorage.removeItem('XBOARD_ACCESS_TOKEN'));
    await heading('需要管理员登录').waitFor();
    assert.equal(await p.getByRole('dialog').count(), 0);
    assert.equal(await p.getByText(invitation.note, { exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    console.log('PASS: real Chromium, four pages, 1280px/390px, dialog retry and copy, login loss');
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
