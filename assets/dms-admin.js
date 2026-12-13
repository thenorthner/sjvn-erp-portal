/* DMS administration (dms_admin.php). Talks only to dms_admin_api.php; the server checks every action again.
   Every piece of data reaches the page through textContent or attributes, never as HTML. */
(function () {
  'use strict';

  const API = 'dms_admin_api.php';
  const GB = 1024 * 1024 * 1024;
  const bootEl = document.getElementById('dms-admin-boot');
  if (!bootEl) return;
  let boot = {};
  try { boot = JSON.parse(bootEl.textContent || '{}'); } catch (e) { boot = {}; }
  const isSuper = boot.isSuper === true;
  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  const csrf = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

  const $ = id => document.getElementById(id);
  const content = $('content');
  const viewH = $('view-h');
  const viewLine = $('view-line');
  const flashEl = $('flash');
  const headBtn = $('head-action');

  /* ------------------------------------------------------------------ state */
  const state = { data: null, bg: null, view: 'overview', loaded: false };

  /* ------------------------------------------------------------------ small helpers */
  function el(tag, attrs, ...kids) {
    const n = document.createElement(tag);
    if (attrs) {
      for (const [k, v] of Object.entries(attrs)) {
        if (v === null || v === undefined || v === false) continue;
        if (k === 'class') n.className = v;
        else if (k === 'text') n.textContent = v;
        else if (k === 'hidden') n.hidden = true;
        else if (k.startsWith('on') && typeof v === 'function') n.addEventListener(k.slice(2), v);
        else if (k === 'dataset') Object.assign(n.dataset, v);
        else n.setAttribute(k, v === true ? '' : String(v));
      }
    }
    for (const kid of kids.flat()) {
      if (kid === null || kid === undefined || kid === false) continue;
      n.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
    }
    return n;
  }
  const clear = n => { while (n.firstChild) n.removeChild(n.firstChild); return n; };
  const num = v => { const n = Number(v); return Number.isFinite(n) ? n : 0; };

  function fmtBytes(n) {
    n = num(n);
    const u = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0, f = n;
    while (f >= 1024 && i < u.length - 1) { f /= 1024; i++; }
    if (i === 0) return n + ' B';
    return (f < 10 ? f.toFixed(1) : Math.round(f).toLocaleString('en-IN')) + ' ' + u[i];
  }
  /* bytes → the number shown in a "GB" field: at most 2 decimals, rounded up so a minimum is never undercut */
  const toGb = (bytes, up) => {
    const g = num(bytes) / GB;
    const r = (up ? Math.ceil(g * 100 - 1e-9) : Math.round(g * 100)) / 100;
    return String(r);
  };
  const pct = (used, total) => (num(total) > 0 ? Math.min(100, Math.round((num(used) / num(total)) * 100)) : (num(used) > 0 ? 100 : 0));

  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function fmtDate(s) {
    const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || ''));
    if (!m) return s ? String(s) : '';
    return `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${m[1]}, ${m[4]}:${m[5]}`;
  }
  const roleName = r => ({ project_admin: 'Project Admin', dept_admin: 'Department Admin', auditor: 'Auditor', contributor: 'Contributor', viewer: 'Viewer' }[r] || r);
  const person = p => (p.employee_id ? `${p.name} (${p.employee_id})` : String(p.name || 'Unknown'));

  /* a used/total bar: the bar is decoration, the words next to it carry the numbers */
  function bar(used, total, label) {
    const p = pct(used, total);
    const level = p >= 95 ? ' dms-bar--full' : p >= 80 ? ' dms-bar--high' : '';
    const fill = el('span', { class: 'dms-bar__fill' });
    fill.style.width = p + '%';
    return el('div', { class: 'dms-meter' },
      el('div', { class: 'dms-bar' + level, 'aria-hidden': 'true' }, fill),
      el('span', { class: 'dms-meter__text' }, label || `${fmtBytes(used)} of ${fmtBytes(total)} (${p}%)`));
  }

  /* ------------------------------------------------------------------ messages */
  function flash(msg, ok) {
    if (!flashEl) return;
    flashEl.textContent = msg || '';
    flashEl.classList.toggle('flash--err', !!msg && !ok);
  }
  function focusHead() {
    if (!viewH) return;
    viewH.focus({ preventScroll: true });
    window.scrollTo({ top: 0 });
  }

  /* ------------------------------------------------------------------ API */
  class ApiError extends Error { constructor(msg, status) { super(msg); this.status = status; } }

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({ action }, params || {}));
    const opt = { method: body ? 'POST' : 'GET', headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (body) {
      opt.headers['Content-Type'] = 'application/json';
      opt.headers['X-CSRF-Token'] = csrf;
      opt.body = JSON.stringify(body);
    }
    let res;
    try { res = await fetch(`${API}?${q.toString()}`, opt); } catch (e) {
      throw new ApiError('The connection failed. Nothing was changed. Check your network and try again.', 0);
    }
    let data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    if (res.status === 401) { sessionEnded(); throw new ApiError('Your session has ended. Sign in again.', 401); }
    if (!res.ok) {
      const msg = res.status === 404
        ? 'That item was not found, or you no longer manage it. The page has been refreshed.'
        : (data && typeof data.error === 'string' ? data.error : 'Something went wrong on the server. Nothing was changed.');
      throw new ApiError(msg, res.status);
    }
    return data || {};
  }

  function sessionEnded() {
    if (!content) return;
    clear(content).append(el('section', { class: 'panel-box dms-empty', 'aria-labelledby': 'se-h' },
      el('h2', { id: 'se-h', text: 'Your session has ended' }),
      el('p', { text: 'You were signed out after a period without activity. Nothing more was changed.' }),
      el('div', { class: 'btn-row' }, el('a', { class: 'btn btn--primary', href: 'login.php', text: 'Sign in again' }))));
    if (headBtn) headBtn.hidden = true;
    flash('');
    focusHead();
  }

  /* the API answers 404 when the person does not (or no longer) manage anything */
  function noAccess() {
    clear(content).append(el('section', { class: 'panel-box dms-empty', 'aria-labelledby': 'na-h' },
      el('h2', { id: 'na-h', text: 'You do not manage any DMS projects' }),
      el('p', { text: 'This page is for Super Admins and Project Admins. Your account does not have either role now, so there is nothing to manage here.' }),
      el('p', { text: 'If you need to manage a project, ask the IT department (Super Admin) to make you its Project Admin.' }),
      el('div', { class: 'btn-row' },
        boot.hasDms ? el('a', { class: 'btn btn--primary', href: 'dms.php', text: 'Go to your documents' }) : null,
        el('a', { class: 'btn btn--secondary', href: 'user_dashboard.php', text: 'Back to your dashboard' }))));
    document.querySelectorAll('.app-side button.app-nav[data-view]').forEach(b => { b.hidden = true; });   // the Sign out button (data-signout) stays
    if (headBtn) headBtn.hidden = true;
    flash('');
  }

  /* ------------------------------------------------------------------ views */
  const heads = {
    overview: ['DMS administration', 'Projects, departments, storage and administrator roles.'],
    'project:create': ['Create project', 'Give a new project its storage from the organisation pool.'],
    'project:edit': ['Edit project', 'Change the name, storage, document-access policy or status of a project.'],
    'workspace:create': ['Add department', 'Create a department workspace inside a project.'],
    'workspace:edit': ['Edit department', 'Change a department\'s storage quota, or archive it.'],
    roles: ['Roles and people', 'Who runs each project and department.'],
    org: ['Storage pool', 'The storage the whole organisation shares among its projects.'],
    approvals: ['Approvals', 'Changes that need a second Super Admin before they take effect.'],
    keys: ['Encryption keys', 'Which key protects the stored files, and whether it works.'],
    bg: ['Break-glass access', 'Emergency, time-limited read access for a Super Admin, approved by a second Super Admin.'],
    retention: ['Retention rules', 'How long each type of document must be kept, and legal holds.'],
    bulk: ['Bulk setup and imports', 'Many projects and departments from one CSV file, and the history of document imports.']
  };

  function show(view, mode, keepFlash) {
    if (!content.querySelector(`.app-view[data-view="${view}"]`)) view = 'overview';
    if (!keepFlash) flash('');
    state.view = view;
    content.querySelectorAll('.app-view').forEach(v => { v.hidden = v.dataset.view !== view; });
    document.querySelectorAll('.app-side [data-view]').forEach(b => {
      // an edit screen has no menu entry of its own: nothing is marked current then
      const on = b.dataset.view === view && (!b.dataset.mode || b.dataset.mode === mode);
      if (on) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current');
    });
    const h = heads[mode ? `${view}:${mode}` : view] || heads.overview;
    viewH.textContent = h[0];
    if (viewLine) viewLine.textContent = h[1];
    if (headBtn) headBtn.hidden = view !== 'overview';
  }

  function go(view, mode, opts) {
    opts = opts || {};
    if (!state.data && view !== 'overview') { flash('Still loading. Try again in a moment.', false); return; }
    if (view === 'project') prepProject(mode, opts.id);
    if (view === 'workspace') prepWorkspace(mode, opts.id, opts.projectId);
    if (view === 'roles') prepRoles(opts);
    if (view === 'org') prepOrg();
    if (view === 'bg') { prepBg(); loadBg(); }
    if (view === 'bulk') loadBulk();
    if (view === 'retention') loadRetention();
    if (view === 'keys') loadKeys();
    if (view === 'approvals') loadApprovals();
    show(view, view === 'project' || view === 'workspace' ? mode || 'create' : null, opts.keepFlash);
    focusHead();
  }

  /* ------------------------------------------------------------------ data */
  const projects = () => (state.data && Array.isArray(state.data.projects) ? state.data.projects : []);
  const findProject = id => projects().find(p => p.id === id) || null;
  function findWs(id) {
    for (const p of projects()) {
      const w = (p.workspaces || []).find(x => x.id === id);
      if (w) return { ws: w, project: p };
    }
    return null;
  }

  async function loadOverview(keepView) {
    try {
      state.data = await api('overview');
      state.loaded = true;
    } catch (e) {
      if (e.status === 404) { noAccess(); return false; }
      if (e.status === 401) return false;
      const ld = $('ov-loading');
      if (ld) { ld.textContent = e.message; ld.hidden = false; }
      flash(e.message, false);
      return false;
    }
    renderOverview();
    fillSelects();
    if (state.view === 'roles') renderRoleList();
    if (state.view === 'org') prepOrg();
    apCount();
    if (!keepView) show('overview', null, true);
    return true;
  }

  /* ------------------------------------------------------------------ overview */
  function renderOverview() {
    const d = state.data;
    const ps = projects();
    const loading = $('ov-loading');
    if (loading) loading.hidden = true;

    const totals = ps.reduce((t, p) => {
      t.quota += num(p.quota_bytes); t.alloc += num(p.allocated_bytes); t.used += num(p.used_bytes);
      t.ws += (p.workspaces || []).length; return t;
    }, { quota: 0, alloc: 0, used: 0, ws: 0 });

    const kpis = clear($('ov-kpis'));
    const kpi = (dt, dd, note) => el('div', { class: 'kpi' }, el('dt', { text: dt }), el('dd', { text: dd }), note ? el('p', { class: 'kpi__note', text: note }) : null);
    const pool = clear($('ov-pool'));
    if (isSuper && d.org) {
      const q = num(d.org.quota), a = num(d.org.allocated);
      kpis.append(
        kpi('Organisation pool', fmtBytes(q)),
        kpi('Given to projects', fmtBytes(a), `${pct(a, q)}% of the pool`),
        kpi('Used by documents', fmtBytes(totals.used), `${pct(totals.used, q)}% of the pool`),
        kpi('Projects', String(ps.length), `${totals.ws} ${totals.ws === 1 ? 'department' : 'departments'}`));
      // the text index's queue: a long one means more workers are needed (docs/dms-operations.md)
      if (d.text_backlog) {
        const tb = d.text_backlog;
        kpis.append(kpi('Waiting for search text', String(num(tb.waiting)), num(tb.reading) ? `${num(tb.reading)} being read now` : 'Files whose words are not searchable yet'));
      }
      pool.append(
        el('div', { class: 'dms-pool__row' }, el('b', { text: 'Pool given to projects' }), bar(a, q)),
        el('div', { class: 'dms-pool__row' }, el('b', { text: 'Pool used by documents' }), bar(totals.used, q)));
      pool.hidden = false;
    } else {
      kpis.append(
        kpi(ps.length === 1 ? 'Project you manage' : 'Projects you manage', String(ps.length)),
        kpi('Departments', String(totals.ws)),
        kpi('Storage of your projects', fmtBytes(totals.quota), `${fmtBytes(totals.alloc)} given to departments`),
        kpi('Used by documents', fmtBytes(totals.used), `${pct(totals.used, totals.quota)}% of your projects' storage`));
      pool.hidden = true;
    }
    kpis.hidden = false;

    const wrap = clear($('ov-projects'));
    if (!ps.length) {
      wrap.append(el('section', { class: 'panel-box dms-empty', 'aria-labelledby': 'np-h' },
        el('h2', { id: 'np-h', text: 'No projects yet' }),
        el('p', { text: isSuper ? 'Create the first project, give it storage from the pool, then add its departments.' : 'You are not the Project Admin of any project now.' }),
        isSuper ? el('div', { class: 'btn-row' }, el('button', { class: 'btn btn--primary', type: 'button', text: 'Create project', onclick: () => go('project', 'create') })) : null));
      return;
    }
    ps.forEach(p => wrap.append(projectPanel(p)));
  }

  function projectPanel(p) {
    const hid = `p-${p.id}-h`;
    const closed = p.status !== 'active';
    const reads = num(p.project_admin_reads_content) === 1;
    const ws = p.workspaces || [];

    const tags = el('p', { class: 'dms-tags' },
      el('span', { class: 'dms-tag' + (closed ? ' dms-tag--muted' : ' dms-tag--ok'), text: closed ? 'Closed: read-only' : 'Open' }),
      el('span', { class: 'dms-tag' + (reads ? ' dms-tag--warn' : ''), text: reads ? 'Project Admin may read documents: On' : 'Project Admin may read documents: Off' }));

    const actions = el('div', { class: 'btn-row dms-actions' },
      isSuper ? el('button', { class: 'btn btn--secondary btn--sm', type: 'button', 'aria-label': `Edit project ${p.code}`, text: 'Edit project', onclick: () => go('project', 'edit', { id: p.id }) }) : null,
      el('button', { class: 'btn btn--secondary btn--sm', type: 'button', 'aria-label': `Add a department to ${p.code}`, text: 'Add department', onclick: () => go('workspace', 'create', { projectId: p.id }) }),
      isSuper ? el('button', { class: 'btn btn--secondary btn--sm', type: 'button', 'aria-label': `Add a Project Admin to ${p.code}`, text: 'Add Project Admin', onclick: () => go('roles', null, { role: 'project_admin', projectId: p.id }) }) : null);

    const admins = p.project_admins || [];
    const adminList = el('div', { class: 'dms-admins' }, el('b', { text: 'Project Admins: ' }));
    if (!admins.length) adminList.append(el('span', { class: 'dms-muted', text: 'none yet' }));
    else adminList.append(el('ul', { class: 'dms-people', role: 'list' }, admins.map(a => el('li', null,
      el('span', { text: person(a) }),
      isSuper ? revokeBtn(a.id, `${person(a)} as Project Admin of ${p.code}`) : null))));

    let table;
    if (!ws.length) {
      table = el('p', { class: 'dms-muted', text: 'No departments yet. Use Add department to create the first one.' });
    } else {
      table = el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
        el('caption', { class: 'sr-only', text: `Departments of ${p.code}: storage, files, members and Department Admins` }),
        el('thead', null, el('tr', null,
          el('th', { scope: 'col', text: 'Department' }),
          el('th', { scope: 'col', text: 'Storage used' }),
          el('th', { scope: 'col', class: 'num', text: 'Files' }),
          el('th', { scope: 'col', class: 'num', text: 'Members' }),
          el('th', { scope: 'col', text: 'Department Admins' }),
          el('th', { scope: 'col', text: 'Status' }),
          el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))),
        el('tbody', null, ws.map(w => wsRow(p, w)))));
    }

    return el('section', { class: 'panel-box dms-project', 'aria-labelledby': hid },
      el('div', { class: 'dms-project__head' },
        el('div', null,
          el('h2', { id: hid }, el('span', { class: 'dms-code', text: p.code }), ' ', p.name),
          tags),
        actions),
      el('div', { class: 'dms-project__quota' },
        el('div', { class: 'dms-pool__row' }, el('b', { text: 'Given to departments' }), bar(p.allocated_bytes, p.quota_bytes)),
        el('div', { class: 'dms-pool__row' }, el('b', { text: 'Used by documents' }), bar(p.used_bytes, p.quota_bytes))),
      adminList,
      table);
  }

  /* Dept Admins are appointed only by a Project Admin of the project (grant_role enforces it), never by a Super Admin
     as such, so the UI says who the next step belongs to instead of offering a button that is always refused. */
  function nextStepAfterDept(p) {
    if (!p || p.can_appoint) return 'Next, give it a Department Admin.';
    const pas = p.project_admins || [];
    return pas.length
      ? `Next, a Project Admin of ${p.code} (${pas.map(person).join(', ')}) appoints its Department Admin.`
      : `Next, give ${p.code} a Project Admin: they appoint the Department Admins.`;
  }

  function wsRow(p, w) {
    const archived = w.status !== 'active';
    const das = w.dept_admins || [];
    const label = `${p.code} / ${w.department}`;
    return el('tr', null,
      el('th', { scope: 'row', text: w.department }),
      el('td', { class: 'dms-td-bar' }, bar(num(w.used_bytes) + num(w.reserved_bytes), w.quota_bytes)),
      el('td', { class: 'num', text: String(num(w.files)) }),
      el('td', { class: 'num', text: String(num(w.members)) }),
      el('td', null, das.length
        ? el('ul', { class: 'dms-people', role: 'list' }, das.map(a => el('li', null, el('span', { text: person(a) }), revokeBtn(a.id, `${person(a)} as Department Admin of ${label}`))))
        : el('span', { class: 'dms-muted', text: p.can_appoint ? 'None: add one' : ((p.project_admins || []).length ? 'None yet: a Project Admin adds one' : 'None yet: needs a Project Admin first') })),
      el('td', null, el('span', { class: 'dms-tag' + (archived ? ' dms-tag--muted' : ' dms-tag--ok'), text: archived ? 'Archived' : 'Active' })),
      el('td', null, el('div', { class: 'row-actions' },
        el('button', { class: 'btn btn--secondary btn--sm', type: 'button', 'aria-label': `Edit ${label}`, text: 'Edit', onclick: () => go('workspace', 'edit', { id: w.id }) }),
        p.can_appoint ? el('button', { class: 'btn btn--secondary btn--sm', type: 'button', 'aria-label': `Add a Department Admin to ${label}`, text: 'Add Dept Admin', onclick: () => go('roles', null, { role: 'dept_admin', wsId: w.id }) }) : null)));
  }

  function revokeBtn(id, what) {
    return el('button', {
      class: 'btn btn--secondary btn--sm btn--danger dms-revoke', type: 'button', 'aria-label': `Remove ${what}`, text: 'Remove',
      onclick: async ev => {
        if (!confirm(`Remove ${what}?\n\nThey lose this role on their next page load and are told about it.`)) return;
        const b = ev.currentTarget;
        b.disabled = true;
        try {
          await api('revoke_role', { id: num(id) });
          await loadOverview(true);
          flash(`Removed ${what}.`, true);
        } catch (e) {
          flash(e.message, false);
          if (e.status === 404) await loadOverview(true);
        } finally { b.disabled = false; }
      }
    });
  }

  /* ------------------------------------------------------------------ selects shared by the forms */
  function fillSelect(sel, firstLabel, groups) {
    if (!sel) return;
    const keep = sel.value;
    clear(sel).append(el('option', { value: '', text: firstLabel }));
    groups.forEach(g => {
      if (g.label) sel.append(el('optgroup', { label: g.label }, g.options.map(o => el('option', { value: o.value, text: o.text }))));
      else g.options.forEach(o => sel.append(el('option', { value: o.value, text: o.text })));
    });
    if ([...sel.options].some(o => o.value === keep)) sel.value = keep;
  }

  function fillSelects() {
    const ps = projects();
    const pOpts = ps.map(p => ({ value: p.id, text: `${p.code}: ${p.name}${p.status !== 'active' ? ' (closed)' : ''}` }));
    fillSelect($('wf-project'), '(Choose a project)', [{ options: pOpts }]);
    fillSelect($('rf-project'), '(Choose a project)', [{ options: pOpts }]);
    const groupsOf = list => list.filter(p => (p.workspaces || []).length).map(p => ({
      label: `${p.code}: ${p.name}`,
      options: p.workspaces.map(w => ({ value: w.id, text: `${p.code} / ${w.department}${w.status !== 'active' ? ' (archived)' : ''}` }))
    }));
    const wsGroups = groupsOf(ps);
    // only departments whose Dept Admin this person may appoint (Project Admin of that project)
    fillSelect($('rf-ws'), '(Choose a department)', groupsOf(ps.filter(p => p.can_appoint)));
    fillSelect($('bf-ws'), '(Choose a department)', wsGroups);
    const dl = $('wf-dept-list');
    if (dl) clear(dl).append(...(state.data.departments || []).map(d => el('option', { value: d })));
    if (rf) roleScope();
  }

  /* ------------------------------------------------------------------ forms: common */
  function resetErrors(form) {
    form.querySelectorAll('[aria-invalid="true"]').forEach(f => f.removeAttribute('aria-invalid'));
    form.querySelectorAll('.field__error').forEach(e => { e.hidden = true; });
    const st = form.querySelector('[data-form-status]');
    if (st) st.textContent = '';
  }
  function formStatus(form, msg) {
    const st = form.querySelector('[data-form-status]');
    if (st) st.textContent = msg || '';
  }
  /* system.js checks the fields of form.form on submit and marks the ones to fix; this only sends a valid form */
  function onSubmit(form, handler) {
    if (!form) return;
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.checkValidity()) return;
      const btn = form.querySelector('[type="submit"]');
      if (btn && btn.disabled) return;
      if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
      formStatus(form, 'Saving…');
      try {
        await handler(form);
      } catch (err) {
        formStatus(form, err.message);
        flash(err.message, false);
        if (err.status === 404) await loadOverview(true);
      } finally {
        if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
      }
    });
  }
  const setMode = (fieldEl, on) => {
    if (!fieldEl) return;
    fieldEl.hidden = !on;
    fieldEl.querySelectorAll('input, select, textarea').forEach(i => { i.disabled = !on; });
  };
  async function done(msg) {
    await loadOverview(true);
    show('overview', null, true);
    flash(msg, true);
    focusHead();
  }

  /* ------------------------------------------------------------------ project form (Super Admin) */
  const pf = $('projectForm');
  function prepProject(mode, id) {
    if (!pf) return;
    pf.reset();
    resetErrors(pf);
    const p = mode === 'edit' ? findProject(id) : null;
    pf.dataset.mode = p ? 'edit' : 'create';
    $('pf-id').value = p ? p.id : '';
    setMode($('pf-code-field'), !p);
    setMode($('pf-policy'), !!p);
    setMode($('pf-status'), !!p);
    $('pf-h').textContent = p ? `Edit ${p.code}` : 'New project';
    $('pf-submit').textContent = p ? 'Save changes' : 'Create project';
    const q = $('pf-quota');
    const hint = $('pf-quota-hint');
    const org = state.data.org || { quota: 0, allocated: 0 };
    const tsel = $('pf-template'), tpls = state.data.folder_templates || {};
    tsel.textContent = '';
    Object.keys(tpls).forEach(k => {
      const o = document.createElement('option');
      o.value = k;
      o.textContent = tpls[k].label;
      tsel.appendChild(o);
    });
    tsel.value = (p && p.folder_template) || 'standard';
    tsel.dataset.initial = tsel.value;
    const thint = $('pf-template-hint');
    const showTpl = () => {
      const t = tpls[tsel.value];
      thint.textContent = (t ? 'Folders: ' + t.folders.join(', ') + '. ' : '') + (p ? 'A change applies to departments added from now on.' : 'Each folder gets a checklist of the documents it should hold.');
    };
    tsel.onchange = showTpl;
    showTpl();
    tsel.closest('.field').hidden = !Object.keys(tpls).length;
    if (p) {
      $('pf-name').value = p.name;
      q.value = toGb(p.quota_bytes);
      q.dataset.initial = q.value;
      q.min = toGb(p.allocated_bytes, true);
      const free = num(org.quota) - num(org.allocated);
      hint.textContent = `At least ${fmtBytes(p.allocated_bytes)} (already given to its departments). ${fmtBytes(free)} of the pool is still free.`;
      $('pf-reads').checked = num(p.project_admin_reads_content) === 1;
      $('pf-reads').dataset.initial = $('pf-reads').checked ? '1' : '0';
      $(p.status === 'active' ? 'pf-st-active' : 'pf-st-closed').checked = true;
    } else {
      q.value = '';
      q.dataset.initial = '';
      q.min = '0';
      hint.textContent = `Taken from the organisation's storage pool: ${fmtBytes(num(org.quota) - num(org.allocated))} is free.`;
    }
  }
  onSubmit(pf, async form => {
    const mode = form.dataset.mode;
    const q = $('pf-quota');
    if (mode === 'create') {
      const code = $('pf-code').value.trim().toUpperCase();
      await api('create_project', { code, name: $('pf-name').value.trim(), quota_gb: num(q.value), folder_template: $('pf-template').value });
      await done(`Project ${code} created. Now add its departments.`);
      return;
    }
    const p = findProject($('pf-id').value);
    if (!p) throw new ApiError('That project was not found. The page has been refreshed.', 404);
    const reads = $('pf-reads').checked;
    const statusEl = form.querySelector('input[name="status"]:checked');
    const status = statusEl ? statusEl.value : p.status;
    if (reads && $('pf-reads').dataset.initial !== '1'
        && !confirm(`Let the Project Admins of ${p.code} read the documents of all its departments?\n\nDepartment Admins are not asked. Every opening is logged.`)) {
      formStatus(form, 'Not saved.');
      return;
    }
    if (status === 'closed' && p.status === 'active'
        && !confirm(`Close ${p.code}? Every department becomes read-only until the project is reopened.`)) {
      formStatus(form, 'Not saved.');
      return;
    }
    const body = { id: p.id, name: $('pf-name').value.trim(), project_admin_reads_content: reads, status };
    if (q.value !== q.dataset.initial) body.quota_gb = num(q.value);
    if ($('pf-template').value !== $('pf-template').dataset.initial) body.folder_template = $('pf-template').value;
    const res = await api('update_project', body);
    await done(res && res.pending ? res.note : `Project ${p.code} saved.`);
  });

  /* ------------------------------------------------------------------ workspace form */
  const wf = $('wsForm');
  function wsProjectHint() {
    const p = findProject($('wf-project').value);
    const h = $('wf-project-hint');
    if (!p) { h.textContent = ''; return; }
    const free = num(p.quota_bytes) - num(p.allocated_bytes);
    h.textContent = `${fmtBytes(free)} of ${p.code}'s ${fmtBytes(p.quota_bytes)} is not yet given to a department.` + (p.status !== 'active' ? ' This project is closed.' : '');
  }
  function prepWorkspace(mode, id, projectId) {
    if (!wf) return;
    wf.reset();
    resetErrors(wf);
    const f = mode === 'edit' ? findWs(id) : null;
    wf.dataset.mode = f ? 'edit' : 'create';
    $('wf-id').value = f ? f.ws.id : '';
    setMode($('wf-project-field'), !f);
    setMode($('wf-dept-field'), !f);
    setMode($('wf-status'), !!f);
    $('wf-h').textContent = f ? `Edit ${f.project.code} / ${f.ws.department}` : 'Add a department';
    $('wf-submit').textContent = f ? 'Save changes' : 'Add department';
    const q = $('wf-quota');
    const hint = $('wf-quota-hint');
    const sum = $('wf-summary');
    if (f) {
      const used = num(f.ws.used_bytes) + num(f.ws.reserved_bytes);
      const free = num(f.project.quota_bytes) - num(f.project.allocated_bytes);
      q.value = toGb(f.ws.quota_bytes);
      q.dataset.initial = q.value;
      q.min = toGb(used, true);
      hint.textContent = `At least ${fmtBytes(used)} (already used, counting every version and the recycle bin). Up to ${fmtBytes(num(f.ws.quota_bytes) + free)} is possible in this project.`;
      clear(sum).append(el('b', { text: 'Now: ' }), `${fmtBytes(used)} used of ${fmtBytes(f.ws.quota_bytes)}, ${num(f.ws.files)} files, ${num(f.ws.members)} members.`);
      sum.hidden = false;
      $(f.ws.status === 'active' ? 'wf-st-active' : 'wf-st-archived').checked = true;
    } else {
      sum.hidden = true;
      q.value = '';
      q.dataset.initial = '';
      q.min = '0';
      hint.textContent = 'Counts every version of every file and the recycle bin.';
      const ps = projects();
      $('wf-project').value = projectId && findProject(projectId) ? projectId : (ps.length === 1 ? ps[0].id : '');
      wsProjectHint();
    }
  }
  if (wf) $('wf-project').addEventListener('change', wsProjectHint);
  onSubmit(wf, async form => {
    const q = $('wf-quota');
    if (form.dataset.mode === 'create') {
      const p = findProject($('wf-project').value);
      const dept = $('wf-dept').value.trim();
      await api('create_workspace', { project_id: $('wf-project').value, department: dept, quota_gb: num(q.value) });
      await done(`${p ? p.code + ' / ' : ''}${dept} created with its standard folders. ${nextStepAfterDept(p)}`);
      return;
    }
    const f = findWs($('wf-id').value);
    if (!f) throw new ApiError('That department was not found. The page has been refreshed.', 404);
    const statusEl = form.querySelector('input[name="status"]:checked');
    const status = statusEl ? statusEl.value : f.ws.status;
    const label = `${f.project.code} / ${f.ws.department}`;
    if (status === 'archived' && f.ws.status === 'active' && !confirm(`Archive ${label}? It becomes read-only until it is made active again.`)) {
      formStatus(form, 'Not saved.');
      return;
    }
    const body = { id: f.ws.id, status };
    if (q.value !== q.dataset.initial) body.quota_gb = num(q.value);
    await api('update_workspace', body);
    await done(`${label} saved.`);
  });

  /* ------------------------------------------------------------------ roles */
  const rf = $('roleForm');
  let lookupTimer = 0, lookupSeq = 0;

  function roleScope() {
    const role = $('rf-role').value;
    setMode($('rf-project-field'), role === 'project_admin' || role === 'auditor');
    setMode($('rf-ws-field'), role === 'dept_admin');
    const ps = $('rf-project');
    // an auditor may cover the whole organisation (no project) or one project
    ps.required = role === 'project_admin';
    const first = ps.options[0];
    if (first) first.textContent = role === 'auditor' ? 'Whole organisation (every project)' : '(Choose a project)';
    const wsSel = $('rf-ws'), wsFirst = wsSel.options[0];
    if (wsFirst) wsFirst.textContent = wsSel.options.length > 1 ? '(Choose a department)'
      : '(None: only a Project Admin of the project can appoint its Department Admin)';
  }

  function prepRoles(opts) {
    if (!rf) return;
    rf.reset();
    resetErrors(rf);
    clearResults('');
    $('rf-q').value = '';
    const rs = $('rf-role');
    if (opts.role && [...rs.options].some(o => o.value === opts.role)) rs.value = opts.role;
    else if (!isSuper) rs.value = 'dept_admin';
    roleScope();
    if (opts.projectId) $('rf-project').value = opts.projectId;
    if (opts.wsId) $('rf-ws').value = opts.wsId;
    renderRoleList();
  }

  function clearResults(msg) {
    const list = clear($('rf-results-list'));
    $('rf-results').hidden = true;
    $('rf-count').textContent = msg || '';
    return list;
  }

  async function lookup() {
    const q = $('rf-q').value.trim();
    const seq = ++lookupSeq;
    if (q.length < 2) { clearResults(q.length ? 'Type at least 2 letters.' : ''); return; }
    $('rf-count').textContent = 'Searching…';
    let res;
    try { res = await api('users_lookup', null, { q }); } catch (e) {
      if (seq === lookupSeq) clearResults(e.message);
      return;
    }
    if (seq !== lookupSeq) return;  // a newer search has started
    const users = Array.isArray(res.users) ? res.users : [];
    const list = clearResults(users.length ? (users.length === 15 ? 'The first 15 people found. Type more to narrow the list.' : `${users.length} ${users.length === 1 ? 'person' : 'people'} found. Choose one below.`) : 'Nobody found. Check the spelling, or try the employee ID.');
    users.forEach((p, i) => {
      const rid = `rf-u-${num(p.id)}`;
      list.append(el('label', { class: 'dms-check dms-result', for: rid },
        el('input', { type: 'radio', name: 'user_id', id: rid, value: String(num(p.id)), required: i === 0 ? true : null }),
        el('span', null, el('b', { text: p.name || '' }),
          el('small', { text: [p.employee_id, p.department === 'ALL' ? 'All departments' : p.department].filter(Boolean).join(' · ') }))));
    });
    $('rf-results').hidden = !users.length;
  }

  if (rf) {
    $('rf-role').addEventListener('change', roleScope);
    $('rf-q').addEventListener('input', () => {
      clearTimeout(lookupTimer);
      $('rf-q').removeAttribute('aria-invalid');
      $('rf-q-err').hidden = true;
      lookupTimer = setTimeout(lookup, 300);
    });
    $('rf-q').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(lookupTimer); lookup(); } });
    rf.addEventListener('submit', () => {
      // the person is picked from search results, which system.js does not know about: checked here
      if (rf.querySelector('input[name="user_id"]:checked')) return;
      const err = $('rf-q-err');
      err.textContent = 'Search for the person and choose them from the list.';
      err.hidden = false;
      $('rf-q').setAttribute('aria-invalid', 'true');
      // the other fields are fine: the search box is the first thing to fix
      if ([...rf.elements].every(x => x.name === 'user_id' || x.disabled || !x.willValidate || x.checkValidity())) setTimeout(() => $('rf-q').focus(), 0);
    }, true);
  }
  onSubmit(rf, async form => {
    const picked = form.querySelector('input[name="user_id"]:checked');
    if (!picked) { formStatus(form, 'Choose the person first.'); $('rf-q').focus(); return; }
    const role = $('rf-role').value;
    const body = { role, user_id: num(picked.value) };
    if (role === 'project_admin' || role === 'auditor') body.project_id = $('rf-project').value;
    if (role === 'dept_admin') body.workspace_id = $('rf-ws').value;
    const name = (picked.closest('label').querySelector('b') || {}).textContent || 'The person';
    let where = 'the whole organisation';
    if (role === 'dept_admin') { const f = findWs(body.workspace_id); where = f ? `${f.project.code} / ${f.ws.department}` : 'the department'; }
    else if (body.project_id) { const p = findProject(body.project_id); where = p ? p.code : 'the project'; }
    if (role === 'dept_admin' && !confirm(`Make ${name} Department Admin of ${where}?\n\nA Department Admin can open, download and manage every document of that department, and decides who else may.`)) {
      formStatus(form, 'Not saved.');
      return;
    }
    const res = await api('assign_role', body);
    await loadOverview(true);
    prepRoles({ role });
    flash(res && res.pending ? res.note : `${name} is now ${roleName(role)} of ${where}.`, true);
    focusHead();
  });

  function renderRoleList() {
    const body = $('rl-body');
    if (!body || !state.data) return;
    clear(body);
    const rows = [];
    const pcode = id => { const p = findProject(id); return p ? p.code : 'a project you do not manage'; };
    projects().forEach(p => {
      (p.project_admins || []).forEach(a => rows.push({ id: a.id, who: person(a), role: 'Project Admin', where: `${p.code}: ${p.name}`, canRevoke: isSuper }));
      (p.workspaces || []).forEach(w => (w.dept_admins || []).forEach(a => rows.push({ id: a.id, who: person(a), role: 'Department Admin', where: `${p.code} / ${w.department}`, canRevoke: true })));
    });
    if (isSuper) (state.data.auditors || []).forEach(a => rows.push({ id: a.id, who: person(a), role: 'Auditor', where: a.project_id ? pcode(a.project_id) : 'Whole organisation', canRevoke: true }));
    $('rl-count').textContent = `${rows.length} ${rows.length === 1 ? 'role' : 'roles'}${isSuper ? '' : ' in your projects'}`;
    if (!rows.length) { body.append(el('p', { class: 'dms-muted', text: 'Nobody has an administrator role yet.' })); return; }
    body.append(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl' },
      el('caption', { class: 'sr-only', text: 'Current administrator and auditor roles' }),
      el('thead', null, el('tr', null,
        el('th', { scope: 'col', text: 'Person' }), el('th', { scope: 'col', text: 'Role' }), el('th', { scope: 'col', text: 'Where' }),
        el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))),
      el('tbody', null, rows.map(r => el('tr', null,
        el('th', { scope: 'row', text: r.who }), el('td', { text: r.role }), el('td', { text: r.where }),
        el('td', null, r.canRevoke ? el('div', { class: 'row-actions' }, revokeBtn(r.id, `${r.who} as ${r.role} of ${r.where}`)) : null)))))));
  }

  /* ------------------------------------------------------------------ org pool (Super Admin) */
  const of = $('orgForm');
  /* ------------------------------------------------------------------ two-person approval */
  function apCount() {
    const c = $('ap-count');
    if (!c || !state.data) return;
    const n = num(state.data.approvals_open);
    c.hidden = !n;
    c.textContent = n ? String(n) : '';
  }
  async function loadApprovals() {
    const open = $('ap-open'), done = $('ap-done');
    if (!open) return;
    let r;
    try { r = await api('approvals'); } catch (e) { clear(open).append(el('p', { class: 'dms-muted', text: e.message })); return; }
    $('ap-off').hidden = r.two_person;
    if (state.data) { state.data.approvals_open = r.open.length; apCount(); }
    clear(open);
    if (!r.open.length) open.append(el('p', { class: 'dms-muted', text: 'Nothing is waiting.' }));
    else open.append(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
      el('caption', { class: 'sr-only', text: 'Requests waiting for a second Super Admin' }),
      el('thead', null, el('tr', null, ['Asked on', 'Asked by', 'Change', 'Lapses on'].map(h => el('th', { scope: 'col', text: h })),
        el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))),
      el('tbody', null, r.open.map(a => {
        const mine = a.requested_by === r.me;
        const acts = el('div', { class: 'row-actions' });
        if (mine) acts.append(bgBtn('Withdraw', `Withdraw your request: ${a.summary}`, 'btn--secondary', () => apDecide(a, 'withdraw')));
        else acts.append(
          bgBtn('Approve', `Approve: ${a.summary}`, 'btn--secondary', () => apDecide(a, 'approve')),
          bgBtn('Reject', `Reject: ${a.summary}`, 'btn--secondary btn--danger', () => apDecide(a, 'reject')));
        return el('tr', null,
          el('td', { class: 'num', text: fmtDate(a.requested_at) }),
          el('td', null, el('span', { 'data-no-i18n': '', text: a.requested_by_name || '' }), mine ? el('small', { class: 'dms-muted', text: ' (you)' }) : null),
          el('td', { class: 'dms-reason', 'data-no-i18n': '', lang: 'en', text: a.summary }),
          el('td', { class: 'num', text: fmtDate(a.expires_at) }),
          el('td', null, acts));
      })))));
    clear(done);
    if (!r.done.length) { done.append(el('p', { class: 'dms-muted', text: 'No decisions yet.' })); return; }
    const label = { approved: 'Approved', rejected: 'Rejected', withdrawn: 'Withdrawn', expired: 'Lapsed' };
    done.append(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
      el('caption', { class: 'sr-only', text: 'Recent decisions' }),
      el('thead', null, el('tr', null, ['Decided on', 'Change', 'Asked by', 'Result', 'Decided by', 'Note'].map(h => el('th', { scope: 'col', text: h })))),
      el('tbody', null, r.done.map(a => el('tr', null,
        el('td', { class: 'num', text: a.decided_at ? fmtDate(a.decided_at) : '' }),
        el('td', { class: 'dms-reason', 'data-no-i18n': '', lang: 'en', text: a.summary }),
        el('td', { 'data-no-i18n': '', text: a.requested_by_name || '' }),
        el('td', null, el('span', { class: `dms-tag ${a.status === 'approved' ? 'dms-tag--warn' : 'dms-tag--muted'}`, text: label[a.status] || a.status })),
        el('td', { 'data-no-i18n': '', text: a.decided_by_name || '' }),
        el('td', { class: 'dms-reason', 'data-no-i18n': '', text: a.note || '' })))))));
  }
  async function apDecide(a, decision) {
    let note = '';
    if (decision === 'approve' && !confirm(`Approve this change?\n\n${a.summary}\n\nAsked by ${a.requested_by_name}. It takes effect at once and your name is recorded as the approver.`)) return;
    if (decision === 'withdraw' && !confirm(`Withdraw your request?\n\n${a.summary}`)) return;
    if (decision === 'reject') {
      note = prompt(`Reject this change? Say briefly why (the person who asked is told).\n\n${a.summary}`) || '';
      if (!note.trim()) return;
    }
    try {
      await api('approval_decide', { id: a.id, decision, note });
      flash({ approve: 'Approved. The change is in effect.', reject: 'Rejected.', withdraw: 'Withdrawn.' }[decision], true);
    } catch (e) { flash(e.message, false); }
    await loadApprovals();
  }

  /* ------------------------------------------------------------------ encryption keys (read only) */
  async function loadKeys() {
    const sum = $('ky-summary'), use = $('ky-usage'), hist = $('ky-history');
    if (!sum) return;
    clear(sum).append(el('p', { class: 'dms-hint', text: 'Checking the key…' }));
    let k;
    try { k = await api('key_status'); } catch (e) { clear(sum).append(el('p', { class: 'dms-hint', text: e.message })); return; }
    const where = k.active_kind === 'vault' ? 'Held in Vault' + (k.vault ? ' at ' + k.vault : '') + '. The key never leaves it.' : 'A local key in the key folder on this server.';
    const master = { env: 'From the DMS_MASTER_KEY setting.', file: 'In the key file on this server.', vault: 'Kept wrapped by Vault; no plain copy on disk.', missing: 'Missing.' }[k.master];
    clear(sum).append(el('dl', { class: 'kpis dms-kpis--3' },
      el('div', { class: 'kpi' }, el('dt', { text: 'Active key' }), el('dd', null, el('code', { text: k.active }))),
      el('div', { class: 'kpi' }, el('dt', { text: 'Where it is' }), el('dd', { class: 'dms-ky-small', text: where })),
      el('div', { class: 'kpi' }, el('dt', { text: 'Check' }), el('dd', null, k.check === 'ok'
        ? el('span', { class: 'dms-ky-chip dms-ky-chip--ok', text: 'Works' })
        : el('span', { class: 'dms-ky-chip dms-ky-chip--err', text: 'Failed' })))),
      el('p', { class: 'dms-hint' }, el('span', { text: 'Master key k1:' }), ' ', el('span', { text: master })),
      el('p', { class: 'dms-hint' }, el('span', { text: 'Signing key (audit log, its anchors, review seals):' }), ' ', el('code', { text: k.signing })));
    if (k.signing_missing) sum.append(el('p', { class: 'dms-ky-err', role: 'alert', text: 'The signing key is not on this server, so nothing can be written to the audit log. Restore the key folder from the key backup.' }));
    if (k.check !== 'ok') sum.append(el('p', { class: 'dms-ky-err', role: 'alert' }, el('span', { text: 'New uploads will fail until this is fixed:' }), ' ', el('span', { lang: 'en', 'data-no-i18n': '', text: k.check_error || '' })));
    const lost = k.keys.filter(x => x.missing && x.versions + x.previews);
    if (lost.length) sum.append(el('p', { class: 'dms-ky-err', role: 'alert', text: 'Some stored files are wrapped by a key that is not on this server and cannot be read. Restore the key folder from the key backup.' }));
    clear(use).append(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl' },
      el('caption', { class: 'sr-only', text: 'Files by key' }),
      el('thead', null, el('tr', null, ['Key', 'Kind', 'File versions', 'Preview copies', ''].map(h => el('th', { scope: 'col', text: h })))),
      el('tbody', null, k.keys.map(x => el('tr', null,
        el('td', null, el('code', { text: x.id })),
        el('td', { text: x.kind === 'vault' ? 'Vault' : 'Local' }),
        el('td', { class: 'num', text: String(x.versions) }),
        el('td', { class: 'num', text: String(x.previews) }),
        el('td', null, x.missing ? el('span', { class: 'dms-ky-chip dms-ky-chip--err', text: 'Key missing' })
          : x.active ? el('span', { class: 'dms-ky-chip dms-ky-chip--ok', text: 'Active' })
          : x.versions + x.previews ? el('span', { class: 'dms-ky-chip', text: 'Keep until rewrapped' }) : el('span', { class: 'dms-ky-chip', text: 'No longer needed for files' }))))))));
    clear(hist);
    if (k.history.length) {
      hist.append(el('h3', { class: 'dms-sub-h', text: 'Recent key changes' }),
        el('ul', { class: 'dms-ky-steps' }, k.history.map(h => el('li', null, el('span', { 'lang': 'en', text: h.detail || h.action }), ' · ', el('time', { text: new Date(String(h.ts).replace(' ', 'T') + 'Z').toLocaleString('en-IN') })))));
    }
  }

  function prepOrg() {
    if (!of || !state.data || !state.data.org) return;
    resetErrors(of);
    const o = state.data.org;
    const used = projects().reduce((t, p) => t + num(p.used_bytes), 0);
    const s = clear($('of-summary'));
    s.append(el('dl', { class: 'kpis dms-kpis--3' },
      el('div', { class: 'kpi' }, el('dt', { text: 'Pool size' }), el('dd', { text: fmtBytes(o.quota) })),
      el('div', { class: 'kpi' }, el('dt', { text: 'Given to projects' }), el('dd', { text: fmtBytes(o.allocated) })),
      el('div', { class: 'kpi' }, el('dt', { text: 'Not yet given' }), el('dd', { text: fmtBytes(Math.max(0, num(o.quota) - num(o.allocated))) }))),
      el('div', { class: 'dms-pool__row' }, el('b', { text: 'Given to projects' }), bar(o.allocated, o.quota)),
      el('div', { class: 'dms-pool__row' }, el('b', { text: 'Used by documents' }), bar(used, o.quota)));
    const q = $('of-quota');
    q.value = toGb(o.quota);
    q.min = toGb(o.allocated, true);
    $('of-quota-hint').textContent = `At least ${fmtBytes(o.allocated)} (already given to projects). 1 TB = 1024 GB.`;
  }
  onSubmit(of, async () => {
    await api('set_org_quota', { quota_gb: num($('of-quota').value) });
    await loadOverview(true);
    prepOrg();
    formStatus(of, '');
    flash('The pool size was saved.', true);
    focusHead();
  });

  /* ------------------------------------------------------------------ break-glass (Super Admin) */
  const bf = $('bgForm');
  function reasonCount() {
    const n = $('bf-reason').value.trim().length;
    $('bf-reason-count').textContent = n < 30 ? `${n} characters: ${30 - n} more needed` : `${n} characters`;
  }
  function prepBg() {
    if (!bf) return;
    resetErrors(bf);
    reasonCount();
  }
  if (bf) $('bf-reason').addEventListener('input', reasonCount);

  /* ------------------------------------------------------------------ bulk setup (CSV) and import history */
  let csvText = '';
  const RESULT_LABEL = { project: 'New project', would: 'Will be added', created: 'Added', exists: 'Already there', refused: 'Refused' };
  function istTime(ts) {
    if (!ts) return '';
    const d = new Date(String(ts).replace(' ', 'T') + '+05:30');
    return isNaN(d) ? ts : d.toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
  }
  async function loadBulk() {
    try {
      const r = await api('import_runs');
      const rows = Array.isArray(r.runs) ? r.runs : [];
      $('ir-empty').hidden = rows.length > 0;
      $('ir-wrap').hidden = rows.length === 0;
      const tb = $('ir-rows');
      tb.textContent = '';
      rows.forEach(x => tb.appendChild(el('tr', null,
        el('td', { class: 'num', text: istTime(x.started) + (x.finished ? '' : ' (running or stopped)') }),
        el('td', { text: x.workspace }), el('td', { text: x.owner || '' }),
        el('td', { class: 'num', text: String(x.imported) }), el('td', { class: 'num', text: String(x.skipped) }),
        el('td', { class: 'num', text: String(x.failed) }), el('td', { class: 'num', text: x.size }))));
    } catch (e) { flash(e.message, false); }
  }
  function showCsv(r) {
    const tb = $('cs-rows');
    tb.textContent = '';
    (r.rows || []).forEach(x => tb.appendChild(el('tr', { class: x.result === 'refused' ? 'is-bad' : null },
      el('td', { class: 'num', text: String(x.row) }), el('td', { text: RESULT_LABEL[x.result] || x.result }),
      el('td', { text: x.project }), el('td', { text: x.department }), el('td', { text: x.message }))));
    $('cs-result').hidden = !(r.rows || []).length;
    const c = r.counts || {};
    const what = `${c.projects || 0} new project(s) and ${c.created || 0} department(s)`;
    $('cs-status').textContent = r.dry
      ? `${what} can be created; ${c.exists || 0} already there; ${c.refused || 0} refused.` + ((c.projects || c.created) ? ' Press Create these to make them.' : '')
      : `Created ${what}; ${c.exists || 0} already there; ${c.refused || 0} refused.`;
    $('cs-go').hidden = !r.dry || !(c.projects || c.created);
  }
  const csvForm = $('csvForm');
  if (csvForm) {
    $('cs-file').addEventListener('change', () => { csvText = ''; $('cs-go').hidden = true; $('cs-result').hidden = true; $('cs-status').textContent = ''; });
    csvForm.addEventListener('submit', async ev => {
      ev.preventDefault();
      const f = $('cs-file').files[0];
      if (!f) { $('cs-status').textContent = 'Choose a CSV file first.'; return; }
      if (f.size > 900 * 1024) { $('cs-status').textContent = 'The file is larger than 900 KB. Split it into smaller files.'; return; }
      csvText = await f.text();
      $('cs-status').textContent = 'Checking…';
      try { showCsv(await api('csv_setup', { csv: csvText, dry: 1 })); } catch (e) { $('cs-status').textContent = e.message; }
    });
    $('cs-go').addEventListener('click', async () => {
      if (!csvText) return;
      $('cs-go').disabled = true;
      $('cs-status').textContent = 'Creating…';
      try {
        showCsv(await api('csv_setup', { csv: csvText, dry: 0 }));
        csvText = '';
        await loadOverview(true);
        show('bulk', null, true);
      } catch (e) { $('cs-status').textContent = e.message; } finally { $('cs-go').disabled = false; }
    });
  }

  /* ------------------------------------------------------------------ retention rules */
  async function loadRetention() {
    try {
      const r = await api('retention_rules');
      const rows = Array.isArray(r.rules) ? r.rules : [];
      $('rt-empty').hidden = rows.length > 0;
      $('rt-wrap').hidden = rows.length === 0;
      if (r.held !== null && r.held !== undefined) { $('rt-held').hidden = false; $('rt-held').textContent = `Files under legal hold across the organisation: ${r.held}.`; }
      const tb = $('rt-rows');
      tb.textContent = '';
      rows.forEach(x => {
        const act = el('td');
        if (r.can_edit) act.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Remove',
          'aria-label': `Remove the rule for ${x.doc_type}`,
          onclick: async () => {
            if (!window.confirm(`Remove the retention rule for "${x.doc_type}"? Files of this type can then be deleted.`)) return;
            try { await api('retention_remove', { id: x.id }); flash(`Rule for ${x.doc_type} removed.`); loadRetention(); } catch (e) { flash(e.message, false); }
          } }));
        tb.appendChild(el('tr', null, el('td', { text: x.doc_type }), el('td', { class: 'num', text: `${x.keep_years} year${x.keep_years == 1 ? '' : 's'}` }),
          el('td', { text: x.note || '' }), el('td', { text: x.by_name || '' }), act));
      });
    } catch (e) { flash(e.message, false); }
  }
  const retForm = $('retForm');
  if (retForm) retForm.addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await api('retention_set', { doc_type: $('rt-type').value.trim(), keep_years: $('rt-years').value, note: $('rt-note').value.trim() });
      $('rt-status').textContent = 'Rule saved.';
      retForm.reset();
      loadRetention();
    } catch (e) { $('rt-status').textContent = e.message; }
  });

  async function loadBg() {
    const body = $('bl-body');
    if (!body) return;
    try {
      state.bg = await api('bg_list');
    } catch (e) {
      clear(body).append(el('p', { class: 'dms-muted', text: e.message }));
      return;
    }
    renderBg();
  }

  function bgStatus(r) {
    if (r.status === 'pending') return { text: 'Waiting for a second Super Admin', cls: 'dms-tag--warn' };
    if (r.status === 'rejected') return { text: 'Rejected', cls: 'dms-tag--muted' };
    if (num(r.active) === 1) return { text: `Active until ${fmtDate(r.expires_at)}`, cls: 'dms-tag--err' };
    return { text: `Ended ${fmtDate(r.expires_at)}`, cls: 'dms-tag--muted' };
  }

  function renderBg() {
    const body = clear($('bl-body'));
    const rows = state.bg && Array.isArray(state.bg.requests) ? state.bg.requests : [];
    if (!rows.length) { body.append(el('p', { class: 'dms-muted', text: 'No requests yet.' })); return; }
    body.append(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
      el('caption', { class: 'sr-only', text: 'Break-glass requests, newest first' }),
      el('thead', null, el('tr', null,
        el('th', { scope: 'col', text: 'Asked on' }), el('th', { scope: 'col', text: 'Asked by' }), el('th', { scope: 'col', text: 'Department' }),
        el('th', { scope: 'col', text: 'Reason' }), el('th', { scope: 'col', text: 'Status' }), el('th', { scope: 'col', text: 'Decided by' }),
        el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))),
      el('tbody', null, rows.map(r => {
        const st = bgStatus(r);
        const where = `${r.project_code} / ${r.department}`;
        const acts = el('div', { class: 'row-actions' });
        if (r.status === 'pending' && !r.mine) {
          acts.append(
            bgBtn('Approve', `Approve ${r.requester}'s request for ${where}`, 'btn--secondary', () => bgDecide(r, 'approve')),
            bgBtn('Reject', `Reject ${r.requester}'s request for ${where}`, 'btn--secondary btn--danger', () => bgDecide(r, 'reject')));
        } else if (r.status === 'pending') {
          acts.append(el('span', { class: 'dms-muted', text: 'Your request: another Super Admin decides' }));
        }
        if (r.status === 'approved' && num(r.active) === 1) {
          if (r.mine && boot.hasDms) acts.append(el('a', { class: 'btn btn--secondary btn--sm', href: 'dms.php', text: 'Open documents' }));
          acts.append(bgBtn('End now', `End the access of ${r.requester} to ${where} now`, 'btn--secondary btn--danger', () => bgEnd(r)));
        }
        return el('tr', null,
          el('td', { class: 'num', text: fmtDate(r.created_at) }),
          el('td', null, r.requester || '', r.mine ? el('small', { class: 'dms-muted', text: ' (you)' }) : null),
          el('td', { text: where }),
          el('td', { class: 'dms-reason', text: r.reason || '' }),
          el('td', null, el('span', { class: `dms-tag ${st.cls}`, text: st.text })),
          el('td', { text: r.approver ? `${r.approver}${r.decided_at ? ', ' + fmtDate(r.decided_at) : ''}` : '' }),
          el('td', null, acts));
      })))));
  }
  const bgBtn = (text, label, cls, fn) => el('button', { class: `btn btn--sm ${cls}`, type: 'button', 'aria-label': label, text, onclick: fn });

  async function bgDecide(r, decision) {
    const where = `${r.project_code} / ${r.department}`;
    const hours = num(state.bg && state.bg.hours) || num(boot.bgHours) || 2;
    const q = decision === 'approve'
      ? `Approve emergency read access to ${where} for ${r.requester}?\n\nIt lasts ${hours} hours. The department's Department Admins are told. Your name is recorded as the approver.\n\nReason given: ${r.reason}`
      : `Reject ${r.requester}'s request for ${where}?`;
    if (!confirm(q)) return;
    try {
      await api('bg_decide', { id: r.id, decision });
      flash(decision === 'approve' ? `Approved: ${r.requester} can read ${where} for ${hours} hours.` : `Rejected the request for ${where}.`, true);
    } catch (e) { flash(e.message, false); }
    await loadBg();
  }

  async function bgEnd(r) {
    const where = `${r.project_code} / ${r.department}`;
    if (!confirm(`End ${r.requester}'s access to ${where} now?`)) return;
    try {
      await api('bg_end', { id: r.id });
      flash(`The access to ${where} has ended.`, true);
    } catch (e) { flash(e.message, false); }
    await loadBg();
  }

  onSubmit(bf, async form => {
    const sel = $('bf-ws');
    const f = findWs(sel.value);
    const where = f ? `${f.project.code} / ${f.ws.department}` : 'this department';
    if (!confirm(`Ask for ${num(boot.bgHours) || 2} hours of read access to ${where}? Another Super Admin must approve.`)) { formStatus(form, 'Not sent.'); return; }
    await api('bg_request', { workspace_id: sel.value, reason: $('bf-reason').value.trim() });
    form.reset();
    reasonCount();
    formStatus(form, '');
    flash(`Request sent for ${where}. The other Super Admins have been told; one of them must approve it.`, true);
    await loadBg();
    focusHead();
  });

  /* ------------------------------------------------------------------ navigation */
  document.addEventListener('click', e => {
    const t = e.target.closest('button[data-view]');
    if (t && (t.closest('.app-side') || t === headBtn || t.closest('#content'))) {
      e.preventDefault();
      go(t.dataset.view, t.dataset.mode || null);
      return;
    }
    const c = e.target.closest('a[data-confirm]');
    if (c && !confirm(c.getAttribute('data-confirm'))) e.preventDefault();
  });

  loadOverview();
})();
