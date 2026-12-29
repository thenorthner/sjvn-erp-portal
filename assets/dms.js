/* Document Management System: the document browser (dms.php).
   Every list and action goes to dms_api.php, which checks permissions on every request. What this script hides or
   shows is for convenience only. All DOM is built with createElement / textContent: no server data is ever parsed
   as HTML. POSTs carry the X-CSRF-Token header; every request is same-origin with credentials.
   A 401 from any request means the session ended (idle timeout): the "Your session ended" dialog opens. */
(function () {
  'use strict';

  var root = document.querySelector('[data-dms]');
  if (!root) return;

  var API = 'dms_api.php';
  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var MAX_UPLOAD = parseInt(root.getAttribute('data-max-upload'), 10) || 0;
  var CHUNK = parseInt(root.getAttribute('data-chunk'), 10) || 0;   // files larger than this go up in chunks
  var ALLOWED = (root.getAttribute('data-allowed') || '').split(',').filter(Boolean);
  var PREVIEWABLE = ['pdf', 'png', 'jpg', 'jpeg'];
  var UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
  var CLASS_LABEL = { 'public': 'Public', internal: 'Internal', confidential: 'Confidential', restricted: 'Restricted' };
  var ROLE_LABEL = { dept_admin: 'Dept Admin', contributor: 'Contributor', viewer: 'Viewer',
                     project_admin: 'Project Admin (read only)', break_glass: 'Break-glass access (read only)' };
  var PERM_LABEL = { VIEW: 'View', PREVIEW: 'Preview', DOWNLOAD: 'Download', UPLOAD: 'Upload', CREATE_FOLDER: 'Create folders',
                     RENAME: 'Rename', MOVE: 'Move', EDIT_METADATA: 'Edit details', NEW_VERSION: 'New version', DELETE: 'Delete',
                     RESTORE: 'Restore from bin', SHARE: 'Share', MANAGE_PERMISSIONS: 'Manage permissions' };

  var state = {
    workspaces: [], ws: null, view: 'files',
    folderId: null, page: 1, sort: 'name', dir: 'asc', filter: '',
    listing: null, openDoc: null, ended: false,
    sel: {}   // selected files of the current listing: id → row
  };

  /* ── small helpers ─────────────────────────────────────────────── */
  function $(id) { return document.getElementById(id); }

  /** el('button', {class:'btn', type:'button', onclick: fn, text:'Save'}, child, …). Never sets innerHTML. */
  function el(tag, attrs) {
    var n = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) return;
        if (k === 'text') n.textContent = String(v);
        else if (k === 'class') n.className = v;
        else if (k.slice(0, 2) === 'on' && typeof v === 'function') n.addEventListener(k.slice(2), v);
        else if (k === 'hidden') n.hidden = !!v;
        else if (k === 'disabled') n.disabled = !!v;
        else if (k === 'checked') n.checked = !!v;
        else if (k === 'value') n.value = String(v);
        else n.setAttribute(k, v === true ? '' : String(v));
      });
    }
    for (var i = 2; i < arguments.length; i++) append(n, arguments[i]);
    return n;
  }
  function append(n, c) {
    if (c === null || c === undefined || c === false) return;
    if (Array.isArray(c)) { c.forEach(function (x) { append(n, x); }); return; }
    n.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
  }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); return n; }
  function icon(name) {
    var t = $('dms-icons');
    var s = t && t.content.querySelector('[data-ic="' + name + '"] svg');
    return s ? s.cloneNode(true) : null;
  }
  function has(perms, p) { return Array.isArray(perms) && perms.indexOf(p) !== -1; }
  function ext(name) { var m = /\.([^.]+)$/.exec(name || ''); return m ? m[1].toLowerCase() : ''; }
  function bytes(n) {
    n = Number(n) || 0;
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
    return (i === 0 ? String(n) : n.toFixed(n < 10 ? 1 : 0)) + ' ' + u[i];
  }
  function when(s) {
    if (!s) return '';
    var d = new Date(String(s).replace(' ', 'T'));
    if (isNaN(d)) return String(s);
    return d.toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  }
  function role() { return state.ws ? state.ws.role : null; }
  function isDA() { return role() === 'dept_admin'; }
  function canWriteRole() { return role() === 'dept_admin' || role() === 'contributor'; }
  function canWriteWs() { return state.ws && !state.ws.read_only && (role() === 'dept_admin' || role() === 'contributor'); }
  function fileIcon(name) {
    var e = ext(name);
    if (e === 'xlsx' || e === 'csv') return icon('sheet');
    if (e === 'png' || e === 'jpg' || e === 'jpeg') return icon('image');
    if (e === 'dwg') return icon('drawing');
    return icon('file');
  }

  /* ── messages ──────────────────────────────────────────────────── */
  var flashEl = $('flash');
  var flashTimer = null;
  function flash(msg, isErr) {
    clearTimeout(flashTimer);
    flashEl.textContent = msg || '';
    flashEl.classList.toggle('flash--err', !!isErr);
    if (msg && !isErr) flashTimer = setTimeout(function () { flashEl.textContent = ''; }, 8000);
  }
  function fail(e) {
    if (e && e.sessionEnded) return;
    flash((e && e.message) || 'Something went wrong. Try again.', true);
  }

  /* ── API ───────────────────────────────────────────────────────── */
  function ApiError(message, status, data) { this.message = message; this.status = status; this.data = data || {}; }
  ApiError.prototype = Object.create(Error.prototype);

  function sessionEnded() {
    if (state.ended) return;
    state.ended = true;
    document.querySelectorAll('dialog[open]').forEach(function (d) { if (d.id !== 'dms-ended') d.close(); });
    flash('Your session ended. Sign in again to continue.', true);
    var d = $('dms-ended');
    if (d && !d.open) d.showModal();
  }

  // assets/session-timeout.js found the session ended: this page's own message
  document.addEventListener('portal:session-ended', function (e) { if ($('dms-ended')) { e.preventDefault(); sessionEnded(); } });

  function defaultError(status) {
    if (status === 404) return 'That item was not found, or you do not have access to it.';
    if (status === 403) return 'You are not allowed to do that.';
    if (status === 413) return 'Not enough storage left in this department.';
    if (status === 429) return 'Too many files opened in a short time. Wait a few minutes and try again.';
    return 'Something went wrong on the server. Try again.';
  }

  function url(action, params) {
    var q = 'action=' + encodeURIComponent(action);
    if (params) Object.keys(params).forEach(function (k) {
      if (params[k] !== undefined && params[k] !== null && params[k] !== '') q += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    return API + '?' + q;
  }

  /** GET when body is undefined, else POST JSON with the CSRF header. Resolves to the JSON; rejects with ApiError. */
  function api(action, params, body) {
    if (state.ended) return Promise.reject({ sessionEnded: true });
    var opts = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CSRF-Token'] = CSRF;
      opts.body = JSON.stringify(body);
    }
    return fetch(url(action, params), opts).then(function (res) {
      if (res.status === 401) { sessionEnded(); throw { sessionEnded: true }; }
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) throw new ApiError(data.error || defaultError(res.status), res.status, data);
        return data;
      });
    }, function () {
      throw new ApiError('The server could not be reached. Check your connection and try again.', 0);
    });
  }
  function post(action, body) { return api(action, null, body || {}); }

  /* Downloads go through fetch so a 401 / 404 / 429 shows a message instead of a JSON page. */
  function download(docId, name, versionId) {
    if (state.ended) return;
    flash('Preparing ' + name + '…');
    fetch(url('download', { id: docId, version_id: versionId }), { credentials: 'same-origin' }).then(function (res) {
      if (res.status === 401) { sessionEnded(); throw { sessionEnded: true }; }
      if (!res.ok) return res.json().catch(function () { return {}; }).then(function (d) { throw new ApiError(d.error || defaultError(res.status), res.status); });
      return res.blob().then(function (b) {
        var href = URL.createObjectURL(b);
        var a = el('a', { href: href, download: name, hidden: true });
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(href); a.remove(); }, 2000);
        flash('Downloaded ' + name + '.');
      });
    }).catch(fail);
  }

  /* ── dialogs ───────────────────────────────────────────────────── */
  var lastFocus = null;
  function openDialog(d) {
    if (state.ended && d.id !== 'dms-ended') return;
    if (!d.open) { lastFocus = document.activeElement; d.showModal(); }
  }
  document.addEventListener('click', function (e) {
    var c = e.target.closest('[data-close]');
    if (c) { var d = c.closest('dialog'); if (d) d.close(); }
  });
  document.querySelectorAll('dialog.dms-dialog').forEach(function (d) {
    d.addEventListener('close', function () {
      if (d.id === 'dms-preview') clear($('dms-preview-body'));     // stop the iframe
      if (lastFocus && document.contains(lastFocus) && !document.querySelector('dialog[open]')) lastFocus.focus();
    });
    if (d.id === 'dms-ended') d.addEventListener('cancel', function (e) { e.preventDefault(); });
    if (d.id === 'dms-doc') d.addEventListener('close', function () {
      var h = readHash();
      if (h.d) { delete h.d; history.replaceState(null, '', hashFor(h)); }
      state.openDoc = null;
    });
  });

  function confirmBox(title, text, okLabel, danger) {
    return new Promise(function (resolve) {
      var d = $('dms-confirm'), ok = $('dms-confirm-ok');
      $('dms-confirm-h').textContent = title;
      $('dms-confirm-text').textContent = text;
      ok.textContent = okLabel || 'Yes';
      ok.className = 'btn ' + (danger ? 'btn--danger' : 'btn--primary');
      var done = false;
      function finish(v) { if (done) return; done = true; ok.removeEventListener('click', onOk); d.removeEventListener('close', onClose); resolve(v); }
      function onOk() { finish(true); d.close(); }
      function onClose() { finish(false); }
      ok.addEventListener('click', onOk);
      d.addEventListener('close', onClose);
      openDialog(d);
      d.querySelector('[data-close]').focus();
    });
  }

  /** Name prompt. submit(name) returns a promise; a rejection shows its message under the field. */
  function promptBox(title, label, value, okLabel, submit) {
    var d = $('dms-prompt'), form = $('dms-prompt-form'), inp = $('dms-prompt-input'), err = $('dms-prompt-err');
    $('dms-prompt-h').textContent = title;
    $('dms-prompt-label').textContent = label;
    $('dms-prompt-ok').textContent = okLabel || 'Save';
    inp.value = value || '';
    inp.removeAttribute('aria-invalid');
    err.hidden = true;
    form.onsubmit = function (e) {
      e.preventDefault();
      var v = inp.value.trim();
      if (!v) { showErr(label.indexOf('Name') === 0 || label === 'Name' ? 'Enter a name.' : 'Fill this in.'); return; }
      $('dms-prompt-ok').disabled = true;
      submit(v).then(function () { d.close(); }, function (ex) {
        if (ex && ex.sessionEnded) return;
        showErr((ex && ex.message) || 'That did not work.');
      }).then(function () { $('dms-prompt-ok').disabled = false; });
    };
    function showErr(m) { err.textContent = m; err.hidden = false; inp.setAttribute('aria-invalid', 'true'); inp.focus(); }
    openDialog(d);
    inp.focus();
    if (value) { var dot = value.lastIndexOf('.'); inp.setSelectionRange(0, dot > 0 ? dot : value.length); }
  }

  /* ── badges ────────────────────────────────────────────────────── */
  function classBadge(cls, perms) {
    var b = el('span', { class: 'dms-badge dms-badge--' + cls, text: CLASS_LABEL[cls] || cls });
    if (cls === 'restricted' && perms && !has(perms, 'DOWNLOAD')) {
      return [b, ' ', el('span', { class: 'dms-chip', title: 'Only the Dept Admin can download a Restricted file.', text: 'No download' })];
    }
    return b;
  }
  function statusChips(d) {
    var out = [];
    if (d.status === 'scanning') out.push(el('span', { class: 'dms-chip dms-chip--wait', text: 'Being scanned' }));
    if (d.status === 'quarantined') out.push(el('span', { class: 'dms-chip dms-chip--bad', text: 'Blocked by antivirus' }));
    if (d.locked_by_me) out.push(el('span', { class: 'dms-chip dms-chip--lock' }, icon('lock'), 'Checked out by you'));
    else if (d.locked || d.locked_by) out.push(el('span', { class: 'dms-chip dms-chip--lock' }, icon('lock'), d.locked_by ? 'Checked out by ' + d.locked_by : 'Checked out'));
    var x = expiryChip(d.days_left);
    if (x) out.push(x);
    return out;
  }

  /* ── routing (location.hash: #ws=<id>&f=<folder>&v=<view>&d=<doc>) ── */
  function readHash() {
    var o = {};
    location.hash.replace(/^#/, '').split('&').forEach(function (p) {
      var kv = p.split('=');
      if (kv[0]) o[decodeURIComponent(kv[0])] = decodeURIComponent(kv[1] || '');
    });
    return o;
  }
  function hashFor(o) {
    var parts = [];
    ['ws', 'f', 'v', 'd'].forEach(function (k) { if (o[k]) parts.push(k + '=' + encodeURIComponent(o[k])); });
    return '#' + parts.join('&');
  }
  function go(o) {
    var h = hashFor(o);
    if (h === location.hash) route(); else location.hash = h;
  }
  window.addEventListener('hashchange', route);

  function route() {
    if (!state.workspaces.length) return;
    var h = readHash();
    var ws = state.workspaces.filter(function (w) { return w.id === h.ws; })[0] || state.ws || state.workspaces[0];
    var wsChanged = !state.ws || state.ws.id !== ws.id;
    state.ws = ws;
    $('dms-ws').value = ws.id;
    var views = ['files', 'search', 'mine', 'reviews', 'recycle', 'members', 'reports', 'intake', 'blocked', 'notifications'];
    var v = views.indexOf(h.v) !== -1 ? h.v : 'files';
    if ((v === 'members' || v === 'reports' || v === 'intake' || v === 'blocked') && !isDA()) v = 'files';
    if (v === 'recycle' && !canWriteRole()) v = 'files';
    if (wsChanged) { renderWsChrome(); loadQuota(); refreshCheckoutCount(); }
    var f = UUID.test(h.f || '') ? h.f : ws.root_id;
    if (f !== state.folderId) { state.page = 1; state.filter = ''; $('dms-filter').value = ''; state.sel = {}; }
    state.folderId = f;
    showView(v);
    if (v === 'files') loadList().then(function () { if (UUID.test(h.d || '')) openDoc(h.d); });
  }

  function showView(v) {
    var prev = state.view;
    state.view = v;
    document.querySelectorAll('[data-nav]').forEach(function (b) {
      if (b.getAttribute('data-nav') === v) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current');
    });
    document.querySelectorAll('#content .app-view').forEach(function (s) { s.hidden = s.getAttribute('data-view') !== v; });
    var heads = {
      files: [state.ws ? state.ws.department : 'Files', state.ws ? 'Folders and files of this department. Only its members can open them.' : ''],
      search: ['Search', 'Find documents across the workspaces you belong to.'],
      mine: ['My documents', 'Files you have checked out, starred or opened recently, from all your workspaces.'],
      reviews: ['Reviews', 'Documents waiting for your decision, and the reviews you have sent.'],
      recycle: ['Recycle bin', isDA() ? 'Deleted folders and files of this workspace.' : 'Folders and files you deleted.'],
      members: ['Members', 'Who can open ' + (state.ws ? state.ws.label : 'this workspace') + ', and what they can do.'],
      blocked: ['Blocked files', 'Files in ' + (state.ws ? state.ws.label : 'this workspace') + ' that the virus scan blocked, and what to do with them.'],
      intake: ['Email and scanner', 'Ways for files to arrive in ' + (state.ws ? state.ws.label : 'this workspace') + ' without uploading them one by one.'],
      reports: ['Reports', 'Figures for ' + (state.ws ? state.ws.label : 'this workspace') + ': files, storage, activity and reviews.'],
      notifications: ['Notifications', 'Messages about your documents and access.']
    };
    $('view-h').textContent = heads[v][0];
    $('view-line').textContent = heads[v][1];
    if (v !== 'files') { $('dms-new-folder').hidden = true; $('dms-upload-open').hidden = true; }
    if (v === 'search') { renderSearchIdle(); fillTypeFilter(); }
    if (v === 'recycle') loadBin();
    if (v === 'members') loadMembers();
    if (v === 'reports') loadReport();
    if (v === 'intake') loadIntake();
    if (v === 'blocked') loadBlocked();
    if (v === 'notifications') loadNotifs();
    if (v === 'mine') loadMine();
    if (v === 'reviews') document.dispatchEvent(new CustomEvent('dms:view', { detail: { view: v } }));
    if (prev !== v) $('view-h').focus();
  }

  document.querySelectorAll('[data-nav]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.getAttribute('data-nav');
      go({ ws: state.ws && state.ws.id, f: v === 'files' ? state.folderId : null, v: v === 'files' ? null : v });
    });
  });

  /* ── workspaces ────────────────────────────────────────────────── */
  function loadWorkspaces() {
    return api('workspaces').then(function (data) {
      state.workspaces = (data.workspaces || []).filter(function (w) { return w.root_id; }).map(function (w) {
        w.label = w.project_code + ' / ' + w.department;
        return w;
      });
      var sel = clear($('dms-ws'));
      if (!state.workspaces.length) {
        sel.appendChild(el('option', { value: '', text: 'No workspace' }));
        $('dms-role-line').textContent = 'No document workspace';
        $('dms-none').hidden = false;
        loadShared();
        document.querySelectorAll('[data-nav]').forEach(function (b) { b.disabled = true; });
        $('view-h').textContent = 'Documents';
        $('view-line').textContent = '';
        return;
      }
      var groups = {};
      state.workspaces.forEach(function (w) {
        var key = w.project_code + ': ' + w.project_name;
        if (!groups[key]) { groups[key] = el('optgroup', { label: key }); sel.appendChild(groups[key]); }
        groups[key].appendChild(el('option', { value: w.id, text: w.department + (w.read_only ? ' (read only)' : '') }));
      });
      sel.disabled = state.workspaces.length < 2;
      route();
      loadNotifCount();
    }).catch(function (e) {
      fail(e);
      $('dms-role-line').textContent = '';
    });
  }
  $('dms-ws').addEventListener('change', function () {
    var w = state.workspaces.filter(function (x) { return x.id === $('dms-ws').value; })[0];
    if (!w) return;
    var v = (state.view === 'members' || state.view === 'reports' || state.view === 'intake' || state.view === 'blocked') && w.role !== 'dept_admin' ? null : (state.view === 'files' ? null : state.view);
    go({ ws: w.id, f: w.root_id, v: v });
  });

  function renderWsChrome() {
    var w = state.ws;
    $('dms-role-line').textContent = (ROLE_LABEL[w.role] || 'Member') + ' · ' + w.label;
    var eb = clear($('dms-eyebrow'));
    append(eb, [el('b', { text: w.project_code }), el('span', { 'aria-hidden': 'true', text: '·' }), el('span', { text: w.project_name || '' }),
      w.read_only ? [el('span', { 'aria-hidden': 'true', text: '·' }), el('span', { text: 'Read only' })] : null]);
    document.querySelector('[data-nav="members"]').hidden = w.role !== 'dept_admin';
    document.querySelector('[data-nav="reports"]').hidden = w.role !== 'dept_admin';
    document.querySelector('[data-nav="intake"]').hidden = w.role !== 'dept_admin';
    document.querySelector('[data-nav="blocked"]').hidden = w.role !== 'dept_admin';
    document.querySelector('[data-nav="recycle"]').hidden = !(w.role === 'dept_admin' || w.role === 'contributor');
    var note = $('dms-access-note');
    var msg = '';
    if (w.role === 'project_admin') msg = 'You can read this workspace because your project allows Project Admins to read content. You cannot change anything. Every file you open is recorded.';
    else if (w.role === 'break_glass') msg = 'Emergency (break-glass) access: read only, for a limited time. Every file you open is recorded and the Dept Admins are told.';
    else if (w.read_only) msg = 'This workspace is read only: it is archived or its project is closed. You can open files but not change them.';
    note.textContent = msg;
    note.hidden = !msg;
  }

  /* ── quota meter (Contributors and Dept Admins) ────────────────── */
  function loadQuota() {
    var box = $('dms-quota');
    if (!state.ws || (state.ws.role !== 'dept_admin' && state.ws.role !== 'contributor')) { box.hidden = true; return; }
    var wsId = state.ws.id;
    api('quota', { workspace_id: wsId }).then(function (q) {
      if (!state.ws || state.ws.id !== wsId) return;
      state.quota = q;
      box.hidden = false;
      var used = (q.used || 0) + (q.reserved || 0), total = q.total || 0;
      var pct = total > 0 ? Math.min(100, Math.round(used * 100 / total)) : 100;
      var fill = $('dms-quota-fill');
      fill.style.width = pct + '%';
      var lvl = total === 0 || pct >= 100 ? 'full' : pct >= 95 ? 'high' : pct >= 80 ? 'warn' : 'ok';
      box.className = 'dms-quota dms-quota--' + lvl;
      $('dms-quota-used').textContent = total > 0 ? bytes(used) : '0';
      $('dms-quota-of').textContent = total > 0 ? 'of ' + bytes(total) + ' · ' + pct + '%' : 'none allocated';
      $('dms-quota-text').textContent = total > 0
        ? bytes(used) + ' of ' + bytes(total) + ' used (' + pct + '%). ' + bytes(q.remaining) + ' free.'
        : 'No storage has been allocated to this workspace yet.';
      var stateMsg = {
        ok: '',
        warn: 'Storage is over 80% full. Delete old versions or files you no longer need.',
        high: 'Storage is over 95% full. Uploads will stop soon. Ask your Dept Admin to free space or request more.',
        full: total === 0 ? 'Uploads are not possible until your Project Admin allocates storage.' : 'Storage is full. Uploads are blocked until space is freed or the quota is raised.'
      }[lvl];
      $('dms-quota-state').textContent = stateMsg;
      // the recycle bin still counts: say so where it helps
      if (lvl !== 'ok') $('dms-quota-state').textContent += ' Files in the recycle bin still count until they are deleted for good.';
    }).catch(function (e) { if (e && e.status === 404) box.hidden = true; else fail(e); });
  }

  /* ── files view ────────────────────────────────────────────────── */
  var listSeq = 0;
  function loadList() {
    if (!state.folderId) return Promise.resolve();
    var seq = ++listSeq;
    var body = $('dms-list-body');
    body.setAttribute('aria-busy', 'true');
    return api('list', { folder_id: state.folderId, page: state.page, sort: state.sort, dir: state.dir, filter: state.filter }).then(function (data) {
      if (seq !== listSeq) return;
      state.listing = data;
      renderList(data);
    }).catch(function (e) {
      if (seq !== listSeq) return;
      if (e && e.status === 404 && state.ws && state.folderId !== state.ws.root_id) {
        flash('That folder was not found, or you do not have access to it. Showing the top folder.', true);
        go({ ws: state.ws.id, f: state.ws.root_id });
        return;
      }
      fail(e);
    }).then(function () { body.removeAttribute('aria-busy'); });
  }

  /* the folder checklist: the document types this folder should hold, ticked when present (dms_folder_requirements) */
  var checklistSeq = 0;
  function loadChecklist(f) {
    var box = $('dms-checklist'), seq = ++checklistSeq;
    api('checklist', { folder_id: f.id }).then(function (r) {
      if (seq !== checklistSeq) return;
      clear(box);
      var items = r.items || [];
      box.hidden = !items.length && !r.can_edit;
      if (box.hidden) return;
      var missing = items.filter(function (i) { return !i.count; });
      if (items.length) {
        box.appendChild(el('p', { class: 'dms-checklist__h' }, el('b', { text: 'Checklist:' }), ' ',
          el('span', { text: missing.length ? missing.length + ' of ' + items.length + ' missing' : 'all ' + items.length + ' present' })));
        var ul = el('ul', { class: 'dms-checklist__list' });
        items.forEach(function (i) {
          ul.appendChild(el('li', { class: 'dms-checklist__item ' + (i.count ? 'is-ok' : 'is-missing') },
            el('span', { 'aria-hidden': 'true', class: 'dms-checklist__mark', text: i.count ? '✓' : '!' }),
            el('span', { text: i.label }),
            el('span', { class: 'sr-only', text: i.count ? ': present' : ': missing' }),
            i.count ? el('small', { text: ' (' + i.count + ')' }) : null));
        });
        box.appendChild(ul);
      }
      if (r.can_edit) box.appendChild(checklistEditor(f, items));
      if (r.can_edit && f.is_root) loadGaps(box);
    }).catch(function () { if (seq === checklistSeq) box.hidden = true; });
  }
  function checklistEditor(f, items) {
    var det = el('details', { class: 'dms-checklist__edit' }, el('summary', { text: items.length ? 'Change the checklist' : 'Set a checklist for this folder' }));
    var form = el('form', { class: 'dms-checklist__form' });
    var have = {};
    items.forEach(function (i) { have[i.code] = true; });
    det.appendChild(el('p', { class: 'form__note', text: 'Tick the document types this folder and the folders inside it should hold. Everyone who opens the folder sees what is missing.' }));
    det.appendChild(form);
    docTypes().then(function (types) {
      var grid = el('div', { class: 'dms-checklist__grid' });
      types.forEach(function (t) {
        var cid = 'dms-req-' + t.code;
        grid.appendChild(el('div', { class: 'dms-check' }, el('input', { type: 'checkbox', id: cid, name: 'types', value: t.code, checked: have[t.code] ? true : null }), el('label', { for: cid, text: t.label })));
      });
      form.appendChild(el('fieldset', null, el('legend', { class: 'sr-only', text: 'Required document types' }), grid));
      form.appendChild(el('div', { class: 'btn-row' }, el('button', { type: 'submit', class: 'btn btn--primary btn--sm', text: 'Save checklist' })));
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var codes = Array.prototype.map.call(form.querySelectorAll('input[name=types]:checked'), function (x) { return x.value; });
      post('checklist_set', { folder_id: f.id, types: codes }).then(function () { flash('Checklist saved.'); loadChecklist(f); }).catch(fail);
    });
    return det;
  }
  function loadGaps(box) {
    api('checklist_gaps', { workspace_id: state.ws.id }).then(function (r) {
      var gaps = (r.folders || []).filter(function (g) { return g.missing.length; });
      if (!gaps.length) return;
      var ul = el('ul', { class: 'dms-gaps' });
      gaps.forEach(function (g) {
        var li = el('li', null, el('a', { href: 'dms.php' + hashFor({ ws: state.ws.id, f: g.folder_id }), 'data-no-i18n': '', text: g.name }), ' — ',
          el('span', { text: 'Missing:' }), ' ');
        g.missing.forEach(function (m, k) { li.appendChild(el('span', { text: m })); if (k < g.missing.length - 1) li.appendChild(document.createTextNode(', ')); });
        ul.appendChild(li);
      });
      box.appendChild(el('div', { class: 'dms-gaps__wrap' }, el('p', { class: 'dms-checklist__h' }, el('b', { text: 'Folders with missing documents' })), ul));
    }).catch(function () {});
  }

  function renderPath(list, crumbs, onPick) {
    clear(list);
    crumbs.forEach(function (c, i) {
      var last = i === crumbs.length - 1;
      list.appendChild(el('li', { class: 'dms-path__item' },
        last ? el('span', { 'aria-current': 'location', text: c.name })
             : el('button', { type: 'button', class: 'dms-path__btn', text: c.name, onclick: function () { onPick(c.id); } })));
    });
  }

  function renderList(data) {
    var f = data.folder, fp = f.perms || [];
    renderPath($('dms-path'), data.breadcrumb || [], function (id) { go({ ws: state.ws.id, f: id }); });
    $('dms-folder-h').textContent = state.ws && f.id === state.ws.root_id ? 'All files' : f.name;
    $('dms-list-cap').textContent = 'Folders and files in ' + f.name + ', sorted by ' + state.sort + (state.dir === 'desc' ? ', descending' : ', ascending');

    // header buttons
    $('dms-new-folder').hidden = !has(fp, 'CREATE_FOLDER');
    $('dms-upload-open').hidden = !has(fp, 'UPLOAD');
    var fa = clear($('dms-folder-actions'));
    if (!f.is_root) {
      var folderRow = { id: f.id, name: f.name, perms: fp, inherit_perms: f.inherit_perms };
      fa.appendChild(folderMenu(folderRow, 'This folder'));
    } else if (has(fp, 'MANAGE_PERMISSIONS')) {
      fa.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Folder permissions',
        onclick: function () { openAcl({ id: f.id, name: f.name }); } }));
    }

    if (data.page === 1) loadChecklist(f);

    // sort header state
    document.querySelectorAll('#dms-list th[data-sort]').forEach(function (th) {
      var k = th.getAttribute('data-sort');
      if (k === state.sort) th.setAttribute('aria-sort', state.dir === 'desc' ? 'descending' : 'ascending');
      else th.removeAttribute('aria-sort');
    });

    var listed = {};
    (data.documents || []).forEach(function (d) { listed[d.id] = d; });
    Object.keys(state.sel).forEach(function (id) { if (listed[id]) state.sel[id] = listed[id]; else delete state.sel[id]; });
    var body = clear($('dms-list-body'));
    var folders = data.page === 1 ? (data.folders || []) : [];
    folders.forEach(function (c) { body.appendChild(folderRowEl(c)); });
    (data.documents || []).forEach(function (d) { body.appendChild(docRowEl(d)); });
    if (!body.firstChild) {
      var msg = state.filter ? 'Nothing in this folder matches "' + state.filter + '".' : 'This folder is empty.';
      if (!state.filter && has(fp, 'UPLOAD')) msg += ' Upload files or drag them here.';
      body.appendChild(el('tr', null, el('td', { colspan: '6', class: 'dms-empty', text: msg })));
    }

    var pager = $('dms-pager');
    pager.hidden = (data.pages || 1) <= 1;
    $('dms-page-text').textContent = 'Page ' + data.page + ' of ' + data.pages + ' (' + data.total + ' files)';
    pager.querySelector('[data-page="prev"]').disabled = data.page <= 1;
    pager.querySelector('[data-page="next"]').disabled = data.page >= data.pages;
    renderBulk();
    document.dispatchEvent(new CustomEvent('dms:list', { detail: { ids: (data.documents || []).map(function (d) { return d.id; }) } }));
  }

  function folderRowEl(c) {
    var open = el('button', { type: 'button', class: 'dms-name', onclick: function () { go({ ws: state.ws.id, f: c.id }); } },
      icon('folder'), el('span', { text: c.name }), el('span', { class: 'sr-only', text: ' (folder)' }));
    return el('tr', { class: 'dms-row dms-row--folder' },
      el('td', null, open),
      el('td', null, c.inherit_perms === 0 ? el('span', { class: 'dms-chip', text: 'Own permissions' }) : ''),
      el('td', null, ''),
      el('td', { class: 'num' }, ''),
      el('td', { class: 'num', text: when(c.created_at) }),
      el('td', null, el('div', { class: 'row-actions' }, folderMenu(c))));
  }

  function docRowEl(d) {
    var open = el('button', { type: 'button', class: 'dms-name', onclick: function () { openDoc(d.id); } },
      fileIcon(d.name), el('span', null, el('span', { class: 'dms-name__file', text: d.name }),
        d.title ? el('small', { class: 'dms-name__title', text: d.title }) : null,
        d.doc_number ? el('small', { class: 'dms-docno', lang: 'en', text: d.doc_number }) : null));
    var actions = el('div', { class: 'row-actions' });
    if (has(d.perms, 'PREVIEW') && (d.previewable || PREVIEWABLE.indexOf(ext(d.name)) !== -1)) {
      actions.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-icbtn', title: 'Preview', onclick: function () { preview(d); } },
        icon('eye'), el('span', { class: 'sr-only', text: 'Preview ' + d.name }), el('span', { 'aria-hidden': 'true', text: 'Preview' })));
    }
    if (has(d.perms, 'DOWNLOAD')) {
      actions.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-icbtn', title: 'Download', onclick: function () { download(d.id, d.name); } },
        icon('download'), el('span', { class: 'sr-only', text: 'Download ' + d.name }), el('span', { 'aria-hidden': 'true', text: 'Download' })));
    }
    actions.appendChild(docMenu(d));
    var cb = el('input', { type: 'checkbox', class: 'dms-sel', 'aria-label': 'Select ' + d.name, checked: state.sel[d.id] ? true : null });
    cb.addEventListener('change', function () { if (cb.checked) state.sel[d.id] = d; else delete state.sel[d.id]; renderBulk(); });
    return el('tr', { class: 'dms-row' + (state.sel[d.id] ? ' is-selected' : ''), 'data-doc': d.id },
      el('td', null, el('div', { class: 'dms-namecell' }, el('span', { class: 'dms-selcell' }, cb), open), el('div', { class: 'dms-chips' }, statusChips(d))),
      el('td', null, classBadge(d.classification, d.perms)),
      el('td', { class: 'num', text: d.version_no ? 'v' + d.version_no : '' }),
      el('td', { class: 'num', text: d.size || '' }),
      el('td', { class: 'num', text: when(d.updated_at) }),
      el('td', null, actions));
  }

  /* a small disclosure menu (details/summary): keyboard and screen-reader friendly without ARIA menus */
  function menu(label, items) {
    items = items.filter(Boolean);
    if (!items.length) return el('span');
    var det = el('details', { class: 'dms-menu' });
    var list = el('ul', { class: 'dms-menu__list', role: 'list' });
    items.forEach(function (it) {
      list.appendChild(el('li', null, el('button', { type: 'button', class: 'dms-menu__item' + (it.danger ? ' dms-menu__item--danger' : ''), text: it.text,
        onclick: function () { det.open = false; it.run(); } })));
    });
    det.appendChild(el('summary', { class: 'btn btn--secondary btn--sm', title: 'More actions' }, icon('more'), el('span', { 'aria-hidden': 'true', text: 'More' }), el('span', { class: 'sr-only', text: label })));
    det.appendChild(list);
    det.addEventListener('keydown', function (e) { if (e.key === 'Escape') { det.open = false; det.querySelector('summary').focus(); } });
    return det;
  }
  document.addEventListener('click', function (e) {
    document.querySelectorAll('details.dms-menu[open]').forEach(function (m) { if (!m.contains(e.target)) m.open = false; });
  });

  function folderMenu(c, label) {
    var p = c.perms || [];
    return menu((label || 'More actions for folder') + ' ' + c.name, [
      has(p, 'RENAME') && { text: 'Rename', run: function () { renameFolder(c); } },
      // moving a folder changes what its subtree inherits: the API allows it to the Dept Admin only
      has(p, 'MOVE') && isDA() && { text: 'Move', run: function () { moveItem('folder', c); } },
      has(p, 'MANAGE_PERMISSIONS') && { text: 'Permissions', run: function () { openAcl(c); } },
      has(p, 'DELETE') && { text: 'Delete', danger: true, run: function () { deleteFolder(c); } }
    ]);
  }
  function docMenu(d) {
    var p = d.perms || [];
    return menu('More actions for ' + d.name, [
      { text: 'Details and versions', run: function () { openDoc(d.id); } },
      has(p, 'RENAME') && { text: 'Rename', run: function () { renameDoc(d); } },
      has(p, 'MOVE') && { text: 'Move', run: function () { moveItem('doc', d); } },
      has(p, 'DELETE') && { text: 'Delete', danger: true, run: function () { deleteDoc(d); } }
    ]);
  }

  // sorting, filter, paging
  document.querySelectorAll('.dms-sort').forEach(function (b) {
    b.addEventListener('click', function () {
      var k = b.getAttribute('data-sort');
      if (state.sort === k) state.dir = state.dir === 'asc' ? 'desc' : 'asc';
      else { state.sort = k; state.dir = k === 'name' ? 'asc' : 'desc'; }
      state.page = 1;
      loadList();
    });
  });
  var filterTimer = null;
  $('dms-filter').addEventListener('input', function () {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(function () { state.filter = $('dms-filter').value.trim(); state.page = 1; loadList(); }, 300);
  });
  $('dms-pager').addEventListener('click', function (e) {
    var b = e.target.closest('[data-page]');
    if (!b || !state.listing) return;
    state.page = Math.max(1, Math.min(state.listing.pages, state.page + (b.getAttribute('data-page') === 'next' ? 1 : -1)));
    loadList().then(function () { $('dms-list').scrollIntoView({ block: 'start' }); });
  });

  /* ── folder actions ────────────────────────────────────────────── */
  $('dms-new-folder').addEventListener('click', function () {
    promptBox('New folder', 'Folder name', '', 'Create folder', function (name) {
      return post('mkdir', { parent_id: state.folderId, name: name }).then(function () {
        flash('Folder "' + name + '" created.');
        loadList();
      });
    });
  });
  function renameFolder(c) {
    promptBox('Rename folder', 'New name for "' + c.name + '"', c.name, 'Rename', function (name) {
      return post('rename_folder', { id: c.id, name: name }).then(function () { flash('Folder renamed to "' + name + '".'); loadList(); });
    });
  }
  function deleteFolder(c) {
    var txt = isDA()
      ? 'The folder "' + c.name + '" and everything in it go to the recycle bin. You can restore them from there.'
      : 'The folder "' + c.name + '" goes to the recycle bin. You can delete only empty folders you created.';
    confirmBox('Delete this folder?', txt, 'Move to recycle bin', true).then(function (ok) {
      if (!ok) return;
      post('delete_folder', { id: c.id }).then(function () {
        flash('Folder "' + c.name + '" moved to the recycle bin.');
        if (c.id === state.folderId && state.listing && state.listing.breadcrumb.length > 1) {
          var bc = state.listing.breadcrumb;
          go({ ws: state.ws.id, f: bc[bc.length - 2].id });
        } else loadList();
      }).catch(fail);
    });
  }

  /* ── document actions ──────────────────────────────────────────── */
  function renameDoc(d, after) {
    promptBox('Rename file', 'New name for "' + d.name + '" (keep the .' + ext(d.name) + ' ending)', d.name, 'Rename', function (name) {
      return post('rename_doc', { id: d.id, name: name }).then(function () { flash('File renamed to "' + name + '".'); loadList(); if (after) after(); });
    });
  }
  function deleteDoc(d, after) {
    confirmBox('Delete this file?', '"' + d.name + '" goes to the recycle bin with all its versions. It can be restored from there.', 'Move to recycle bin', true).then(function (ok) {
      if (!ok) return;
      post('delete_doc', { id: d.id }).then(function () {
        flash('"' + d.name + '" moved to the recycle bin.');
        loadList();
        if (after) after();
      }).catch(fail);
    });
  }

  /* ── several files at once (dms/lib/bulk.php) ─────────────────── */
  function selected() { return Object.keys(state.sel).map(function (id) { return state.sel[id]; }); }
  function renderBulk() {
    var all = selected(), n = all.length, bar = $('dms-bulkbar');
    var rows = state.listing ? (state.listing.documents || []) : [];
    var sa = $('dms-sel-all');
    sa.hidden = !rows.length;
    sa.checked = rows.length > 0 && n === rows.length;
    sa.indeterminate = n > 0 && n < rows.length;
    document.querySelectorAll('#dms-list-body tr[data-doc]').forEach(function (tr) { tr.classList.toggle('is-selected', !!state.sel[tr.getAttribute('data-doc')]); });
    bar.hidden = n === 0;
    if (!n) return;
    var can = function (p) { return all.filter(function (d) { return has(d.perms, p); }).length; };
    $('dms-bulk-count').textContent = n === 1 ? '1 file selected' : n + ' files selected';
    $('dms-bulk-zip').disabled = !can('DOWNLOAD');
    $('dms-bulk-move').disabled = !can('MOVE');
    $('dms-bulk-class').disabled = !can('EDIT_METADATA');
    $('dms-bulk-del').disabled = !can('DELETE');
  }
  $('dms-sel-all').addEventListener('change', function () {
    var on = this.checked;
    state.sel = {};
    if (on && state.listing) (state.listing.documents || []).forEach(function (d) { state.sel[d.id] = d; });
    document.querySelectorAll('#dms-list-body .dms-sel').forEach(function (c) { c.checked = on; });
    renderBulk();
  });
  $('dms-bulk-clear').addEventListener('click', function () {
    state.sel = {};
    document.querySelectorAll('#dms-list-body .dms-sel').forEach(function (c) { c.checked = false; });
    renderBulk();
    $('dms-filter').focus();
  });
  /** The selected files that allow $perm, and a sentence about the ones left out. */
  function usable(perm) {
    var all = selected(), ok = all.filter(function (d) { return has(d.perms, perm); });
    var left = all.length - ok.length;
    return { docs: ok, note: left ? ' ' + (left === 1 ? '1 selected file is' : left + ' selected files are') + ' left out because you cannot do this to them.' : '' };
  }
  /** Runs one request per file, one after another, then says what happened. */
  function runEach(docs, what, call, where) {
    var st = $('dms-bulk-status'), i = 0, done = [], failed = [];
    var btns = document.querySelectorAll('#dms-bulkbar button');
    btns.forEach(function (b) { b.disabled = true; });
    function next() {
      if (i >= docs.length) return finish();
      var x = docs[i++];
      st.textContent = (what === 'move' ? 'Moving ' : 'Deleting ') + i + ' of ' + docs.length + '…';
      return call(x).then(function () { done.push(x); }, function (ex) {
        if (ex && ex.sessionEnded) throw ex;
        failed.push(x.name + ' (' + ((ex && ex.message) || 'failed') + ')');
      }).then(next);
    }
    function finish() {
      st.textContent = '';
      var msg = what === 'move' ? (done.length === 1 ? '1 file moved to "' + where + '".' : done.length + ' files moved to "' + where + '".')
                                : (done.length === 1 ? '1 file moved to the recycle bin.' : done.length + ' files moved to the recycle bin.');
      if (failed.length) msg += ' Not done: ' + failed.join('; ') + '.';
      flash(msg, failed.length > 0 && !done.length);
      state.sel = {};
      loadList();
    }
    next().catch(function (ex) { if (!(ex && ex.sessionEnded)) fail(ex); });
  }
  $('dms-bulk-del').addEventListener('click', function () {
    var u = usable('DELETE');
    if (!u.docs.length) return;
    confirmBox(u.docs.length === 1 ? 'Delete 1 file?' : 'Delete ' + u.docs.length + ' files?',
      'They go to the recycle bin with all their versions and can be restored from there.' + u.note, 'Move to recycle bin', true).then(function (ok) {
      if (ok) runEach(u.docs, 'delete', function (x) { return post('delete_doc', { id: x.id }); });
    });
  });
  $('dms-bulk-move').addEventListener('click', function () {
    var u = usable('MOVE');
    if (!u.docs.length) return;
    if (u.note) flash(u.note.trim());
    moveItem('docs', { ids: u.docs.map(function (x) { return x.id; }), docs: u.docs, folder_id: state.folderId, name: u.docs.length + ' files' });
  });
  $('dms-bulk-class').addEventListener('click', function () {
    var u = usable('EDIT_METADATA');
    if (!u.docs.length) return;
    $('dms-bulk-class-text').textContent = (u.docs.length === 1 ? '1 file' : u.docs.length + ' files') + ' will get the classification you choose.' + u.note;
    var cur = u.docs.map(function (x) { return x.classification; });
    $('dms-bulk-class-sel').value = cur.every(function (c) { return c === cur[0]; }) ? cur[0] : 'internal';
    var d = $('dms-bulk-class-d');
    $('dms-bulk-class-form').onsubmit = function (e) {
      e.preventDefault();
      var ok = $('dms-bulk-class-ok'), cls = $('dms-bulk-class-sel').value;
      ok.disabled = true;
      post('bulk_classify', { ids: u.docs.map(function (x) { return x.id; }), classification: cls }).then(function (r) {
        d.close();
        var bad = (r.results || []).filter(function (x) { return !x.ok; });
        var msg = r.changed === 1 ? '1 file is now ' + CLASS_LABEL[cls] + '.' : r.changed + ' files are now ' + CLASS_LABEL[cls] + '.';
        if (bad.length) msg += ' Not changed: ' + bad.map(function (x) { return (x.name || 'a file') + ' (' + x.error + ')'; }).join('; ') + '.';
        flash(msg, bad.length > 0 && !r.changed);
        state.sel = {};
        loadList();
      }).catch(fail).then(function () { ok.disabled = false; });
    };
    openDialog(d);
    $('dms-bulk-class-sel').focus();
  });
  $('dms-bulk-zip').addEventListener('click', function () {
    var u = usable('DOWNLOAD');
    if (!u.docs.length) return;
    if (u.docs.length > 50) { flash('A ZIP can hold at most 50 files. Choose fewer.', true); return; }
    var btn = this, st = $('dms-bulk-status');
    btn.disabled = true;
    st.textContent = 'Preparing the ZIP of ' + u.docs.length + ' files…';
    fetch(url('download_zip'), { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF, 'Accept': 'application/zip, application/json' },
      body: JSON.stringify({ ids: u.docs.map(function (x) { return x.id; }) }) }).then(function (res) {
      if (res.status === 401) { sessionEnded(); throw { sessionEnded: true }; }
      if (!res.ok) return res.json().catch(function () { return {}; }).then(function (j) { throw new ApiError(j.error || defaultError(res.status), res.status, j); });
      var cd = res.headers.get('Content-Disposition') || '', m = /filename="([^"]+)"/.exec(cd);
      return res.blob().then(function (b) {
        var href = URL.createObjectURL(b);
        var a = el('a', { href: href, download: m ? m[1] : 'documents.zip', hidden: true });
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(href); a.remove(); }, 2000);
        flash((u.docs.length === 1 ? '1 file' : u.docs.length + ' files') + ' downloaded as a ZIP.' + u.note);
      });
    }).catch(fail).then(function () { st.textContent = ''; btn.disabled = false; renderBulk(); });
  });

  /* ── move: folder picker ───────────────────────────────────────── */
  function moveItem(kind, item, after) {
    var d = $('dms-picker'), list = $('dms-picker-list'), err = $('dms-picker-err'), ok = $('dms-picker-ok');
    var cur = null;
    $('dms-picker-h').textContent = kind === 'docs' ? 'Move ' + item.ids.length + ' files to' : 'Move "' + item.name + '" to';
    err.hidden = true;
    function load(folderId) {
      clear(list).appendChild(el('li', { class: 'dms-empty', text: 'Loading folders…' }));
      ok.disabled = true;
      api('list', { folder_id: folderId, page: 1 }).then(function (data) {
        cur = data;
        renderPath($('dms-picker-path'), data.breadcrumb || [], load);
        clear(list);
        var kids = (data.folders || []).filter(function (c) { return !(kind === 'folder' && c.id === item.id); });
        kids.forEach(function (c) {
          list.appendChild(el('li', null, el('button', { type: 'button', class: 'dms-picker-item', onclick: function () { load(c.id); } },
            icon('folder'), el('span', { text: c.name }), el('span', { class: 'sr-only', text: ' (open)' }))));
        });
        if (!kids.length) list.appendChild(el('li', { class: 'dms-empty', text: 'No folders inside.' }));
        var need = kind === 'folder' ? 'CREATE_FOLDER' : 'UPLOAD';
        var here = data.folder.id;
        var same = kind === 'folder' ? here === state.folderId || here === item.id : here === (item.folder_id || state.folderId);
        ok.disabled = !has(data.folder.perms, need) || same;
        ok.textContent = 'Move to "' + data.folder.name + '"';
        $('dms-picker-note').textContent = same ? 'It is already here. Open another folder.'
          : (!has(data.folder.perms, need) ? 'You cannot move things into this folder.' : 'Choose a folder in this workspace. Files cannot be moved to another department.');
      }).catch(function (e) { clear(list); fail(e); });
    }
    ok.onclick = function () {
      if (!cur) return;
      ok.disabled = true;
      var target = cur.folder;
      if (kind === 'docs') { d.close(); runEach(item.docs, 'move', function (x) { return post('move_doc', { id: x.id, target_id: target.id }); }, target.name); return; }
      post(kind === 'folder' ? 'move_folder' : 'move_doc', { id: item.id, target_id: target.id }).then(function () {
        d.close();
        flash('"' + item.name + '" moved to "' + target.name + '".');
        loadList();
        if (after) after();
      }).catch(function (e) {
        if (e && e.sessionEnded) return;
        err.textContent = e.message; err.hidden = false; ok.disabled = false;
      });
    };
    openDialog(d);
    load(state.ws.root_id);
  }

  /* ── preview ───────────────────────────────────────────────────── */
  var previewSeq = 0;
  function preview(d, at) {
    var seq = ++previewSeq;   // a later preview or view makes an answer still on its way stale
    var native = PREVIEWABLE.indexOf(ext(d.name)) !== -1;
    if (!native && !d.previewable) { flash('This file type has no preview. Download it instead.', true); return; }
    var body = clear($('dms-preview-body'));
    /* at.version: an older version from the Versions table ({ id, no }); without it the newest version opens */
    var pq = at && at.version ? { id: d.id, version_id: at.version.id } : { id: d.id };
    $('dms-preview-h').textContent = 'Preview: ' + d.name + (at && at.version ? ' (version ' + at.version.no + ')' : '');
    if (native) {
      /* from a search hit: open at the page the words are on (the browser's PDF viewer reads #page; #search marks the
         words where the page has a text layer: a scanned page has none, so the found text is shown above instead) */
      var frag = at && at.page ? '#page=' + at.page + (at.word ? '&search=' + encodeURIComponent(at.word) : '') : '';
      if (at && at.page) body.appendChild(el('p', { class: 'dms-notice dms-found' }, el('b', { text: 'Found on page ' + at.page + ':' }), ' ',
        el('span', { 'data-no-i18n': '', lang: 'en', text: at.snippet || '' })));
      body.appendChild(el('iframe', { class: 'dms-preview-frame', title: 'Preview of ' + d.name, src: url('preview', pq) + frag, referrerpolicy: 'same-origin' }));
      body.appendChild(el('p', { class: 'form__note', text: 'Opening a preview is recorded in the audit log.' }));
      openDialog($('dms-preview'));
      return;
    }
    /* Office and text files: the server makes a PDF copy the first time (a few seconds), then serves it.
       Fetch it first, so a failure shows as a message instead of an error page inside the frame. */
    var wait = el('p', { class: 'form__note', role: 'status', text: 'Preparing the preview. The first time can take a few seconds…' });
    body.appendChild(wait);
    openDialog($('dms-preview'));
    fetch(url('preview', pq), { credentials: 'same-origin' }).then(function (res) {
      if (res.status === 401) { sessionEnded(); throw { sessionEnded: true }; }
      if (!res.ok) return res.json().catch(function () { return {}; }).then(function (j) { throw new ApiError(j.error || defaultError(res.status), res.status, j); });
      return res.blob();
    }).then(function (blob) {
      if (!$('dms-preview').open || seq !== previewSeq) return;   // not the heading text: the Hindi layer rewrites it
      var obj = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
      clear(body);
      var fr = el('iframe', { class: 'dms-preview-frame', title: 'Preview of ' + d.name, src: obj });
      body.appendChild(fr);
      body.appendChild(el('p', { class: 'form__note', text: 'This is a PDF copy made for viewing; layout can differ slightly from Microsoft Office. Download the file for the original. Opening a preview is recorded in the audit log.' }));
      $('dms-preview').addEventListener('close', function rev() { URL.revokeObjectURL(obj); $('dms-preview').removeEventListener('close', rev); });
    }).catch(function (ex) {
      if ((ex && ex.sessionEnded) || seq !== previewSeq) return;
      clear(body);
      body.appendChild(el('p', { class: 'flash flash--err', text: ex.message || defaultError(0) }));
    });
  }

  /* Restricted files: server-rendered page images stamped with the viewer's name; the file itself never comes here */
  function viewPages(d) {
    previewSeq++;
    var body = clear($('dms-preview-body'));
    $('dms-preview-h').textContent = 'View: ' + d.name;
    body.appendChild(el('p', { class: 'form__note', text: 'Loading…' }));
    openDialog($('dms-preview'));
    api('view_info', { id: d.id }).then(function (r) {
      var total = Math.max(1, r.pages || 1), page = 1;
      clear(body);
      var img = el('img', { class: 'dms-view-page', alt: 'Page 1 of ' + total + ' of ' + d.name, draggable: 'false' });
      img.addEventListener('contextmenu', function (e) { e.preventDefault(); });
      var label = el('span', { class: 'dms-view-count', 'aria-live': 'polite' });
      var prev = el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Previous page' });
      var next = el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Next page' });
      var err = el('p', { class: 'flash flash--err', hidden: true });
      function show(n) {
        page = n;
        img.src = url('view_page', { id: d.id, page: n });
        img.alt = 'Page ' + n + ' of ' + total + ' of ' + d.name;
        label.textContent = 'Page ' + n + ' of ' + total;
        prev.disabled = n <= 1; next.disabled = n >= total;
        err.hidden = true;
      }
      img.addEventListener('error', function () { err.textContent = 'This page could not be shown. You may have viewed too many pages in a short time: wait a few minutes.'; err.hidden = false; });
      prev.addEventListener('click', function () { if (page > 1) show(page - 1); });
      next.addEventListener('click', function () { if (page < total) show(page + 1); });
      body.appendChild(el('div', { class: 'btn-row dms-view-nav' }, prev, label, next));
      body.appendChild(err);
      body.appendChild(el('div', { class: 'dms-view-wrap' }, img));
      body.appendChild(el('p', { class: 'form__note', text: 'Every page you open is recorded in the audit log and marked with your name, employee ID, the time and your network address.' }));
      show(1);
    }).catch(function (e) { clear(body); if (!(e && e.sessionEnded)) body.appendChild(el('p', { class: 'flash flash--err', text: e.message })); });
  }

  /* ── document details ──────────────────────────────────────────── */
  function openDoc(id) {
    var d = $('dms-doc'), body = clear($('dms-doc-body'));
    body.appendChild(el('p', { class: 'dms-empty', text: 'Loading…' }));
    $('dms-doc-h').textContent = 'Document';
    openDialog(d);
    return api('doc', { id: id }).then(function (data) {
      state.openDoc = data.document;
      renderDoc(data.document, data.versions || []);
    }).catch(function (e) {
      clear(body);
      if (e && e.sessionEnded) return;
      body.appendChild(el('p', { class: 'flash flash--err', text: e.message }));
    });
  }
  /* whether the words inside are searchable yet (dms/lib/searchtext.php): asked again while the file waits or is
     being read, with a bar that fills page by page for a scanned PDF */
  var TEXT_STATE = {
    waiting: ['Waiting to be read', 'wait', 'The words inside will be searchable after the next reading, usually within 10 minutes. You can close this; it carries on.'],
    reading: ['Being read', 'lock', ''],
    ready: ['Searchable', 'ok', 'The words inside this file can be found with search.'],
    no_text: ['No text found', 'wait', 'Nothing readable was found inside. Find it by its name, number or details.'],
    failed: ['Could not be read', 'bad', 'This file could not be read for search. Find it by its name, number or details.'],
    not_indexed: ['Not searched inside', 'lock', 'Confidential and Restricted files are never searched inside, so their words stay out of the search index.']
  };
  var textPoll = null;
  function searchTextSection(doc) {
    var sec = el('section', { class: 'dms-doc-sec dms-text', 'aria-labelledby': 'dms-text-h' },
      el('h3', { id: 'dms-text-h', class: 'dms-sub-h', text: 'Search inside the file' }),
      el('div', { id: 'dms-text-out' }), el('p', { id: 'dms-text-live', class: 'sr-only', 'aria-live': 'polite' }));
    renderTextState(sec.querySelector('#dms-text-out'), doc.search_text, null);
    pollText(doc.id, doc.search_text);
    return sec;
  }
  function renderTextState(box, s, live) {
    var st = TEXT_STATE[s.state] || TEXT_STATE.waiting;
    var bar = box.querySelector('.dms-ocr');
    if (box.getAttribute('data-state') === s.state && s.state === 'reading' && bar && (s.total > 0) === bar.classList.contains('is-known')) {
      setBar(bar, s);   // same state: move the bar only
      return;
    }
    clear(box).setAttribute('data-state', s.state);
    box.appendChild(el('p', { class: 'dms-text__head' }, el('span', { class: 'dms-chip dms-chip--' + st[1], text: st[0] })));
    if (s.state === 'reading') {
      bar = el('div', { class: 'dms-ocr', role: 'progressbar', 'aria-labelledby': 'dms-text-h' },
        el('div', { class: 'dms-ocr__track' }, el('span', { class: 'dms-ocr__fill' })), el('p', { class: 'dms-ocr__count' }));
      box.appendChild(bar);
      setBar(bar, s);
      box.appendChild(el('p', { class: 'form__note', text: 'Scanned pages are read one by one with OCR. You can close this; it carries on.' }));
    } else {
      var note = st[2];
      if (s.state === 'ready' && s.ocr) note += ' Scanned pages were read with OCR.';
      if (s.state === 'ready' && s.partial) note += ' Only part of the scanned pages could be read in the time allowed.';
      box.appendChild(el('p', { class: 'form__note', text: note }));
    }
    if (live !== null) { var lv = $('dms-text-live'); if (lv) lv.textContent = st[0]; }
  }
  function setBar(bar, s) {
    var known = s.total > 0;
    bar.classList.toggle('is-known', known);
    var pct = known ? Math.min(100, Math.round(s.done * 100 / s.total)) : 0;
    bar.querySelector('.dms-ocr__fill').style.width = known ? pct + '%' : '';
    if (known) { bar.setAttribute('aria-valuemin', '0'); bar.setAttribute('aria-valuemax', String(s.total)); bar.setAttribute('aria-valuenow', String(s.done)); }
    else { bar.removeAttribute('aria-valuenow'); }
    bar.querySelector('.dms-ocr__count').textContent = known ? 'Reading scanned pages: ' + s.done + ' of ' + s.total : 'Reading the file…';
  }
  function pollText(id, s) {
    clearTimeout(textPoll);
    if (!s || (s.state !== 'waiting' && s.state !== 'reading')) return;
    textPoll = setTimeout(function () {
      if (!state.openDoc || state.openDoc.id !== id || !$('dms-doc').open) return;
      api('text_status', { id: id }).then(function (r) {
        var box = $('dms-text-out');
        if (!state.openDoc || state.openDoc.id !== id || !box) return;
        renderTextState(box, r.search_text, true);
        pollText(id, r.search_text);
      }).catch(function () { /* a failed check is tried again when the file is opened next */ });
    }, s.state === 'reading' ? 3000 : 10000);
  }
  /* digital signatures in a PDF (dms/lib/dsc.php): checked when asked, kept per version on the server */
  var SIG_STATE = {
    valid: ['Valid', 'ok', 'The signature is intact and the signer\'s certificate comes from a trusted certifying authority.'],
    unconfirmed: ['Signer not confirmed', 'wait', 'The signature is intact, but the signer\'s certificate could not be traced to a trusted certifying authority.'],
    expired: ['Certificate expired', 'wait', 'The signature is intact, but the signer\'s certificate has expired since. It may have been valid when the file was signed.'],
    broken: ['Broken', 'bad', 'The file was changed after this signature was made, or the signature is damaged. Do not rely on it.'],
    unsupported: ['Not supported', 'wait', 'This is an old kind of signature that cannot be checked here.'],
    invalid: ['Unreadable', 'bad', 'This signature is malformed and cannot be checked.']
  };
  function signaturesSection(doc) {
    var out = el('div', { id: 'dms-sig-out', 'aria-live': 'polite' });
    var btn = el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Check signatures' });
    btn.addEventListener('click', function () {
      btn.disabled = true;
      clear(out).appendChild(el('p', { class: 'form__note', text: 'Checking the signatures…' }));
      api('signatures', { id: doc.id }).then(function (r) { renderSignatures(out, r); })
        .catch(function (e) { clear(out).appendChild(el('p', { class: 'flash flash--err', text: e.message })); })
        .then(function () { btn.disabled = false; });
    });
    return el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-sig-h' },
      el('h3', { id: 'dms-sig-h', class: 'dms-sub-h', text: 'Digital signatures' }),
      el('p', { class: 'form__note', text: 'Checks the DSC or eSign signatures in this PDF: whether the file is unchanged since signing, and who signed it.' }),
      el('div', { class: 'btn-row' }, btn), out);
  }
  function renderSignatures(out, r) {
    clear(out);
    var sigs = r.signatures || [];
    if (!sigs.length) { out.appendChild(el('p', { class: 'dms-notice', text: 'This PDF has no digital signature.' })); return; }
    if (r.changed_after) out.appendChild(el('p', { class: 'dms-notice dms-notice--warn', role: 'alert', text: 'The file was changed after its last signature: something was added to it later. The signatures below cover an earlier state of the file.' }));
    var list = el('ol', { class: 'dms-sigs' });
    sigs.forEach(function (s) {
      var st = SIG_STATE[s.state] || SIG_STATE.invalid;
      var who = s.signer ? s.signer.cn + (s.signer.o ? ', ' + s.signer.o : '') : '';
      list.appendChild(el('li', { class: 'dms-sig' },
        el('div', { class: 'dms-sig__head' }, el('span', { class: 'dms-chip dms-chip--' + st[1], text: st[0] }),
          who ? el('b', { 'data-no-i18n': '', text: who }) : null),
        el('p', { class: 'dms-sig__line', text: st[2] }),
        s.issuer && s.issuer.cn ? el('p', { class: 'dms-sig__line' }, el('span', { text: 'Certificate issued by:' }), ' ', el('span', { 'data-no-i18n': '', text: s.issuer.cn + (s.issuer.o ? ', ' + s.issuer.o : '') })) : null,
        s.signed_at ? el('p', { class: 'dms-sig__line' }, el('span', { text: 'Signing time written in the file:' }), ' ', el('span', { text: when(s.signed_at) })) : null,
        s.valid_to ? el('p', { class: 'dms-sig__line' }, el('span', { text: 'Certificate valid until:' }), ' ', el('span', { text: when(s.valid_to) })) : null,
        s.reason ? el('p', { class: 'dms-sig__line' }, el('span', { text: 'Reason:' }), ' ', el('span', { 'data-no-i18n': '', lang: 'en', text: s.reason })) : null,
        s.location ? el('p', { class: 'dms-sig__line' }, el('span', { text: 'Place:' }), ' ', el('span', { 'data-no-i18n': '', lang: 'en', text: s.location })) : null,
        s.state !== 'invalid' && s.state !== 'unsupported' ? el('p', { class: 'dms-sig__line', text: s.covers_all ? 'Covers the whole file.' : 'Covers the file as it was before later additions.' }) : null));
    });
    out.appendChild(list);
    if (!r.ca) out.appendChild(el('p', { class: 'form__note', text: 'No list of trusted certifying authorities is set up on this server (DMS_DSC_CA_FILE), so no signer can be confirmed. Ask IT to add the CCA India roots.' }));
    out.appendChild(el('p', { class: 'form__note', text: 'Whether a certificate was revoked is not checked: the server does not reach the certifying authorities online.' }));
  }

  function refreshDoc() { if (state.openDoc && $('dms-doc').open) openDoc(state.openDoc.id); }

  function renderDoc(doc, versions) {
    var p = doc.perms || [];
    var body = clear($('dms-doc-body'));
    $('dms-doc-h').textContent = doc.name;

    // summary
    body.appendChild(el('div', { class: 'dms-doc-sum' },
      classBadge(doc.classification, p), statusChips(doc),
      el('p', { class: 'form__note', text: (doc.owner ? 'Owner: ' + doc.owner.name + '. ' : '') + 'Size ' + doc.size + '. Updated ' + when(doc.updated_at) + '.' })));
    if (doc.classification === 'restricted' && !has(p, 'DOWNLOAD')) {
      body.appendChild(el('p', { class: 'dms-notice', text: doc.view_pages
        ? 'Restricted document: you can read it as page images marked with your name. It cannot be downloaded or printed from here.'
        : 'Restricted document: only the Dept Admin can open or download it. Everyone else sees its details only.' }));
    }
    if (doc.shared_with_me) {
      var sw = doc.shared_with_me;
      body.appendChild(el('div', { class: 'dms-notice dms-notice--share' },
        el('p', { text: 'Shared with you by ' + (sw.by || 'the Dept Admin') + ' until ' + when(sw.until) + '. Reason: ' + sw.reason }),
        el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Remove from my list', onclick: function () {
          confirmBox('Remove this file from your list?', 'You will no longer be able to open it. Only its Dept Admin can share it with you again.', 'Remove', true).then(function (ok) {
            if (ok) post('share_revoke', { id: doc.id, share_id: sw.id }).then(function () { $('dms-doc').close(); flash('Removed. You can no longer open "' + doc.name + '".'); loadShared(); }).catch(fail);
          });
        } })));
    }
    if (doc.legal_hold) {
      body.appendChild(el('p', { class: 'dms-notice dms-notice--hold' }, icon('lock'),
        el('span', { text: 'Legal hold since ' + when(doc.legal_hold.at) + ': ' + (doc.legal_hold.reason || '') + '. It cannot be deleted or given new versions until the Dept Admin lifts the hold.' })));
    } else if (doc.retention_until && doc.retention_until > new Date().toISOString().slice(0, 10)) {
      body.appendChild(el('p', { class: 'form__note', text: 'Kept under the retention rule for ' + (doc.doc_type || '') + ' files until ' + doc.retention_until + '. It cannot be deleted before then.' }));
    }

    // actions
    var acts = el('div', { class: 'btn-row dms-doc-acts' });
    acts.appendChild(starButton(doc, false));
    var previewable = !!doc.previewable;
    if (has(p, 'PREVIEW') && previewable) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { preview(doc); } }, icon('eye'), 'Preview'));
    if (has(p, 'DOWNLOAD')) acts.appendChild(el('button', { type: 'button', class: 'btn btn--primary btn--sm', onclick: function () { download(doc.id, doc.name); } }, icon('download'), 'Download'));
    if (doc.view_pages) acts.appendChild(el('button', { type: 'button', class: 'btn btn--primary btn--sm', onclick: function () { viewPages(doc); } }, icon('eye'), 'View (watermarked)'));
    if (!doc.locked_by && has(p, 'NEW_VERSION')) {
      acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Check out',
        title: 'Lock the file while you edit it, so nobody else adds a version',
        onclick: function () { post('checkout', { id: doc.id }).then(function () { flash('Checked out. Others cannot add versions until you check it in.'); refreshDoc(); loadList(); refreshCheckoutCount(); }).catch(fail); } }));
    }
    if (doc.locked_by && (doc.locked_by_me || isDA())) {
      acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: doc.locked_by_me ? 'Check in' : 'Release check-out',
        onclick: function () { post('checkin', { id: doc.id }).then(function () { flash('Checked in.'); refreshDoc(); loadList(); refreshCheckoutCount(); }).catch(fail); } }));
    }
    if (has(p, 'NEW_VERSION')) acts.appendChild(newVersionPicker(doc));
    if (has(p, 'RENAME')) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Rename', onclick: function () { renameDoc(doc, refreshDoc); } }));
    if (has(p, 'MOVE')) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Move', onclick: function () { moveItem('doc', doc, refreshDoc); } }));
    if (doc.can_hold) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: doc.legal_hold ? 'Lift legal hold' : 'Legal hold',
      title: doc.legal_hold ? 'Allow this file to be deleted or changed again' : 'Stop anyone deleting or replacing this file (court case, inquiry, audit)',
      onclick: function () {
        var on = !doc.legal_hold;
        promptBox(on ? 'Put under legal hold' : 'Lift legal hold', on ? 'Reason (case, order or inquiry number)' : 'Why the hold is lifted', '', on ? 'Put on hold' : 'Lift hold', function (v) {
          return post('legal_hold', { id: doc.id, on: on ? 1 : 0, reason: v }).then(function () { flash(on ? 'The file is now under legal hold.' : 'Legal hold lifted.'); refreshDoc(); });
        });
      } }));
    if (has(p, 'DELETE')) acts.appendChild(el('button', { type: 'button', class: 'btn btn--danger btn--sm', text: 'Delete',
      onclick: function () { deleteDoc(doc, function () { $('dms-doc').close(); }); } }));
    if (acts.firstChild) body.appendChild(acts);
    if (doc.status === 'scanning') body.appendChild(el('p', { class: 'form__note', text: 'This file is still being scanned for viruses. It can be opened once the scan is clean.' }));
    if (doc.search_text && doc.search_text.state !== 'unsupported') body.appendChild(searchTextSection(doc));
    body.appendChild(el('div', { id: 'dms-doc-review' }));   // filled by assets/dms-review.js
    if (ext(doc.name) === 'pdf' && has(p, 'PREVIEW') && doc.status !== 'scanning') body.appendChild(signaturesSection(doc));

    // metadata
    body.appendChild(metaSection(doc, has(p, 'EDIT_METADATA')));
    body.appendChild(linksSection(doc));
    if (doc.is_dept_admin) body.appendChild(sharesSection(doc));

    // versions
    var vs = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-ver-h' }, el('h3', { id: 'dms-ver-h', class: 'dms-sub-h', text: 'Versions' }));
    var cmpOk = versions.filter(function (v) { return v.scan_status === 'clean' || v.scan_status === 'not_scanned'; });
    if (cmpOk.length >= 2 && has(p, 'PREVIEW') && COMPARE_EXT.indexOf(ext(doc.name)) !== -1) {
      vs.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-cmp-open', text: 'Compare versions', onclick: function () { compareDialog(doc, cmpOk); } }));
    }
    var tbl = el('table', { class: 'tbl dms-tbl dms-tbl--compact dms-ver-tbl' },
      el('caption', { class: 'sr-only', text: 'Versions of ' + doc.name + ', newest first' }),
      el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Version' }), el('th', { scope: 'col', text: 'Uploaded' }),
        el('th', { scope: 'col', text: 'By' }), el('th', { scope: 'col', text: 'Size' }), el('th', { scope: 'col', text: 'Scan' }),
        el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))));
    var tb = el('tbody');
    versions.forEach(function (v, i) {
      var okScan = v.scan_status === 'clean' || v.scan_status === 'not_scanned';
      var cell = el('div', { class: 'row-actions' });
      var fname = doc.name.replace(/(\.[^.]+)$/, '_v' + v.version_no + '$1');
      if (i > 0 && okScan && has(p, 'PREVIEW') && doc.previewable) cell.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm',
        onclick: function () { preview(doc, { version: { id: v.id, no: v.version_no } }); } },
        el('span', { 'aria-hidden': 'true', text: 'Preview' }), el('span', { class: 'sr-only', text: 'Preview version ' + v.version_no })));
      if (okScan && has(p, 'DOWNLOAD')) cell.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { download(doc.id, i === 0 ? doc.name : fname, v.id); } },
        el('span', { 'aria-hidden': 'true', text: 'Download' }), el('span', { class: 'sr-only', text: 'Download version ' + v.version_no })));
      if (i > 0 && okScan && has(p, 'NEW_VERSION')) cell.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm',
        onclick: function () { restoreVersion(doc, v); } },
        el('span', { 'aria-hidden': 'true', text: 'Restore' }), el('span', { class: 'sr-only', text: 'Restore version ' + v.version_no })));
      tb.appendChild(el('tr', null,
        el('td', { text: 'v' + v.version_no + (i === 0 ? ' (latest)' : '') }),
        el('td', { class: 'num', text: when(v.created_at) }),
        el('td', { text: v.uploaded_by || '' }),
        el('td', { class: 'num', text: v.size }),
        el('td', { text: { clean: 'Clean', not_scanned: 'Not scanned', pending: 'Waiting', infected: 'Infected' }[v.scan_status] || v.scan_status }),
        el('td', null, cell)));
    });
    tbl.appendChild(tb);
    vs.appendChild(el('div', { class: 'tbl-wrap' }, tbl));
    vs.appendChild(el('p', { class: 'form__note', text: 'Every version counts towards the department’s storage.' }));
    body.appendChild(vs);
    body.appendChild(commentsSection(doc));

    // who accessed this (Dept Admin)
    if (isDA()) {
      var hs = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-hist-h' }, el('h3', { id: 'dms-hist-h', class: 'dms-sub-h', text: 'Who accessed this' }));
      var holder = el('div');
      hs.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Show access history', onclick: function (e) {
        var btn = e.currentTarget;
        btn.disabled = true;
        api('doc_history', { id: doc.id }).then(function (h) { btn.remove(); renderHistory(holder, h.events || []); }).catch(function (ex) { btn.disabled = false; fail(ex); });
      } }));
      hs.appendChild(holder);
      body.appendChild(hs);
    }
    document.dispatchEvent(new CustomEvent('dms:doc', { detail: { doc: doc } }));
  }

  /* ── document types, automatic numbers and type fields (dms/lib/doctypes.php) ── */
  var typeCache = {};   // workspace id → promise of the types list
  function docTypes() {
    var ws = state.ws ? state.ws.id : '';
    if (!typeCache[ws]) typeCache[ws] = api('doc_types', { workspace_id: ws }).then(function (r) { return r.types || []; })
      .catch(function (e) { delete typeCache[ws]; throw e; });
    return typeCache[ws];
  }
  function expiryChip(days) {
    if (days === null || days === undefined) return null;
    if (days < 0) return el('span', { class: 'dms-chip dms-chip--bad', text: 'Expired' });
    if (days === 0) return el('span', { class: 'dms-chip dms-chip--bad', text: 'Expires today' });
    if (days <= 30) return el('span', { class: 'dms-chip dms-chip--warn', text: days === 1 ? 'Expires tomorrow' : 'Expires in ' + days + ' days' });
    return null;
  }
  function fieldValueText(f, v) {
    if (v === undefined || v === null || v === '') return '—';
    if (f.kind === 'date') return dateText(v);
    if (f.kind === 'money') return '₹ ' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    return String(v);
  }
  function dateText(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
    return m ? m[3] + '.' + m[2] + '.' + m[1] : (v || '');
  }

  function metaSection(doc, editable) {
    var sec = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-meta-h' }, el('h3', { id: 'dms-meta-h', class: 'dms-sub-h', text: 'Details' }));
    var holder = el('div', null, el('p', { class: 'form__note', text: 'Loading…' }));
    sec.appendChild(holder);
    docTypes().then(function (types) { clear(holder); holder.appendChild(editable ? metaForm(doc, types) : metaList(doc, types)); })
      .catch(function () { clear(holder); holder.appendChild(editable ? metaForm(doc, []) : metaList(doc, [])); });
    return sec;
  }

  function typeOf(doc, types) { return types.filter(function (t) { return t.code === doc.type_code; })[0] || null; }

  function metaList(doc, types) {
    var t = typeOf(doc, types), dl = el('dl', { class: 'dms-meta' });
    function row(k, v, en) { dl.appendChild(el('dt', { text: k })); dl.appendChild(el('dd', en ? { lang: 'en', text: v } : { text: v })); }
    row('Title', doc.title || '—', !!doc.title);
    if (doc.description) {
      dl.appendChild(el('dt', { text: 'Description' }));
      dl.appendChild(el('dd', { class: 'dms-meta__text', lang: 'en', text: doc.description }));
    }
    row('Document type', doc.doc_type || '—');
    dl.appendChild(el('dt', { text: 'Document number' }));
    dl.appendChild(el('dd', null, doc.doc_number ? el('span', { class: 'dms-docno', lang: 'en', text: doc.doc_number }) : '—'));
    if (t) t.fields.forEach(function (f) {
      var v = doc.type_fields ? doc.type_fields[f.key] : null;
      dl.appendChild(el('dt', { text: f.label }));
      dl.appendChild(el('dd', null, el('span', { lang: f.kind === 'text' ? 'en' : null, text: fieldValueText(f, v) }), f.expiry && v ? [' ', expiryChip(doc.days_left)] : null));
    });
    if (doc.type_fields && doc.type_fields.earlier_number) row('Earlier number', doc.type_fields.earlier_number, true);
    row('Document date', doc.doc_date ? dateText(doc.doc_date) : '—');
    row('Tags', doc.tags || '—', !!doc.tags);
    return dl;
  }

  function metaForm(doc, types) {
    var form = el('form', { class: 'form dms-meta-form', novalidate: true });
    var legacy = doc.doc_type && !doc.type_code;   // a free-text type from before the standard types
    var canRetype = !doc.numbered || doc.is_dept_admin;

    form.appendChild(el('div', { class: 'field' }, el('label', { for: 'dms-m-title', text: 'Title' }),
      el('input', { id: 'dms-m-title', name: 'title', type: 'text', maxlength: 250, value: doc.title || '', autocomplete: 'off' })));
    if (doc.can_describe) {
      var desc = el('textarea', { id: 'dms-m-desc', name: 'description', rows: 3, maxlength: 1000 });
      desc.value = doc.description || '';
      form.appendChild(el('div', { class: 'field dms-meta-form__wide' }, el('label', { for: 'dms-m-desc', text: 'Description' }), desc));
    }

    // type
    var tsel = el('select', { id: 'dms-m-type', name: 'type_code', 'aria-describedby': 'dms-m-type-hint', disabled: canRetype ? null : true });
    if (!doc.numbered) tsel.appendChild(el('option', { value: '', text: '(No type)' }));
    if (legacy) tsel.appendChild(el('option', { value: '=legacy', text: doc.doc_type + ' (old free-text type)', selected: true }));
    types.forEach(function (t) { tsel.appendChild(el('option', { value: t.code, text: t.label, selected: t.code === doc.type_code ? true : null })); });
    var thint = el('span', { class: 'form__note', id: 'dms-m-type-hint' });
    form.appendChild(el('div', { class: 'field' }, el('label', { for: 'dms-m-type', text: 'Document type' }), tsel, thint));

    // number: given automatically for a typed document, typed in by hand otherwise
    var numBox = el('div', { class: 'field' });
    form.appendChild(numBox);
    var fieldsBox = el('div', { class: 'dms-typefields' });
    form.appendChild(fieldsBox);

    form.appendChild(el('div', { class: 'field' }, el('label', { for: 'dms-m-date', text: 'Document date' }),
      el('input', { id: 'dms-m-date', name: 'doc_date', type: 'date', value: doc.doc_date || '' })));
    form.appendChild(el('div', { class: 'field' }, el('label', { for: 'dms-m-tags', text: 'Tags (separate with commas)' }),
      el('input', { id: 'dms-m-tags', name: 'tags', type: 'text', maxlength: 500, value: doc.tags || '', autocomplete: 'off' })));

    var sel = el('select', { id: 'dms-m-class', name: 'classification', 'aria-describedby': 'dms-m-class-hint' });
    ['public', 'internal', 'confidential', 'restricted'].forEach(function (c) {
      sel.appendChild(el('option', { value: c, text: CLASS_LABEL[c], selected: c === doc.classification ? true : null }));
    });
    form.appendChild(el('div', { class: 'field' }, el('label', { for: 'dms-m-class', text: 'Classification' }), sel,
      el('span', { class: 'form__note', id: 'dms-m-class-hint', text: isDA() ? 'Only the Dept Admin can download a Restricted file. Other members can at most read it as page images marked with their name.' : 'Only the Dept Admin can lower a classification.' })));

    var current = function () { return types.filter(function (t) { return t.code === tsel.value; })[0] || null; };
    function draw() {
      var t = current();
      clear(numBox); clear(fieldsBox);
      // the hint under the type
      if (doc.numbered && !canRetype) thint.textContent = 'This document has a number, so only the Dept Admin can change its type.';
      else if (doc.numbered) thint.textContent = 'Changing the type keeps the number ' + doc.doc_number + '.';
      else if (t) thint.textContent = 'When you save, this file gets the next number of its series' + (t.pattern ? ': ' + t.pattern : '.') + ' The number never changes afterwards.';
      else thint.textContent = 'Choose a type to give this file an automatic number and its own fields.';
      // the number
      if (doc.numbered) {
        numBox.appendChild(el('span', { class: 'field__label', text: 'Document number' }));
        numBox.appendChild(el('p', { class: 'dms-docno dms-docno--big', lang: 'en', text: doc.doc_number }));
        numBox.appendChild(el('span', { class: 'form__note', text: 'Given automatically. It cannot be changed.' }));
      } else if (t) {
        numBox.appendChild(el('span', { class: 'field__label', text: 'Document number' }));
        numBox.appendChild(el('p', { class: 'form__note', text: doc.doc_number ? 'Given when you save. The number entered earlier (' + doc.doc_number + ') is kept as "Earlier number".' : 'Given when you save.' }));
      } else {
        numBox.appendChild(el('label', { for: 'dms-m-number', text: 'Document number (from outside, optional)' }));
        numBox.appendChild(el('input', { id: 'dms-m-number', name: 'doc_number', type: 'text', maxlength: 80, value: doc.doc_number || '', autocomplete: 'off' }));
      }
      // the type's own fields
      if (!t) return;
      var vals = doc.type_fields || {};
      fieldsBox.appendChild(el('p', { class: 'dms-typefields__h', text: t.label + ' details' }));
      t.fields.forEach(function (f) {
        var id = 'dms-tf-' + f.key, v = vals[f.key] || '', input;
        if (f.kind === 'select') {
          input = el('select', { id: id, name: 'f_' + f.key, 'aria-required': f.required ? 'true' : null });
          input.appendChild(el('option', { value: '', text: f.required ? '(Choose)' : '(None)' }));
          (f.options || []).forEach(function (o) { input.appendChild(el('option', { value: o, text: o, selected: o === v ? true : null })); });
        } else {
          input = el('input', { id: id, name: 'f_' + f.key, value: v, autocomplete: 'off', 'aria-required': f.required ? 'true' : null,
            type: f.kind === 'date' ? 'date' : 'text', inputmode: f.kind === 'money' || f.kind === 'number' ? 'decimal' : null,
            maxlength: f.kind === 'text' ? 200 : null });
        }
        var err = el('span', { class: 'field__error', id: id + '-err', hidden: true });
        input.setAttribute('aria-describedby', id + '-err');
        fieldsBox.appendChild(el('div', { class: 'field' + (f.expiry ? ' dms-typefields__expiry' : '') },
          el('label', { for: id }, f.label, f.required ? el('abbr', { title: 'required', class: 'req', text: ' *' }) : null), input,
          f.expiry ? el('span', { class: 'form__note', text: 'Reminders go to the owner and the Dept Admin 30 days and 7 days before this date, and when it passes.' }) : null,
          err));
      });
      // fill the empty fields from the file's searchable text (a scanned MDCC, a typed letter): suggestions to check
      if (doc.search_text && doc.search_text.state === 'ready') {
        var fillNote = el('span', { class: 'form__note', role: 'status' });
        var fillBtn = el('button', { type: 'button', class: 'btn btn--secondary btn--sm' }, icon('search'), 'Fill from the file’s text');
        fillBtn.addEventListener('click', function () {
          fillBtn.disabled = true;
          fillNote.textContent = 'Reading…';
          api('type_suggest', { id: doc.id, type: t.code }).then(function (r) {
            var got = r.fields || {}, n = 0;
            t.fields.forEach(function (f) {
              var inp = form.elements['f_' + f.key];
              if (!inp || inp.value || got[f.key] === undefined) return;
              inp.value = got[f.key];
              if (inp.value) { n++; inp.classList.add('is-suggested'); }
            });
            fillNote.textContent = n ? n + (n === 1 ? ' field filled' : ' fields filled') + ' from the text. Check them before you save.' : 'Nothing more could be read from the text. Fill the fields by hand.';
          }).catch(function (ex) { fillNote.textContent = ex.message; }).then(function () { fillBtn.disabled = false; });
        });
        fieldsBox.appendChild(el('div', { class: 'dms-fill' }, fillBtn, fillNote));
      }
    }
    tsel.addEventListener('change', draw);
    draw();

    var status = el('p', { class: 'form__status', role: 'status' });
    form.appendChild(el('div', { class: 'btn-row' }, el('button', { type: 'submit', class: 'btn btn--primary btn--sm', text: 'Save details' })));
    form.appendChild(status);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      // a date that does not exist (31/02) reaches the script as an empty value: saving it would clear the stored date
      var badDate = Array.prototype.find.call(form.querySelectorAll('input[type="date"]'), function (x) { return x.validity && x.validity.badInput; });
      if (badDate) { status.textContent = 'This date does not exist. Correct it or leave it empty.'; badDate.focus(); return; }
      var t = current();
      var body = { id: doc.id, title: form.elements.title.value, doc_date: form.elements.doc_date.value, tags: form.elements.tags.value, classification: sel.value };
      if (form.elements.description) body.description = form.elements.description.value;
      if (tsel.value === '=legacy') { body.doc_type = doc.doc_type; body.doc_number = form.elements.doc_number ? form.elements.doc_number.value : (doc.doc_number || ''); }
      else {
        body.type_code = tsel.value;
        if (form.elements.doc_number) body.doc_number = form.elements.doc_number.value;
        body.fields = {};
        if (t) t.fields.forEach(function (f) { body.fields[f.key] = form.elements['f_' + f.key].value; });
      }
      fieldsBox.querySelectorAll('.field__error').forEach(function (x) { x.hidden = true; x.textContent = ''; });
      fieldsBox.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); });
      var btn = form.querySelector('[type="submit"]');
      btn.disabled = true;
      status.textContent = 'Saving…';
      post('update_meta', body).then(function (r) {
        status.textContent = r.new_number ? 'Details saved. Number given: ' + r.doc_number : 'Details saved.';
        flash(r.new_number ? '"' + doc.name + '" is now ' + r.doc_number + '.' : 'Details of "' + doc.name + '" saved.');
        loadList();
        refreshDoc();
      }).catch(function (ex) {
        if (ex && ex.sessionEnded) return;
        status.textContent = ex.message;
        var errs = (ex.data && ex.data.fields) || {};
        var first = null;
        Object.keys(errs).forEach(function (k) {
          var inp = $('dms-tf-' + k), er = $('dms-tf-' + k + '-err');
          if (!inp || !er) return;
          inp.setAttribute('aria-invalid', 'true'); er.textContent = errs[k]; er.hidden = false;
          if (!first) first = inp;
        });
        if (first) first.focus();
      }).then(function () { btn.disabled = false; });
    });
    return form;
  }

  function renderHistory(holder, events) {
    clear(holder);
    if (!events.length) { holder.appendChild(el('p', { class: 'form__note', text: 'No access has been recorded yet.' })); return; }
    var ACT = { view: 'Opened details', download: 'Downloaded', preview: 'Previewed', upload: 'Uploaded', new_version: 'New version',
                rename: 'Renamed', move: 'Moved', 'delete': 'Deleted', restore: 'Restored', edit_metadata: 'Edited details',
                checkout: 'Checked out', checkin: 'Checked in', restore_version: 'Restored a version', access_document: 'Tried to open' };
    var tb = el('tbody');
    events.forEach(function (ev) {
      tb.appendChild(el('tr', { class: ev.result !== 'success' ? 'dms-row--denied' : null },
        el('td', { class: 'num', text: when(ev.ts) }),
        el('td', { text: (ev.name || 'Unknown') + (ev.employee_id ? ' (' + ev.employee_id + ')' : '') }),
        el('td', { text: (ACT[ev.action] || ev.action) + (ev.result !== 'success' ? ' (' + ev.result + ')' : '') }),
        el('td', { text: ev.ip || '' })));
    });
    holder.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl dms-tbl--compact' },
      el('caption', { class: 'sr-only', text: 'Access history, newest first' }),
      el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'When' }), el('th', { scope: 'col', text: 'Who' }),
        el('th', { scope: 'col', text: 'What' }), el('th', { scope: 'col', text: 'IP address' }))), tb)));
  }

  function restoreVersion(doc, v) {
    confirmBox('Restore version ' + v.version_no + '?', 'A copy of version ' + v.version_no + ' becomes the newest version of "' + doc.name + '". Older versions are kept. The copy uses ' + v.size + ' of storage.', 'Restore version').then(function (ok) {
      if (!ok) return;
      post('restore_version', { id: doc.id, version_id: v.id }).then(function (r) {
        flash('Version ' + v.version_no + ' restored as version ' + r.version + '.');
        refreshDoc(); loadList(); loadQuota();
      }).catch(fail);
    });
  }

  function newVersionPicker(doc) {
    var id = 'dms-nv-' + doc.id;
    var input = el('input', { type: 'file', id: id, class: 'sr-only', accept: '.' + ext(doc.name) });
    var lab = el('label', { for: id, class: 'btn btn--secondary btn--sm dms-file-btn', text: 'Upload new version' });
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      input.value = '';
      if (!file) return;
      if (ext(file.name) !== ext(doc.name)) { flash('A new version must be a .' + ext(doc.name) + ' file.', true); return; }
      var wrap = lab.parentNode;
      var prog = el('progress', { max: '100', value: '0', 'aria-label': 'Upload progress for the new version' });
      wrap.appendChild(prog);
      // pre-flight for size, type and quota; a 404 there (no UPLOAD right on the folder) is left to the server to judge
      preflight(file, doc.folder_id).then(function (chk) {
        if (!chk.ok) throw new ApiError(chk.error, 422);
      }, function (e) { if (!(e && e.status === 404)) throw e; }).then(function () {
        return sendFile(file, { document_id: doc.id }, function (pct) { prog.value = pct; });
      }).then(function (r) {
        flash('Version ' + r.version + ' of "' + doc.name + '" uploaded' + (r.status === 'scanning' ? '. It can be opened once the virus scan is clean.' : '.'));
        refreshDoc(); loadList(); loadQuota();
      }).catch(fail).then(function () { prog.remove(); });
    });
    return el('span', { class: 'dms-file-wrap' }, input, lab);
  }

  /* ── upload ────────────────────────────────────────────────────── */
  var queue = [];
  function preflight(file, folderId) {
    return api('upload_check', { folder_id: folderId || state.folderId, name: file.name, size: file.size });
  }

  /** XHR (for upload progress). Resolves with the JSON; rejects with ApiError (data.conflict on 409). */
  function sendFile(file, extra, onProgress) {
    return new Promise(function (resolve, reject) {
      if (state.ended) { reject({ sessionEnded: true }); return; }
      var fd = new FormData();
      Object.keys(extra).forEach(function (k) { if (extra[k] !== undefined && extra[k] !== null && extra[k] !== '') fd.append(k, extra[k]); });
      fd.append('file', file, file.name);
      var xhr = new XMLHttpRequest();
      xhr.open('POST', url('upload'));
      xhr.withCredentials = true;
      xhr.setRequestHeader('X-CSRF-Token', CSRF);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.upload.onprogress = function (e) { if (e.lengthComputable && onProgress) onProgress(Math.round(e.loaded * 100 / e.total)); };
      xhr.onload = function () {
        if (xhr.status === 401) { sessionEnded(); reject({ sessionEnded: true }); return; }
        var data = {};
        try { data = JSON.parse(xhr.responseText); } catch (e) { data = {}; }
        if (xhr.status >= 200 && xhr.status < 300) resolve(data);
        else reject(new ApiError(data.error || defaultError(xhr.status), xhr.status, data));
      };
      xhr.onerror = function () { reject(new ApiError('The upload was interrupted. Check your connection and try again.', 0)); };
      xhr.send(fd);
    });
  }

  /** One chunk as multipart (works within the server's per-request upload limit). Resolves with the JSON. */
  function sendChunk(uploadId, offset, blob, onProgress) {
    return new Promise(function (resolve, reject) {
      if (state.ended) { reject({ sessionEnded: true }); return; }
      var fd = new FormData();
      fd.append('upload_id', uploadId);
      fd.append('offset', String(offset));
      fd.append('chunk', blob, 'chunk');
      var xhr = new XMLHttpRequest();
      xhr.open('POST', url('upload_chunk'));
      xhr.withCredentials = true;
      xhr.setRequestHeader('X-CSRF-Token', CSRF);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.upload.onprogress = function (e) { if (e.lengthComputable && onProgress) onProgress(e.loaded); };
      xhr.onload = function () {
        if (xhr.status === 401) { sessionEnded(); reject({ sessionEnded: true }); return; }
        var data = {};
        try { data = JSON.parse(xhr.responseText); } catch (e) { data = {}; }
        if (xhr.status >= 200 && xhr.status < 300) resolve(data);
        else reject(new ApiError(data.error || defaultError(xhr.status), xhr.status, data));
      };
      xhr.onerror = function () { reject(new ApiError('The connection dropped.', 0)); };
      xhr.send(fd);
    });
  }

  /** Large files: start (or carry on with) a chunked upload. A dropped connection is retried with a growing wait,
      from the offset the server says it has; after that the item keeps its upload id, so pressing Upload again
      resumes instead of starting over. */
  function sendChunked(it, extra, onProgress) {
    var file = it.file, size = file.size;
    var start = it.uploadId
      ? post('upload_status', { upload_id: it.uploadId }).then(function (r) { return { id: it.uploadId, received: r.received, chunk: it.chunk }; },
          function (e) { if (e && e.status === 404) { it.uploadId = null; return begin(); } throw e; })
      : begin();
    function begin() {
      return post('upload_start', Object.assign({ name: file.name, size: size }, extra)).then(function (r) {
        it.uploadId = r.upload_id; it.chunk = r.chunk_size;
        return { id: r.upload_id, received: r.received, chunk: r.chunk_size };
      });
    }
    return start.then(function (s) {
      var offset = s.received, tries = 0;
      function next() {
        if (offset >= size) return post('upload_finish', { upload_id: s.id });
        var blob = file.slice(offset, Math.min(size, offset + s.chunk));
        return sendChunk(s.id, offset, blob, function (loaded) { onProgress(Math.round((offset + loaded) * 100 / size)); })
          .then(function (r) { offset = r.received; tries = 0; return next(); }, function (e) {
            if (e && e.sessionEnded) throw e;
            if (e && e.status === 409 && e.data && typeof e.data.received === 'number') { offset = e.data.received; return next(); }
            if (e && e.status === 0 && tries < 5) {
              tries++;
              return new Promise(function (res) { setTimeout(res, 1000 * Math.pow(2, tries)); }).then(function () {
                return post('upload_status', { upload_id: s.id }).then(function (r) { offset = r.received; return next(); });
              }).catch(function (x) { if (x && x.status === 0) return next(); throw x; });
            }
            if (e && e.status === 0) {
              throw new ApiError('The connection dropped at ' + Math.round(offset * 100 / size) + '%. Press Upload again to carry on from there.', 0, { resumable: true });
            }
            throw e;
          });
      }
      return next();
    }).then(function (r) { it.uploadId = null; return r; });
  }

  function openUpload(files) {
    if (!state.listing || !has(state.listing.folder.perms, 'UPLOAD')) { flash('You cannot upload to this folder.', true); return; }
    $('dms-upload-to').textContent = 'Uploading to: ' + (state.listing.breadcrumb || []).map(function (c) { return c.name; }).join(' / ');
    if (!$('dms-upload').open) { queue = []; renderQueue(); }
    openDialog($('dms-upload'));
    if (files && files.length) addFiles(files);
  }
  $('dms-upload-open').addEventListener('click', function () { openUpload(); });
  $('dms-files').addEventListener('change', function () { addFiles(this.files); this.value = ''; });

  /* ── scan with the phone camera: page photos become one PDF here in the browser, then go up like any file ── */
  var camPages = [];   // { file, url, rot }
  /* pages in one scan: every page is drawn on a full-size canvas in the phone's memory, and a low-end phone's
     browser tab can be closed by the system past a few dozen; scan a longer file in parts */
  var CAM_MAX = 30;
  function camName() {
    var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return 'Scan ' + d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + '-' + p(d.getMinutes());
  }
  function renderCam() {
    var ol = clear($('dms-cam-pages'));
    camPages.forEach(function (pg, i) {
      var img = el('img', { src: pg.url, alt: 'Page ' + (i + 1), class: 'dms-cam__img' });
      img.style.transform = 'rotate(' + pg.rot + 'deg)';
      ol.appendChild(el('li', { class: 'dms-cam__page' }, img,
        el('span', { class: 'dms-cam__no', text: 'Page ' + (i + 1) }),
        el('div', { class: 'row-actions' },
          el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { pg.rot = (pg.rot + 90) % 360; renderCam(); } },
            el('span', { 'aria-hidden': 'true', text: 'Rotate' }), el('span', { class: 'sr-only', text: 'Rotate page ' + (i + 1) })),
          i > 0 ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { camPages.splice(i - 1, 0, camPages.splice(i, 1)[0]); renderCam(); } },
            el('span', { 'aria-hidden': 'true', text: 'Move up' }), el('span', { class: 'sr-only', text: 'Move page ' + (i + 1) + ' up' })) : null,
          el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { URL.revokeObjectURL(pg.url); camPages.splice(i, 1); renderCam(); } },
            el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove page ' + (i + 1) })))));
    });
    $('dms-cam-make').disabled = !camPages.length;
    if (camPages.length && !$('dms-cam-name').value) $('dms-cam-name').value = camName();
  }
  if ($('dms-cam-input')) {
    $('dms-cam-input').addEventListener('change', function () {
      var skipped = 0;
      Array.prototype.forEach.call(this.files, function (f) {
        if (!/^image\/(jpeg|png|webp)$/.test(f.type) || camPages.length >= CAM_MAX) { skipped++; return; }
        camPages.push({ file: f, url: URL.createObjectURL(f), rot: 0 });
      });
      this.value = '';
      // say what was left out: a HEIC photo from an iPhone's library, or pages past the hundredth
      $('dms-cam-status').textContent = camPages.length + (camPages.length === 1 ? ' page' : ' pages')
        + (skipped ? '. ' + skipped + (skipped === 1 ? ' photo was' : ' photos were') + ' left out: only JPEG, PNG or WebP photos, up to ' + CAM_MAX + ' pages in one scan.' : '');
      renderCam();
    });
    $('dms-cam-make').addEventListener('click', function () {
      var btn = this, st = $('dms-cam-status'), clean = $('dms-cam-clean').checked;
      btn.disabled = true;
      var jpegs = [], i = 0;
      (function next() {
        if (i >= camPages.length) {
          var name = ($('dms-cam-name').value.trim() || camName()).replace(/[\\/:*?"<>|]+/g, '-').replace(/\.pdf$/i, '') + '.pdf';
          var pdf = new File([imagesToPdf(jpegs)], name, { type: 'application/pdf' });
          camPages.forEach(function (pg) { URL.revokeObjectURL(pg.url); });
          camPages = [];
          $('dms-cam-name').value = '';
          renderCam();
          st.textContent = '"' + name + '" is ready in the list below. Press Upload to send it.';
          addFiles([pdf]);
          return;
        }
        st.textContent = 'Making the PDF: page ' + (i + 1) + ' of ' + camPages.length;
        pageJpeg(camPages[i], clean).then(function (j) { jpegs.push(j); i++; next(); })
          .catch(function () { st.textContent = 'Page ' + (i + 1) + ' could not be read. Remove it and try again.'; btn.disabled = false; });
      })();
    });
  }
  /* one page photo: turned, scaled to about 200 dpi on A4, optionally cleaned to look like a scan; JPEG bytes and size */
  function pageJpeg(pg, clean) {
    return new Promise(function (resolve, reject) {
      var img = new Image();
      img.onload = function () {
        var w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, 2339 / Math.max(w, h));
        w = Math.round(w * k); h = Math.round(h * k);
        var side = pg.rot % 180 !== 0, c = document.createElement('canvas');
        c.width = side ? h : w; c.height = side ? w : h;
        var g = c.getContext('2d');
        g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
        g.translate(c.width / 2, c.height / 2); g.rotate(pg.rot * Math.PI / 180);
        g.drawImage(img, -w / 2, -h / 2, w, h);
        if (clean) {
          // grey, then stretch the levels so paper turns white and ink turns dark (helps OCR and printing)
          var d = g.getImageData(0, 0, c.width, c.height), px = d.data, hist = new Uint32Array(256), n = px.length / 4;
          for (var a = 0; a < px.length; a += 4) { var y = (px[a] * 299 + px[a + 1] * 587 + px[a + 2] * 114) / 1000 | 0; px[a] = y; hist[y]++; }
          var lo = 0, hi = 255, acc = 0;
          for (acc = 0; lo < 255 && (acc += hist[lo]) < n * 0.02; lo++);
          for (acc = 0; hi > 0 && (acc += hist[hi]) < n * 0.25; hi--);
          if (hi - lo < 40) { lo = 0; hi = 255; }
          for (var b = 0; b < px.length; b += 4) { var v = (px[b] - lo) * 255 / (hi - lo); v = v < 0 ? 0 : v > 255 ? 255 : v; px[b] = px[b + 1] = px[b + 2] = v; }
          g.putImageData(d, 0, 0);
        }
        c.toBlob(function (blob) {
          if (!blob) { reject(); return; }
          blob.arrayBuffer().then(function (buf) { resolve({ bytes: new Uint8Array(buf), w: c.width, h: c.height }); }, reject);
        }, 'image/jpeg', 0.82);
      };
      img.onerror = reject;
      img.src = pg.url;
    });
  }
  /* a plain PDF: one A4 page per JPEG (DCTDecode), the photo fitted inside with a small margin */
  function imagesToPdf(pages) {
    var parts = [], len = 0, offs = [];
    function put(x) { var b = typeof x === 'string' ? new TextEncoder().encode(x) : x; parts.push(b); len += b.length; }
    function obj(n, body) { offs[n] = len; put(n + ' 0 obj\n'); [].concat(body).forEach(put); put('\nendobj\n'); }
    var count = pages.length, kids = [];
    for (var i = 0; i < count; i++) kids.push((3 + i * 3) + ' 0 R');
    put('%PDF-1.4\n%\xE2\xE3\xCF\xD3\n');
    obj(1, '<< /Type /Catalog /Pages 2 0 R >>');
    obj(2, '<< /Type /Pages /Kids [' + kids.join(' ') + '] /Count ' + count + ' >>');
    pages.forEach(function (p, i) {
      var land = p.w > p.h, W = land ? 842 : 595, H = land ? 595 : 842, m = 18;
      var s = Math.min((W - 2 * m) / p.w, (H - 2 * m) / p.h), dw = +(p.w * s).toFixed(2), dh = +(p.h * s).toFixed(2);
      var x = +((W - dw) / 2).toFixed(2), y = +((H - dh) / 2).toFixed(2), n = 3 + i * 3;
      var cs = 'q ' + dw + ' 0 0 ' + dh + ' ' + x + ' ' + y + ' cm /Im0 Do Q';
      obj(n, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + W + ' ' + H + '] /Resources << /XObject << /Im0 ' + (n + 2) + ' 0 R >> >> /Contents ' + (n + 1) + ' 0 R >>');
      obj(n + 1, '<< /Length ' + cs.length + ' >>\nstream\n' + cs + '\nendstream');
      obj(n + 2, ['<< /Type /XObject /Subtype /Image /Width ' + p.w + ' /Height ' + p.h + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + p.bytes.length + ' >>\nstream\n', p.bytes, '\nendstream']);
    });
    var total = 3 + count * 3, xref = len, lines = ['xref\n0 ' + total + '\n0000000000 65535 f \n'];
    for (var k = 1; k < total; k++) lines.push(String(offs[k]).padStart(10, '0') + ' 00000 n \n');
    put(lines.join('') + 'trailer\n<< /Size ' + total + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n');
    return new Blob(parts, { type: 'application/pdf' });
  }

  function addFiles(list) {
    Array.prototype.forEach.call(list, function (f) {
      var item = { file: f, status: 'ready', msg: '', pct: 0, conflictId: null };
      var e = ext(f.name);
      if (ALLOWED.length && ALLOWED.indexOf(e) === -1) { item.status = 'error'; item.msg = 'Files of type .' + (e || '?') + ' are not allowed.'; }
      else if (MAX_UPLOAD && f.size > MAX_UPLOAD) { item.status = 'error'; item.msg = 'Larger than ' + bytes(MAX_UPLOAD) + '.'; }
      else if (f.size === 0) { item.status = 'error'; item.msg = 'The file is empty.'; }
      queue.push(item);
    });
    renderQueue();
  }

  function renderQueue() {
    var ul = clear($('dms-queue'));
    $('dms-queue-h').hidden = !queue.length;
    queue.forEach(function (it, i) {
      var li = el('li', { class: 'dms-queue__item dms-queue__item--' + it.status },
        el('div', { class: 'dms-queue__name' }, fileIcon(it.file.name), el('span', { text: it.file.name }), el('small', { text: bytes(it.file.size) })));
      if (it.status === 'sending') li.appendChild(el('progress', { max: '100', value: String(it.pct), 'aria-label': 'Upload progress for ' + it.file.name }));
      var msg = { ready: it.msg || 'Ready to upload', checking: 'Checking…', sending: 'Uploading ' + it.pct + '%', done: it.msg || 'Uploaded', error: it.msg, conflict: it.msg, skipped: 'Skipped' }[it.status];
      li.appendChild(el('p', { class: 'dms-queue__msg', text: msg }));
      var acts = el('div', { class: 'row-actions' });
      if (it.status === 'conflict') {
        acts.appendChild(el('button', { type: 'button', class: 'btn btn--primary btn--sm', text: 'Upload as new version', onclick: function () { sendOne(it, it.conflictId); } }));
        acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Skip', onclick: function () { it.status = 'skipped'; renderQueue(); } }));
      }
      if (it.status === 'ready' || it.status === 'error') {
        acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { queue.splice(i, 1); renderQueue(); } },
          el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove ' + it.file.name + ' from the list' })));
      }
      if (acts.firstChild) li.appendChild(acts);
      ul.appendChild(li);
    });
    $('dms-upload-go').disabled = !queue.some(function (it) { return it.status === 'ready'; });
  }

  function sendOne(it, asVersionOf) {
    it.status = 'sending'; it.pct = 0; renderQueue();
    var extra = asVersionOf ? { document_id: asVersionOf }
      : { folder_id: state.folderId, classification: $('dms-up-class').value, title: $('dms-up-title').value.trim() };
    var lastPaint = 0;
    var send = CHUNK && it.file.size > CHUNK ? function (f, x, p) { return sendChunked(it, x, p); } : sendFile;
    return send(it.file, extra, function (pct) {
      it.pct = pct;
      var now = Date.now();
      if (now - lastPaint > 200 || pct === 100) { lastPaint = now; renderQueue(); }
    }).then(function (r) {
      it.status = 'done';
      it.msg = (asVersionOf ? 'Uploaded as version ' + r.version : 'Uploaded') +
        (r.status === 'scanning' ? '. Being scanned for viruses; it opens once the scan is clean.' : '.') +
        (r.duplicate_of ? ' The same content is already stored as "' + r.duplicate_of.name + '".' : '');
    }, function (e) {
      if (e && e.sessionEnded) { it.status = 'error'; it.msg = 'Your session ended.'; return; }
      if (e.status === 409 && e.data && e.data.conflict && !asVersionOf) {
        it.status = 'conflict'; it.conflictId = e.data.document_id; it.msg = e.message;
      } else if (asVersionOf && e.status === 404) {
        it.status = 'error'; it.msg = 'You cannot add a version to that file (it may be checked out by someone else). Rename your file and upload it again.';
      } else if (e.data && e.data.resumable) {
        it.status = 'ready'; it.msg = e.message;   // keeps it.uploadId: the next Upload carries on
      } else { it.status = 'error'; it.msg = e.message; }
    }).then(renderQueue);
  }

  $('dms-upload-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var todo = queue.filter(function (it) { return it.status === 'ready'; });
    if (!todo.length) return;
    $('dms-upload-go').disabled = true;
    var chain = Promise.resolve();
    todo.forEach(function (it) {
      chain = chain.then(function () {
        if (state.ended) return;
        it.status = 'checking'; renderQueue();
        return preflight(it.file).then(function (chk) {
          if (!chk.ok) { it.status = 'error'; it.msg = chk.error || 'This file cannot be uploaded.'; renderQueue(); return; }
          if (chk.exists) {
            it.status = 'conflict'; it.conflictId = chk.exists;
            it.msg = 'A file with this name is already in the folder. Upload it as a new version of that file, or skip it.';
            renderQueue(); return;
          }
          return sendOne(it, null);
        }, function (ex) {
          it.status = 'error'; it.msg = (ex && ex.message) || 'Check failed.'; renderQueue();
        });
      });
    });
    chain.then(function () {
      var ok = queue.filter(function (it) { return it.status === 'done'; }).length;
      var bad = queue.filter(function (it) { return it.status === 'error'; }).length;
      var cf = queue.filter(function (it) { return it.status === 'conflict'; }).length;
      flash(ok + ' uploaded' + (bad ? ', ' + bad + ' failed' : '') + (cf ? ', ' + cf + ' waiting for your choice (name already used)' : '') + '.', bad > 0);
      loadList(); loadQuota();
      renderQueue();
    });
  });

  /* drag and drop: onto the upload dialog's drop zone, or straight onto the folder listing */
  function dropZone(zone, onFiles) {
    var depth = 0;
    zone.addEventListener('dragenter', function (e) { if (!hasFiles(e)) return; e.preventDefault(); depth++; zone.classList.add('is-over'); });
    zone.addEventListener('dragover', function (e) { if (!hasFiles(e)) return; e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; });
    zone.addEventListener('dragleave', function () { depth = Math.max(0, depth - 1); if (!depth) zone.classList.remove('is-over'); });
    zone.addEventListener('drop', function (e) {
      if (!hasFiles(e)) return;
      e.preventDefault(); depth = 0; zone.classList.remove('is-over');
      onFiles(e.dataTransfer.files);
    });
  }
  function hasFiles(e) { return e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1; }
  dropZone($('dms-drop'), addFiles);
  dropZone($('dms-drop-target'), function (files) { openUpload(files); });
  $('dms-drop-target').addEventListener('dragenter', function () {
    $('dms-drop-hint').hidden = !(state.listing && has(state.listing.folder.perms, 'UPLOAD'));
  });
  $('dms-drop-target').addEventListener('drop', function () { $('dms-drop-hint').hidden = true; });
  $('dms-drop-target').addEventListener('dragleave', function (e) { if (!this.contains(e.relatedTarget)) $('dms-drop-hint').hidden = true; });

  /* ── my documents: checked out, starred, recent (dms/lib/mydocs.php) ── */
  function starButton(d, small) {
    var b = el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-star' + (small ? ' dms-icbtn' : ''), 'aria-pressed': d.starred ? 'true' : 'false',
      title: d.starred ? 'Remove the star' : 'Star this file to find it quickly under My documents' },
      icon('star'), small ? el('span', { class: 'sr-only', text: (d.starred ? 'Remove the star from ' : 'Star ') + d.name }) : el('span', { text: d.starred ? 'Starred' : 'Star' }));
    b.addEventListener('click', function () {
      b.disabled = true;
      post('star', { id: d.id, on: d.starred ? '0' : '1' }).then(function (r) {
        d.starred = r.starred;
        var nb = starButton(d, small);
        b.replaceWith(nb);
        nb.focus();
        flash(r.starred ? '"' + d.name + '" starred.' : 'Star removed from "' + d.name + '".');
        if (state.view === 'mine') loadMine();
      }).catch(function (ex) { b.disabled = false; fail(ex); });
    });
    return b;
  }

  function myTable(holder, docs, kind, empty) {
    clear(holder);
    if (!docs.length) { holder.appendChild(el('p', { class: 'dms-empty', text: empty })); return; }
    var ACT = { view: 'Opened', preview: 'Previewed', download: 'Downloaded', view_page: 'Read (watermarked)', upload: 'Uploaded',
                new_version: 'New version', edit_metadata: 'Edited details', rename: 'Renamed', checkout: 'Checked out',
                checkin: 'Checked in', restore_version: 'Restored a version' };
    var tb = el('tbody');
    docs.forEach(function (d) {
      var href = 'dms.php' + hashFor({ ws: d.workspace_id, f: d.folder_id, d: d.id });
      var whenCell = kind === 'recent' ? [el('span', { text: ACT[d.last_action] || 'Opened' }), el('br'), el('span', { class: 'form__note', text: when(d.last_at) })]
        : kind === 'checkouts' ? [el('span', { text: 'Since ' + when(d.locked_at) })]
        : [el('span', { text: when(d.updated_at) })];
      var acts = el('div', { class: 'row-actions' }, starButton(d, true));
      if (kind === 'checkouts') acts.insertBefore(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Check in',
        onclick: function () { post('checkin', { id: d.id }).then(function () { flash('"' + d.name + '" checked in.'); loadMine(); }).catch(fail); } }), acts.firstChild);
      tb.appendChild(el('tr', null,
        el('td', null, el('a', { href: href, class: 'dms-name' }, fileIcon(d.name),
          el('span', null, el('span', { class: 'dms-name__file', text: d.name }), d.title ? el('small', { class: 'dms-name__title', text: d.title }) : null,
            d.doc_number ? el('small', { class: 'dms-docno', lang: 'en', text: d.doc_number }) : null)),
          el('div', { class: 'dms-chips' }, expiryChip(d.days_left))),
        el('td', null, el('span', { text: d.workspace }), el('br'), el('a', { href: 'dms.php' + hashFor({ ws: d.workspace_id, f: d.folder_id }), text: 'Folder: ' + d.folder_name })),
        el('td', null, classBadge(d.classification, d.perms)),
        el('td', { class: 'num' }, whenCell),
        el('td', null, acts)));
    });
    var whenH = kind === 'recent' ? 'Last used' : kind === 'checkouts' ? 'Checked out' : 'Updated';
    holder.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl dms-my-tbl' },
      el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Document' }), el('th', { scope: 'col', text: 'Where' }),
        el('th', { scope: 'col', text: 'Classification' }), el('th', { scope: 'col', text: whenH }), el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))), tb)));
  }

  function loadMine() {
    loadShared();
    var parts = [['checkouts', 'dms-my-checkouts', 'You have no files checked out.'],
                 ['starred', 'dms-my-starred', 'No starred files yet. Open a file and choose Star to keep it here.'],
                 ['recent', 'dms-my-recent', 'Files you open will appear here.']];
    return Promise.all(parts.map(function (p) {
      return api('my_docs', { kind: p[0] }).then(function (r) {
        myTable($(p[1]), r.documents || [], p[0], p[2]);
        if (p[0] === 'checkouts') showCheckoutCount(r.counts);
      }).catch(function (ex) {
        if (ex && ex.sessionEnded) return;
        clear($(p[1])).appendChild(el('p', { class: 'flash flash--err', text: ex.message }));
      });
    }));
  }
  function refreshCheckoutCount() {
    api('my_docs', { kind: 'checkouts' }).then(function (r) { showCheckoutCount(r.counts); }).catch(function () {});
  }
  function showCheckoutCount(c) {
    var b = $('dms-co-count');
    if (!b || !c) return;
    b.hidden = !c.checkouts;
    b.textContent = c.checkouts ? String(c.checkouts) : '';
    b.title = c.checkouts ? c.checkouts + ' checked out by you' : '';
  }

  /* ── search ────────────────────────────────────────────────────── */
  var searchTypes = [];
  function fillTypeFilter() {
    var s = $('dms-q-type'), y = $('dms-q-year');
    if (y && y.options.length === 1) {
      for (var yr = new Date().getFullYear(); yr >= 2000; yr--) y.appendChild(el('option', { value: String(yr), text: String(yr) }));
    }
    // the saved searches are shown once the types are in the list, so running one keeps its type and field
    if (!s || s.options.length > 1) { loadSaved(); return; }
    docTypes().then(function (types) {
      if (s.options.length > 1) return;
      searchTypes = types;
      types.forEach(function (t) { s.appendChild(el('option', { value: t.code, text: t.label })); });
      fillFieldFilter();
    }).catch(function () {}).then(loadSaved);
  }
  /* the fields of the chosen type ("Supplier", "MDCC number"): search inside one of them */
  function fillFieldFilter(keep) {
    var code = $('dms-q-type').value, f = clear($('dms-q-field'));
    var t = searchTypes.filter(function (x) { return x.code === code; })[0];
    var fields = t ? (t.fields || []).filter(function (x) { return x.kind === 'text' || x.kind === 'select' || x.kind === 'number'; }) : [];
    f.appendChild(el('option', { value: '', text: 'Any field' }));
    fields.forEach(function (x) { f.appendChild(el('option', { value: x.key, text: x.label })); });
    if (keep) f.value = keep;
    $('dms-q-fieldwrap').hidden = !fields.length;
    $('dms-q-valuewrap').hidden = !fields.length || !f.value;
    if (!fields.length) $('dms-q-value').value = '';
  }
  $('dms-q-type').addEventListener('change', function () { fillFieldFilter(); });
  $('dms-q-field').addEventListener('change', function () { $('dms-q-valuewrap').hidden = !this.value; if (this.value) $('dms-q-value').focus(); });
  function renderSearchIdle() {
    var out = $('dms-search-results');
    if (!out.firstChild) out.appendChild(el('p', { class: 'form__note', text: 'Results appear here.' }));
  }
  function searchParams() {
    var field = $('dms-q-fieldwrap').hidden ? '' : $('dms-q-field').value;
    return { q: $('dms-q').value.trim(), type: $('dms-q-type').value, expiring: $('dms-q-exp').value, year: $('dms-q-year').value,
             field: field, value: field ? $('dms-q-value').value.trim() : '', scope: $('dms-q-scope').value };
  }
  function setSearchParams(p) {
    $('dms-q').value = p.q || ''; $('dms-q-type').value = p.type || ''; $('dms-q-exp').value = p.expiring || '';
    $('dms-q-year').value = p.year || ''; $('dms-q-scope').value = p.scope === 'current' ? 'current' : 'all';
    fillFieldFilter(p.field || '');
    $('dms-q-value').value = p.value || '';
    $('dms-q-valuewrap').hidden = !p.field;
  }
  var lastSearch = null;
  $('dms-search-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var p = searchParams(), q = p.q;
    var out = clear($('dms-search-results'));
    var filtered = p.type || p.expiring || p.year || (p.field && p.value.length >= 2);
    if (q.length < 2 && !filtered) { out.appendChild(el('p', { class: 'field__error', text: 'Type at least two characters, or choose a filter.' })); $('dms-q').focus(); return; }
    if (p.field && p.value.length < 2) { out.appendChild(el('p', { class: 'field__error', text: 'Type at least two characters for the field, or choose "Any field".' })); $('dms-q-value').focus(); return; }
    out.appendChild(el('p', { class: 'form__note', role: 'status', text: 'Searching…' }));
    var scope = p.scope === 'current' && state.ws ? state.ws.id : null;
    api('search', { q: q.length >= 2 ? q : '', workspace_id: scope, type: p.type, expiring: p.expiring, year: p.year, field: p.field, value: p.value }).then(function (r) {
      clear(out);
      lastSearch = p;
      var res = r.results || [];
      var what = q.length >= 2 ? 'for "' + q + '"' : 'with these filters';
      out.appendChild(el('div', { class: 'dms-search-head' },
        el('p', { class: 'form__note', role: 'status', text: res.length ? res.length + (res.length >= 100 ? '+ ' : ' ') + 'documents found ' + what + '.' : 'No documents found ' + what + '.' }),
        el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: saveSearch }, icon('star'), 'Save this search')));
      if (!res.length) return;
      var tb = el('tbody');
      res.forEach(function (d) {
        var ws = state.workspaces.filter(function (w) { return w.label === d.workspace; })[0];
        var wsId = ws ? ws.id : (state.ws && state.ws.id);
        var href = 'dms.php' + hashFor({ ws: wsId, f: d.folder_id, d: d.id });
        var fields = (d.fields || []).length ? el('small', { class: 'dms-name__fields' }, (d.fields || []).map(function (f, k) {
          return el('span', null, k ? ' · ' : '', el('span', { text: f[0] + ': ' }), el('b', { 'data-no-i18n': '', text: f[1] }));
        })) : null;
        var atPage = d.page && ext(d.name) === 'pdf' && (d.perms || []).indexOf('PREVIEW') !== -1
          ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-atpage', onclick: function () { preview(d, { page: d.page, word: q, snippet: d.snippet }); } }, icon('eye'), 'Open at page ' + d.page)
          : null;
        tb.appendChild(el('tr', null,
          el('td', null, el('a', { href: href, class: 'dms-name' }, fileIcon(d.name),
            el('span', null, el('span', { class: 'dms-name__file', text: d.name }), d.title ? el('small', { class: 'dms-name__title', text: d.title }) : null,
              fields,
              d.snippet ? el('small', { class: 'dms-name__snip', text: (d.page ? 'Page ' + d.page + ': ' : 'In the file: ') + d.snippet }) : null)), atPage),
          el('td', null, d.doc_number ? el('span', { class: 'dms-docno', lang: 'en', text: d.doc_number }) : null,
            d.doc_type ? el('small', { class: 'dms-doctype', text: d.doc_type }) : null, expiryChip(d.days_left)),
          el('td', null, el('span', { text: d.workspace }), el('br'), el('a', { href: 'dms.php' + hashFor({ ws: wsId, f: d.folder_id }), text: 'Folder: ' + d.folder_name })),
          el('td', null, classBadge(d.classification, d.perms)),
          el('td', { class: 'num', text: when(d.updated_at) })));
      });
      out.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
        el('caption', { class: 'sr-only', text: 'Search results ' + what }),
        el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Document' }), el('th', { scope: 'col', text: 'Number' }),
          el('th', { scope: 'col', text: 'Where' }), el('th', { scope: 'col', text: 'Classification' }), el('th', { scope: 'col', text: 'Updated' }))), tb)));
    }).catch(function (ex) { clear(out); fail(ex); });
  });

  /* saved searches (dms_saved_searches): the words and filters, one click to run again */
  function loadSaved() {
    var box = $('dms-saved');
    if (!box) return;
    api('saved_searches').then(function (r) {
      clear(box);
      var list = r.searches || [];
      if (!list.length) return;
      box.appendChild(el('span', { class: 'dms-saved__h', text: 'Saved searches:' }));
      list.forEach(function (sv) {
        box.appendChild(el('span', { class: 'dms-saved__item' },
          el('button', { type: 'button', class: 'dms-saved__run', 'data-no-i18n': '', text: sv.name, onclick: function () { setSearchParams(sv.params || {}); $('dms-search-form').requestSubmit(); } }),
          el('button', { type: 'button', class: 'dms-saved__del', 'aria-label': 'Remove the saved search ' + sv.name, title: 'Remove', onclick: function () {
            post('saved_search_remove', { id: sv.id }).then(function () { flash('Saved search removed.'); loadSaved(); }).catch(fail);
          } }, '×')));
      });
    }).catch(function () {});
  }
  function saveSearch() {
    if (!lastSearch) return;
    var p = lastSearch;
    var guess = [p.q, p.type ? (searchTypes.filter(function (t) { return t.code === p.type; })[0] || { label: p.type }).label : '', p.value, p.year].filter(Boolean).join(' · ').slice(0, 80);
    promptBox('Save this search', 'Name', guess, 'Save', function (v) {
      return post('saved_search_add', { name: v, q: p.q, type: p.type, expiring: p.expiring, year: p.year, field: p.field, value: p.value, scope: p.scope })
        .then(function () { flash('Saved. It is under the search form.'); loadSaved(); });
    });
  }

  /* ── recycle bin ───────────────────────────────────────────────── */
  function loadBin() {
    var out = clear($('dms-bin'));
    out.appendChild(el('p', { class: 'form__note', text: 'Loading…' }));
    api('recycle', { workspace_id: state.ws.id }).then(function (r) {
      clear(out);
      $('dms-bin-note').textContent = 'Items stay here for ' + r.retention_days + ' days, then they are deleted for good. They still count towards storage until then.';
      var rows = (r.folders || []).map(function (f) { f.kind = 'folder'; return f; }).concat((r.documents || []).map(function (d) { d.kind = 'doc'; return d; }));
      rows.sort(function (a, b) { return String(b.deleted_at).localeCompare(String(a.deleted_at)); });
      if (!rows.length) { out.appendChild(el('p', { class: 'dms-empty', text: 'The recycle bin is empty.' })); return; }
      if (!r.can_restore) out.appendChild(el('p', { class: 'form__note', text: 'Only the Dept Admin can restore items. Ask them if you deleted something by mistake.' }));
      var tb = el('tbody');
      rows.forEach(function (it) {
        var acts = el('div', { class: 'row-actions' });
        if (r.can_restore) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { restoreItem(it); } },
          el('span', { 'aria-hidden': 'true', text: 'Restore' }), el('span', { class: 'sr-only', text: 'Restore ' + it.name })));
        if (r.can_purge) acts.appendChild(el('button', { type: 'button', class: 'btn btn--danger btn--sm', onclick: function () { purgeItem(it); } },
          el('span', { 'aria-hidden': 'true', text: 'Delete for good' }), el('span', { class: 'sr-only', text: 'Delete ' + it.name + ' for good' })));
        tb.appendChild(el('tr', null,
          el('td', null, el('span', { class: 'dms-name dms-name--static' }, it.kind === 'folder' ? icon('folder') : fileIcon(it.name), el('span', { text: it.name }),
            el('span', { class: 'sr-only', text: it.kind === 'folder' ? ' (folder and its contents)' : '' }))),
          el('td', { text: it.kind === 'folder' ? 'Folder' : 'File in ' + (it.folder_name || '') }),
          el('td', { class: 'num', text: it.size || '' }),
          el('td', { class: 'num', text: when(it.deleted_at) }),
          el('td', null, acts)));
      });
      out.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
        el('caption', { class: 'sr-only', text: 'Deleted folders and files, most recent first' }),
        el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Name' }), el('th', { scope: 'col', text: 'Type' }),
          el('th', { scope: 'col', text: 'Size' }), el('th', { scope: 'col', text: 'Deleted' }), el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))), tb)));
    }).catch(function (e) { clear(out); fail(e); });
  }
  function restoreItem(it) {
    post('restore', { type: it.kind === 'folder' ? 'folder' : 'document', id: it.id }).then(function () {
      flash('"' + it.name + '" restored.');
      loadBin();
    }).catch(fail);
  }
  function purgeItem(it) {
    var what = it.kind === 'folder' ? 'the folder "' + it.name + '", every folder and file inside it, and all their versions' : '"' + it.name + '" and all its versions';
    confirmBox('Delete for good?', 'This permanently deletes ' + what + '. It cannot be undone, and nobody (including IT) can get it back. The storage is freed at once.', 'Delete for good', true).then(function (ok) {
      if (!ok) return;
      post('purge', { type: it.kind === 'folder' ? 'folder' : 'document', id: it.id }).then(function () {
        flash('"' + it.name + '" deleted for good.');
        loadBin(); loadQuota();
      }).catch(fail);
    });
  }

  /* ── members (Dept Admin) ──────────────────────────────────────── */
  var membersCache = null;
  function loadMembers() {
    var out = clear($('dms-members'));
    out.appendChild(el('p', { class: 'form__note', text: 'Loading…' }));
    return api('members', { workspace_id: state.ws.id }).then(function (r) {
      membersCache = { ws: state.ws.id, list: r.members || [] };
      var roleSel = $('dms-member-role');
      var hasDA = !!roleSel.querySelector('option[value="dept_admin"]');
      if (r.can_assign_dept_admin && !hasDA) roleSel.appendChild(el('option', { value: 'dept_admin', text: 'Dept Admin: manages files, members and permissions' }));
      if (!r.can_assign_dept_admin && hasDA) roleSel.querySelector('option[value="dept_admin"]').remove();
      clear(out);
      if (!membersCache.list.length) { out.appendChild(el('p', { class: 'dms-empty', text: 'No members yet.' })); return; }
      var tb = el('tbody');
      membersCache.list.forEach(function (m) {
        var canRemove = m.role !== 'dept_admin' || r.can_assign_dept_admin;
        tb.appendChild(el('tr', null,
          el('td', null, el('div', { class: 'who' }, el('div', null, el('b', { text: m.name }), el('small', { text: m.email || '' })))),
          el('td', { text: m.employee_id || '' }),
          el('td', { text: m.department || '' }),
          el('td', null, el('span', { class: 'role' + (m.role === 'dept_admin' ? ' role--admin' : ''), text: ROLE_LABEL[m.role] || m.role })),
          el('td', null, el('div', { class: 'row-actions' }, canRemove ? el('button', { type: 'button', class: 'btn btn--danger btn--sm', onclick: function () { removeMember(m); } },
            el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove ' + m.name })) : null))));
      });
      out.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl' },
        el('caption', { class: 'sr-only', text: 'Members of ' + state.ws.label }),
        el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Name' }), el('th', { scope: 'col', text: 'Employee ID' }),
          el('th', { scope: 'col', text: 'Department' }), el('th', { scope: 'col', text: 'Role' }), el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))), tb)));
    }).catch(function (e) { clear(out); fail(e); });
  }
  $('dms-member-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var who = $('dms-who'), roleV = $('dms-member-role').value;
    if (!who.value.trim()) { who.setAttribute('aria-invalid', 'true'); flash('Enter an employee ID or email.', true); who.focus(); return; }
    who.removeAttribute('aria-invalid');
    var btn = this.querySelector('[type="submit"]');
    btn.disabled = true;
    post('member_add', { workspace_id: state.ws.id, who: who.value.trim(), role: roleV }).then(function (r) {
      flash((r.name || 'The employee') + ' now has ' + (ROLE_LABEL[roleV] || roleV) + ' access to ' + state.ws.label + '.');
      who.value = '';
      loadMembers();
    }).catch(fail).then(function () { btn.disabled = false; });
  });
  function removeMember(m) {
    confirmBox('Remove ' + m.name + '?', m.name + ' will lose access to ' + state.ws.label + ' documents at once. Files they checked out are released. The files they own stay.', 'Remove access', true).then(function (ok) {
      if (!ok) return;
      post('member_remove', { id: m.id }).then(function () { flash(m.name + ' was removed.'); loadMembers(); }).catch(fail);
    });
  }

  /* ── folder permissions (ACL) ──────────────────────────────────── */
  function openAcl(folder) {
    var body = clear($('dms-acl-body'));
    $('dms-acl-h').textContent = 'Permissions: ' + folder.name;
    body.appendChild(el('p', { class: 'form__note', text: 'Loading…' }));
    openDialog($('dms-acl'));
    var membersP = (membersCache && membersCache.ws === state.ws.id) ? Promise.resolve(membersCache.list)
      : api('members', { workspace_id: state.ws.id }).then(function (r) { membersCache = { ws: state.ws.id, list: r.members || [] }; return membersCache.list; }, function () { return null; });
    Promise.all([api('acl', { folder_id: folder.id }), membersP]).then(function (res) { renderAcl(folder, res[0], res[1]); })
      .catch(function (e) { clear(body); if (!(e && e.sessionEnded)) body.appendChild(el('p', { class: 'flash flash--err', text: e.message })); });
  }

  function renderAcl(folder, acl, members) {
    var body = clear($('dms-acl-body'));
    var status = el('p', { class: 'form__status', role: 'status' });
    body.appendChild(el('p', { class: 'form__note', text: 'Each role starts with its normal rights. Here you can allow extra rights or deny rights in this folder and every folder inside it. A deny always wins over an allow. The Dept Admin always keeps full control.' }));

    // inheritance and rules for a whole role: the API allows these to the Dept Admin only
    var da = isDA();
    if (da) {
      var inh = el('input', { type: 'checkbox', id: 'dms-acl-inherit', checked: acl.inherit_perms === 1 });
      inh.addEventListener('change', function () {
        var v = inh.checked;
        post('set_inherit', { id: folder.id, inherit: v ? 1 : 0 }).then(function () {
          status.textContent = v ? 'This folder now follows the permissions of the folders above it.' : 'This folder no longer takes extra rights from the folders above it. Denies above still apply.';
          loadList();
        }).catch(function (e) { inh.checked = !v; fail(e); });
      });
      body.appendChild(el('div', { class: 'dms-check' }, inh, el('label', { for: 'dms-acl-inherit', text: 'Take permissions from the folders above (inherit)' })));
      body.appendChild(el('p', { class: 'form__note', text: 'When this is off, only the rights set on this folder apply to Contributors and Viewers here.' }));
    } else {
      body.appendChild(el('p', { class: 'form__note', text: (acl.inherit_perms === 1
        ? 'This folder takes permissions from the folders above it.'
        : 'This folder does not take extra rights from the folders above it.') + ' Only the Dept Admin can change this, set rules for a whole role or move folders. You can set rules for single members.' }));
    }

    // entries
    var memberName = {};
    (members || []).forEach(function (m) { memberName[String(m.user_id)] = m.name + (m.employee_id ? ' (' + m.employee_id + ')' : ''); });
    var entries = acl.entries || [];
    if (!entries.length) body.appendChild(el('p', { class: 'dms-empty', text: 'No extra rules on this folder.' }));
    else {
      var tb = el('tbody');
      entries.forEach(function (en) {
        var who = en.principal_type === 'role' ? 'Everyone with role ' + (ROLE_LABEL[en.principal] || en.principal)
          : (en.user_name ? en.user_name + (en.employee_id ? ' (' + en.employee_id + ')' : '') : memberName[en.principal] || 'User #' + en.principal);
        tb.appendChild(el('tr', null,
          el('td', { text: who }),
          el('td', null, el('span', { class: 'dms-chip ' + (en.effect === 'deny' ? 'dms-chip--bad' : 'dms-chip--ok'), text: en.effect === 'deny' ? 'Deny' : 'Allow' })),
          el('td', { text: (en.perms || []).map(function (p) { return PERM_LABEL[p] || p; }).join(', ') }),
          el('td', null, (en.principal_type === 'role' && !da) ? null : el('button', { type: 'button', class: 'btn btn--danger btn--sm', onclick: function () {
            post('acl_remove', { folder_id: folder.id, id: en.id }).then(function () { flash('Rule removed.'); openAcl(folder); }).catch(fail);
          } }, el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove rule for ' + who })))));
      });
      body.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl dms-tbl dms-tbl--compact' },
        el('caption', { class: 'sr-only', text: 'Permission rules on ' + folder.name }),
        el('thead', null, el('tr', null, el('th', { scope: 'col', text: 'Who' }), el('th', { scope: 'col', text: 'Effect' }),
          el('th', { scope: 'col', text: 'Rights' }), el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Actions' })))), tb)));
    }

    // add a rule
    var form = el('form', { class: 'form dms-acl-form', novalidate: true });
    form.appendChild(el('h3', { class: 'dms-sub-h', text: 'Add or change a rule' }));
    var ptype = el('select', { id: 'dms-acl-ptype' }, da ? el('option', { value: 'role', text: 'A role' }) : null, el('option', { value: 'user', text: 'One member' }));
    var principalWrap = el('div', { class: 'field' });
    function principalField() {
      clear(principalWrap);
      if (ptype.value === 'role') {
        var s = el('select', { id: 'dms-acl-principal', name: 'principal' });
        (acl.roles || ['contributor', 'viewer']).filter(function (r) { return r !== 'dept_admin'; }).forEach(function (r) { s.appendChild(el('option', { value: r, text: ROLE_LABEL[r] || r })); });
        principalWrap.appendChild(el('label', { for: 'dms-acl-principal', text: 'Role' }));
        principalWrap.appendChild(s);
      } else if (members) {
        var su = el('select', { id: 'dms-acl-principal', name: 'principal' });
        members.filter(function (m) { return m.role !== 'dept_admin'; }).forEach(function (m) {
          su.appendChild(el('option', { value: String(m.user_id), text: m.name + (m.employee_id ? ' (' + m.employee_id + ')' : '') + ', ' + (ROLE_LABEL[m.role] || m.role) }));
        });
        principalWrap.appendChild(el('label', { for: 'dms-acl-principal', text: 'Member' }));
        principalWrap.appendChild(su);
      } else {
        principalWrap.appendChild(el('label', { for: 'dms-acl-principal', text: 'Member user number' }));
        principalWrap.appendChild(el('input', { id: 'dms-acl-principal', name: 'principal', inputmode: 'numeric', autocomplete: 'off' }));
      }
    }
    ptype.addEventListener('change', principalField);
    principalField();
    var effect = el('select', { id: 'dms-acl-effect' }, el('option', { value: 'allow', text: 'Allow' }), el('option', { value: 'deny', text: 'Deny' }));
    form.appendChild(el('div', { class: 'dms-acl-grid' },
      el('div', { class: 'field' }, el('label', { for: 'dms-acl-ptype', text: 'Rule for' }), ptype),
      principalWrap,
      el('div', { class: 'field' }, el('label', { for: 'dms-acl-effect', text: 'Effect' }), effect)));
    var fs = el('fieldset', { class: 'dms-perms' }, el('legend', { text: 'Rights' }));
    (acl.permission_names || Object.keys(PERM_LABEL)).filter(function (p) { return p !== 'SHARE'; }).forEach(function (p) {
      var id = 'dms-acl-p-' + p;
      fs.appendChild(el('div', { class: 'dms-check' }, el('input', { type: 'checkbox', id: id, value: p }), el('label', { for: id, text: PERM_LABEL[p] || p })));
    });
    form.appendChild(fs);
    form.appendChild(el('p', { class: 'form__note', text: 'Allow cannot give read-only visitors (Project Admin, break-glass) any write rights. Sharing outside the workspace is switched off.' }));
    form.appendChild(el('div', { class: 'btn-row' }, el('button', { type: 'submit', class: 'btn btn--primary btn--sm', text: 'Save rule' })));
    form.appendChild(status);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var perms = Array.prototype.map.call(fs.querySelectorAll('input:checked'), function (c) { return c.value; });
      var principal = form.querySelector('#dms-acl-principal').value.trim();
      if (!perms.length) { status.textContent = 'Choose at least one right.'; return; }
      if (!principal) { status.textContent = 'Choose who the rule is for.'; return; }
      post('acl_set', { folder_id: folder.id, principal_type: ptype.value, principal: principal, effect: effect.value, perms: perms }).then(function () {
        flash('Permission rule saved for "' + folder.name + '".');
        openAcl(folder);
        loadList();
      }).catch(function (ex) { if (!(ex && ex.sessionEnded)) status.textContent = ex.message; });
    });
    body.appendChild(form);
  }

  /* ── reports: the department's figures (dms/lib/reports.php) ────── */
  var SVGNS = 'http://www.w3.org/2000/svg';
  function svgEl(tag, attrs) {
    var n = document.createElementNS(SVGNS, tag);
    Object.keys(attrs || {}).forEach(function (k) { if (k === 'text') n.textContent = attrs[k]; else n.setAttribute(k, attrs[k]); });
    return n;
  }
  function fmtN(n) { return Number(n || 0).toLocaleString('en-IN'); }
  function shortDate(iso) {
    var d = new Date(iso + 'T00:00:00');
    return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' });
  }
  function niceMax(m) {
    if (m <= 4) return 4;
    var p = Math.pow(10, Math.floor(Math.log10(m))), f = m / p;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p;
  }
  function barRange(b, per) { return per === 1 ? shortDate(b.start) : shortDate(b.start) + ' – ' + shortDate(b.end); }
  function tableView(caption, head, rows) {
    return el('details', { class: 'dms-chart__table' }, el('summary', { text: 'Show as a table' }),
      el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl' }, el('caption', { class: 'sr-only', text: caption }),
        el('thead', null, el('tr', null, head.map(function (h) { return el('th', { scope: 'col', text: h }); }))),
        el('tbody', null, rows.map(function (r) { return el('tr', null, r.map(function (c, i) { return el(i ? 'td' : 'th', i ? { class: 'num', text: c } : { scope: 'row', text: c }); })); })))));
  }
  /* columns over time: one series, so no legend; the tallest column is labelled, the rest are in the tooltip and the table */
  function columnChart(rep, key, title) {
    var bars = rep.bars, per = rep.period.per;
    var unit = per === 1 ? 'per day' : 'per week';
    var fig = el('figure', { class: 'dms-chart' });
    fig.appendChild(el('figcaption', null, el('span', { class: 'dms-chart__title', text: title + ' ' + unit }),
      el('span', { class: 'dms-chart__total', text: 'Total ' + fmtN(rep.in_period[key]) })));
    var plot = el('div', { class: 'dms-chart__plot' });
    var tip = el('div', { class: 'dms-chart__tip', role: 'status', hidden: true });
    fig.appendChild(plot);
    plot.appendChild(tip);
    var max = 0, maxI = -1;
    bars.forEach(function (b, i) { if (b[key] > max) { max = b[key]; maxI = i; } });
    function draw() {
      var old = plot.querySelector('svg');
      if (old) plot.removeChild(old);
      var W = Math.max(260, plot.clientWidth || 480), H = 170, L = 34, R = 8, T = 18, B = 24;
      var top = niceMax(max), iw = W - L - R, ih = H - T - B, slot = iw / bars.length;
      var bw = Math.max(2, Math.min(24, slot - 2));
      var svg = svgEl('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, role: 'img',
        'aria-label': title + ' ' + unit + ', ' + rep.period.from + ' to ' + rep.period.to + ': total ' + rep.in_period[key] + (max ? ', most ' + max + ' in ' + barRange(bars[maxI], per) : '') + '. The table below has every value.' });
      [0, 0.5, 1].forEach(function (f) {
        var y = T + ih - f * ih;
        svg.appendChild(svgEl('line', { x1: L, x2: W - R, y1: y, y2: y, class: f ? 'dms-chart__grid' : 'dms-chart__base' }));
        svg.appendChild(svgEl('text', { x: L - 6, y: y + 4, 'text-anchor': 'end', class: 'dms-chart__tick', text: fmtN(top * f) }));
      });
      [0, Math.floor((bars.length - 1) / 2), bars.length - 1].forEach(function (i, k) {
        svg.appendChild(svgEl('text', { x: L + slot * i + slot / 2, y: H - 6, 'text-anchor': k === 0 ? 'start' : k === 2 ? 'end' : 'middle', class: 'dms-chart__tick', text: shortDate(bars[i].start) }));
      });
      bars.forEach(function (b, i) {
        var v = b[key], h = v ? Math.max(2, v / top * ih) : 0, x = L + slot * i + (slot - bw) / 2, y = T + ih - h, r = Math.min(4, bw / 2, h);
        if (h) svg.appendChild(svgEl('path', { class: 'dms-chart__bar', d: 'M' + x + ',' + (T + ih) + 'V' + (y + r) + 'Q' + x + ',' + y + ' ' + (x + r) + ',' + y +
          'H' + (x + bw - r) + 'Q' + (x + bw) + ',' + y + ' ' + (x + bw) + ',' + (y + r) + 'V' + (T + ih) + 'Z' }));
        if (i === maxI && max) svg.appendChild(svgEl('text', { x: x + bw / 2, y: y - 5, 'text-anchor': 'middle', class: 'dms-chart__val', text: fmtN(v) }));
        var hit = svgEl('rect', { x: L + slot * i, y: T, width: slot, height: ih, class: 'dms-chart__hit' });
        hit.addEventListener('mouseenter', function () {
          tip.textContent = barRange(b, per) + ': ' + fmtN(v);
          tip.hidden = false;
          var tx = L + slot * i + slot / 2;
          tip.style.left = Math.min(Math.max(tx, 60), W - 60) + 'px';
          tip.style.top = Math.max(0, y - 34) + 'px';
          hit.classList.add('is-on');
        });
        hit.addEventListener('mouseleave', function () { tip.hidden = true; hit.classList.remove('is-on'); });
        svg.appendChild(hit);
      });
      plot.insertBefore(svg, tip);
    }
    fig.__draw = draw;
    if (window.ResizeObserver) {
      var lastW = 0;
      new ResizeObserver(function () { var w = plot.clientWidth; if (w && Math.abs(w - lastW) > 4) { lastW = w; draw(); } }).observe(plot);
    }
    fig.appendChild(tableView(title + ' ' + unit, [per === 1 ? 'Day' : 'Week', title], bars.map(function (b) { return [barRange(b, per), fmtN(b[key])]; })));
    return fig;
  }
  /* one whole split by category: horizontal bars with the count at the tip */
  function hbarChart(title, rows) {
    var max = Math.max.apply(null, rows.map(function (r) { return r.n; }).concat([1]));
    var total = rows.reduce(function (s, r) { return s + r.n; }, 0);
    var fig = el('figure', { class: 'dms-chart' }, el('figcaption', null, el('span', { class: 'dms-chart__title', text: title })));
    if (!total) { fig.appendChild(el('p', { class: 'form__note', text: 'No files yet.' })); return fig; }
    var list = el('ul', { class: 'dms-hbars', role: 'list' });
    rows.forEach(function (r) {
      var share = Math.round(r.n / total * 100);
      list.appendChild(el('li', { class: 'dms-hbars__row', title: r.label + ': ' + fmtN(r.n) + ' (' + share + '%)' },
        el('span', { class: 'dms-hbars__label' + (r.muted ? ' is-muted' : ''), text: r.label, 'data-no-i18n': r.data ? '' : null }),
        el('span', { class: 'dms-hbars__track' }, r.n ? el('span', { class: 'dms-hbars__bar' + (r.muted ? ' is-muted' : ''), style: 'width:calc((100% - 48px) * ' + (r.n / max).toFixed(4) + ')' }) : null,
          el('span', { class: 'dms-hbars__val', text: fmtN(r.n) }))));
    });
    fig.appendChild(list);
    return fig;
  }
  function tile(label, value, sub, warn) {
    return el('div', { class: 'dms-tile' + (warn ? ' is-warn' : '') },
      el('span', { class: 'dms-tile__label', text: label }),
      el('span', { class: 'dms-tile__value', text: value }),
      sub ? el('span', { class: 'dms-tile__sub' }, warn ? icon('warn') : null, el('span', { text: sub })) : null);
  }
  function fileButton(rep, f) {
    return el('button', { type: 'button', class: 'dms-name', onclick: function () { go({ ws: rep.workspace.id, f: f.folder_id, v: 'files', d: f.id || f.document_id }); } },
      fileIcon(f.name), el('span', null, el('span', { class: 'dms-name__file', 'data-no-i18n': '', text: f.name })));
  }
  function smallTable(caption, head, rows, empty) {
    if (!rows.length) return el('p', { class: 'form__note', text: empty });
    return el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl' }, el('caption', { class: 'sr-only', text: caption }),
      el('thead', null, el('tr', null, head.map(function (h, i) { return el('th', { scope: 'col', class: i && typeof rows[0][i] === 'string' && /^[\d,.]+$/.test(rows[0][i]) ? 'num' : null, text: h }); }))),
      el('tbody', null, rows.map(function (r) { return el('tr', null, r.map(function (c) {
        return typeof c === 'string' ? el('td', { class: /^[\d,.]+$/.test(c) ? 'num' : null, text: c }) : el('td', null, c); })); }))));
  }
  var CLASS_LABEL = { public: 'Public', internal: 'Internal', confidential: 'Confidential', restricted: 'Restricted' };
  var repSeq = 0;
  function loadReport() {
    if (!state.ws) return;
    var days = $('dms-rep-days').value, seq = ++repSeq;
    $('dms-rep-note').textContent = 'Loading the figures…';
    $('dms-rep-csv').disabled = true;
    api('report', { workspace_id: state.ws.id, days: days }).then(function (rep) {
      if (seq !== repSeq || state.view !== 'reports') return;
      state.report = rep;
      renderReport(rep);
    }).catch(function (e) { if (seq === repSeq) { $('dms-rep-note').textContent = ''; fail(e); } });
  }
  function renderReport(rep) {
    var now = rep.now, p = rep.in_period, rv = rep.reviews, pct = now.quota_bytes ? Math.round(now.used_bytes / now.quota_bytes * 100) : 0;
    $('dms-rep-note').textContent = rep.period.from === rep.period.to ? '' : 'From ' + shortDate(rep.period.from) + ' to ' + shortDate(rep.period.to) + '. Figures as of ' + when(rep.generated_at) + '.';
    $('dms-rep-csv').disabled = false;
    var tiles = clear($('dms-rep-tiles'));
    tiles.appendChild(tile('Files', fmtN(now.files), fmtN(now.folders) + ' folders, ' + fmtN(now.versions) + ' versions'));
    tiles.appendChild(tile('Storage used', now.used, 'of ' + now.quota + ' (' + pct + '%)', pct >= 90));
    tiles.appendChild(tile('Uploads', fmtN(p.uploads), fmtN(p.new_files) + ' new files, ' + fmtN(p.new_versions) + ' new versions'));
    tiles.appendChild(tile('Opens', fmtN(p.opens), p.openers === 1 ? 'by 1 person' : 'by ' + fmtN(p.openers) + ' people'));
    tiles.appendChild(tile('Reviews in progress', fmtN(rv.open), rv.overdue ? (rv.overdue === 1 ? '1 overdue' : fmtN(rv.overdue) + ' overdue') : 'None overdue', rv.overdue > 0));
    tiles.appendChild(tile('Refused attempts', fmtN(p.refused), 'Not allowed by the DMS. Each is in the audit log.', false));

    var act = clear($('dms-rep-activity'));
    var c1 = columnChart(rep, 'uploads', 'Uploads'), c2 = columnChart(rep, 'opens', 'Opens');
    act.appendChild(c1); act.appendChild(c2);
    c1.__draw(); c2.__draw();

    var kinds = clear($('dms-rep-kinds'));
    kinds.appendChild(hbarChart('By document type', rep.by_type.map(function (t) {
      return { label: t.group === 'other' ? 'Other types' : t.group === 'none' ? 'No type given' : t.label, n: t.n, muted: !!t.group, data: !t.group };
    })));
    kinds.appendChild(hbarChart('By classification', rep.by_class.map(function (c) { return { label: CLASS_LABEL[c.key], n: c.n }; })));

    var rvOut = clear($('dms-rep-reviews'));
    var closed = rv.approved + rv.rejected + rv.returned;
    rvOut.appendChild(el('p', { text: closed
      ? 'Decided in this period: ' + fmtN(rv.approved) + ' approved, ' + fmtN(rv.rejected) + ' rejected, ' + fmtN(rv.returned) + ' returned for changes. ' + (rv.median_days < 1 ? 'Half were decided within a day.' : 'Half were decided within ' + rv.median_days + ' days.')
      : 'No review was decided in this period.' }));
    if (rv.overdue_list.length) {
      rvOut.appendChild(el('h3', { class: 'dms-sub-h', text: 'Overdue reviews' }));
      rvOut.appendChild(smallTable('Overdue reviews', ['File', 'Version', 'Due on', 'Sent by'],
        rv.overdue_list.map(function (r) { return [fileButton(rep, r), 'v' + r.version_no, dateOnly(r.due_on), el('span', { 'data-no-i18n': '', text: r.sent_by })]; }), ''));
    }

    clear($('dms-rep-top')).appendChild(smallTable('Most opened files', ['File', 'Opens', 'People'],
      rep.top_files.map(function (f) { return [fileButton(rep, f), fmtN(f.opens), fmtN(f.people)]; }), 'No file was opened in this period.'));
    clear($('dms-rep-up')).appendChild(smallTable('Who uploaded', ['Person', 'Uploads', 'Files'],
      rep.uploaders.map(function (x) { return [el('span', { 'data-no-i18n': '', text: x.name + (x.employee_id ? ' (' + x.employee_id + ')' : '') }), fmtN(x.uploads), fmtN(x.files)]; }), 'Nothing was uploaded in this period.'));

    var att = clear($('dms-rep-att')), items = [], a = rep.attention;
    if (now.quarantined) items.push(now.quarantined === 1 ? '1 file is blocked by the virus scan.' : fmtN(now.quarantined) + ' files are blocked by the virus scan.');
    if (now.scanning) items.push(now.scanning === 1 ? '1 file is still being scanned.' : fmtN(now.scanning) + ' files are still being scanned.');
    if (pct >= 90) items.push('Storage is ' + pct + '% full. Empty the recycle bin or ask IT for more space.');
    if (now.in_bin) items.push(now.in_bin === 1 ? '1 file is in the recycle bin and still uses storage.' : fmtN(now.in_bin) + ' files are in the recycle bin and still use storage.');
    if (a.active_shares) items.push(a.active_shares === 1 ? '1 file is shared with someone outside the department.' : fmtN(a.active_shares) + ' files are shared with people outside the department.');
    if (items.length) att.appendChild(el('ul', { class: 'dms-rep-list' }, items.map(function (t) { return el('li', { text: t }); })));
    if (a.stale_checkouts.length) {
      att.appendChild(el('h3', { class: 'dms-sub-h', text: 'Checked out for more than ' + a.stale_days + ' days' }));
      att.appendChild(smallTable('Checked out for more than ' + a.stale_days + ' days', ['File', 'Checked out by', 'Since'],
        a.stale_checkouts.map(function (f) { return [fileButton(rep, f), el('span', { 'data-no-i18n': '', text: f.by }), dateOnly(f.since)]; }), ''));
    }
    if (!items.length && !a.stale_checkouts.length) att.appendChild(el('p', { class: 'form__note', text: 'Nothing needs attention.' }));
  }
  $('dms-rep-days').addEventListener('change', loadReport);
  /* CSV of the same figures. A cell that starts with = + - @ is prefixed with ' so a spreadsheet does not run it as a formula. */
  function csvCell(v) {
    var s = String(v === null || v === undefined ? '' : v);
    if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
    return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }
  $('dms-rep-csv').addEventListener('click', function () {
    var r = state.report;
    if (!r) return;
    var rows = [['Section', 'Item', 'Value'], ['Workspace', r.workspace.label, ''], ['Period', r.period.from + ' to ' + r.period.to, r.period.days + ' days'],
      ['Now', 'Files', r.now.files], ['Now', 'Folders', r.now.folders], ['Now', 'Versions', r.now.versions], ['Now', 'Files in recycle bin', r.now.in_bin],
      ['Now', 'Storage used (bytes)', r.now.used_bytes], ['Now', 'Storage quota (bytes)', r.now.quota_bytes],
      ['Period', 'New files', r.in_period.new_files], ['Period', 'New versions', r.in_period.new_versions], ['Period', 'Uploads', r.in_period.uploads],
      ['Period', 'Opens', r.in_period.opens], ['Period', 'People who opened files', r.in_period.openers], ['Period', 'Files deleted', r.in_period.deleted],
      ['Period', 'Refused attempts', r.in_period.refused],
      ['Reviews', 'In progress', r.reviews.open], ['Reviews', 'Overdue', r.reviews.overdue], ['Reviews', 'Approved in period', r.reviews.approved],
      ['Reviews', 'Rejected in period', r.reviews.rejected], ['Reviews', 'Returned in period', r.reviews.returned], ['Reviews', 'Median days to decide', r.reviews.median_days === null ? '' : r.reviews.median_days]];
    r.bars.forEach(function (b) { rows.push(['Uploads by ' + (r.period.per === 1 ? 'day' : 'week'), b.start + (b.start === b.end ? '' : ' to ' + b.end), b.uploads]); });
    r.bars.forEach(function (b) { rows.push(['Opens by ' + (r.period.per === 1 ? 'day' : 'week'), b.start + (b.start === b.end ? '' : ' to ' + b.end), b.opens]); });
    r.by_type.forEach(function (t) { rows.push(['Document type', t.label, t.n]); });
    r.by_class.forEach(function (c) { rows.push(['Classification', CLASS_LABEL[c.key], c.n]); });
    r.top_files.forEach(function (f) { rows.push(['Most opened', f.name, f.opens]); });
    r.uploaders.forEach(function (x) { rows.push(['Uploads by person', x.name + (x.employee_id ? ' (' + x.employee_id + ')' : ''), x.uploads]); });
    var csv = '﻿' + rows.map(function (row) { return row.map(csvCell).join(','); }).join('\r\n') + '\r\n';
    var a = el('a', { href: URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' })),
      download: 'dms-report-' + r.workspace.label.replace(/[^A-Za-z0-9]+/g, '-') + '-' + r.period.to + '.csv' });
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
  });

  /* ── email and scanner intake (dms/lib/intake.php) ─────────────── */
  var CLS_LABEL = { public: 'Public', internal: 'Internal', confidential: 'Confidential' };
  /* ── blocked files: quarantine review (dms/lib/quarantine.php) ── */
  var SCAN_LABEL = { infected: 'Blocked', pending: 'Waiting for a scan', clean: 'Clean', not_scanned: 'Not scanned' };
  function loadBlocked() {
    if (!state.ws) return;
    var list = $('dms-q-list');
    api('quarantine', { workspace_id: state.ws.id }).then(function (r) {
      if (state.view !== 'blocked') return;
      $('dms-q-noav').hidden = r.engine;
      clear(list);
      if (!r.files.length) { list.appendChild(el('p', { class: 'form__note', text: 'No file is blocked or waiting for a scan.' })); return; }
      list.appendChild(el('ul', { class: 'dms-q-cards', role: 'list' }, r.files.map(function (f) { return blockedCard(f, r.engine); })));
    }).catch(fail);
  }
  function blockedCard(f, engine) {
    var open = el('button', { type: 'button', class: 'dms-name', onclick: function () { go({ ws: state.ws.id, f: f.folder_id, v: 'files', d: f.id }); } },
      fileIcon(f.name), el('span', null, el('span', { class: 'dms-name__file', 'data-no-i18n': '', text: f.name })));
    var vers = el('ul', { class: 'dms-q-vers', role: 'list' }, f.versions.map(function (v) {
      var bad = v.scan_status === 'infected', wait = v.scan_status === 'pending';
      return el('li', null,
        el('span', { class: 'dms-q-vno', text: 'Version ' + v.version_no }),
        el('span', { class: 'dms-chip ' + (bad ? 'dms-chip--bad' : wait ? '' : 'dms-chip--ok'), text: SCAN_LABEL[v.scan_status] || v.scan_status }),
        el('small', { class: 'dms-in-sub' }, el('span', { 'data-no-i18n': '', text: v.uploaded_by || '' }), ' · ', el('span', { text: when(v.created_at + 'Z') })));
    }));
    var msg = el('p', { class: 'form__status', role: 'status' });
    var actions = el('div', { class: 'btn-row' });
    if (engine) actions.appendChild(el('button', { type: 'button', class: 'btn btn--secondary', onclick: function (e) {
      var b = e.currentTarget; b.disabled = true; msg.textContent = 'Scanning…';
      post('quarantine_rescan', { id: f.id }).then(function (r) {
        flash(r.status === 'available' ? '"' + f.name + '" is clean and can be opened again.' : r.status === 'quarantined' ? 'Still blocked: the scanner found a threat again.' : 'Scanned.');
        loadBlocked();
      }).catch(function (x) { b.disabled = false; msg.textContent = ''; fail(x); });
    } }, 'Scan again'));
    var form = null;
    if (f.status === 'quarantined' && f.latest_ok) {
      var rid = 'dms-q-r-' + f.id;
      var reason = el('textarea', { id: rid, rows: '2', maxlength: '300', required: '' });
      form = el('form', { class: 'form dms-q-release', novalidate: '' },
        el('div', { class: 'field' }, el('label', { for: rid, text: 'Why is it safe to release?' }), reason,
          el('p', { class: 'dms-hint', text: 'The latest version is clean. The blocked version will stay blocked. Your reason is recorded in the audit log.' })),
        el('div', { class: 'btn-row' }, el('button', { type: 'submit', class: 'btn btn--primary', text: 'Release the file' })));
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (reason.value.trim().length < 10) { reason.setAttribute('aria-invalid', 'true'); msg.textContent = 'Say in a few words why this file is safe to release (at least 10 characters).'; reason.focus(); return; }
        post('quarantine_release', { id: f.id, reason: reason.value }).then(function () { flash('"' + f.name + '" was released.'); loadBlocked(); }).catch(fail);
      });
    }
    actions.appendChild(el('button', { type: 'button', class: 'btn btn--danger', onclick: function () { deleteDoc(f, loadBlocked); } }, 'Move to recycle bin'));
    var note = f.status !== 'quarantined' ? 'Waiting for the virus scan. It cannot be opened until then.'
      : f.latest_ok ? 'An older version is blocked; the latest version is clean.'
      : 'The latest version is blocked. To keep the file, restore an older clean version or add a clean one, then release it.';
    return el('li', { class: 'dms-q-card' },
      el('div', { class: 'dms-row-between' }, open, el('span', { class: 'dms-chip ' + (f.status === 'quarantined' ? 'dms-chip--bad' : ''), text: f.status === 'quarantined' ? 'Blocked by antivirus' : 'Being scanned' })),
      el('p', { class: 'dms-q-note', text: note }), vers, form, actions, msg);
  }

  function loadIntake() {
    if (!state.ws) return;
    var list = $('dms-in-list'), log = $('dms-in-log');
    api('intake', { workspace_id: state.ws.id }).then(function (r) {
      if (state.view !== 'intake') return;
      $('dms-in-noauth').hidden = !!r.authserv_set;
      clear(list);
      if (!r.channels.length) list.appendChild(el('p', { class: 'form__note', text: 'No email address or scanner yet.' }));
      else list.appendChild(el('ul', { class: 'dms-in-cards', role: 'list' }, r.channels.map(intakeCard)));
      clear(log);
      if (!r.log.length) { log.appendChild(el('p', { class: 'form__note', text: 'Nothing received yet.' })); return; }
      log.appendChild(el('div', { class: 'tbl-wrap' }, el('table', { class: 'tbl' },
        el('caption', { class: 'sr-only', text: 'Recently received' }),
        el('thead', null, el('tr', null, ['When', 'By', 'File', 'Result'].map(function (h) { return el('th', { scope: 'col', text: h }); }))),
        el('tbody', null, r.log.map(function (x) {
          var who = x.sender ? el('span', null, el('span', { 'data-no-i18n': '', text: x.sender }), x.subject ? el('small', { class: 'dms-in-sub', 'data-no-i18n': '', text: x.subject }) : null)
            : el('span', { 'data-no-i18n': '', text: x.channel || '' });
          var file = x.document_id ? el('button', { type: 'button', class: 'dms-name', onclick: function () { go({ ws: state.ws.id, f: x.folder_id, v: 'files', d: x.document_id }); } },
            fileIcon(x.file_name), el('span', null, el('span', { class: 'dms-name__file', 'data-no-i18n': '', text: x.file_name })))
            : el('span', { 'data-no-i18n': '', text: x.file_name || '—' });
          return el('tr', null,
            el('td', { class: 'num', text: when(x.received_at + 'Z') }),
            el('td', null, who),
            el('td', null, file),
            el('td', null, x.result === 'imported' ? el('span', { class: 'dms-chip dms-chip--ok', text: 'Added' })
              : el('span', null, el('span', { class: 'dms-chip dms-chip--bad', text: 'Refused' }), el('small', { class: 'dms-in-sub', text: x.reason || '' }))));
        })))));
    }).catch(fail);
  }
  function intakeCard(c) {
    var paused = c.status !== 'active';
    var where = c.kind === 'email'
      ? el('div', { class: 'dms-in-addr' }, el('code', { 'data-no-i18n': '', text: c.address }),
          el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Copy', onclick: function () {
            (navigator.clipboard ? navigator.clipboard.writeText(c.address) : Promise.reject()).then(function () { flash('Address copied.'); }, function () { flash('Select the address and copy it.', true); }); } }))
      : el('div', { class: 'dms-in-addr' }, el('span', { class: 'form__note', text: 'Drop folder for the scanner (IT shares it on the network):' }), el('code', { 'data-no-i18n': '', text: c.drop_folder }));
    var acts = el('div', { class: 'row-actions' },
      el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: paused ? 'Turn on' : 'Pause', onclick: function () { changeIntake(c, paused ? 'resume' : 'pause'); } }),
      el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: c.kind === 'email' ? 'New address' : 'New folder name', onclick: function () { changeIntake(c, 'new_token'); } }),
      el('button', { type: 'button', class: 'btn btn--danger btn--sm', text: 'Remove', onclick: function () { changeIntake(c, 'remove'); } }));
    return el('li', { class: 'dms-in-card' + (paused ? ' is-paused' : '') },
      el('div', { class: 'dms-in-card__head' },
        el('span', { class: 'dms-in-card__name', 'data-no-i18n': '', text: c.name }),
        el('span', { class: 'dms-chip', text: c.kind === 'email' ? 'Email' : 'Scanner' }),
        paused ? el('span', { class: 'dms-chip dms-chip--wait', text: 'Paused' }) : el('span', { class: 'dms-chip dms-chip--ok', text: 'On' })),
      where,
      el('dl', { class: 'dms-in-meta' },
        el('div', null, el('dt', { text: 'Folder' }), el('dd', null, el('span', { 'data-no-i18n': '', text: c.folder_name }),
          c.folder_gone ? el('span', { class: 'dms-chip dms-chip--bad', text: 'Deleted: set this up again' }) : null)),
        el('div', null, el('dt', { text: 'Classification' }), el('dd', { text: CLS_LABEL[c.classification] })),
        el('div', null, el('dt', { text: 'Set up by' }), el('dd', null, c.created_by ? el('span', { 'data-no-i18n': '', text: c.created_by }) : el('span', { text: 'A former Dept Admin' }))),
        el('div', null, el('dt', { text: 'Last file' }), el('dd', { text: c.last_used_at ? when(c.last_used_at + 'Z') : 'Not used yet.' }))),
      acts);
  }
  function changeIntake(c, op) {
    var ask = {
      pause: null,
      resume: c.kind === 'scanner' ? ['Turn on ' + c.name + '?', 'Scanned files will be stored under your name from now on.', 'Turn on'] : null,
      new_token: c.kind === 'email'
        ? ['Give ' + c.name + ' a new address?', 'The old address stops working at once. Tell the people who use it.', 'New address']
        : ['Give ' + c.name + ' a new folder name?', 'The scanner must be set up again with the new folder name. Ask IT to change the share.', 'New folder name'],
      remove: ['Remove ' + c.name + '?', 'Nothing more will arrive through it. Files already added stay.', 'Remove', true]
    }[op];
    (ask ? confirmBox(ask[0], ask[1], ask[2], ask[3]) : Promise.resolve(true)).then(function (ok) {
      if (!ok) return;
      post('intake_change', { id: c.id, op: op }).then(function () { loadIntake(); }).catch(fail);
    });
  }
  $('dms-in-kind').addEventListener('change', function () { var f = $('dms-in-folder'); if (f.value === 'Inbox' || f.value === 'Scans') f.value = this.value === 'scanner' ? 'Scans' : 'Inbox'; });
  $('dms-in-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var name = $('dms-in-name');
    if (!name.value.trim()) { name.setAttribute('aria-invalid', 'true'); name.focus(); flash('Give it a name.', true); return; }
    name.removeAttribute('aria-invalid');
    post('intake_add', { workspace_id: state.ws.id, kind: $('dms-in-kind').value, name: name.value, folder: $('dms-in-folder').value, classification: $('dms-in-cls').value })
      .then(function () { name.value = ''; flash('Added.'); loadIntake(); }).catch(fail);
  });

  /* ── comparing two versions (dms/lib/compare.php) ───────────────── */
  var COMPARE_EXT = ['pdf', 'docx', 'xlsx', 'pptx', 'txt', 'csv'];
  function compareDialog(doc, versions) {   // versions: newest first
    var d = $('dms-cmp-d'), from = clear($('dms-cmp-from')), to = clear($('dms-cmp-to')), out = clear($('dms-cmp-out'));
    $('dms-cmp-h').textContent = 'Compare versions of ' + doc.name;
    versions.forEach(function (v) {
      var t = 'v' + v.version_no + ' · ' + when(v.created_at) + (v.uploaded_by ? ' · ' + v.uploaded_by : '');
      from.appendChild(el('option', { value: v.id, text: t }));
      to.appendChild(el('option', { value: v.id, text: t }));
    });
    to.value = versions[0].id;
    from.value = versions[1].id;
    $('dms-cmp-form').onsubmit = function (e) {
      e.preventDefault();
      if (from.value === to.value) { clear(out).appendChild(el('p', { class: 'flash flash--err', text: 'Choose two different versions.' })); return; }
      var ok = $('dms-cmp-ok');
      ok.disabled = true;
      clear(out).appendChild(el('p', { class: 'form__note', text: 'Comparing…' }));
      api('compare', { id: doc.id, from: from.value, to: to.value }).then(function (r) { renderCompare(out, r); })
        .catch(function (ex) { if (ex && ex.sessionEnded) return; clear(out).appendChild(el('p', { class: 'flash flash--err', text: ex.message })); })
        .then(function () { ok.disabled = false; });
    };
    openDialog(d);
    $('dms-cmp-form').requestSubmit();
  }
  function wordsEl(words) {
    var span = el('span');
    words.forEach(function (w) { span.appendChild(w[1] ? el('mark', { class: 'dms-diff__chg', text: w[0] }) : document.createTextNode(w[0])); });
    return span;
  }
  function renderCompare(out, r) {
    clear(out);
    var res = r.result, a = 'v' + r.from.version_no, b = 'v' + r.to.version_no;
    var head = el('p', { class: 'dms-cmp-sum' });
    if (r.identical) head.textContent = a + ' and ' + b + ' are the same file, byte for byte.';
    else if (res === null) head.textContent = a + ' and ' + b + ' are too different to show line by line. Preview both versions instead.';
    else if (res.same) head.textContent = a + ' and ' + b + ' have the same text. They differ only in layout, formatting or pictures.';
    else {
      head.appendChild(el('span', { class: 'dms-diff__n dms-diff__n--add', text: res.added === 1 ? '1 line added' : res.added + ' lines added' }));
      head.appendChild(document.createTextNode(' '));
      head.appendChild(el('span', { class: 'dms-diff__n dms-diff__n--del', text: res.removed === 1 ? '1 line removed' : res.removed + ' lines removed' }));
      head.appendChild(el('span', { class: 'form__note', text: ' ' + a + ' → ' + b + '. Changed lines come in pairs: the old line, then the new one.' }));
    }
    out.appendChild(head);
    out.appendChild(el('p', { class: 'form__note', text: a + ': ' + r.from.size + ', ' + when(r.from.created_at) + (r.from.uploaded_by ? ', ' + r.from.uploaded_by : '') + '. ' +
      b + ': ' + r.to.size + ', ' + when(r.to.created_at) + (r.to.uploaded_by ? ', ' + r.to.uploaded_by : '') + '.' }));
    if (!res || !res.rows || !res.rows.length) return;
    var tb = el('tbody');
    res.rows.forEach(function (row) {
      if (row.t === '…') {
        tb.appendChild(el('tr', { class: 'dms-diff__skip' }, el('td', { colspan: 4, text: row.skip === 1 ? '1 unchanged line' : row.skip + ' unchanged lines' })));
        return;
      }
      var cls = row.t === '+' ? 'dms-diff__add' : row.t === '-' ? 'dms-diff__del' : 'dms-diff__ctx';
      var sign = row.t === '+' ? '+' : row.t === '-' ? '−' : '';
      tb.appendChild(el('tr', { class: cls },
        el('td', { class: 'dms-diff__no', text: row.a ? String(row.a) : '' }),
        el('td', { class: 'dms-diff__no', text: row.b ? String(row.b) : '' }),
        el('td', { class: 'dms-diff__sign' }, el('span', { 'aria-hidden': 'true', text: sign }),
          el('span', { class: 'sr-only', text: row.t === '+' ? 'Added' : row.t === '-' ? 'Removed' : 'Unchanged' })),
        el('td', { class: 'dms-diff__text', 'data-no-i18n': '' }, row.words ? wordsEl(row.words) : document.createTextNode(row.text))));
    });
    out.appendChild(el('div', { class: 'tbl-wrap dms-diff-wrap' }, el('table', { class: 'dms-diff' },
      el('caption', { class: 'sr-only', text: 'Changes from ' + a + ' to ' + b }),
      el('thead', null, el('tr', null, el('th', { scope: 'col', text: a }), el('th', { scope: 'col', text: b }),
        el('th', { scope: 'col' }, el('span', { class: 'sr-only', text: 'Change' })), el('th', { scope: 'col', text: 'Text' }))), tb)));
    if (res.truncated) out.appendChild(el('p', { class: 'form__note', text: 'Only the first part of the changes is shown. Download both versions to see the rest.' }));
  }

  /* ── sharing one file outside the department (dms/lib/shares.php) ── */
  function dateOnly(iso) { return iso ? when(iso).replace(/,.*$/, '') : ''; }
  /** "Shared with you": in My documents, and on its own for someone with no workspace. */
  function loadShared() {
    return api('shared_with_me').then(function (r) {
      var docs = r.documents || [];
      var noWs = !state.workspaces.length;
      var box = noWs ? $('dms-none-shared') : $('dms-my-shared-box');
      var holder = clear(noWs ? $('dms-none-shared-list') : $('dms-my-shared'));
      box.hidden = !docs.length;
      if (!docs.length) return;
      var ul = el('ul', { class: 'dms-shared', role: 'list' });
      docs.forEach(function (d) {
        ul.appendChild(el('li', { class: 'dms-shared__item' },
          el('div', { class: 'dms-shared__main' },
            el('button', { type: 'button', class: 'dms-link__name', 'data-no-i18n': '', text: d.name, onclick: function () { openDoc(d.id); } }),
            el('span', { class: 'dms-link__meta' }, el('span', { 'data-no-i18n': '', text: d.workspace }), classBadge(d.classification),
              el('span', { text: has(d.perms, 'DOWNLOAD') ? 'View and download' : 'View only' })),
            el('p', { class: 'dms-link__note' }, el('span', { text: 'From ' + (d.by || 'the Dept Admin') + ': ' }), el('span', { 'data-no-i18n': '', text: d.reason }))),
          el('span', { class: 'dms-shared__until', text: 'Until ' + dateOnly(d.expires_at) })));
      });
      holder.appendChild(ul);
    }).catch(function () {});
  }
  function sharesSection(doc) {
    var sec = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-share-sh' },
      el('h3', { id: 'dms-share-sh', class: 'dms-sub-h', text: 'Shared outside the department' }));
    var list = el('ul', { class: 'dms-links', role: 'list' });
    var note = el('p', { class: 'form__note', text: 'Loading…' });
    sec.append(note, list);
    var addBtn = null;
    function load() {
      return api('shares', { id: doc.id }).then(function (r) {
        var all = r.shares || [], act = all.filter(function (s) { return s.active; }), ended = all.filter(function (s) { return !s.active; });
        clear(list);
        note.textContent = r.blocked ? r.blocked : (act.length ? '' : 'Not shared with anyone outside the department.');
        note.hidden = !r.blocked && act.length > 0;
        act.forEach(function (s) { list.appendChild(shareRow(s)); });
        if (ended.length) {
          var det = el('details', { class: 'dms-share-ended' }, el('summary', { text: ended.length === 1 ? '1 ended share' : ended.length + ' ended shares' }));
          var ul = el('ul', { class: 'dms-links', role: 'list' });
          ended.forEach(function (s) { ul.appendChild(shareRow(s)); });
          det.appendChild(ul);
          list.appendChild(el('li', null, det));
        }
        if (!r.blocked && !addBtn) {
          addBtn = el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Share with someone outside the department', onclick: function () { shareDialog(doc, r, load); } });
          sec.appendChild(addBtn);
        }
      });
    }
    function shareRow(s) {
      var state_ = s.active ? 'Until ' + dateOnly(s.expires_at)
        : s.revoked ? 'Ended by ' + (s.revoked.by || 'someone') + ' on ' + dateOnly(s.revoked.at) : 'Ended on ' + dateOnly(s.expires_at);
      return el('li', { class: 'dms-link' + (s.active ? '' : ' is-ended') },
        el('span', { class: 'dms-link__kind', text: s.can_download ? 'View and download' : 'View only' }),
        el('div', { class: 'dms-link__main' },
          el('span', { class: 'dms-share__who' }, el('strong', { 'data-no-i18n': '', text: s.name }), ' ',
            el('span', { class: 'dms-link__num', 'data-no-i18n': '', text: s.employee_id || '' }), s.department ? el('span', { 'data-no-i18n': '', text: ' · ' + s.department }) : null),
          el('span', { class: 'dms-link__meta' }, el('span', { text: state_ }), s.by ? el('span', { text: 'Shared by ' + s.by }) : null),
          el('p', { class: 'dms-link__note', 'data-no-i18n': '', text: s.reason })),
        s.active ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () {
          confirmBox('End this share?', s.name + ' will no longer be able to open this file, and will be told.', 'End share', true).then(function (ok) {
            if (ok) post('share_revoke', { id: doc.id, share_id: s.id }).then(function () { flash('Share ended.'); load(); }).catch(fail);
          });
        } }, el('span', { 'aria-hidden': 'true', text: 'End' }), el('span', { class: 'sr-only', text: 'End the share with ' + s.name })) : null);
    }
    load().catch(function (e) { if (e && e.sessionEnded) return; note.textContent = e.message; });
    return sec;
  }
  function shareDialog(doc, info, reload) {
    var d = $('dms-share-d'), dl = $('dms-share-dl');
    $('dms-share-who').value = '';
    $('dms-share-reason').value = '';
    $('dms-share-days').value = '30';
    dl.checked = false;
    dl.disabled = !info.download_allowed;
    $('dms-share-dl-note').textContent = info.download_allowed ? 'Without this, the person can only view the file in the browser.'
      : 'Confidential files can only be viewed, not downloaded, when shared.';
    $('dms-share-form').onsubmit = function (e) {
      e.preventDefault();
      var who = $('dms-share-who').value.trim(), why = $('dms-share-reason').value.trim();
      if (!who) { flash('Enter the employee ID or email of the person.', true); $('dms-share-who').focus(); return; }
      if (why.length < 5) { flash('Say why the file is shared (at least 5 characters).', true); $('dms-share-reason').focus(); return; }
      var ok = $('dms-share-ok');
      ok.disabled = true;
      post('share_add', { id: doc.id, who: who, days: parseInt($('dms-share-days').value, 10), download: dl.checked, reason: why }).then(function () {
        d.close();
        flash('Shared. The person has been told.');
        return reload();
      }).catch(fail).then(function () { ok.disabled = false; });
    };
    openDialog(d);
    $('dms-share-who').focus();
  }

  /* ── related files (dms/lib/links.php) ──────────────────────────── */
  var LINK_LABEL = {
    related: ['Related to', 'Related to'], supersedes: ['Replaces', 'Replaced by'], amends: ['Amends', 'Amended by'],
    replies_to: ['Reply to', 'Replied to by'], attachment_of: ['Attachment of', 'Has attachment']
  };
  function openLinked(o) {
    if (state.ws && o.workspace_id === state.ws.id) { openDoc(o.id); return; }
    $('dms-doc').close();
    go({ ws: o.workspace_id, f: o.folder_id, v: 'files', d: o.id });
  }
  function linksSection(doc) {
    var sec = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-link-sh' }, el('h3', { id: 'dms-link-sh', class: 'dms-sub-h', text: 'Related files' }));
    var list = el('ul', { class: 'dms-links', role: 'list' });
    var note = el('p', { class: 'form__note', text: 'Loading…' });
    sec.append(note, list);
    var addBtn = null;
    function load() {
      return api('links', { id: doc.id }).then(function (r) {
        var ls = r.links || [];
        clear(list);
        note.textContent = ls.length ? '' : 'No related files.';
        note.hidden = ls.length > 0;
        ls.forEach(function (l) {
          var o = l.doc, num = o.auto_number || o.doc_number;
          var li = el('li', { class: 'dms-link' },
            el('span', { class: 'dms-link__kind', text: LINK_LABEL[l.kind] ? LINK_LABEL[l.kind][l.direction === 'out' ? 0 : 1] : l.kind }),
            el('div', { class: 'dms-link__main' },
              el('button', { type: 'button', class: 'dms-link__name', 'data-no-i18n': '', text: o.name, onclick: function () { openLinked(o); } }),
              el('span', { class: 'dms-link__meta' },
                num ? el('span', { class: 'dms-link__num', 'data-no-i18n': '', text: num }) : null,
                o.workspace ? el('span', { text: 'In ' + o.workspace }) : null,
                classBadge(o.classification)),
              l.note ? el('p', { class: 'dms-link__note', 'data-no-i18n': '', text: l.note }) : null),
            l.can_remove ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () {
              confirmBox('Remove this link?', 'Both files stay as they are; only the link between them is removed.', 'Remove link', true).then(function (ok) {
                if (ok) post('link_remove', { id: doc.id, link_id: l.id }).then(function () { flash('Link removed.'); load(); }).catch(fail);
              });
            } }, el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove the link to ' + o.name })) : null);
          list.appendChild(li);
        });
        if (r.can_add && !(state.ws && state.ws.read_only) && !addBtn) {
          addBtn = el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Link a related file', onclick: function () { linkPicker(doc, load); } });
          sec.appendChild(addBtn);
        }
        loadSuggest();
      });
    }
    /* files with the same PO, contract or MDCC number that are not linked yet: one click to link or open */
    var sugBox = el('div', { class: 'dms-suggest', hidden: true });
    sec.appendChild(sugBox);
    function loadSuggest() {
      api('link_suggest', { id: doc.id }).then(function (r) {
        clear(sugBox);
        var ss = r.suggestions || [];
        sugBox.hidden = !ss.length;
        if (!ss.length) return;
        sugBox.appendChild(el('p', { class: 'dms-suggest__h', text: 'Maybe related: same reference' }));
        var ul = el('ul', { class: 'dms-links', role: 'list' });
        ss.forEach(function (sg) {
          var o = sg.doc;
          ul.appendChild(el('li', { class: 'dms-link dms-link--suggest' },
            el('div', { class: 'dms-link__main' },
              el('button', { type: 'button', class: 'dms-link__name', 'data-no-i18n': '', text: o.name, onclick: function () { openLinked(o); } }),
              el('span', { class: 'dms-link__meta' }, el('span', { 'data-no-i18n': '', lang: 'en', text: sg.because }),
                o.workspace ? el('span', { text: 'In ' + o.workspace }) : null, classBadge(o.classification))),
            r.can_add && !(state.ws && state.ws.read_only) ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () {
              post('link_add', { id: doc.id, target_id: o.id, kind: 'related', note: sg.because }).then(function () { flash('Linked.'); load(); }).catch(fail);
            } }, el('span', { 'aria-hidden': 'true', text: 'Link' }), el('span', { class: 'sr-only', text: 'Link ' + o.name })) : null));
        });
        sugBox.appendChild(ul);
      }).catch(function () { sugBox.hidden = true; });
    }
    load().catch(function (e) { if (e && e.sessionEnded) return; note.textContent = e.message; });
    return sec;
  }
  var linkSeq = 0;
  function linkPicker(doc, reload) {
    var d = $('dms-link-d'), q = $('dms-link-q'), box = $('dms-link-results'), out = $('dms-link-list'), st = $('dms-link-status');
    var chosen = null, timer = null, seq = ++linkSeq;
    $('dms-link-kind').value = 'related';
    $('dms-link-note').value = '';
    q.value = '';
    box.hidden = true; clear(out); st.textContent = '';
    function find() {
      var text = q.value.trim(), mine = ++linkSeq;
      seq = mine;
      chosen = null;
      if (text.length < 2) { box.hidden = true; clear(out); st.textContent = ''; return; }
      st.textContent = 'Searching…';
      api('search', { q: text }).then(function (r) {
        if (seq !== mine) return;
        var rs = (r.results || []).filter(function (x) { return x.id !== doc.id; }).slice(0, 12);
        clear(out);
        box.hidden = !rs.length;
        st.textContent = rs.length ? (rs.length === 1 ? '1 file found.' : rs.length + ' files found.') : 'No files match.';
        rs.forEach(function (x, i) {
          var id = 'dms-link-r-' + i;
          var rb = el('input', { type: 'radio', name: 'dms-link-pick', id: id, value: x.id });
          rb.addEventListener('change', function () { chosen = x; });
          out.appendChild(el('div', { class: 'dms-link-opt' }, rb,
            el('label', { for: id },
              el('span', { class: 'dms-link__name', 'data-no-i18n': '', text: x.name }),
              el('span', { class: 'dms-link__meta' },
                x.doc_number ? el('span', { class: 'dms-link__num', 'data-no-i18n': '', text: x.doc_number }) : null,
                el('span', { 'data-no-i18n': '', text: x.workspace + ' · ' + x.folder_name })))));
        });
      }).catch(function (e) { if (seq === mine) st.textContent = (e && e.message) || ''; });
    }
    q.oninput = function () { clearTimeout(timer); timer = setTimeout(find, 250); };
    q.onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); find(); } };
    $('dms-link-form').onsubmit = function (e) {
      e.preventDefault();
      if (!chosen) { st.textContent = 'Choose the other file first.'; q.focus(); return; }
      var ok = $('dms-link-ok');
      ok.disabled = true;
      post('link_add', { id: doc.id, target_id: chosen.id, kind: $('dms-link-kind').value, note: $('dms-link-note').value }).then(function () {
        d.close();
        flash('Linked to "' + chosen.name + '".');
        return reload();
      }).catch(fail).then(function () { ok.disabled = false; });
    };
    openDialog(d);
    $('dms-link-kind').focus();
  }

  /* ── comments and @mentions (dms/lib/comments.php) ─────────────── */
  /** The comment text with each "@Name" of a person it mentions marked; everything is text, nothing is HTML. */
  function commentText(c) {
    var p = el('p', { class: 'dms-cmt__text', 'data-no-i18n': '' });
    var names = (c.mentions || []).map(function (m) { return '@' + m.name; });
    var s = c.body || '';
    while (s.length) {
      var at = -1, nm = '';
      names.forEach(function (n) { var k = s.toLowerCase().indexOf(n.toLowerCase()); if (k !== -1 && (at === -1 || k < at || (k === at && n.length > nm.length))) { at = k; nm = n; } });
      if (at === -1) { p.appendChild(document.createTextNode(s)); break; }
      if (at) p.appendChild(document.createTextNode(s.slice(0, at)));
      p.appendChild(el('span', { class: 'dms-mention', text: s.substr(at, nm.length) }));
      s = s.slice(at + nm.length);
    }
    return p;
  }
  function commentsSection(doc) {
    var sec = el('section', { class: 'dms-doc-sec', 'aria-labelledby': 'dms-cmt-h' }, el('h3', { id: 'dms-cmt-h', class: 'dms-sub-h', text: 'Comments' }));
    var list = el('ol', { class: 'dms-cmts', role: 'list' });
    var note = el('p', { class: 'form__note', text: 'Loading…' });
    sec.append(note, list);
    function load() {
      return api('comments', { id: doc.id }).then(function (r) {
        var cs = r.comments || [];
        clear(list);
        note.textContent = cs.length ? '' : 'No comments yet.';
        note.hidden = cs.length > 0;
        cs.forEach(function (c) {
          var head = el('p', { class: 'dms-cmt__head' },
            el('strong', { 'data-no-i18n': '', text: c.author }),
            el('time', { datetime: c.created_at, text: when(c.created_at) }),
            c.version_no ? el('span', { class: 'dms-cmt__ver', text: 'on v' + c.version_no }) : null);
          var li = el('li', { class: 'dms-cmt' + (c.deleted ? ' is-gone' : '') + (c.mine ? ' is-mine' : '') }, head);
          if (c.deleted) li.appendChild(el('p', { class: 'dms-cmt__gone', text: 'Comment removed by ' + (c.deleted.by || 'someone') + ' on ' + when(c.deleted.at) + '.' }));
          else li.appendChild(commentText(c));
          if (c.can_delete) head.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm dms-cmt__del', onclick: function () {
            confirmBox('Remove this comment?', 'It is removed for everyone. The record of who wrote it and who removed it stays.', 'Remove', true).then(function (ok) {
              if (ok) post('comment_delete', { id: doc.id, comment_id: c.id }).then(function () { flash('Comment removed.'); load(); }).catch(fail);
            });
          } }, el('span', { 'aria-hidden': 'true', text: 'Remove' }), el('span', { class: 'sr-only', text: 'Remove the comment by ' + c.author })));
          list.appendChild(li);
        });
      });
    }
    load().then(function () {
      if (state.ws && state.ws.read_only) { sec.appendChild(el('p', { class: 'form__note', text: 'This workspace is read-only, so no comments can be added.' })); return; }
      sec.appendChild(commentForm(doc, load));
    }).catch(function (e) {
      if (e && e.status === 403) { sec.remove(); return; }   // details only: no comments
      if (e && e.sessionEnded) return;
      note.textContent = e.message;
    });
    return sec;
  }
  var cmtSeq = 0;
  function commentForm(doc, reload) {
    var n = ++cmtSeq, tid = 'dms-cmt-text-' + n, lid = 'dms-cmt-sugg-' + n, hid = 'dms-cmt-hint-' + n;
    var ta = el('textarea', { id: tid, rows: 3, maxlength: 2000, 'aria-describedby': hid, role: 'combobox', 'aria-autocomplete': 'list',
      'aria-controls': lid, 'aria-expanded': 'false', 'data-no-i18n': '' });
    var sugg = el('ul', { id: lid, class: 'dms-cmt-sugg', role: 'listbox', 'aria-label': 'People you can mention', hidden: true });
    var count = el('span', { class: 'dms-cmt-count', 'aria-live': 'polite' });
    var btn = el('button', { type: 'submit', class: 'btn btn--primary btn--sm', text: 'Add comment' });
    var form = el('form', { class: 'form dms-cmt-form', novalidate: true },
      el('div', { class: 'field' },
        el('label', { for: tid, text: 'Add a comment' }),
        el('div', { class: 'dms-cmt-box' }, ta, sugg),
        el('span', { class: 'form__note', id: hid, text: 'Type @ and a name to mention someone who can open this file. They get a notification.' })),
      el('div', { class: 'btn-row' }, btn, count));
    var people = null, picked = {}, items = [], active = -1, q = null;

    function query() {   // "@" and up to two words just before the cursor
      var before = ta.value.slice(0, ta.selectionStart);
      var m = /(^|\s)@([^\s@]{0,30}(?: [^\s@]{0,30})?)$/.exec(before);
      return m ? { text: m[2], start: before.length - m[2].length - 1 } : null;
    }
    function close() { sugg.hidden = true; ta.setAttribute('aria-expanded', 'false'); ta.removeAttribute('aria-activedescendant'); items = []; active = -1; }
    function show() {
      q = query();
      if (!q) return close();
      if (people === null) {
        people = [];
        api('comment_people', { id: doc.id }).then(function (r) { people = r.people || []; show(); }).catch(function () {});
        return;
      }
      var t = q.text.toLowerCase();
      items = people.filter(function (p) {
        var nm = p.name.toLowerCase();
        return !t || nm.indexOf(t) === 0 || nm.split(' ').some(function (w) { return w.indexOf(t) === 0; }) || String(p.employee_id || '').toLowerCase().indexOf(t) === 0;
      }).slice(0, 6);
      clear(sugg);
      if (!items.length) return close();
      active = 0;
      items.forEach(function (p, i) {
        sugg.appendChild(el('li', { id: lid + '-' + i, role: 'option', class: 'dms-cmt-opt', 'aria-selected': i === 0 ? 'true' : 'false', 'data-no-i18n': '',
          onmousedown: function (e) { e.preventDefault(); pick(i); } },
          el('span', { text: p.name }), p.employee_id ? el('small', { text: p.employee_id }) : null));
      });
      sugg.hidden = false;
      ta.setAttribute('aria-expanded', 'true');
      ta.setAttribute('aria-activedescendant', lid + '-0');
    }
    function move(d) {
      if (!items.length) return;
      active = (active + d + items.length) % items.length;
      Array.prototype.forEach.call(sugg.children, function (li, i) { li.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
      ta.setAttribute('aria-activedescendant', lid + '-' + active);
    }
    function pick(i) {
      var p = items[i];
      if (!p || !q) return;
      var v = ta.value, end = q.start + 1 + q.text.length, ins = '@' + p.name + ' ';
      ta.value = v.slice(0, q.start) + ins + v.slice(end);
      var c = q.start + ins.length;
      ta.setSelectionRange(c, c);
      picked[p.name] = p.id;
      close();
      ta.focus();
      upd();
    }
    function upd() { var l = ta.value.length; count.textContent = l > 1800 ? (2000 - l) + ' characters left' : ''; }
    ta.addEventListener('input', function () { show(); upd(); });
    ta.addEventListener('blur', function () { setTimeout(close, 150); });
    ta.addEventListener('keydown', function (e) {
      if (sugg.hidden) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); }
        return;
      }
      if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
      else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(active); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var text = ta.value.trim();
      if (!text) { flash('Write a comment first.', true); ta.focus(); return; }
      var ids = Object.keys(picked).filter(function (nm) { return text.toLowerCase().indexOf('@' + nm.toLowerCase()) !== -1; }).map(function (nm) { return picked[nm]; });
      btn.disabled = true;
      post('comment_add', { id: doc.id, body: text, mentions: ids }).then(function (r) {
        ta.value = ''; picked = {}; upd();
        var msg = 'Comment added.';
        if (r.notified) msg += r.notified === 1 ? ' 1 person was notified.' : ' ' + r.notified + ' people were notified.';
        if (r.dropped) msg += ' ' + (r.dropped === 1 ? '1 mention was' : r.dropped + ' mentions were') + ' not sent: only people who can open this file can be mentioned.';
        flash(msg);
        return reload();
      }).catch(fail).then(function () { btn.disabled = false; });
    });
    return form;
  }

  /* ── notifications ─────────────────────────────────────────────── */
  function setUnread(n) {
    var b = $('dms-unread');
    b.hidden = !n;
    // a generic span cannot carry aria-label: say "unread" with screen-reader-only text instead
    clear(b);
    if (n) b.append(String(n), el('span', { class: 'sr-only', text: ' unread' }));
  }
  function loadNotifCount() {
    api('notifications').then(function (r) {
      setUnread((r.notifications || []).filter(function (n) { return String(n.is_read) === '0'; }).length);
    }).catch(function () {});
  }
  function loadNotifs() {
    var out = clear($('dms-notifs'));
    out.appendChild(el('p', { class: 'form__note', text: 'Loading…' }));
    api('notifications').then(function (r) {
      clear(out);
      var list = r.notifications || [];
      var unread = list.filter(function (n) { return String(n.is_read) === '0'; }).length;
      setUnread(unread);
      $('dms-notif-read').disabled = !unread;
      if (!list.length) { out.appendChild(el('p', { class: 'dms-empty', text: 'You have no notifications.' })); return; }
      var ul = el('ul', { class: 'dms-notifs', role: 'list' });
      list.forEach(function (n) {
        var isNew = String(n.is_read) === '0';
        ul.appendChild(el('li', { class: 'dms-notif' + (isNew ? ' is-new' : '') + (n.kind === 'security_alert' || n.kind === 'break_glass' ? ' dms-notif--alert' : '') },
          isNew ? el('span', { class: 'dms-chip dms-chip--ok', text: 'New' }) : null,
          el('p', { text: n.message }),
          el('time', { datetime: String(n.created_at).replace(' ', 'T'), text: when(n.created_at) }),
          n.document_id && n.workspace_id ? el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Open file',
            onclick: function () { go({ ws: n.workspace_id, f: n.folder_id, v: 'files', d: n.document_id }); } }) : null));
      });
      out.appendChild(ul);
    }).catch(function (e) { clear(out); fail(e); });
  }
  $('dms-notif-read').addEventListener('click', function () {
    post('notif_read').then(function () { flash('All notifications marked as read.'); loadNotifs(); }).catch(fail);
  });

  /* ── extension point: assets/dms-review.js (review and approval) uses these through window.DMS ── */
  window.DMS = {
    el: el, clear: clear, icon: icon, has: has, when: when, flash: flash, fail: fail, ApiError: ApiError,
    sessionEnded: sessionEnded, defaultError: defaultError, csrf: CSRF, openDialog: openDialog, confirmBox: confirmBox,
    promptBox: promptBox, openDoc: openDoc, refreshDoc: refreshDoc, loadList: loadList, go: go, isDA: isDA,
    state: function () { return state; }
  };

  /* ── start ─────────────────────────────────────────────────────── */
  loadWorkspaces();
})();
