/* Browser checks for the DMS pages (run.php test 45). Drives headless Chrome through the DevTools protocol with
   Node's own WebSocket (node --experimental-websocket on Node 20), so no package is installed.
   Input on stdin, JSON: { chrome, base, ws, docs: {a, b, pdf}, names: {a, pdf}, token, sids: {fin_con, sa1, aud}, tmp,
   data_words: names that are data, not interface text (a department name stays as it is in Hindi) }.
   Output: one JSON array of { name, ok, detail } on stdout. Exit 0 even when checks fail (run.php judges them);
   exit 2 when the browser cannot be started. */
import { spawn } from 'node:child_process';
import { readFileSync, existsSync, mkdtempSync, rmSync } from 'node:fs';
import { join } from 'node:path';

const input = JSON.parse(readFileSync(0, 'utf8'));
const results = [];
const sleep = ms => new Promise(r => setTimeout(r, ms));

const profile = mkdtempSync(join(input.tmp, 'chrome-'));
const chrome = spawn(input.chrome, ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run',
  '--no-default-browser-check', '--disable-gpu', '--disable-extensions', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
let port = 0;
for (let i = 0; i < 100 && !port; i++) {
  const f = join(profile, 'DevToolsActivePort');
  if (existsSync(f)) port = parseInt(readFileSync(f, 'utf8').split('\n')[0], 10) || 0;
  if (!port) await sleep(100);
}
const quit = code => { try { chrome.kill('SIGKILL'); } catch (e) {} try { rmSync(profile, { recursive: true, force: true }); } catch (e) {} process.exit(code); };
if (!port) { console.log(JSON.stringify([{ name: 'browser starts', ok: false, detail: 'no DevTools port' }])); quit(2); }

const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const page = targets.find(t => t.type === 'page');
const sock = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((res, rej) => { sock.onopen = res; sock.onerror = rej; });
let seq = 0;
const waiting = new Map();
const errors = [];
sock.onmessage = ev => {
  const m = JSON.parse(ev.data);
  if (m.id && waiting.has(m.id)) { const w = waiting.get(m.id); waiting.delete(m.id); m.error ? w.rej(new Error(m.error.message)) : w.res(m.result); return; }
  if (m.method === 'Runtime.exceptionThrown') errors.push((m.params.exceptionDetails.exception || {}).description || m.params.exceptionDetails.text);
  if (m.method === 'Runtime.consoleAPICalled' && m.params.type === 'error') errors.push(m.params.args.map(a => a.value ?? a.description).join(' '));
};
const send = (method, params = {}) => new Promise((res, rej) => { const id = ++seq; waiting.set(id, { res, rej }); sock.send(JSON.stringify({ id, method, params })); });
await send('Page.enable');
await send('Runtime.enable');
await send('Network.enable');

const evaluate = async expr => {
  const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true });
  if (r.exceptionDetails) throw new Error((r.exceptionDetails.exception || {}).description || r.exceptionDetails.text);
  return r.result.value;
};
const waitFor = async (expr, ms = 8000) => {
  const end = Date.now() + ms;
  let last;
  while (Date.now() < end) {
    try { last = await evaluate(expr); if (last) return last; } catch (e) { last = e.message; }
    await sleep(100);
  }
  throw new Error('timed out waiting for: ' + expr + (last ? ' (last: ' + JSON.stringify(last).slice(0, 200) + ')' : ''));
};
const go = async url => {
  await send('Page.navigate', { url: 'about:blank' });   // always a fresh load, even when only the #hash differs
  await waitFor(`location.href === 'about:blank'`);
  await send('Page.navigate', { url: input.base + url });
  await waitFor(`location.href !== 'about:blank' && document.readyState === 'complete'`, 20000);   // the page's own scripts have run
};
const signIn = async (who, lang = 'en') => {
  // leave the page first: a request it sends while there is no cookie gets a new, empty session, whose cookie would replace ours
  await send('Page.navigate', { url: 'about:blank' });
  await waitFor(`location.href === 'about:blank'`);
  await send('Network.clearBrowserCookies');
  const domain = new URL(input.base).hostname;
  await send('Network.setCookie', { name: 'PHPSESSID', value: input.sids[who], domain, path: '/', httpOnly: true });
  await send('Network.setCookie', { name: 'sjvn_lang', value: lang, domain, path: '/' });
};
const run = async (name, fn) => {
  const before = errors.length;
  try {
    const detail = await fn();
    const js = errors.slice(before);
    results.push({ name, ok: js.length === 0, detail: js.length ? 'JavaScript error: ' + js.join(' | ').slice(0, 400) : (detail ?? '') });
  } catch (e) {
    let where = '';
    try { where = await evaluate(`location.href + ' lang=' + document.documentElement.lang + ' :: ' + document.body.innerText.replace(/\\s+/g, ' ').slice(0, 300)`); } catch (x) {}
    const js = errors.slice(before);
    results.push({ name, ok: false, detail: (String(e.message || e).slice(0, 300) + ' || page: ' + where + (js.length ? ' || JS: ' + js.join(' | ') : '')).slice(0, 900) });
  }
};
const q = s => JSON.stringify(s);
const ws = input.ws;
const A = input.docs.a, B = input.docs.b, P = input.docs.pdf;

await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
await signIn('fin_con');

await run('the file list shows the department\'s files', async () => {
  await go(`/dms.php#ws=${ws}`);
  await waitFor(`document.querySelector('#dms-list-body tr[data-doc=${q(A)}]') && document.querySelector('#dms-list-body tr[data-doc=${q(B)}]')`);
});

await run('ticking two files shows the selection bar with the count; Clear hides it', async () => {
  await evaluate(`[${q(A)}, ${q(B)}].forEach(id => document.querySelector('#dms-list-body tr[data-doc="' + id + '"] .dms-sel').click())`);
  const shown = await waitFor(`!document.getElementById('dms-bulkbar').hidden && document.getElementById('dms-bulk-count').textContent`);
  if (shown !== '2 files selected') throw new Error('count said: ' + shown);
  const btns = await evaluate(`['dms-bulk-zip','dms-bulk-class','dms-bulk-del'].filter(id => document.getElementById(id)).length`);
  if (btns !== 3) throw new Error('bulk actions missing');
  await evaluate(`document.getElementById('dms-bulk-clear').click()`);
  await waitFor(`document.getElementById('dms-bulkbar').hidden && !document.querySelector('#dms-list-body .dms-sel:checked')`);
});

await run('the details panel: type form, versions, review panel; the star shows under My documents', async () => {
  await go(`/dms.php#ws=${ws}&d=${A}`);
  await waitFor(`document.getElementById('dms-doc').open && document.getElementById('dms-m-type') && document.querySelector('#dms-doc-body table')`);
  await waitFor(`/Send for review/.test(document.getElementById('dms-doc-review').textContent)`);
  await evaluate(`document.querySelector('#dms-doc-body .dms-star').click()`);
  await waitFor(`document.querySelector('#dms-doc-body .dms-star[aria-pressed="true"]')`);
  await evaluate(`document.getElementById('dms-doc').close()`);
  await go(`/dms.php#ws=${ws}&v=mine`);
  await waitFor(`document.getElementById('dms-my-starred').textContent.includes(${q(input.names.a)})`);
});

const typeBadDate = async id => {
  for (const digits of ['02312026', '31022026']) {   // month first or day first, as the browser's language has it
    await evaluate(`(() => { const i = document.getElementById('${id}'); i.value = ''; i.blur(); i.focus(); })()`);
    for (const c of digits) await send('Input.dispatchKeyEvent', { type: 'char', text: c, key: c });
    if (await evaluate(`document.getElementById('${id}').validity.badInput`)) return;
  }
  throw new Error('could not type an impossible date');
};
await run('a date that does not exist is not saved: the form says so and sends nothing', async () => {
  await go(`/dms.php#ws=${ws}&d=${A}`);
  await waitFor(`document.getElementById('dms-doc').open && document.getElementById('dms-m-date')`);
  await evaluate(`window.__sent = 0; const f0 = window.fetch; window.fetch = function (u) { if (String(u).includes('update_meta')) window.__sent++; return f0.apply(this, arguments); }; 1`);
  await typeBadDate('dms-m-date');
  await evaluate(`document.querySelector('.dms-meta-form').requestSubmit()`);
  await waitFor(`/does not exist/.test(document.querySelector('.dms-meta-form .form__status').textContent)`);
  if (await evaluate('window.__sent')) throw new Error('the form was sent');
});

await run('Send for review: an impossible due date is refused, and no review starts', async () => {
  await go(`/dms.php#ws=${ws}&d=${A}`);
  await waitFor(`document.getElementById('dms-doc').open && [...document.querySelectorAll('#dms-doc-review button')].some(b => /Send for review/.test(b.textContent))`);
  await evaluate(`window.__sent = 0; const f0 = window.fetch; window.fetch = function (u) { if (String(u).includes('action=start')) { window.__sent++; return Promise.reject(new Error('stub')); } return f0.apply(this, arguments); };
    [...document.querySelectorAll('#dms-doc-review button')].find(b => /Send for review/.test(b.textContent)).click(); 1`);
  await waitFor(`document.getElementById('dms-rv-start').open && document.querySelector('.dms-rv-cand')`);
  await evaluate(`document.querySelector('.dms-rv-cand').click()`);
  await typeBadDate('dms-rv-due');
  await evaluate(`document.getElementById('dms-rv-start-form').requestSubmit()`);
  await waitFor(`/does not exist/.test(document.getElementById('dms-rv-start-err').textContent)`);
  if (await evaluate('window.__sent')) throw new Error('the review was sent');
});

/* The idle warning (assets/session-timeout.js), with the server's answers replaced and the clock moved by hand. */
const IDLE = `
  window.__pings = []; window.__left = 900; window.__skew = 0;
  const now0 = Date.now; Date.now = () => now0() + window.__skew;
  const si = window.setInterval; window.setInterval = (f, ms, ...a) => si(f, ms === 5000 ? 200 : ms, ...a);
  const f1 = window.fetch; window.fetch = function (u) {
    if (!String(u).includes('session_ping.php')) return f1.apply(this, arguments);
    const on = String(u).includes('active=1'); window.__pings.push(on); if (window.__down) return Promise.reject(new TypeError('offline')); if (on && window.__left) window.__left = 900;
    return Promise.resolve(window.__left ? new Response(JSON.stringify({ idle_left: window.__left })) : new Response('{}', { status: 401 }));
  };`;
const withIdle = async fn => {
  const { identifier } = await send('Page.addScriptToEvaluateOnNewDocument', { source: IDLE });
  try { await fn(); } finally { await send('Page.removeScriptToEvaluateOnNewDocument', { identifier }); }
};
const escape = async () => { for (const type of ['keyDown', 'keyUp']) await send('Input.dispatchKeyEvent', { type, key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 }); };

await run('before the idle sign-out the page asks "Are you still there?", above an open dialog; the button or Escape keeps the session', () => withIdle(async () => {
  await go(`/dms.php#ws=${ws}&d=${A}`);
  await waitFor(`document.getElementById('dms-doc').open`);
  for (const how of ['button', 'escape']) {
    await evaluate(`(() => { window.__pings = []; window.__left = 100; window.__skew += 800000; })()`);
    await waitFor(`document.getElementById('idle-warn') && document.getElementById('idle-warn').open`);
    if (await evaluate(`window.__pings.includes(true)`)) throw new Error('active=1 was sent although nobody touched the page');
    const top = await evaluate(`(() => { const b = document.querySelector('#idle-warn button'), r = b.getBoundingClientRect(); return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2) === b; })()`);
    if (!top) throw new Error('the question is not on top');
    if (how === 'button') await evaluate(`document.querySelector('#idle-warn button').click()`); else await escape();
    await waitFor(`window.__pings.includes(true) && !document.getElementById('idle-warn').open`);
    await sleep(500);
    if (await evaluate(`document.getElementById('idle-warn').open`)) throw new Error('asked again right after the answer');
    if (!await evaluate(`document.getElementById('dms-doc').open`)) throw new Error(how + ' also closed the file underneath');
  }
  await evaluate(`window.__left = 0; window.__skew += 1000000; 1`);
  await waitFor(`document.getElementById('dms-ended').open && !document.getElementById('idle-ended')`);
}));

await run('search finds the file by a word of its name; the type and expiry filters are there', async () => {
  await go(`/dms.php#ws=${ws}&v=search`);
  await waitFor(`document.getElementById('dms-q') && document.getElementById('dms-q-type') && document.getElementById('dms-q-exp')`);
  await evaluate(`(() => { const i = document.getElementById('dms-q'); i.value = ${q(input.token)}; document.getElementById('dms-search-form').requestSubmit(); })()`);
  await waitFor(`document.getElementById('dms-search-results').textContent.includes(${q(input.names.a)})`);
});

await run('a PDF\'s signatures can be checked from its details', async () => {
  await go(`/dms.php#ws=${ws}&d=${P}`);
  await waitFor(`[...document.querySelectorAll('#dms-doc-body button')].find(b => b.textContent === 'Check signatures')`);
  await evaluate(`[...document.querySelectorAll('#dms-doc-body button')].find(b => b.textContent === 'Check signatures').click()`);
  await waitFor(`/no digital signature/.test(document.getElementById('dms-sig-out').textContent)`);
  await evaluate(`document.getElementById('dms-doc').close()`);
});

await run('Hindi: the page, the list and the details panel are in Hindi', async () => {
  await signIn('fin_con', 'hi');
  await go(`/dms.php#ws=${ws}&d=${P}`);
  await waitFor(`document.documentElement.lang === 'hi'`);
  await waitFor(`/[\\u0900-\\u097F]/.test(document.querySelector('[data-nav="files"]').textContent) && document.getElementById('dms-doc').open`);
  const h = await waitFor(`(document.getElementById('dms-sig-h') || {}).textContent`);
  if (!/[ऀ-ॿ]/.test(h)) throw new Error('signature heading not in Hindi: ' + h);
  const english = await evaluate(`[...document.querySelectorAll('main h1, main h2, main h3, nav [data-nav]')].filter(e => e.offsetParent && !e.closest('[data-no-i18n]') && /^[A-Za-z][A-Za-z ,.'-]{3,}$/.test(e.textContent.trim()) && !${q(input.data_words)}.includes(e.textContent.trim())).map(e => e.textContent.trim())`);
  if (english.length) throw new Error('still English: ' + english.join(' | '));
  await evaluate(`document.getElementById('dms-doc').close()`);
});

await run('on a phone (375 px) nothing is wider than the screen', async () => {
  await signIn('fin_con');
  await send('Emulation.setDeviceMetricsOverride', { width: 375, height: 812, deviceScaleFactor: 2, mobile: true });
  await go(`/dms.php#ws=${ws}`);
  await waitFor(`document.querySelector('#dms-list-body tr[data-doc]')`);
  await sleep(300);
  const w = await evaluate(`[document.documentElement.scrollWidth, innerWidth, [...document.querySelectorAll('body *')].filter(e => e.getBoundingClientRect().right > innerWidth + 1 && getComputedStyle(e).position !== 'fixed' && !e.closest('.tbl-wrap, dialog:not([open])')).slice(0, 3).map(e => e.tagName + '.' + e.className)]`);
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
  if (w[0] > w[1] + 1) throw new Error(`page is ${w[0]} px wide on a ${w[1]} px screen: ${w[2].join(', ')}`);
});

await run('DMS administration: the Approvals view opens for a Super Admin', async () => {
  await signIn('sa1');
  await go('/dms_admin.php');
  // click until the page's script has taken over the nav (it may still be starting)
  await waitFor(`(() => { const v = document.querySelector('div.app-view[data-view="approvals"]'); if (v.hidden) document.querySelector('.app-nav[data-view="approvals"]').click(); return !v.hidden && document.getElementById('ap-open').textContent.length > 0; })()`, 15000);
});

await run('Edit user: a refused change keeps the form and what was typed', async () => {
  await signIn('sa1');
  await go('/admin_dashboard.php');
  await waitFor(`typeof editUser === 'function'`);
  await evaluate(`editUser(${Number(input.edit_user)})`);
  await waitFor(`document.getElementById('eu-phone')`);
  await evaluate(`(() => { document.getElementById('eu-name').value = 'Typed name'; const p = document.getElementById('eu-phone'); p.value = 'ext 12'; document.getElementById('editForm').requestSubmit(); })()`);
  await waitFor(`/10 to 15 digits, for example/.test([...document.querySelectorAll('[role="status"], [role="alert"], .flash')].map(e => e.textContent).join(' ')) && document.getElementById('eu-name') && document.getElementById('eu-name').value === 'Typed name'`);
});

await run('a long form on a portal page: typing keeps the session; after a sign-out the text is still there', () => withIdle(async () => {
  await signIn('sa1');
  await go('/notices_admin.php');
  await waitFor(`document.getElementById('n-body')`);
  await evaluate(`document.getElementById('n-body').focus(); window.__skew += 70000; 1`);
  await sleep(500);
  if (await evaluate(`window.__pings.length`)) throw new Error('a page nobody touched asked too early');
  for (const c of 'typed') await send('Input.dispatchKeyEvent', { type: 'keyDown', text: c, key: c });
  await waitFor(`window.__pings.length === 1 && window.__pings[0]`);
  await evaluate(`window.__skew += 70000; 1`);
  await send('Input.insertText', { text: ' more' });   // dictation, some phone keyboards: no key event
  await waitFor(`window.__pings.length === 2 && window.__pings[1]`);
  await evaluate(`window.__down = true; window.__skew += 70000; 1`);
  for (let i = 0; i < 20; i++) { await send('Input.dispatchKeyEvent', { type: 'keyDown', text: '.', key: '.' }); await sleep(20); }
  if (await evaluate(`window.__pings.length`) !== 3) throw new Error('without a connection every key sent a request');
  await evaluate(`window.__down = false; window.__skew += 16000; 1`);
  await waitFor(`window.__pings.length === 4 && window.__pings[3]`);   // tried again by itself
  await evaluate(`document.getElementById('n-title').value = 'T'; window.__left = 0; window.__skew += 1000000; 1`);
  await waitFor(`document.getElementById('idle-ended') && document.getElementById('idle-ended').open`);
  await evaluate(`document.querySelector('#idle-ended button').click(); document.getElementById('n-body').form.requestSubmit(); 1`);
  await waitFor(`document.getElementById('idle-ended').open && document.getElementById('n-body').value.startsWith('typed more...')`);
}));

await run('Audit log: an Auditor verifies the log and sees it intact', async () => {
  await signIn('aud');
  await go('/dms_audit.php');
  await waitFor(`document.getElementById('aud-verify-btn')`);
  await evaluate(`document.getElementById('aud-verify-btn').click()`);
  const t = await waitFor(`(() => { const t = (document.querySelector('.aud-verify') || {}).textContent || ''; return /^Checking/.test(t) ? '' : t; })()`, 20000);
  if (!/^Intact/.test(t)) throw new Error(t);
});

console.log(JSON.stringify(results));
sock.close();
quit(0);
