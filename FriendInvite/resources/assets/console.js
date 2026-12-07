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

  async function copy(host, value, field) {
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
      if (current()) K.toast('已复制', 'ok');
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
    field.focus();
    field.select();
    try {
      if (document.execCommand?.('copy')) {
        fallback?.dismiss();
        K.toast('已复制', 'ok');
        return;
      }
    } catch {
      // Clipboard access is optional; keep the visible field selected.
    }
    K.toast('复制失败，请手动复制选中的文字', 'warn');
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
    const email = input('email', '', { name: 'email', maxlength: 254, autocomplete: 'off' });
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
      K.field('限定邮箱（可选）', email, null, 'full'),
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
      if (submit.disabled) return;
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
    create.disabled = !!blocked || (noPlans && !pendingCreates.size);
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
        cell('状态', (row) => K.status(states[row.state]?.[1], states[row.state]?.[0] || '未知')),
        cell('邮箱', (row) =>
          el(
            'div',
            { class: 'friend-cell-text' },
            row.email ? `限定：${row.email}` : null,
            row.email && row.used_email ? '\n' : null,
            row.used_email ? `领取：${row.used_email}` : null,
            row.email || row.used_email ? null : '—',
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
      noPlans
        ? K.banner('warn', '请先在设置中选择至少一个可赠送的套餐。')
        : !data.config.accepting
          ? K.banner('warn', '好友注册已暂停，启用后方可领取邀请。')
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
    };
    const remember = () => {
      current.accepting = accepting.querySelector('input').checked;
      current.invite_days = days.value;
      current.register_url = register.value;
      markDirty();
    };
    [accepting, days, register].forEach((field) => field.addEventListener('input', remember));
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
      if (current.saving || !authorized()) return;
      remember();
      const { accepting, invite_days, register_url, revision } = current;
      const plan_ids = [...plans.querySelectorAll('[name="plan_ids"]:checked')].map(({ value }) =>
        Number(value),
      );
      saving(true);
      current.error = '';
      clear(status);
      try {
        await api('settings', {
          accepting,
          invite_days: Number(invite_days),
          register_url,
          plan_ids,
          revision,
        });
        if (draft !== current) return;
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

  function connectBot(host) {
    const token = input('password', '', {
      name: 'token',
      maxlength: 240,
      required: true,
      autocomplete: 'new-password',
    });
    const status = notice();
    const submit = el('button', { type: 'submit', class: 'primary' }, '连接机器人');
    const handle = modal(
      host,
      '连接机器人',
      el(
        'form',
        {
          onsubmit: async (event) => {
            event.preventDefault();
            if (submit.disabled || !handle.alive()) return;
            if (!token.value.trim()) {
              clear(status, K.banner('warn', '请输入独立机器人的 Token。'));
              return;
            }
            submit.disabled = token.disabled = true;
            clear(status);
            try {
              await api('telegram/connect', { token: token.value.trim() });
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
              token.value = '';
              submit.disabled = token.disabled = false;
            }
          },
        },
        K.field('机器人 Token', token, '请使用专用机器人，不要复用 XBoard 的机器人。'),
        status,
        el(
          'div',
          { class: 'dialog-actions' },
          button('取消', () => handle.dismiss()),
          submit,
        ),
      ),
    );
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
    clear(
      body,
      el(
        'div',
        { class: 'stats' },
        K.stat(
          '机器人连接',
          bot.connected ? '已连接' : '未连接',
          bot.username ? `@${bot.username}` : null,
          bot.connected ? 'ok' : 'warn',
        ),
        K.stat(
          '管理员绑定',
          bot.owner_id ? '已绑定' : '未绑定',
          null,
          bot.owner_id ? 'ok' : 'warn',
        ),
      ),
      bot.pending
        ? K.banner(
            'warn',
            `有待恢复的${bot.pending === 'connect' ? '连接' : '断开'}操作。请优先恢复，确认不能恢复后再清除本地连接。`,
          )
        : null,
      card(
        '机器人操作',
        bot.webhook_url
          ? el(
              'p',
              { class: 'subtle friend-details' },
              'Webhook：',
              validUrl(bot.webhook_url) || '—',
            )
          : null,
        bot.pending
          ? actions(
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
            )
          : bot.connected
            ? actions(
                bot.owner_id
                  ? botAction(
                      '解除绑定',
                      '当前管理员不再能通过此机器人管理邀请，可重新绑定。',
                      'unpair',
                    )
                  : button('绑定管理员', () => pairBot(host), 'primary'),
                botAction(
                  '断开机器人',
                  '将移除插件的 Telegram Webhook 和当前绑定，机器人不再处理邀请。',
                  'disconnect',
                ),
              )
            : actions(button('连接机器人', () => connectBot(host), 'primary')),
      ),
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

  const router = K.router({
    nav,
    main: page,
    fallback: 'invites',
    pages: Object.assign(Object.create(null), {
      invites: view('邀请', '按套餐和期限创建一次性注册链接，查看领取进度。', invites),
      settings: view('设置', '配置允许赠送的套餐、注册入口和默认邀请有效期。', settings),
      telegram: view('Telegram', '连接专用机器人、绑定管理员并恢复未完成的连接操作。', telegram),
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
