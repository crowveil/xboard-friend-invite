'use strict';
(() => {
  const K = window.Kit;
  const { el, clear } = K;
  const base =
    new URL('../..', location.href).pathname.replace(/\/$/, '') + '/api/v1/friend-invite/admin/';
  const header = document.getElementById('friend-header');
  const gate = document.getElementById('friend-gate');
  const page = document.getElementById('friend-page');
  const nav = el('nav', { class: 'kit-nav', 'aria-label': '控制台导航' });
  const tokenKey = 'XBOARD_ACCESS_TOKEN';
  const states = {
    pending: ['待领取', 'info'],
    used: ['已领取', 'ok'],
    expired: ['已过期', 'warn'],
    revoked: ['已撤销', ''],
  };
  const mailStates = {
    pending: ['邮件待发送', 'info'],
    sent: ['邮件已提交', 'ok'],
    failed: ['邮件发送失败，请手动分享', 'bad'],
    unknown: ['邮件结果待核对', 'warn'],
    skipped: ['邮件已跳过', ''],
  };
  function mailStatus(row) {
    const state = mailStates[row.mail_status];
    return state ? K.status(state[1], state[0]) : null;
  }
  const needsEmail = (config) => config.access_enabled || config.mail_enabled;
  const assetNames = ['console.html', 'console.css', 'console.js', 'kit.css', 'kit.js'];
  const tableNames = ['state', 'invitations', 'updates', 'outbox', 'events'];
  const upgrade =
    '请检查插件版本，重载常驻 PHP 进程；如控制台资源缺失，请运行 friend-invite:manage repair-assets。';
  const login = '请先在同一域名登录 XBoard 管理后台，确认账号有管理员权限且插件已启用。';
  let active = false,
    checking = false,
    epoch = 0,
    auth = '',
    draft,
    dialog;
  const pendingCreates = new Map();
  let probing = false;
  let invitationStatus = 'all',
    invitationPage = 1;

  const button = (label, click, cls) =>
    el('button', { type: 'button', class: cls, onclick: click }, label);
  const actions = (...children) => el('div', { class: 'actions' }, children);
  const option = (value, text) => el('option', { value }, text);
  const card = (title, ...children) =>
    el('section', { class: 'card stack' }, el('h2', {}, title), children);
  const notice = () => el('div', { role: 'status' });
  const cell = (label, render) => ({ label, render });
  const input = (type, value, attrs) => el('input', { type, value, ...attrs });
  const validUrl = (value) => {
    try {
      const url = new URL(value);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
    } catch {
      return '';
    }
  };

  function errorText(error) {
    const trace = error.body?.trace;
    const detail =
      typeof trace === 'string' && /^[\w-]{1,80}$/.test(trace) ? `（诊断编号 ${trace}）` : '';
    const reason = typeof error.body?.error === 'string' ? error.body.error : '';
    if (error.status === 409) return `${reason || '服务端状态已变化。'} 请重载最新状态或重试。`;
    if (error.status === 503) return upgrade + detail;
    if (error.status === 422)
      return (
        Object.values(error.body?.errors || {})
          .flat()
          .find((item) => typeof item === 'string') ||
        reason ||
        '输入校验失败，请检查后重试。'
      );
    if (error.code === 'REQUEST_TIMEOUT') return '请求超时，请重试。';
    if (error.status === 0) return '网络请求失败，请检查连接后重试。';
    if (error.status === 404) return reason || '记录不存在，请刷新后重试。';
    return '操作失败，请重试或检查部署。' + detail;
  }

  function showError(slot, error) {
    if (slot.isConnected) clear(slot, K.banner('bad', errorText(error)));
  }

  function authorized() {
    if ((active || checking) && K.token() !== auth) lock('需要管理员登录', login);
    return active;
  }

  async function api(path, body, timeout = 45000) {
    authorized();
    const generation = epoch;
    if (!active && !checking) throw new K.ApiError(401, 'NOT_SIGNED_IN');
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(base + path, {
        method: body === undefined ? 'GET' : 'POST',
        headers: {
          Accept: 'application/json',
          Authorization: auth,
          ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal,
      });
      if ([401, 403].includes(response.status)) throw new K.ApiError(response.status);
      const text = await response.text();
      let data;
      try {
        data = text ? JSON.parse(text) : {};
      } catch {
        data = {};
      }
      if (!response.ok) throw new K.ApiError(response.status, data?.error, data);
      authorized();
      if (generation !== epoch) throw new K.ApiError(401, 'NOT_SIGNED_IN');
      return data;
    } catch (error) {
      if (generation === epoch) {
        authorized();
        if (generation === epoch && [401, 403].includes(error.status))
          lock('需要管理员登录', login);
      }
      if (controller.signal.aborted) throw new K.ApiError(0, 'REQUEST_TIMEOUT');
      if (!(error instanceof K.ApiError)) throw new K.ApiError(0, 'NETWORK_ERROR');
      throw error;
    } finally {
      clearTimeout(timer);
    }
  }

  async function copy(host, value, field, notify = K.toast) {
    if (!authorized() || !host.isConnected) return;
    const generation = epoch;
    const originalDialog = dialog;
    const current = () =>
      generation === epoch &&
      authorized() &&
      host.isConnected &&
      dialog === originalDialog &&
      (!field || field.isConnected);
    try {
      await navigator.clipboard.writeText(value);
      if (current()) notify('已复制', 'ok');
      return;
    } catch {
      // Do not restore or reinsert a secret after its page or dialog has closed.
    }
    if (!current()) return;
    let fallback;
    if (!field) {
      field = input('text', value, { readonly: true });
      fallback = modal(host, '一次性注册链接', K.field('请手动选择复制', field));
    }
    if (field.select) {
      field.focus();
      field.select();
    } else {
      window.getSelection()?.selectAllChildren(field);
    }
    try {
      if (document.execCommand?.('copy')) {
        fallback?.dismiss();
        notify('已复制', 'ok');
        return;
      }
    } catch {
      // Clipboard access is optional; keep the visible field selected.
    }
    notify('复制失败，请手动复制选中的文字', 'warn');
  }

  function closeDialog() {
    dialog?.dismiss();
  }

  function modal(host, title, content, onClose) {
    closeDialog();
    let dismissed = false;
    const modal = K.modal({ title, content, onClose: dismiss });
    const handle = {
      dismiss,
      alive: () => !dismissed && modal.dialog.open && host.isConnected && authorized(),
    };
    function dismiss() {
      if (dismissed) return;
      dismissed = true;
      if (dialog === handle) dialog = undefined;
      if (modal.dialog.open) modal.close();
      for (const control of modal.dialog.querySelectorAll('input, textarea')) control.value = '';
      clear(modal.dialog);
      modal.dialog.remove();
      onClose?.();
    }
    modal.dialog.querySelector('[aria-label="关闭"]').addEventListener('click', dismiss);
    modal.dialog.addEventListener('cancel', (event) => {
      event.preventDefault();
      dismiss();
    });
    dialog = handle;
    return handle;
  }

  function confirmAction(
    host,
    title,
    description,
    perform,
    { label = title, danger = true, done = () => router.refresh() } = {},
  ) {
    const status = notice();
    const submit = button(
      label,
      async () => {
        if (submit.disabled) return;
        submit.disabled = true;
        clear(status);
        try {
          if (!handle.alive()) return;
          await perform();
          if (handle.alive()) {
            handle.dismiss();
            done();
          }
        } catch (error) {
          if (handle.alive()) showError(status, error);
        } finally {
          submit.disabled = false;
        }
      },
      danger ? 'primary danger-fill' : 'primary',
    );
    const cancel = button('取消', () => handle.dismiss());
    const handle = modal(
      host,
      title,
      el(
        'div',
        { class: 'stack' },
        el('p', {}, description),
        status,
        el('div', { class: 'dialog-actions' }, cancel, submit),
      ),
    );
    cancel.focus();
  }

  function lock(title, message) {
    epoch++;
    active = checking = false;
    auth = '';
    draft = undefined;
    pendingCreates.clear();
    invitationStatus = 'all';
    invitationPage = 1;
    for (const control of page.querySelectorAll('input, textarea')) control.value = '';
    clear(page);
    for (const toast of document.querySelectorAll('.kit-toasts')) toast.remove();
    closeDialog();
    clear(header, K.header({ title: '好友邀请' }));
    clear(gate, K.gate({ title, message, actionText: '重新检查', onAction: check }));
    gate.hidden = false;
  }

  async function check() {
    if (checking || active) return;
    auth = K.token();
    if (!auth) {
      lock('需要管理员登录', login);
      return;
    }
    checking = true;
    const generation = epoch;
    clear(gate, el('p', { role: 'status', class: 'subtle' }, '正在检查管理员登录…'));
    try {
      const session = await api('session');
      if (generation !== epoch) return;
      if (session.capabilities?.kit_console !== true) {
        lock('控制台与服务端版本不匹配', upgrade);
        return;
      }
      checking = false;
      active = true;
      clear(header, K.header({ title: '好友邀请', version: session.version, nav }));
      clear(gate);
      gate.hidden = true;
      void router.go();
    } catch (error) {
      if (generation === epoch) lock('无法检查管理登录', errorText(error));
    }
  }

  async function probeSession() {
    if (!authorized() || probing) return;
    probing = true;
    try {
      await api('session?probe=1', undefined, 8000);
    } catch {
      // api() locks on explicit denial; connectivity errors are retried next time.
    } finally {
      probing = false;
    }
  }

  function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
  }

  function inviteBlocked() {
    if (draft?.saving) return '正在保存设置，请等待保存完成后再创建邀请。';
    if (draft?.dirty) return '有未保存的设置，请先保存或丢弃草稿，再创建邀请。';
    return '';
  }

  function openInvite(host, data, plans) {
    if (inviteBlocked()) return;
    const content = el('div', { class: 'stack' });
    const status = notice();
    const plan = el(
      'select',
      { name: 'plan_id', required: true },
      plans.map((row) => option(row.id, row.name)),
    );
    const duration = el(
      'select',
      { name: 'duration', required: true },
      Object.entries(data.durations).map(([id, label]) => option(id, label)),
    );
    const days = input('number', data.config.invite_days, {
      name: 'invite_days',
      min: 1,
      max: 90,
      required: true,
    });
    const note = input('text', '', { name: 'note', maxlength: 120 });
    const required = needsEmail(data.config);
    const email = input('email', '', {
      name: 'email',
      maxlength: required ? 64 : 254,
      autocomplete: 'off',
      required,
    });
    const emailHelp = [
      data.config.access_enabled ? '名单同步成功后才会生成邀请。' : '',
      data.config.mail_enabled ? '邀请链接会自动发送到此邮箱。' : '',
    ].join('');
    let retry,
      created = false;
    const resume = pendingCreates.size
      ? button('恢复上次创建', () => {
          const previous = Array.from(pendingCreates.keys()).pop();
          if (previous) void sendInvite(JSON.parse(previous));
        })
      : null;
    const fields = el(
      'fieldset',
      { class: 'friend-form-fields form' },
      K.field('套餐', plan),
      K.field('期限', duration),
      K.field('邀请有效天数', days),
      K.field('备注（可选）', note),
      K.field(required ? '受邀邮箱（必填）' : '限定邮箱（可选）', email, emailHelp, 'full'),
    );
    const submit = el('button', { type: 'submit', class: 'primary' }, '生成邀请');
    const noPlans = !plans.length || !Object.keys(data.durations).length;
    submit.disabled = noPlans;
    const form = el(
      'form',
      { onsubmit: submitInvite },
      fields,
      status,
      el(
        'div',
        { class: 'dialog-actions' },
        button('取消', () => handle.dismiss()),
        resume,
        submit,
      ),
    );
    content.append(form);
    const handle = modal(host, '创建邀请', content, () => {
      retry = undefined;
      if (created && host.isConnected && active) void router.refresh();
    });
    function submitInvite(event) {
      event.preventDefault();
      if (submit.disabled || !email.reportValidity()) return;
      void sendInvite({
        plan_id: Number(plan.value),
        duration: duration.value,
        invite_days: Number(days.value),
        note: note.value || null,
        email: email.value || null,
      });
    }
    async function sendInvite(payload) {
      if (fields.disabled || !handle.alive()) return;
      const blocked = inviteBlocked();
      if (blocked) {
        clear(status, K.banner('warn', blocked));
        return;
      }
      const signature = JSON.stringify(payload);
      const requestId =
        pendingCreates.get(signature) ?? (retry?.signature === signature ? retry.id : uuid());
      retry = { signature, id: requestId };
      pendingCreates.set(signature, requestId);
      fields.disabled = submit.disabled = true;
      if (resume) resume.disabled = true;
      clear(status);
      try {
        const { invitation } = await api('create', { ...payload, request_id: requestId });
        if (!invitation?.id) throw new K.ApiError(0, 'NETWORK_ERROR');
        if (!handle.alive()) return;
        pendingCreates.delete(signature);
        created = true;
        note.value = email.value = '';
        const url = validUrl(invitation.state === 'pending' ? invitation.url : null);
        const link = url ? input('text', url, { readonly: true }) : null;
        clear(
          content,
          K.banner('info', '邀请已生成。'),
          mailStatus(invitation),
          link
            ? K.field('一次性注册链接', link)
            : K.banner('warn', '当前邀请没有可复制的注册链接。'),
          el(
            'div',
            { class: 'dialog-actions' },
            link ? button('复制链接', () => copy(host, url, link), 'primary') : null,
            button('关闭', () => handle.dismiss()),
          ),
        );
      } catch (error) {
        if (error.status === 422 && pendingCreates.get(signature) === requestId) {
          pendingCreates.delete(signature);
          // A rejected operation is final. Reuse IDs only for uncertain results or field errors.
          if (!error.body?.errors) retry = undefined;
        }
        if (handle.alive()) showError(status, error);
      } finally {
        fields.disabled = false;
        submit.disabled = noPlans;
        if (resume) resume.disabled = !pendingCreates.size;
      }
    }
  }

  async function invites(host, body, head) {
    const data = await api(`state?page=${invitationPage}&status=${invitationStatus}`);
    if (!host.isConnected) return;
    const plans = data.plans.filter(({ id }) => data.config.plan_ids.includes(id));
    const last = Math.min(10000, Math.max(1, Math.ceil(data.total / data.page_size)));
    if (data.page > last) {
      invitationPage = last;
      void router.refresh();
      return;
    }
    const create = button('创建邀请', () => openInvite(host, data, plans), 'primary');
    const noPlans = !plans.length || !Object.keys(data.durations).length;
    const blocked = inviteBlocked();
    const verifyMissing = needsEmail(data.config) && data.cloudflare?.email_verify === false;
    create.disabled =
      !!blocked || ((noPlans || verifyMissing || !data.config.accepting) && !pendingCreates.size);
    head.append(actions(create));
    const select = el(
      'select',
      { name: 'status', onchange: () => navigate(1, select.value) },
      option('all', '全部状态'),
      Object.entries(states).map(([id, [label]]) => option(id, label)),
    );
    select.value = data.status;
    const previous = button('上一页', () => navigate(data.page - 1), 'small');
    const next = button('下一页', () => navigate(data.page + 1), 'small');
    previous.disabled = data.page <= 1;
    next.disabled = data.page >= last;
    function navigate(number, status = invitationStatus) {
      invitationStatus = status;
      invitationPage = number;
      void router.refresh();
    }
    const rows = K.table(
      [
        cell('套餐', (row) => row.plan_name),
        cell('期限', (row) => row.duration_label),
        cell('备注', (row) => el('span', { class: 'friend-cell-text' }, row.note || '—')),
        cell('状态', (row) =>
          el(
            'div',
            { class: 'friend-invite-status' },
            K.status(states[row.state]?.[1], states[row.state]?.[0] || '未知'),
            mailStatus(row),
          ),
        ),
        cell('邮箱', (row) =>
          el(
            'div',
            { class: 'friend-cell-text' },
            row.email ? `限定：${row.email}` : null,
            row.email && row.used_email ? '\n' : null,
            row.used_email ? `领取：${row.used_email}` : null,
            row.email || row.used_email ? null : '—',
            data.config.access_enabled && row.state === 'pending' && !row.email
              ? el(
                  'p',
                  { class: 'subtle' },
                  '旧邀请未绑定邮箱，无法自动放行。请按需撤销并重新邀请。',
                )
              : null,
          ),
        ),
        cell('创建时间', (row) => K.fmt.datetime(row.created_at)),
        cell('到期时间', (row) => K.fmt.datetime(row.expires_at)),
        cell('操作', (row) => {
          const url = row.state === 'pending' && validUrl(row.url);
          return actions(
            url ? button('复制链接', () => copy(host, url), 'small') : null,
            ['pending', 'expired'].includes(row.state)
              ? button(
                  '撤销',
                  () =>
                    confirmAction(
                      host,
                      '撤销邀请',
                      '撤销后，此邀请码无法再用于注册。此操作不可撤回。',
                      () => api('revoke', { id: row.id }),
                      { label: '确认撤销' },
                    ),
                  'small danger',
                )
              : null,
          );
        }),
      ],
      data.invitations,
      '当前筛选没有邀请记录。',
    );
    clear(
      body,
      el(
        'div',
        { class: 'stats friend-invite-stats' },
        Object.entries(states).map(([id, [label, kind]]) =>
          K.stat(label, data.stats[id], null, id === 'pending' ? 'lead' : kind),
        ),
      ),
      blocked ? K.banner('warn', blocked) : null,
      verifyMissing ? K.banner('warn', '先在 XBoard 开启邮箱验证，再创建绑定邮箱的邀请。') : null,
      noPlans
        ? K.banner('warn', '请先在设置中选择至少一个可赠送的套餐。')
        : !data.config.accepting
          ? K.banner('warn', '好友注册已暂停，重新开放后可创建并领取邀请。')
          : null,
      card(
        '邀请记录',
        K.field('按状态筛选', select, null, 'friend-filter'),
        rows,
        el(
          'div',
          { class: 'actions friend-pagination' },
          previous,
          el('span', { class: 'subtle' }, `第 ${data.page} / ${last} 页 · 共 ${data.total} 条`),
          next,
        ),
      ),
    );
  }

  function deliverySettings(host, data, current, markDirty) {
    const { config, cloudflare } = data;
    const mail = K.toggle('自动发送邀请邮件', current.mail_enabled, { name: 'mail_enabled' });
    const access = K.toggle('启用 Cloudflare Access 联动', current.access_enabled, {
      name: 'access_enabled',
    });
    const help = (text) => el('p', { class: 'subtle friend-details' }, text);
    const account = input('text', current.account_id, {
      name: 'account_id',
      autocomplete: 'off',
      placeholder: '32 位 Cloudflare 账户 ID',
      required: true,
      maxlength: 32,
      pattern: '[A-Fa-f0-9]{32}',
      title: '32 位十六进制账户 ID',
    });
    // The token exists only in this live field and the request being sent, never in the draft.
    const token = input('password', '', {
      name: 'api_token',
      autocomplete: 'new-password',
      maxlength: 512,
      pattern: '\\S+',
      title: '请输入不含空格的专用令牌',
    });
    const minutes = input('number', current.sync_minutes, {
      name: 'sync_minutes',
      required: true,
      min: 1,
      max: 1440,
    });
    const list = el('select', { name: 'list_id', required: true });
    const info = notice();
    const feedback = notice();
    const summary = notice();
    const canReuseToken = () =>
      cloudflare.has_token && account.value.trim().toLowerCase() === config.account_id;
    const credentials = () => ({
      account_id: account.value.trim().toLowerCase(),
      ...(token.value.trim() ? { api_token: token.value.trim() } : {}),
    });
    const credentialsReady = () => account.reportValidity() && token.reportValidity();
    const alive = () => host.isConnected && authorized() && draft === current;

    function showLists(items) {
      clear(
        list,
        option('', '请选择名单'),
        items.map((row) => option(row.id, row.name)),
      );
      list.value = current.list_id;
      if (!list.value) list.value = '';
    }
    showLists(current.list_id ? [{ id: current.list_id, name: current.list_name }] : []);
    function selectList() {
      current.list_id = list.value;
      current.list_name = list.value ? list.selectedOptions[0].textContent : '';
      markDirty();
    }
    list.addEventListener('change', () => {
      clear(feedback);
      selectList();
    });
    const refreshSecret = () => {
      token.required = !canReuseToken() || !!current.reenter;
      token.placeholder = token.required ? '请输入专用令牌' : '已保存，留空沿用';
    };
    account.addEventListener('input', () => {
      current.account_id = account.value;
      current.list_id = current.list_name = token.value = '';
      current.reenter = false;
      showLists([]);
      clear(feedback);
      markDirty();
    });
    token.addEventListener('input', () => {
      current.reenter = !!token.value;
      clear(feedback);
      markDirty();
    });
    minutes.addEventListener('input', () => {
      current.sync_minutes = minutes.value;
      markDirty();
    });
    function showSummary(state) {
      clear(
        summary,
        el(
          'div',
          { class: 'friend-sync' },
          K.status(
            state.error ? 'bad' : state.last_sync ? 'ok' : 'info',
            state.error ? '同步失败' : state.last_sync ? '已同步' : '等待首次同步',
          ),
          state.last_sync
            ? help(
                `上次成功 ${K.fmt.datetime(state.last_sync)} · 共 ${state.count} 个邮箱 · 新增 ${state.added} · 移除 ${state.removed}`,
              )
            : null,
        ),
        state.error
          ? K.banner(
              'bad',
              (state.last_attempt ? K.fmt.datetime(state.last_attempt) + ' · ' : '') + state.error,
            )
          : null,
      );
    }
    showSummary(cloudflare);
    const test = button('测试连接', () =>
      operate(async () => {
        if (!credentialsReady()) return;
        const { lists } = await api('cloudflare/lists', credentials());
        if (!alive()) return;
        showLists(lists);
        if (current.list_id && !list.value) selectList();
        clear(feedback, K.status('ok', `连接成功 · ${lists.length} 份邮箱名单`));
      }),
    );
    const createList = button('新建名单', () => {
      if (!credentialsReady()) return;
      const name = input('text', '', {
        name: 'name',
        required: true,
        maxlength: 100,
        autocomplete: 'off',
        pattern: '.*\\S.*',
      });
      const status = notice();
      const submit = el('button', { type: 'submit', class: 'primary' }, '确认新建');
      const handle = modal(
        host,
        '新建邮箱名单',
        el(
          'form',
          {
            onsubmit: async (event) => {
              event.preventDefault();
              if (!handle.alive() || submit.disabled || !name.reportValidity()) return;
              name.disabled = submit.disabled = true;
              clear(status, '正在创建…');
              try {
                const result = await api('cloudflare/create', {
                  ...credentials(),
                  name: name.value.trim(),
                });
                if (!handle.alive()) return;
                const row = result.list;
                list.append(option(row.id, row.name));
                list.value = row.id;
                selectList();
                handle.dismiss();
                clear(feedback, K.status('ok', '名单已创建，保存设置后开始同步。'));
              } catch (error) {
                if (handle.alive()) {
                  showError(status, error);
                  status.append(help('若结果不确定，请关闭窗口并测试连接，确认名单是否已创建。'));
                }
              } finally {
                name.disabled = submit.disabled = false;
              }
            },
          },
          K.field(
            '名单名称',
            name,
            '立即在 Cloudflare 创建一份空名单。退出而不保存设置也会保留它。',
          ),
          status,
          el(
            'div',
            { class: 'dialog-actions' },
            button('取消', () => handle.dismiss()),
            submit,
          ),
        ),
      );
      name.focus();
    });
    const preview = button('预览同步', () => operate(() => review(false)));
    const sync = button('立即同步', () =>
      operate(async () => {
        if (current.dirty) return;
        summary.hidden = true;
        const result = await api('cloudflare/sync', {});
        if (!alive()) return;
        showSummary(result.cloudflare);
        summary.hidden = false;
        clear(feedback);
      }),
    );
    sync.hidden = !config.access_enabled;

    async function review(confirm) {
      if (!confirm && (!credentialsReady() || !list.reportValidity())) return false;
      const diff = await api('cloudflare/preview', {
        ...credentials(),
        list_id: list.value,
        accepting: current.accepting,
        plan_ids: current.plan_ids,
      });
      if (!alive()) return false;
      if (
        !['count', 'kept', 'added', 'removed'].every(
          (key) => Number.isSafeInteger(diff?.[key]) && diff[key] >= 0,
        )
      )
        throw new K.ApiError(422, '', { error: '未能获取完整的同步预览，请重试。' });
      return new Promise((resolve) => {
        const choices = el('div', { class: 'dialog-actions' });
        const handle = modal(
          host,
          '同步预览',
          el(
            'div',
            { class: 'stack' },
            el('p', { class: 'friend-details' }, '专用名单 · ', current.list_name),
            el(
              'div',
              { class: 'stats friend-invite-stats' },
              K.stat('保留', diff.kept),
              K.stat('新增', diff.added, null, 'ok'),
              K.stat('移除', diff.removed, null, diff.removed ? 'warn' : ''),
              K.stat('同步后', diff.count, null, 'lead'),
            ),
            K.banner(
              diff.removed ? 'warn' : 'info',
              '同步会移除这份名单中不符合条件的邮箱。请把其他访问权限放在单独的名单或策略里。',
            ),
            config.access_enabled &&
              (list.value !== config.list_id || account.value.toLowerCase() !== config.account_id)
              ? help('切换后，原名单将保留并停止同步。如有需要，请在 Cloudflare 更新 Access 策略。')
              : null,
            choices,
          ),
          () => resolve(false),
        );
        const cancel = button(confirm ? '取消' : '关闭预览', () => handle.dismiss());
        choices.append(cancel);
        if (confirm)
          choices.append(
            button(
              '确认保存并同步',
              () => {
                resolve(true);
                handle.dismiss();
              },
              'primary',
            ),
          );
        cancel.focus();
      });
    }

    const options = el(
      'fieldset',
      { class: 'friend-form-fields stack' },
      el(
        'div',
        { class: 'form' },
        K.field('Account ID', account),
        K.field('API Token', token, '只对目标账户授权，允许读写 Zero Trust 名单。令牌加密保存。'),
        K.field('专用邮箱名单', list, '先测试连接以读取现有名单，也可以新建。'),
        K.field('同步间隔（分钟）', minutes, '1 至 1440 分钟。创建邀请时会立即同步。'),
      ),
      actions(test, createList, preview, sync),
      feedback,
      summary,
      help(
        '请在 Cloudflare 将专用名单关联到面板的 Access 策略，额外邮箱请单独管理。同步不会主动撤销已有会话。',
      ),
    );

    function setBusy(form, busy) {
      for (const control of form.querySelectorAll(':scope > fieldset, :scope > .actions button'))
        control.disabled = busy;
    }
    async function operate(fn) {
      if (!alive() || current.saving || options.matches(':disabled')) return;
      const form = options.closest('form');
      const busy = el('span', { class: 'subtle' }, '正在连接 Cloudflare…');
      clear(feedback, busy);
      try {
        const result = fn();
        setBusy(form, true);
        await result;
      } catch (error) {
        showError(feedback, error);
      } finally {
        setBusy(form, false);
        busy.remove();
        sync.disabled = current.dirty;
      }
    }

    function update() {
      options.hidden = options.disabled = !current.access_enabled;
      sync.disabled = current.dirty;
      sync.title = current.dirty ? '请先保存设置，或使用预览同步。' : '';
      summary.hidden = !config.access_enabled || list.value !== config.list_id;
      refreshSecret();
      clear(
        info,
        needsEmail(current) && !cloudflare.email_verify
          ? K.banner('warn', '请先在 XBoard 开启邮箱验证，再使用名单同步或自动发信。')
          : null,
        !current.access_enabled && config.access_enabled
          ? K.banner(
              'warn',
              '保存后停止同步，Cloudflare 名单和访问策略将保留。请自行维护邮箱权限。',
            )
          : null,
        current.access_enabled && !current.accepting
          ? K.banner(
              'warn',
              '暂停注册后，下次同步只保留未封禁账号。恢复注册后再加入有效的待领取邀请。',
            )
          : null,
      );
    }
    function remember() {
      current.mail_enabled = mail.querySelector('input').checked;
      current.access_enabled = access.querySelector('input').checked;
      if (!current.access_enabled) {
        token.value = '';
        current.reenter = false;
      }
    }
    return {
      card: card(
        '邀请邮件与访问权限',
        el(
          'div',
          { class: 'grid-2' },
          el(
            'div',
            {},
            mail,
            help('通过 XBoard 发送新邀请，历史邀请不补发。发送失败时可手动分享链接。'),
          ),
          el(
            'div',
            {},
            access,
            help(
              '同步所有未封禁账号及有效的待领取邀请，不受订阅状态影响。同步失败时不生成邀请码。',
            ),
          ),
        ),
        help('开启任一功能后，新邀请必须绑定邮箱。'),
        info,
        options,
      ),
      toggles: [mail, access],
      update,
      remember,
      forgetToken: () => {
        token.value = '';
      },
      async payload() {
        const enabling =
          (current.access_enabled && !config.access_enabled) ||
          (current.mail_enabled && !config.mail_enabled);
        if ((current.accepting || enabling) && needsEmail(current) && !cloudflare.email_verify)
          throw new K.ApiError(422, '', { error: '请先在 XBoard 开启邮箱验证。' });
        const values = {
          mail_enabled: current.mail_enabled,
          access_enabled: current.access_enabled,
          sync_minutes: Number(
            current.access_enabled ? current.sync_minutes : (config.sync_minutes ?? 5),
          ),
        };
        if (!current.access_enabled) return values;
        if (
          !config.access_enabled ||
          list.value !== config.list_id ||
          !canReuseToken() ||
          !!token.value.trim()
        ) {
          // Keep both preview paths in the same feedback area so either can retry.
          clear(feedback);
          try {
            if (!(await review(true))) return null;
          } catch (error) {
            if (alive()) showError(feedback, error);
            return null;
          }
        }
        return { ...values, ...credentials(), list_id: list.value };
      },
    };
  }

  async function settings(host, body) {
    const data = await api('state');
    if (!host.isConnected) return;
    const config = data.config;
    const current = draft?.dirty
      ? draft
      : (draft = {
          accepting: config.accepting,
          plan_ids: [...config.plan_ids],
          invite_days: config.invite_days,
          register_url: config.register_url,
          mail_enabled: config.mail_enabled ?? false,
          access_enabled: config.access_enabled ?? false,
          sync_minutes: config.sync_minutes ?? 5,
          account_id: config.account_id ?? '',
          list_id: config.list_id ?? '',
          list_name: config.list_name ?? '',
          revision: data.revision,
          dirty: false,
        });
    const status = notice();
    const dirty = el(
      'span',
      { class: 'subtle', hidden: !current.dirty, role: 'status' },
      '有未保存的设置',
    );
    const accepting = K.toggle('开放好友注册', current.accepting, { name: 'accepting' });
    const days = input('number', current.invite_days, {
      name: 'invite_days',
      min: 1,
      max: 90,
      required: true,
    });
    const register = input('text', current.register_url, {
      name: 'register_url',
      maxlength: 1000,
      required: true,
    });
    const plans = K.table(
      [
        cell('允许赠送', (row) =>
          el('input', {
            type: 'checkbox',
            name: 'plan_ids',
            value: row.id,
            checked: current.plan_ids.includes(row.id),
            'aria-label': `允许赠送 ${row.name}`,
            onchange: (event) => {
              current.plan_ids = event.target.checked
                ? [...current.plan_ids, row.id]
                : current.plan_ids.filter((id) => id !== row.id);
              markDirty();
            },
          }),
        ),
        cell('套餐', (row) => row.name),
        cell('权限组', (row) => row.group_id ?? '—'),
        cell('流量（GB）', (row) => row.transfer_enable ?? '—'),
        cell('限速（Mbps）', (row) => row.speed_limit ?? '—'),
        cell('设备限制', (row) => row.device_limit ?? '—'),
      ],
      data.plans,
      '没有可供选择的套餐。',
    );
    const markDirty = () => {
      current.dirty = true;
      dirty.hidden = false;
      delivery?.update();
    };
    const delivery = data.cloudflare ? deliverySettings(host, data, current, markDirty) : null;
    delivery?.update();
    const remember = () => {
      current.accepting = accepting.querySelector('input').checked;
      current.invite_days = days.value;
      current.register_url = register.value;
      delivery?.remember();
      markDirty();
    };
    [accepting, days, register, ...(delivery?.toggles || [])].forEach((field) =>
      field.addEventListener('input', remember),
    );
    const submit = el('button', { type: 'submit', class: 'primary' }, '保存设置');
    const reload = button('重载设置', () => {
      if (!current.dirty) {
        draft = undefined;
        return router.refresh();
      }
      confirmAction(
        host,
        '重载设置',
        '重载会丢弃当前未保存的设置。',
        () => {
          delivery?.forgetToken();
          draft = undefined;
        },
        { label: '丢弃草稿并重载' },
      );
    });
    const fields = el(
      'fieldset',
      { class: 'friend-form-fields stack' },
      card(
        '注册配置',
        accepting,
        el(
          'div',
          { class: 'form' },
          K.field('默认邀请有效天数', days),
          K.field('注册链接模板', register, '仅支持 HTTP(S)，并且须包含恰好一个 {code}。', 'full'),
        ),
      ),
      delivery?.card,
      card('套餐白名单', plans),
    );
    function saving(value) {
      current.saving = fields.disabled = submit.disabled = reload.disabled = value;
    }
    saving(!!current.saving);
    if (current.error) showDraftError();
    function showDraftError() {
      clear(status, K.banner('bad', current.error));
    }
    async function save(event) {
      event.preventDefault();
      if (current.saving || fields.disabled || !authorized() || !event.target.reportValidity())
        return;
      remember();
      const { accepting, invite_days, register_url, revision } = current;
      const plan_ids = [...plans.querySelectorAll('[name="plan_ids"]:checked')].map(({ value }) =>
        Number(value),
      );
      saving(true);
      current.error = '';
      clear(status);
      try {
        const options = delivery ? await delivery.payload() : {};
        if (!options || !host.isConnected || !authorized() || draft !== current) {
          saving(false);
          if (!host.isConnected && draft === current && location.hash === '#settings')
            await router.refresh();
          return;
        }
        const saved = await api('settings', {
          accepting,
          invite_days: Number(invite_days),
          register_url,
          plan_ids,
          revision,
          ...options,
        });
        if (!saved?.ok) throw new K.ApiError(0, 'NETWORK_ERROR');
        if (draft !== current) return;
        delivery?.forgetToken();
        draft = undefined;
        if (host.isConnected) K.toast('设置已保存', 'ok');
        if (['#settings', '#invites', ''].includes(location.hash)) await router.refresh();
      } catch (error) {
        if (draft !== current) return;
        current.error = errorText(error);
        saving(false);
        if (host.isConnected) showDraftError();
        else if (location.hash === '#settings') await router.refresh();
      }
    }
    clear(
      body,
      el(
        'div',
        { class: 'stats' },
        K.stat(
          '好友注册',
          config.accepting ? '开放' : '暂停',
          null,
          config.accepting ? 'ok' : 'warn',
        ),
        delivery
          ? K.stat(
              '邀请邮件',
              config.mail_enabled ? '自动发送' : '关闭',
              null,
              config.mail_enabled ? 'ok' : '',
            )
          : null,
        delivery
          ? K.stat(
              'Access 联动',
              config.access_enabled ? '开启' : '关闭',
              config.access_enabled ? config.list_name : null,
              config.access_enabled ? 'ok' : '',
            )
          : null,
      ),
      data.readiness.length
        ? K.banner(
            'warn',
            el('strong', {}, '注册前置条件尚未满足'),
            el(
              'ul',
              {},
              data.readiness.map((issue) => el('li', {}, issue)),
            ),
          )
        : K.banner('info', 'XBoard 注册前置条件已满足。启用好友注册前，请选择可赠送的套餐。'),
      el(
        'form',
        { class: 'stack', onsubmit: save },
        fields,
        status,
        actions(submit, reload, dirty),
      ),
    );
  }

  // Use the server's exact preview. Never infer the callback from this browser's host.
  function callbackUrl(value) {
    const url = validUrl(value);
    if (!url || url !== value) return '';
    const parsed = new URL(url);
    return parsed.protocol === 'https:' &&
      !parsed.username &&
      !parsed.password &&
      !parsed.search &&
      !parsed.hash &&
      parsed.pathname.endsWith('/api/v1/friend-invite/telegram')
      ? url
      : '';
  }

  function webhookGuide(host, url) {
    const { hostname, pathname } = new URL(url);
    const rule = `(http.host eq "${hostname}"
 and http.request.uri.path eq "${pathname}"
 and (not ssl
      or http.request.method ne "POST"
      or http.request.uri.query ne ""
      or not ip.src in {149.154.160.0/20 91.108.4.0/22}))`;
    const ruleBox = el('pre', { class: 'mono', 'aria-label': 'WAF 阻止规则' }, rule);
    const pathBox = el('code', { 'aria-label': 'Access 公开路径' }, pathname);
    const copyButton = (label, field) =>
      button(label, () => copy(host, field.textContent, field), 'small');
    const guide = el(
      'section',
      { id: 'friend-webhook-guide', class: 'friend-webhook-guide', hidden: true },
      el(
        'div',
        { class: 'heading' },
        el('strong', {}, '1. WAF · 自定义规则'),
        copyButton('复制 WAF 规则', ruleBox),
      ),
      el(
        'p',
        {},
        '开启 Cloudflare 代理，粘贴规则并选「阻止」。仅允许 Telegram 来源向该路径发送无查询参数的 HTTPS POST。',
      ),
      ruleBox,
      el(
        'p',
        { class: 'subtle' },
        '示例网段可能变化，请按 ',
        el(
          'a',
          {
            href: 'https://core.telegram.org/bots/webhooks',
            target: '_blank',
            rel: 'noopener noreferrer',
          },
          'Telegram 官方最新资料',
        ),
        ' 定期核对并更新 WAF。',
      ),
      el(
        'div',
        { class: 'heading' },
        el('strong', {}, '2. Access · 公开路径覆盖'),
        copyButton('复制路径', pathBox),
      ),
      el(
        'p',
        {},
        '在主站应用的「目标」中，仅为 ',
        el('code', {}, hostname),
        ' 公开以下精确路径。不要加通配符或末尾斜杠。',
      ),
      pathBox,
      el(
        'p',
        { class: 'subtle' },
        '回调需免登录、免人机验证。其他路径继续受保护。同步后用已绑定账号私聊发送 ',
        el('code', {}, '/help'),
        ' 验证。',
      ),
      button(
        '收起帮助',
        () => {
          toggle.click();
          toggle.focus();
        },
        'small quiet',
      ),
    );
    const toggle = el(
      'button',
      {
        type: 'button',
        class: 'friend-webhook-question',
        'aria-label': '主站回调设置帮助',
        'aria-controls': guide.id,
        'aria-expanded': 'false',
        title: '查看 Cloudflare Access 与 WAF 示例',
        onclick: () => {
          guide.hidden = !guide.hidden;
          toggle.setAttribute('aria-expanded', String(!guide.hidden));
        },
      },
      '?',
    );
    return { toggle, guide };
  }

  function webhookCard(host, bot, url) {
    const current = bot.connected && callbackUrl(bot.webhook_url);
    const same = !!url && current === url;
    const state = bot.pending
      ? K.status('warn', '等待确认')
      : !url
        ? K.status('warn', '请检查站点地址')
        : !bot.connected
          ? K.status('', '未连接')
          : same
            ? K.status('ok', '已同步')
            : K.status('warn', '待同步');
    const target = el('code', { class: 'friend-details' }, url);
    const { toggle, guide } = url ? webhookGuide(host, url) : {};
    const sync =
      bot.connected && !bot.pending && bot.webhook_revision
        ? button('切换到主站回调地址', () => botDialog(host, bot, url), 'primary')
        : null;
    if (sync) sync.disabled = same || !url;
    return el(
      'section',
      { class: 'card stack friend-webhook' },
      el('div', { class: 'heading' }, el('h2', {}, '主站回调', toggle), state),
      url
        ? el(
            'div',
            { class: 'friend-webhook-target' },
            el('div', { class: 'field' }, el('strong', {}, '配置目标'), target),
            button('复制回调 URL', () => copy(host, url, target), 'small'),
          )
        : K.banner(
            'warn',
            'XBoard 的站点 URL 未设置或无效。请填写有效的公网 HTTPS 地址，可使用子域名和部署路径，然后刷新状态。',
          ),
      bot.connected &&
        el(
          'p',
          { class: 'subtle friend-details' },
          'Telegram 地址（本地记录）',
          el('br'),
          same ? '与配置目标一致' : current || '暂无可用记录',
        ),
      guide,
      url &&
        !bot.pending &&
        el(
          'div',
          { class: 'heading' },
          el(
            'span',
            { class: 'subtle' },
            '地址取自 XBoard 站点 URL。',
            bot.connected && !same ? '确认后，Telegram 才会改用上方地址。' : '',
            'Cloudflare 配置示例见问号。',
          ),
          sync,
        ),
      !url && sync && actions(sync),
    );
  }

  function botDialog(host, bot, url) {
    if (!url) return;
    const edit = bot.connected;
    const token =
      !edit &&
      input('password', '', {
        name: 'token',
        maxlength: 240,
        required: true,
        autocomplete: 'new-password',
      });
    const status = notice();
    const title = edit ? '切换到主站回调地址' : '连接机器人';
    const submit = el('button', { type: 'submit', class: 'primary' }, edit ? '确认切换' : title);
    const handle = modal(
      host,
      title,
      el(
        'form',
        {
          onsubmit: async (event) => {
            event.preventDefault();
            if (submit.disabled || !handle.alive()) return;
            if (token && !token.value.trim()) {
              clear(status, K.banner('warn', '请输入独立机器人的 Token。'));
              return;
            }
            submit.disabled = true;
            if (token) token.disabled = true;
            clear(status);
            try {
              if (edit)
                await api('telegram/webhook', {
                  expected_url: url,
                  revision: bot.webhook_revision,
                  confirm: true,
                });
              else
                await api('telegram/connect', {
                  token: token.value.trim(),
                  expected_url: url,
                });
              if (handle.alive()) {
                handle.dismiss();
                await router.refresh();
              }
            } catch (error) {
              if (handle.alive()) {
                showError(status, error);
                status.append(button('检查连接状态', () => router.refresh(), 'small'));
              }
            } finally {
              if (token) {
                token.value = '';
                token.disabled = false;
              }
              submit.disabled = false;
            }
          },
        },
        token && K.field('机器人 Token', token, '请使用专用机器人，不要复用 XBoard 的机器人。'),
        edit &&
          el(
            'p',
            { class: 'subtle friend-details' },
            '当前登记地址',
            el('br'),
            callbackUrl(bot.webhook_url) || '暂无记录',
          ),
        el('p', { class: 'friend-details' }, '配置目标', el('br'), el('code', {}, url)),
        edit &&
          K.banner(
            'info',
            '确认后将更新 Telegram 回调，保留原有管理员绑定。请先确认该路径允许 Telegram 访问。',
          ),
        status,
        el(
          'div',
          { class: 'dialog-actions' },
          button('取消', () => handle.dismiss()),
          submit,
        ),
      ),
    );
    if (token) token.focus();
    else submit.form.querySelector('button[type=button]')?.focus();
  }

  async function pairBot(host) {
    const content = el('div', { class: 'stack', role: 'status' }, '正在生成绑定命令…');
    const handle = modal(host, '绑定管理员', content);
    try {
      const { command } = await api('telegram/pair', {});
      if (!handle.alive()) return;
      const field = input('text', command, { readonly: true, class: 'mono friend-dialog-secret' });
      clear(
        content,
        el('p', {}, '请在 10 分钟内把一次性命令发送到与专用机器人的私聊。'),
        K.field('一次性绑定命令', field),
        el(
          'div',
          { class: 'dialog-actions' },
          button('复制命令', () => copy(host, command, field), 'primary'),
          button('关闭', () => handle.dismiss()),
        ),
      );
    } catch (error) {
      if (handle.alive()) showError(content, error);
    }
  }

  async function telegram(host, body, head) {
    const { telegram: bot } = await api('state');
    if (!host.isConnected) return;
    head.append(actions(button('刷新状态', () => router.refresh())));
    const botAction = (label, detail, route, payload = {}, danger = true) =>
      button(
        label,
        () =>
          confirmAction(host, label, detail, () => api(`telegram/${route}`, payload), { danger }),
        danger ? 'danger' : 'primary',
      );
    const url = callbackUrl(bot.default_webhook_url);
    const restoring = bot.pending === 'webhook_restore';
    const moving = bot.pending === 'webhook' || restoring;
    function controls() {
      if (moving) {
        const original = callbackUrl(bot.webhook_url);
        const next = callbackUrl(bot.pending_webhook_url);
        return actions(
          botAction(
            restoring ? '重试恢复' : '重试修改',
            el(
              'span',
              { class: 'friend-details' },
              '保留管理员绑定，再次将回调地址设为 ',
              restoring ? original : next,
            ),
            'recover',
            { revision: bot.webhook_revision },
            false,
          ),
          !restoring &&
            botAction(
              '恢复原地址',
              el(
                'span',
                { class: 'friend-details' },
                '取消本次修改，保留管理员绑定，将回调地址恢复为 ',
                original,
              ),
              'webhook/restore',
              { confirm: true, revision: bot.webhook_revision },
              false,
            ),
        );
      }
      if (bot.pending)
        return actions(
          botAction(
            '恢复连接操作',
            '按本地记录重试上一次未完成的 Telegram 操作。',
            'recover',
            {},
            false,
          ),
          botAction(
            '清除本地连接',
            '将清除插件保存的连接和管理员绑定，不会修改 Telegram 的远端 Webhook。',
            'forget',
            { confirm: true },
          ),
        );
      if (!bot.connected) {
        const connect = button('连接机器人', () => botDialog(host, bot, url), 'primary');
        connect.disabled = !url;
        return actions(connect);
      }
      return actions(
        bot.owner_id
          ? botAction('解除绑定', '当前管理员不再能通过此机器人管理邀请，可重新绑定。', 'unpair')
          : button('绑定管理员', () => pairBot(host), 'primary'),
        botAction(
          '断开机器人',
          '将移除插件的 Telegram Webhook 和当前绑定，机器人不再处理邀请。',
          'disconnect',
        ),
      );
    }
    clear(
      body,
      el(
        'div',
        { class: 'stats' },
        K.stat(
          '机器人连接',
          moving ? '等待确认' : bot.connected ? '已连接' : '未连接',
          bot.username ? `@${bot.username}` : null,
          bot.connected && !moving ? 'ok' : 'warn',
        ),
        K.stat(
          '管理员绑定',
          bot.owner_id ? '已绑定' : '未绑定',
          null,
          bot.owner_id ? 'ok' : 'warn',
        ),
      ),
      moving
        ? K.banner(
            'warn',
            restoring
              ? '原地址尚未恢复，机器人暂停处理消息，请重试恢复。'
              : '主站回调同步尚未确认，机器人暂停处理消息，请重试或恢复原地址。',
            !restoring &&
              el(
                'p',
                { class: 'friend-details' },
                '待确认地址 ',
                callbackUrl(bot.pending_webhook_url),
              ),
          )
        : bot.pending
          ? K.banner(
              'warn',
              `有待恢复的${bot.pending === 'connect' ? '连接' : '断开'}操作。请优先恢复，确认不能恢复后再清除本地连接。`,
            )
          : null,
      webhookCard(host, bot, url),
      card('机器人操作', controls()),
    );
  }

  async function diagnostics(host, body, head) {
    const results = await Promise.allSettled([
      api('preflight'),
      api('messages', { action: 'list' }),
      api('export'),
    ]);
    if (!host.isConnected) return;
    const [preflight, queue, report] = results.map((result) => result.value);
    const status = notice();
    const download = button(
      '导出脱敏报告',
      async () => {
        download.disabled = true;
        clear(status);
        try {
          const data = await api('export');
          if (host.isConnected)
            K.download('friend-invite-diagnostics.json', JSON.stringify(data, null, 2));
        } catch (error) {
          showError(status, error);
        } finally {
          download.disabled = false;
        }
      },
      'primary',
    );
    head.append(
      actions(
        button('重新自检', () => router.refresh()),
        download,
      ),
    );
    const checkColumns = [
      cell('检查项', ([name]) => name),
      cell('结果', ([, ok]) => K.status(ok ? 'ok' : 'bad', ok ? '正常' : '异常')),
    ];
    const failed = report?.failed_messages;
    const debug = report?.debug_active;
    const shownAssets = assetNames.map((name) => [name, preflight?.assets?.[name]]);
    const shownTables = tableNames.map((name) => [
      `friend_invite_${name}`,
      preflight?.tables?.[name],
    ]);
    const runtime = preflight?.runtime;
    const attempt = (row, retry) =>
      confirmAction(
        host,
        retry ? '重试失败消息' : '丢弃失败消息',
        retry ? '将此消息重新加入待发送队列。' : '永久移除此失败消息，不会重新发送。',
        () => api('messages', { action: retry ? 'retry' : 'discard', id: row.id }),
        { danger: !retry },
      );
    clear(
      body,
      el(
        'div',
        { class: 'stats' },
        K.stat('失败消息', failed ?? '—', '已停止自动重试的消息总数', 'lead'),
      ),
      status,
      results
        .filter((result) => result.status === 'rejected')
        .map((result) => K.banner('bad', errorText(result.reason))),
      card(
        '部署自检',
        preflight
          ? [
              el(
                'div',
                { class: 'grid-2' },
                el(
                  'div',
                  { class: 'stack' },
                  el('h3', {}, '公开资源'),
                  K.table(checkColumns, shownAssets),
                ),
                el(
                  'div',
                  { class: 'stack' },
                  el('h3', {}, '数据库表'),
                  K.table(checkColumns, shownTables),
                ),
              ),
              el('h3', {}, '运行态'),
              el('p', { class: 'subtle' }, `常驻进程 PID：${runtime?.process_id ?? '—'}`),
              K.table(checkColumns, [
                ['运行接口兼容', runtime?.compatible],
                ['存储目录可写', preflight.storage_writable],
                ['资源锁可访问', preflight.asset_lock_accessible],
                ['已配置应用密钥', preflight.app_key_configured],
                ...Object.entries(runtime?.interfaces || {}),
              ]),
            ]
          : el('p', { class: 'subtle' }, '无法读取部署自检。'),
      ),
      card(
        '调试模式',
        el(
          'p',
          {},
          debug === true
            ? '已开启（开启后最多持续一小时）'
            : debug === false
              ? '已关闭'
              : '无法读取调试状态',
        ),
        debug == null
          ? null
          : actions(
              button(debug ? '关闭调试' : '开启一小时调试', () =>
                confirmAction(
                  host,
                  debug ? '关闭调试' : '开启调试',
                  debug ? '停止记录额外的调试事件。' : '在接下来一小时内记录额外的诊断事件。',
                  () => api('debug', { enabled: !debug }),
                  { danger: false },
                ),
              ),
            ),
      ),
      card(
        '失败通知',
        el('p', { class: 'subtle' }, '最多列出 50 条记录，消息内容不会显示。'),
        queue
          ? K.table(
              [
                cell('消息 ID', (row) => el('code', { class: 'friend-message-id' }, row.id)),
                cell('尝试次数', (row) => row.attempts),
                cell('创建时间', (row) => K.fmt.datetime(row.created_at)),
                cell('操作', (row) =>
                  actions(
                    button('重试', () => attempt(row, true), 'small'),
                    button('丢弃', () => attempt(row, false), 'small danger'),
                  ),
                ),
              ],
              queue.messages,
              '暂无失败通知。',
            )
          : el('p', { class: 'subtle' }, '无法读取失败通知。'),
      ),
    );
  }

  function view(title, description, render) {
    return {
      title,
      async render(main) {
        closeDialog();
        if (!authorized()) return;
        const head = K.pageHead(title, description);
        const body = el(
          'div',
          { class: 'stack' },
          el('p', { role: 'status', class: 'subtle' }, '正在载入…'),
        );
        const host = el('section', { class: 'stack', 'aria-label': title }, head, body);
        main.append(host);
        try {
          await render(host, body, head);
        } catch (error) {
          if (host.isConnected)
            clear(
              body,
              K.banner('bad', errorText(error)),
              actions(button('重试', () => router.refresh())),
            );
        }
      },
    };
  }

  // Clear unsaved credentials before the router detaches the settings page.
  window.addEventListener('hashchange', () => {
    const token = page.querySelector('[name=api_token]');
    if (token) token.value = '';
  });
  const router = K.router({
    nav,
    main: page,
    fallback: 'invites',
    pages: Object.assign(Object.create(null), {
      invites: view('邀请', '按套餐和期限创建一次性注册链接，查看领取进度。', invites),
      settings: view(
        '设置',
        '管理注册入口、赠送套餐、邀请邮件与 Cloudflare Access 名单。',
        settings,
      ),
      telegram: view('Telegram', '管理机器人绑定和主站回调。', telegram),
      debug: view('诊断', '检查部署、处理失败通知并导出脱敏报告。', diagnostics),
    }),
  });
  window.addEventListener('storage', (event) => {
    if (event.key === tokenKey || event.key === null) authorized();
  });
  window.addEventListener('focus', probeSession);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) void probeSession();
  });
  window.setInterval(authorized, 1000);
  window.setInterval(probeSession, 30000);
  clear(header, K.header({ title: '好友邀请' }));
  void check();
})();
