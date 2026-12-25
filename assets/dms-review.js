/* Review and approval workflow in the document browser (dms.php), and the Print button of the approval record.
   Talks to dms_review_api.php, which checks every rule on the server (dms/lib/review.php); what this script shows
   or hides is for convenience only. It plugs into assets/dms.js through window.DMS and three events:
     dms:doc  (document details opened)  → the "Review and approval" section
     dms:list (a folder page was drawn)   → review chips on the file rows
     dms:view (the Reviews view opened)   → waiting for me / sent by me / decided by me
   All DOM is built with createElement / textContent, never from server HTML. */
(function () {
  'use strict';

  document.addEventListener('click', function (e) {
    var p = e.target.closest && e.target.closest('[data-print]');
    if (p) { e.preventDefault(); window.print(); }
  });

  var D = window.DMS;
  if (!D || !document.querySelector('[data-dms]')) return;
  var el = D.el, clear = D.clear, icon = D.icon, has = D.has, when = D.when, flash = D.flash, fail = D.fail;
  var API = 'dms_review_api.php';
  function $(id) { return document.getElementById(id); }

  var STATUS = { in_review: 'In review', approved: 'Approved', rejected: 'Rejected', returned: 'Returned for changes', withdrawn: 'Withdrawn', outdated: 'Outdated' };
  var TONE = { in_review: 'wait', approved: 'ok', rejected: 'bad', returned: 'warn', withdrawn: 'muted', outdated: 'muted' };
  var STEP = { waiting: 'Not their turn yet', pending: 'Waiting for decision', approved: 'Approved', rejected: 'Rejected', returned: 'Returned for changes', skipped: 'Did not act' };
  var STEP_IC = { approved: 'check', rejected: 'xc', returned: 'undo' };
  var ROLE = { dept_admin: 'Dept Admin', contributor: 'Contributor', viewer: 'Viewer' };

  /* ── API (same contract as dms.js: 401 → session ended, errors → ApiError with the server's message) ── */
  function api(action, params, body) {
    if (D.state().ended) return Promise.reject({ sessionEnded: true });
    var q = 'action=' + encodeURIComponent(action);
    if (params) Object.keys(params).forEach(function (k) {
      if (params[k] !== undefined && params[k] !== null && params[k] !== '') q += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
    });
    var opts = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CSRF-Token'] = D.csrf;
      opts.body = JSON.stringify(body);
    }
    return fetch(API + '?' + q, opts).then(function (res) {
      if (res.status === 401) { D.sessionEnded(); throw { sessionEnded: true }; }
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) throw new D.ApiError(data.error || D.defaultError(res.status), res.status, data);
        return data;
      });
    }, function () { throw new D.ApiError('The server could not be reached. Check your connection and try again.', 0); });
  }
  function post(action, body) { return api(action, null, body); }

  function chip(status, text) {
    return el('span', { class: 'dms-chip dms-rv-chip dms-rv-chip--' + (TONE[status] || 'muted') }, el('span', { class: 'dms-rv-dot', 'aria-hidden': 'true' }), text || STATUS[status] || status);
  }
  function day(iso) {
    if (!iso) return '';
    var d = new Date(iso.length === 10 ? iso + 'T00:00:00' : iso);
    return isNaN(d) ? iso : d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
  }
  function todayLocal() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function showErr(p, msg) { p.textContent = msg; p.hidden = !msg; }
  function openDocAt(ref) { D.go({ ws: ref.workspace_id, f: ref.folder_id, d: ref.id }); }

  /* ── nav count ──────────────────────────────────────────────────── */
  function setCount(n, late) {
    var b = $('dms-rv-count');
    if (!b) return;
    b.hidden = !n;
    clear(b);
    b.classList.toggle('dms-count--late', !!late);
    if (n) b.append(String(n), el('span', { class: 'sr-only', text: late ? ' waiting, ' + late + ' overdue' : ' waiting for you' }));
  }
  function refreshCount() { api('summary').then(function (r) { setCount(r.waiting, r.overdue); }).catch(function () {}); }
  refreshCount();
  // not counted as use of the DMS (partials/session.php): an open page nobody touches is still signed out
  setInterval(function () { if (!document.hidden) refreshCount(); }, 120000);

  /* ── chips on the file rows ─────────────────────────────────────── */
  document.addEventListener('dms:list', function (e) {
    var ids = (e.detail && e.detail.ids) || [];
    if (!ids.length) return;
    api('states', { ids: ids.join(',') }).then(function (r) {
      var states = r.states || {};
      Object.keys(states).forEach(function (id) {
        var row = document.querySelector('#dms-list-body tr[data-doc="' + id + '"] .dms-chips');
        if (!row) return;
        row.querySelectorAll('.dms-rv-chip').forEach(function (c) { c.remove(); });
        var s = states[id], c = null;
        if (s.status === 'in_review') c = !s.applies ? chip('outdated', 'Review outdated') : (s.mine ? chip('in_review', 'Waiting for your review') : chip('in_review'));
        else if (s.status === 'approved') c = s.applies ? chip('approved', 'Approved') : chip('withdrawn', 'Approved: earlier version');
        else if (s.status === 'rejected' || s.status === 'returned') c = s.applies ? chip(s.status) : null;
        if (c) row.appendChild(c);
      });
    }).catch(function () {});
  });

  /* ── the "Review and approval" section of the document details ─── */
  var current = null;   // { doc, data }
  document.addEventListener('dms:doc', function (e) {
    var doc = e.detail.doc, slot = $('dms-doc-review');
    if (!slot) return;
    clear(slot);
    api('doc', { id: doc.id }).then(function (data) {
      if (!$('dms-doc').open || !D.state().openDoc || D.state().openDoc.id !== doc.id) return;
      current = { doc: doc, data: data };
      renderPanel(slot, doc, data);
    }).catch(function (ex) { if (!(ex && ex.sessionEnded) && ex.status !== 404) slot.appendChild(el('p', { class: 'form__note', text: 'The review status could not be loaded.' })); });
  });

  function renderPanel(slot, doc, data) {
    clear(slot);
    var r = data.review;
    var sec = el('section', { class: 'dms-doc-sec dms-rv', 'aria-labelledby': 'dms-rv-h' },
      el('div', { class: 'dms-row-between' },
        el('h3', { id: 'dms-rv-h', class: 'dms-sub-h', text: 'Review and approval' }),
        data.can_start ? el('button', { type: 'button', class: 'btn btn--sm ' + (r && r.status === 'in_review' ? 'btn--secondary' : 'btn--primary'), onclick: function () { openStart(doc, data); } },
          icon('send'), 'Send for review') : null));

    if (!r) {
      sec.appendChild(el('p', { class: 'form__note', text: 'This file has not been sent for review.' }));
      slot.appendChild(sec);
      return;
    }

    // status line
    var line = el('div', { class: 'dms-rv-status' }, chip(r.stale ? 'outdated' : r.status, r.stale ? 'Review outdated' : r.label));
    var bits = [];
    if (r.status === 'in_review' && !r.stale) {
      bits.push(r.progress.approved + ' of ' + r.progress.total + ' approved');
      if (r.waiting_on.length) bits.push('waiting for ' + r.waiting_on.join(', '));
    } else if (r.closed_at) {
      bits.push(STATUS[r.status] + ' on ' + when(r.closed_at));
    }
    line.appendChild(el('span', { class: 'dms-rv-status__text', text: bits.join(' · ') }));
    if (r.overdue && !r.stale) line.appendChild(el('span', { class: 'dms-chip dms-chip--bad', text: 'Overdue' }));
    sec.appendChild(line);

    if (r.stale) sec.appendChild(el('p', { class: 'dms-notice dms-notice--warn', text: 'A new version was uploaded after this review started, so no decision can be recorded on it. Send the new version for review.' }));
    else if (r.status === 'approved' && !r.applies_to_current) sec.appendChild(el('p', { class: 'dms-notice dms-notice--warn', text: 'This approval is for version ' + r.version_no + '. The current version has not been approved.' }));

    var meta = 'Version ' + r.version_no + ' sent by ' + r.initiator.name + ' on ' + when(r.created_at) + ' · ' + (r.mode === 'sequential' ? 'one after another' : 'all at once');
    sec.appendChild(el('p', { class: 'form__note dms-rv-meta', text: meta + (r.due_on ? ' · due by ' + day(r.due_on) : '') }));
    if (r.note) sec.appendChild(el('blockquote', { class: 'dms-rv-note' }, el('span', { class: 'sr-only', text: 'Message from the sender: ' }), el('span', { lang: 'en', text: r.note })));
    if (r.status === 'withdrawn' && r.closed_note) sec.appendChild(el('p', { class: 'form__note', text: 'Withdrawn: ' + r.closed_note }));

    // steps
    var ol = el('ol', { class: 'dms-rv-steps', 'aria-label': 'Reviewers' + (r.mode === 'sequential' ? ', in order' : '') });
    r.steps.forEach(function (s) {
      var ic = STEP_IC[s.state] ? icon(STEP_IC[s.state]) : null;
      var li = el('li', { class: 'dms-rv-step dms-rv-step--' + s.state + (s.is_me ? ' is-me' : '') },
        el('span', { class: 'dms-rv-step__mark', 'aria-hidden': 'true' }, ic || String(s.seq)),
        el('div', { class: 'dms-rv-step__body' },
          el('p', { class: 'dms-rv-step__who' },
            el('b', { lang: 'en', text: s.name }), s.employee_id ? el('span', { class: 'dms-rv-emp', lang: 'en', text: s.employee_id }) : null,
            s.is_me ? el('span', { class: 'dms-chip', text: 'You' }) : null),
          el('p', { class: 'dms-rv-step__state' }, el('span', { text: STEP[s.state] || s.state }),
            s.acted_at ? el('time', { datetime: s.acted_at, text: when(s.acted_at) }) : null),
          s.remark ? el('p', { class: 'dms-rv-step__remark', lang: 'en', text: s.remark }) : null,
          s.reassigned ? el('p', { class: 'dms-rv-step__re', lang: 'en', text: s.reassigned }) : null));
      ol.appendChild(li);
    });
    sec.appendChild(ol);

    // actions
    var acts = el('div', { class: 'btn-row dms-rv-acts' });
    if (r.me.can_decide) {
      acts.appendChild(el('button', { type: 'button', class: 'btn btn--primary btn--sm', onclick: function () { openAct(doc, r, 'approve'); } }, icon('check'), 'Approve'));
      acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', onclick: function () { openAct(doc, r, 'return'); } }, icon('undo'), 'Return for changes'));
      acts.appendChild(el('button', { type: 'button', class: 'btn btn--danger btn--sm', onclick: function () { openAct(doc, r, 'reject'); } }, icon('xc'), 'Reject'));
    }
    if (r.me.can_manage && !r.stale) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Change a reviewer', onclick: function () { openReassign(doc, r); } }));
    if (r.me.can_manage) acts.appendChild(el('button', { type: 'button', class: 'btn btn--secondary btn--sm', text: 'Withdraw review', onclick: function () { withdraw(doc, r); } }));
    acts.appendChild(el('a', { class: 'btn btn--secondary btn--sm', href: r.record_url, target: '_blank', rel: 'noopener' }, icon('record'), 'Approval record'));
    sec.appendChild(acts);
    if (r.me.step_state === 'waiting') sec.appendChild(el('p', { class: 'form__note', text: 'You will be asked to decide when the reviewers before you have approved.' }));
    if (r.status === 'in_review' && !r.stale && has(doc.perms, 'NEW_VERSION')) sec.appendChild(el('p', { class: 'form__note', text: 'Uploading a new version closes this review as outdated: decisions apply to the version that was sent.' }));
    if (r.sealed === false) sec.appendChild(el('p', { class: 'dms-notice dms-notice--warn', text: 'This record does not match its seal: it was changed after the review closed. Tell IT.' }));

    // earlier reviews
    if (data.history && data.history.length) {
      var det = el('details', { class: 'dms-rv-history' }, el('summary', { text: 'Earlier reviews (' + data.history.length + ')' }));
      var ul = el('ul', { role: 'list' });
      data.history.forEach(function (h) {
        ul.appendChild(el('li', null, chip(h.status, h.label),
          el('span', { text: ' Version ' + h.version_no + ' · sent by ' + h.initiator + ' on ' + when(h.created_at) + ' ' }),
          el('a', { href: h.record_url, target: '_blank', rel: 'noopener', text: 'Record' })));
      });
      det.appendChild(ul);
      sec.appendChild(det);
    }
    slot.appendChild(sec);
  }

  function afterChange(msg) {
    flash(msg);
    D.refreshDoc();
    if (D.state().view === 'files') D.loadList();
    if (D.state().view === 'reviews') loadTasks();
    refreshCount();
  }

  /* ── send for review ────────────────────────────────────────────── */
  var pick = { doc: null, cands: [], chosen: [] };
  function openStart(doc) {
    var d = $('dms-rv-start');
    pick = { doc: doc, cands: [], chosen: [] };
    $('dms-rv-start-file').textContent = 'File: ' + doc.name;
    $('dms-rv-find').value = '';
    $('dms-rv-note').value = '';
    $('dms-rv-due').value = '';
    $('dms-rv-due').min = todayLocal();
    $('dms-rv-start-form').elements.mode.value = 'sequential';
    showErr($('dms-rv-start-err'), '');
    clear($('dms-rv-cands')).appendChild(el('li', { class: 'form__note', text: 'Loading members…' }));
    renderChosen();
    D.openDialog(d);
    $('dms-rv-find').focus();
    api('candidates', { id: doc.id }).then(function (r) {
      pick.cands = r.candidates || [];
      pick.max = r.max || 10;
      $('dms-rv-cands-note').textContent = r.left_out ? r.left_out + (r.left_out === 1 ? ' member cannot' : ' members cannot') + ' review this file (the owner, or no access to it).' : '';
      renderCands();
    }).catch(function (ex) { clear($('dms-rv-cands')); showErr($('dms-rv-start-err'), ex.message || 'The members could not be loaded.'); });
  }
  function renderCands() {
    var ul = clear($('dms-rv-cands')), f = $('dms-rv-find').value.trim().toLowerCase();
    var list = pick.cands.filter(function (c) {
      return pick.chosen.indexOf(c.id) === -1 && (!f || (c.name + ' ' + (c.employee_id || '') + ' ' + (c.department || '')).toLowerCase().indexOf(f) !== -1);
    });
    if (!pick.cands.length) { ul.appendChild(el('li', { class: 'form__note', text: 'Nobody else in this workspace can review this file.' })); return; }
    if (!list.length) { ul.appendChild(el('li', { class: 'form__note', text: f ? 'No member matches "' + f + '".' : 'Everyone who can review it has been added.' })); return; }
    list.slice(0, 50).forEach(function (c) {
      ul.appendChild(el('li', null, el('button', { type: 'button', class: 'dms-rv-cand', onclick: function () { addChosen(c.id); } },
        el('span', { class: 'dms-rv-cand__who' }, el('b', { lang: 'en', text: c.name }), el('small', { lang: 'en', text: [c.employee_id, c.department].filter(Boolean).join(' · ') })),
        el('span', { class: 'dms-rv-cand__role', text: ROLE[c.role] || c.role }),
        el('span', { class: 'dms-rv-cand__add' }, el('span', { 'aria-hidden': 'true', text: '+' }), el('span', { class: 'sr-only', text: 'Add ' + c.name + ' as reviewer' })))));
    });
  }
  function addChosen(id) {
    if (pick.chosen.length >= (pick.max || 10)) { showErr($('dms-rv-start-err'), 'Choose at most ' + (pick.max || 10) + ' reviewers.'); return; }
    pick.chosen.push(id);
    $('dms-rv-find').value = '';
    showErr($('dms-rv-start-err'), '');
    renderChosen(); renderCands();
    $('dms-rv-find').focus();
  }
  function renderChosen() {
    var ol = clear($('dms-rv-chosen'));
    var n = pick.chosen.length;
    $('dms-rv-chosen-empty').hidden = n > 0;
    $('dms-rv-chosen-n').textContent = n ? String(n) : '';
    var seq = $('dms-rv-start-form').elements.mode.value === 'sequential';
    pick.chosen.forEach(function (id, i) {
      var c = pick.cands.filter(function (x) { return x.id === id; })[0];
      if (!c) return;
      var mv = function (delta) { var j = i + delta; pick.chosen[i] = pick.chosen[j]; pick.chosen[j] = id; renderChosen(); var b = ol.children[j] && ol.children[j].querySelector(delta < 0 ? '[data-up]' : '[data-down]'); if (b && !b.disabled) b.focus(); };
      ol.appendChild(el('li', { class: 'dms-rv-pickrow' },
        el('span', { class: 'dms-rv-pickrow__n', 'aria-hidden': 'true', text: seq ? String(i + 1) : '•' }),
        el('span', { class: 'dms-rv-pickrow__who' }, el('b', { lang: 'en', text: c.name }), el('small', { lang: 'en', text: c.employee_id || '' })),
        seq ? el('button', { type: 'button', class: 'gov-iconbtn dms-rv-ib', 'data-up': '', disabled: i === 0, onclick: function () { mv(-1); } }, icon('up'), el('span', { class: 'sr-only', text: 'Move ' + c.name + ' up' })) : null,
        seq ? el('button', { type: 'button', class: 'gov-iconbtn dms-rv-ib', 'data-down': '', disabled: i === n - 1, onclick: function () { mv(1); } }, icon('down'), el('span', { class: 'sr-only', text: 'Move ' + c.name + ' down' })) : null,
        el('button', { type: 'button', class: 'gov-iconbtn dms-rv-ib', onclick: function () { pick.chosen.splice(i, 1); renderChosen(); renderCands(); } }, icon('x'), el('span', { class: 'sr-only', text: 'Remove ' + c.name }))));
    });
  }
  $('dms-rv-find').addEventListener('input', renderCands);
  $('dms-rv-find').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); var b = $('dms-rv-cands').querySelector('.dms-rv-cand'); if (b) b.click(); }
  });
  Array.prototype.forEach.call($('dms-rv-start-form').elements.mode, function (r) { r.addEventListener('change', renderChosen); });
  $('dms-rv-start-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var err = $('dms-rv-start-err');
    if (!pick.chosen.length) { showErr(err, 'Add at least one reviewer.'); $('dms-rv-find').focus(); return; }
    // a date that does not exist (31/02) reads as empty: the review would start without a due date
    if ($('dms-rv-due').validity.badInput) { showErr(err, 'This date does not exist. Correct it or leave it empty.'); $('dms-rv-due').focus(); return; }
    var due = $('dms-rv-due').value;
    if (due && due < todayLocal()) { showErr(err, 'The due date cannot be in the past.'); $('dms-rv-due').focus(); return; }
    var btn = $('dms-rv-start-ok');
    btn.disabled = true;
    var n = pick.chosen.length;
    post('start', { id: pick.doc.id, reviewers: pick.chosen, mode: $('dms-rv-start-form').elements.mode.value, due_on: due, note: $('dms-rv-note').value })
      .then(function () { $('dms-rv-start').close(); afterChange(n === 1 ? 'Sent for review to 1 person.' : 'Sent for review to ' + n + ' people.'); })
      .catch(function (ex) { if (!(ex && ex.sessionEnded)) showErr(err, ex.message); })
      .then(function () { btn.disabled = false; });
  });

  /* ── approve / return / reject ──────────────────────────────────── */
  var act = null;
  var ACT = {
    approve: { h: 'Approve', ok: 'Approve', cls: 'btn--primary', label: 'Remark (optional)', hint: 'Anything the sender or the next reviewer should know.', min: 0,
               text: function (doc, r) { return 'You are approving version ' + r.version_no + ' of "' + doc.name + '". Your name, the time and the file’s content fingerprint go on the approval record.'; } },
    'return': { h: 'Return for changes', ok: 'Return for changes', cls: 'btn--primary', label: 'What needs to change', hint: 'Required, at least 10 characters. The review closes and the sender is told.', min: 10,
               text: function (doc) { return 'The review of "' + doc.name + '" closes, and it goes back to the sender to revise and send again.'; } },
    reject: { h: 'Reject', ok: 'Reject', cls: 'btn--danger', label: 'Why you reject it', hint: 'Required, at least 10 characters. The review closes and the sender is told.', min: 10,
              text: function (doc) { return 'You are rejecting "' + doc.name + '". The review closes for every reviewer.'; } }
  };
  function openAct(doc, r, kind) {
    var a = ACT[kind];
    act = { doc: doc, r: r, kind: kind };
    $('dms-rv-act-h').textContent = a.h;
    $('dms-rv-act-text').textContent = a.text(doc, r);
    $('dms-rv-remark-label').textContent = a.label;
    $('dms-rv-remark-hint').textContent = a.hint;
    $('dms-rv-remark').value = '';
    $('dms-rv-remark').required = a.min > 0;
    $('dms-rv-remark').removeAttribute('aria-invalid');
    var ok = $('dms-rv-act-ok');
    ok.textContent = a.ok;
    ok.className = 'btn ' + a.cls;
    showErr($('dms-rv-act-err'), '');
    D.openDialog($('dms-rv-act'));
    $('dms-rv-remark').focus();
  }
  $('dms-rv-act-form').addEventListener('submit', function (e) {
    e.preventDefault();
    if (!act) return;
    var a = ACT[act.kind], remark = $('dms-rv-remark').value.trim(), err = $('dms-rv-act-err');
    if (remark.length < a.min) { showErr(err, a.hint); $('dms-rv-remark').setAttribute('aria-invalid', 'true'); $('dms-rv-remark').focus(); return; }
    var ok = $('dms-rv-act-ok');
    ok.disabled = true;
    post('decide', { id: act.r.id, decision: act.kind, remark: remark }).then(function (res) {
      $('dms-rv-act').close();
      var m = {
        approved: 'Approved. Every reviewer has approved: the review is complete.',
        rejected: 'Rejected. The sender has been told.',
        returned: 'Returned to the sender for changes.'
      }[res.status];
      if (!m) m = act.r.mode === 'sequential' ? 'You approved it. It now goes to the next reviewer.' : 'You approved it. Waiting for the other reviewers.';
      afterChange(m);
    }).catch(function (ex) {
      if (ex && ex.sessionEnded) return;
      showErr(err, ex.message);
      if (ex.data && ex.data.outdated) { D.refreshDoc(); refreshCount(); }
    }).then(function () { ok.disabled = false; });
  });

  /* ── change a reviewer / withdraw ───────────────────────────────── */
  var re = null;
  function openReassign(doc, r) {
    re = { doc: doc, r: r };
    var stepSel = clear($('dms-rv-re-step')), userSel = clear($('dms-rv-re-user'));
    r.steps.filter(function (s) { return s.state === 'pending' || s.state === 'waiting'; }).forEach(function (s) {
      stepSel.appendChild(el('option', { value: s.id, text: (r.mode === 'sequential' ? s.seq + '. ' : '') + s.name + ' (' + STEP[s.state].toLowerCase() + ')' }));
    });
    userSel.appendChild(el('option', { value: '', text: 'Loading…' }));
    $('dms-rv-re-reason').value = '';
    showErr($('dms-rv-re-err'), '');
    D.openDialog($('dms-rv-re'));
    stepSel.focus();
    api('candidates', { id: doc.id }).then(function (res) {
      clear(userSel);
      var taken = r.steps.map(function (s) { return s.name; });
      var list = (res.candidates || []).filter(function (c) { return taken.indexOf(c.name) === -1; });
      userSel.appendChild(el('option', { value: '', text: list.length ? '(Choose a member)' : 'Nobody else can review this file' }));
      list.forEach(function (c) { userSel.appendChild(el('option', { value: c.id, text: c.name + (c.employee_id ? ' (' + c.employee_id + ')' : '') })); });
    }).catch(function (ex) { clear(userSel); showErr($('dms-rv-re-err'), ex.message); });
  }
  $('dms-rv-re-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var err = $('dms-rv-re-err'), uid = $('dms-rv-re-user').value, reason = $('dms-rv-re-reason').value.trim();
    if (!uid) { showErr(err, 'Choose the new reviewer.'); $('dms-rv-re-user').focus(); return; }
    if (reason.length < 5) { showErr(err, 'Say why: at least 5 characters.'); $('dms-rv-re-reason').focus(); return; }
    var ok = $('dms-rv-re-ok');
    ok.disabled = true;
    post('reassign', { id: re.r.id, step_id: parseInt($('dms-rv-re-step').value, 10), user_id: parseInt(uid, 10), reason: reason })
      .then(function () { $('dms-rv-re').close(); afterChange('The review step was given to ' + $('dms-rv-re-user').selectedOptions[0].text + '.'); })
      .catch(function (ex) { if (!(ex && ex.sessionEnded)) showErr(err, ex.message); })
      .then(function () { ok.disabled = false; });
  });
  function withdraw(doc, r) {
    D.promptBox('Withdraw this review?', 'Reason (the reviewers who are waiting are told)', '', 'Withdraw review', function (reason) {
      return post('withdraw', { id: r.id, reason: reason }).then(function () { afterChange('The review was withdrawn.'); });
    });
  }

  /* ── the Reviews view ───────────────────────────────────────────── */
  document.addEventListener('dms:view', function (e) { if (e.detail.view === 'reviews') loadTasks(); });

  function docButton(ref) {
    return el('button', { type: 'button', class: 'dms-name dms-rv-docbtn', onclick: function () { openDocAt(ref); } },
      D.icon('file'), el('span', null, el('span', { class: 'dms-name__file', text: ref.name }), ref.title ? el('small', { class: 'dms-name__title', text: ref.title }) : null));
  }
  function loadTasks() {
    var w = $('dms-rv-waiting'), s = $('dms-rv-sent'), dn = $('dms-rv-done');
    api('tasks').then(function (t) {
      setCount(t.counts.waiting, t.counts.overdue);
      $('dms-rv-wait-note').textContent = t.counts.overdue ? t.counts.overdue + ' overdue' : '';
      renderWaiting(clear(w), t.waiting || []);
      renderSent(clear(s), t.sent || []);
      renderDone(clear(dn), t.decided || []);
    }).catch(function (ex) { clear(w); fail(ex); });
  }
  function renderWaiting(box, list) {
    if (!list.length) { box.appendChild(el('p', { class: 'dms-empty', text: 'Nothing is waiting for your decision.' })); return; }
    var ul = el('ul', { class: 'dms-rv-tasks', role: 'list' });
    list.forEach(function (it) {
      var r = it.review, ref = it.doc;
      var mine = r.steps.filter(function (s) { return s.is_me; })[0];
      ul.appendChild(el('li', { class: 'dms-rv-task' + (r.overdue ? ' is-late' : '') + (r.stale ? ' is-stale' : '') },
        el('div', { class: 'dms-rv-task__main' },
          docButton(ref),
          el('p', { class: 'dms-rv-task__meta' },
            el('span', { lang: 'en', text: ref.workspace }),
            el('span', { text: 'Version ' + r.version_no + ' from ' + r.initiator.name }),
            el('span', { text: r.mode === 'sequential' && mine ? 'Step ' + mine.seq + ' of ' + r.steps.length : (r.progress.approved + ' of ' + r.progress.total + ' approved') }),
            it.waiting_since ? el('span', { text: 'Waiting since ' + when(it.waiting_since) }) : null),
          r.note ? el('p', { class: 'dms-rv-task__note', lang: 'en', text: r.note }) : null),
        el('div', { class: 'dms-rv-task__side' },
          r.stale ? chip('outdated', 'Outdated: new version uploaded') : (r.due_on ? el('span', { class: 'dms-chip ' + (r.overdue ? 'dms-chip--bad' : ''), text: (r.overdue ? 'Overdue: was due ' : 'Due ') + day(r.due_on) }) : null),
          el('button', { type: 'button', class: 'btn btn--primary btn--sm', disabled: r.stale, onclick: function () { openDocAt(ref); } }, r.stale ? 'No action needed' : 'Open and decide'))));
    });
    box.appendChild(ul);
  }
  function table(caption, heads) {
    var tb = el('tbody');
    var t = el('table', { class: 'tbl dms-tbl dms-tbl--compact' }, el('caption', { class: 'sr-only', text: caption }),
      el('thead', null, el('tr', null, heads.map(function (h) { return el('th', { scope: 'col', text: h }); }))), tb);
    return [el('div', { class: 'tbl-wrap' }, t), tb];
  }
  function renderSent(box, list) {
    if (!list.length) { box.appendChild(el('p', { class: 'dms-empty', text: 'You have not sent any file for review. Open a file and choose "Send for review".' })); return; }
    var x = table('Reviews you sent, newest first', ['File', 'Status', 'Progress', 'Sent', '']);
    list.forEach(function (it) {
      var r = it.review;
      var prog = r.status === 'in_review' && !r.stale ? r.progress.approved + ' of ' + r.progress.total + ' approved' + (r.waiting_on.length ? ' · waiting for ' + r.waiting_on.join(', ') : '')
                                                       : (r.closed_at ? when(r.closed_at) : '');
      x[1].appendChild(el('tr', null,
        el('td', null, docButton(it.doc)),
        el('td', null, chip(r.stale ? 'outdated' : r.status, r.stale ? 'Review outdated' : r.label), r.overdue && !r.stale ? [' ', el('span', { class: 'dms-chip dms-chip--bad', text: 'Overdue' })] : null),
        el('td', { text: prog }),
        el('td', { class: 'num', text: when(r.created_at) }),
        el('td', null, el('a', { class: 'btn btn--secondary btn--sm', href: 'dms_review_record.php?id=' + encodeURIComponent(r.id), target: '_blank', rel: 'noopener' }, 'Record'))));
    });
    box.appendChild(x[0]);
  }
  function renderDone(box, list) {
    if (!list.length) { box.appendChild(el('p', { class: 'dms-empty', text: 'You have not decided on any review yet.' })); return; }
    var x = table('Your decisions, newest first', ['File', 'Your decision', 'Remark', 'When', 'Review now']);
    list.forEach(function (it) {
      x[1].appendChild(el('tr', null,
        el('td', null, docButton(it.doc)),
        el('td', null, chip(it.my.state === 'approved' ? 'approved' : it.my.state, STEP[it.my.state])),
        el('td', { lang: 'en', text: it.my.remark || '' }),
        el('td', { class: 'num', text: when(it.my.acted_at) }),
        el('td', null, chip(it.review.status, it.review.label))));
    });
    box.appendChild(x[0]);
  }
})();
