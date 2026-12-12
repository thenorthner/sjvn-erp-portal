/* DMS audit log screen (dms_audit.php).
   Talks only to dms_admin_api.php: ?action=audit (one page of 100 rows), audit_export (CSV link), audit_verify.
   Every value from the server is written with textContent, never innerHTML. */
(function () {
  'use strict';

  var API = 'dms_admin_api.php';
  var FILTERS = ['user', 'act', 'result', 'from', 'to', 'object_id'];

  var cfgEl = document.getElementById('aud-config');
  if (!cfgEl) return;
  var cfg = {};
  try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { cfg = {}; }
  var pageSize = cfg.pageSize || 100;

  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';

  var flashEl  = document.getElementById('flash');
  var form     = document.getElementById('aud-filter');
  var actSel   = document.getElementById('f-act');
  var tbody    = document.getElementById('aud-rows');
  var countEl  = document.getElementById('aud-count');
  var prevBtn  = document.getElementById('aud-prev');
  var nextBtn  = document.getElementById('aud-next');
  var exportA  = document.getElementById('aud-export');
  var rowsH    = document.getElementById('rows-h');
  var vBtn     = document.getElementById('aud-verify-btn');
  var vOut     = document.getElementById('aud-verify-out');

  var page = 1;
  var busy = false;

  function flash(msg, ok) {
    if (!flashEl) return;
    flashEl.textContent = msg || '';
    flashEl.classList.toggle('flash--err', !!msg && !ok);
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function apiGet(params) {
    var qs = new URLSearchParams(params).toString();
    return fetch(API + '?' + qs, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf }
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        return { status: res.status, ok: res.ok, data: data || {} };
      });
    });
  }

  function explain(r) {
    if (r.status === 401) return 'Your session has ended. Sign in again to continue.';
    if (r.status === 404) return 'You are not authorised to see the audit log. Ask the IT department if your work needs the Auditor role.';
    if (r.data && typeof r.data.error === 'string') return r.data.error;
    return 'The server could not answer. Try again in a moment.';
  }

  /* ---------- filters ---------- */
  function readFilters() {
    var f = {};
    if (!form) return f;
    FILTERS.forEach(function (k) {
      var input = form.elements[k];
      var v = input ? String(input.value || '').trim() : '';
      if (v !== '') f[k] = v;
    });
    return f;
  }

  function filtersFromUrl() {
    var sp = new URLSearchParams(window.location.search);
    var p = parseInt(sp.get('page') || '1', 10);
    page = p > 0 ? p : 1;
  }

  function syncUrl(f) {
    var sp = new URLSearchParams(f);
    if (page > 1) sp.set('page', String(page));
    var qs = sp.toString();
    try { history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : '')); } catch (e) {}
  }

  function updateExport(f) {
    if (!exportA) return;
    var sp = new URLSearchParams({ action: 'audit_export' });
    Object.keys(f).forEach(function (k) { sp.set(k, f[k]); });
    exportA.setAttribute('href', API + '?' + sp.toString());
  }

  function fillActions(actions) {
    if (!actSel || !Array.isArray(actions)) return;
    var current = actSel.value || actSel.getAttribute('data-initial') || '';
    while (actSel.options.length > 1) actSel.remove(1);
    var seen = false;
    actions.forEach(function (a) {
      if (typeof a !== 'string') return;
      var o = el('option', '', a);
      o.value = a;
      if (a === current) { o.selected = true; seen = true; }
      actSel.appendChild(o);
    });
    if (current !== '' && !seen) {
      var keep = el('option', '', current);
      keep.value = current; keep.selected = true;
      actSel.appendChild(keep);
    }
  }

  /* ---------- table ---------- */
  /* The API sends UTC times as ISO-8601 with a Z suffix. They are shown in India time (IST), the zone the date
     filters use, whatever the zone of the reader's computer. The CSV keeps the UTC time with microseconds. */
  var IST_FMT = null;
  try {
    IST_FMT = new Intl.DateTimeFormat('en-IN', {
      timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', year: 'numeric',
      hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false
    });
  } catch (e) { IST_FMT = null; }

  function parseUtc(ts) {
    if (typeof ts !== 'string' || ts === '') return null;
    var iso = /Z$|[+-]\d{2}:?\d{2}$/.test(ts) ? ts : ts.replace(' ', 'T') + 'Z';   // no zone given: it is UTC
    var d = new Date(iso);
    return isNaN(d.getTime()) ? null : d;
  }

  function fmtTime(ts) {
    var d = parseUtc(ts);
    if (!d) return typeof ts === 'string' ? ts : '';
    if (IST_FMT) return IST_FMT.format(d) + ' IST';
    // fallback without Intl time zones: shift UTC by +05:30 by hand
    var s = new Date(d.getTime() + 330 * 60000).toISOString();
    return s.slice(0, 10) + ' ' + s.slice(11, 19) + ' IST';
  }

  function cell(cls) { return el('td', cls || ''); }

  function stacked(td, main, sub) {
    if (main !== null && main !== undefined && main !== '') td.appendChild(el('span', '', main));
    if (sub !== null && sub !== undefined && sub !== '') td.appendChild(el('small', '', sub));
    if (!td.firstChild) td.textContent = '—';
  }

  function renderRows(rows) {
    tbody.textContent = '';
    if (!rows.length) {
      var tr = el('tr');
      var td = el('td', 'aud-empty', page > 1 ? 'No older entries match these filters.' : 'No entries match these filters.');
      td.colSpan = 9;
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }
    rows.forEach(function (r) {
      var tr = el('tr');
      var action = String(r.action || '');
      var isBg = /^BREAK_GLASS/.test(action);
      var result = String(r.result || '');
      if (result === 'denied') tr.classList.add('is-denied');
      if (result === 'error') tr.classList.add('is-error');
      if (isBg) tr.classList.add('is-bg');

      var t = cell('aud-time');
      var time = el('time', '', fmtTime(r.ts));
      var utc = parseUtc(r.ts);
      if (utc) {
        time.setAttribute('datetime', utc.toISOString());
        time.title = 'UTC ' + utc.toISOString().replace('T', ' ').replace('Z', '');
      }
      t.appendChild(time);
      t.appendChild(el('small', '', 'Entry #' + r.id));
      tr.appendChild(t);

      var who = cell();
      if (r.user_id === null || r.user_id === undefined) stacked(who, 'System or not signed in', null);
      else stacked(who, r.name || ('User #' + r.user_id), r.employee_id ? 'Employee ID ' + r.employee_id : 'User #' + r.user_id);
      tr.appendChild(who);

      var role = cell();
      stacked(role, r.user_role ? String(r.user_role).replace(/_/g, ' ') : '', null);
      tr.appendChild(role);

      var act = cell();
      var actSpan = el('span', 'aud-act' + (isBg ? ' aud-act--bg' : ''), action);
      act.appendChild(actSpan);
      if (isBg) act.appendChild(el('small', '', 'Break-glass'));
      tr.appendChild(act);

      var obj = cell('aud-obj');
      stacked(obj, r.object_type || '', r.object_id || '');
      tr.appendChild(obj);

      var ws = cell();
      stacked(ws, r.workspace || (r.workspace_id ? 'Workspace ' + r.workspace_id : ''), null);
      tr.appendChild(ws);

      var ip = cell('aud-ip');
      stacked(ip, r.ip || '', null);
      if (r.user_agent) ip.title = String(r.user_agent);
      tr.appendChild(ip);

      var res = cell();
      var label = result === 'success' ? 'Success' : result === 'denied' ? 'Denied' : result === 'error' ? 'Error' : result;
      res.appendChild(el('span', 'aud-res aud-res--' + (/^(success|denied|error)$/.test(result) ? result : 'other'), label));
      tr.appendChild(res);

      var det = cell('aud-detail');
      stacked(det, r.detail || '', null);
      tr.appendChild(det);

      tbody.appendChild(tr);
    });
  }

  function loading(msg) {
    tbody.textContent = '';
    var tr = el('tr');
    var td = el('td', 'aud-empty', msg);
    td.colSpan = 9;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }

  function load(focusTable) {
    if (busy || !tbody) return;
    busy = true;
    var f = readFilters();
    updateExport(f);
    syncUrl(f);
    loading('Loading the log…');
    prevBtn.disabled = true; nextBtn.disabled = true;
    var params = Object.assign({ action: 'audit', page: String(page) }, f);
    apiGet(params).then(function (r) {
      busy = false;
      if (!r.ok) {
        loading(explain(r));
        countEl.textContent = '';
        flash(explain(r), false);
        if (r.status === 404 && exportA) exportA.hidden = true;
        return;
      }
      flash('');
      var rows = Array.isArray(r.data.rows) ? r.data.rows : [];
      fillActions(r.data.actions);
      renderRows(rows);
      var first = (page - 1) * pageSize + 1;
      countEl.textContent = rows.length
        ? 'Showing entries ' + first + ' to ' + (first + rows.length - 1) + ' (page ' + page + ').'
        : 'No entries on this page.';
      prevBtn.disabled = page <= 1;
      nextBtn.disabled = rows.length < pageSize;
      if (focusTable && rowsH) rowsH.focus({ preventScroll: false });
    }).catch(function () {
      busy = false;
      loading('Not loaded: the connection failed. Try again.');
      flash('Not loaded: the connection failed. Try again.', false);
    });
  }

  /* ---------- integrity check ---------- */
  function verify() {
    if (!vBtn) return;
    vBtn.disabled = true;
    vOut.className = 'aud-verify';
    vOut.textContent = 'Checking every row of the log. This can take a moment…';
    apiGet({ action: 'audit_verify' }).then(function (r) {
      vBtn.disabled = false;
      if (!r.ok) { vOut.className = 'aud-verify aud-verify--bad'; vOut.textContent = explain(r); return; }
      var d = r.data;
      var n = Number(d.checked) || 0;
      if (d.ok === true) {
        vOut.className = 'aud-verify aud-verify--ok';
        vOut.textContent = '';
        var first = document.createElement('span');
        first.textContent = 'Intact: all ' + n + (n === 1 ? ' row checks' : ' rows check') + ' out. The log has not been changed.';
        vOut.appendChild(first);
        var an = d.anchor || {};
        if (an.state === 'mismatch') {
          vOut.className = 'aud-verify aud-verify--bad';
          vOut.textContent = 'The rows check out, but the log does not match the head saved outside the database. Rows may have been removed from the end or the log rebuilt. Report this to the IT security team.';
        } else {
          var s = document.createElement('span');
          s.textContent = an.state === 'ok'
            ? 'It also matches the head saved outside the database on ' + new Date(an.at).toLocaleString('en-IN') + '.'
            : 'No head has been saved outside the database yet, so rows removed from the end would not show. Ask IT to schedule the daily check.';
          vOut.appendChild(document.createTextNode(' '));
          vOut.appendChild(s);
        }
      } else {
        vOut.className = 'aud-verify aud-verify--bad';
        if (d.missing_key) {
          vOut.textContent = 'Cannot be checked from entry #' + d.broken_at + ' on: it is signed by key ' + d.missing_key + ', which is not on this server. Ask IT to restore the key from the key backup.';
          return;
        }
        vOut.textContent = 'Broken at row ' + n + ' (entry #' + d.broken_at + '). This entry, or one removed just before it, was changed outside the system. Report this to the IT security team.';
      }
    }).catch(function () {
      vBtn.disabled = false;
      vOut.className = 'aud-verify aud-verify--bad';
      vOut.textContent = 'Not checked: the connection failed. Try again.';
    });
  }

  /* ---------- wiring ---------- */
  if (vBtn) vBtn.addEventListener('click', verify);

  if (cfg.canRead && form && tbody) {
    form.addEventListener('submit', function (e) {
      if (e.defaultPrevented) return;      // system.js found a field to fix
      e.preventDefault();
      page = 1;
      load(true);
    });
    form.addEventListener('reset', function () {
      if (actSel) actSel.setAttribute('data-initial', '');
      setTimeout(function () {
        FILTERS.forEach(function (k) { var i = form.elements[k]; if (i) i.value = ''; });
        page = 1;
        load(false);
      }, 0);
    });
    prevBtn.addEventListener('click', function () { if (page > 1) { page--; load(true); } });
    nextBtn.addEventListener('click', function () { page++; load(true); });

    filtersFromUrl();
    load(false);
  }
})();
