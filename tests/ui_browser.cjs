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
    let access = false;
    const originalList = {
      id: '00000000-0000-4000-8000-000000000001',
      name: 'LongList'.repeat(12),
    };
    const selectedList = { id: '00000000-0000-4000-8000-000000000002', name: '面板访问' };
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
          data = { version: '0.3.0', capabilities: { kit_console: true }, summary: {} };
        if (name === 'state')
          data = {
            revision: 'a'.repeat(64),
            config: {
              accepting: true,
              plan_ids: [1],
              invite_days: 7,
              register_url: `${origin}/#/register?code={code}`,
              debug_until: 0,
              access_enabled: access,
              mail_enabled: access,
              sync_minutes: 5,
              account_id: access ? 'c'.repeat(32) : '',
              list_id: access ? originalList.id : '',
              list_name: access ? originalList.name : '',
            },
            cloudflare: {
              email_verify: true,
              has_token: access,
              last_sync: access ? 1700000000 : null,
              count: 42,
              added: 4,
              removed: 2,
            },
            durations: { month: '1 个月', three_years: '3 年' },
            plans: [{ id: 1, name: '亲友套餐', transfer_enable: 100, group_id: 1 }],
            readiness: [],
            telegram: {
              connected: true,
              owner_id: 'synthetic-owner',
              webhook_url: 'https://old.example.test/api/v1/friend-invite/telegram',
              default_webhook_url:
                'https://panel.team.example.test/xboard/api/v1/friend-invite/telegram',
              webhook_revision: 'b'.repeat(64),
            },
            page: Number(target.searchParams.get('page') || 1),
            status: target.searchParams.get('status') || 'all',
            page_size: 20,
            total: 1,
            stats: { pending: 1, used: 0, expired: 0, revoked: 0 },
            invitations: [{ ...invitation, mail_status: access ? 'failed' : 'off' }],
          };
        if (name === 'lists') data = { lists: [originalList, selectedList] };
        if (name === 'preview') data = { count: 43, added: 4, removed: 3, kept: 39 };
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
    const fit = async () => {
      assert.equal(
        await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        true,
      );
      assert.equal(
        await p.evaluate(() =>
          [...document.querySelectorAll('dialog[open]')].every(
            (node) => node.scrollWidth <= node.clientWidth,
          ),
        ),
        true,
      );
    };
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
    await p.locator('a[href="#telegram"]').click();
    const help = p.getByRole('button', { name: '主站回调设置帮助' });
    const callback = p.locator('.friend-webhook');
    await callback.getByText('待同步', { exact: true }).waitFor();
    assert.equal(await p.locator('[name=webhook_domain]').count(), 0);
    assert.equal(await callback.locator('input,textarea').count(), 0);
    const pathValue = '/xboard/api/v1/friend-invite/telegram';
    const targetUrl = 'https://panel.team.example.test' + pathValue;
    await callback.getByText(targetUrl, { exact: true }).waitFor();
    const paste = async (name) => {
      await callback.getByRole('button', { name, exact: true }).click();
      await p.locator('.kit-toast').last().waitFor();
      return p.evaluate(() => navigator.clipboard.readText());
    };
    assert.equal(await paste('复制回调 URL'), targetUrl);
    await help.press('Enter');
    assert.equal(await paste('复制路径'), pathValue);
    const rule = await paste('复制 WAF 规则');
    assert.equal(rule, await p.getByLabel('WAF 阻止规则').textContent());
    assert.ok(rule.includes('http.host eq "panel.team.example.test"'));
    assert.ok(rule.includes('http.request.uri.path eq "' + pathValue + '"'));
    assert.ok(!rule.includes('old.example.test'));
    await p.locator('.kit-toast').last().waitFor({ state: 'hidden' });
    for (const width of [320, 390, 1280]) {
      await p.setViewportSize({ width, height: width === 1280 ? 1220 : 844 });
      await fit();
      await callback.screenshot({ path: path.join(runtime, `webhook-help-${width}.png`) });
    }
    await p.getByRole('button', { name: '收起帮助' }).click();
    assert.equal(await help.getAttribute('aria-expanded'), 'false');
    assert.equal(await help.evaluate((node) => node === document.activeElement), true);
    await callback.screenshot({ path: path.join(runtime, 'webhook-target.png') });
    await p.getByRole('button', { name: '切换到主站回调地址' }).click();
    await p.getByRole('dialog').getByText(targetUrl, { exact: true }).waitFor();
    await p.getByRole('button', { name: '取消', exact: true }).click();
    assert.equal(seen.includes('webhook'), false);
    await p.setViewportSize({ width: 390, height: 844 });
    await p.locator('a[href="#invites"]').click();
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
    await dialog.getByText('关闭', { exact: true }).click();
    await dialog.waitFor({ state: 'hidden' });
    access = true;
    await p.locator('a[href="#settings"]').click();
    await p.getByText('上次成功', { exact: false }).waitFor();
    await p.getByText('已复制', { exact: true }).waitFor({ state: 'hidden' });
    await p.setViewportSize({ width: 1280, height: 1560 });
    await fit();
    await p.screenshot({ path: path.join(runtime, 'access-desktop.png'), fullPage: true });
    await p.setViewportSize({ width: 320, height: 820 });
    await fit();
    await p.screenshot({ path: path.join(runtime, 'access-mobile.png'), fullPage: true });
    await p.getByRole('button', { name: '预览同步' }).click();
    await dialog.getByText(originalList.name, { exact: false }).waitFor();
    await fit();
    await dialog.getByText('关闭预览').click();
    await p.getByRole('button', { name: '测试连接' }).click();
    await p.getByText(/连接成功/).waitFor();
    await p.locator('[name=list_id]').selectOption(selectedList.id);
    await p.getByRole('button', { name: '保存设置' }).click();
    await dialog.getByText('确认保存并同步').waitFor();
    await fit();
    await dialog.getByText('取消').click();
    assert.equal(seen.includes('settings'), false);
    await p.getByRole('button', { name: '重载设置' }).click();
    await dialog.getByText('丢弃草稿并重载').click();
    await p.getByText('有未保存的设置').waitFor({ state: 'hidden' });
    await p.locator('a[href="#invites"]').click();
    await p.getByText('邮件发送失败，请手动分享').waitFor();
    await p.getByRole('button', { name: '创建邀请', exact: true }).click();
    await dialog.getByText('受邀邮箱（必填）').waitFor();
    await fit();
    await dialog.getByRole('button', { name: '生成邀请' }).click();
    assert.equal(
      await dialog.locator('[name=email]').evaluate((input) => input.validity.valueMissing),
      true,
    );
    assert.equal(creates, 2);
    await p.evaluate(() => localStorage.removeItem('XBOARD_ACCESS_TOKEN'));
    await heading('需要管理员登录').waitFor();
    assert.equal(await p.getByRole('dialog').count(), 0);
    assert.equal(await p.getByText(invitation.note, { exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    console.log(
      'PASS: real Chromium, four pages, 1280px/390px/320px, Access preview, mail, retry and copy, login loss',
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
