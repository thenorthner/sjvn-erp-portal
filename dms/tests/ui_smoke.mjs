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
const listeners = [];
sock.onmessage = ev => {
  const m = JSON.parse(ev.data);
  if (m.id && waiting.has(m.id)) { const w = waiting.get(m.id); waiting.delete(m.id); m.error ? w.rej(new Error(m.error.message)) : w.res(m.result); return; }
  if (m.method === 'Runtime.exceptionThrown') errors.push((m.params.exceptionDetails.exception || {}).description || m.params.exceptionDetails.text);
  if (m.method === 'Runtime.consoleAPICalled' && m.params.type === 'error') errors.push(m.params.args.map(a => a.value ?? a.description).join(' '));
  listeners.forEach(l => l(m));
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
  const loaded = new Promise(res => { const l = m => { if (m.method === 'Page.loadEventFired') { listeners.splice(listeners.indexOf(l), 1); res(); } }; listeners.push(l); });
  await send('Page.navigate', { url: 'about:blank' });   // always a fresh load, even when only the #hash differs
  await sleep(50);
  await send('Page.navigate', { url: input.base + url });
  await Promise.race([loaded, sleep(10000)]);
};
const signIn = async (who, lang = 'en') => {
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
