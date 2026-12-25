/*
 * DMS load test for a STAGING copy (docs/dms-operations.md 9). Needs k6 (https://k6.io) on the machine that
 * sends the load, and the file written by dms/tests/load/seed.php --sessions.
 *
 *   k6 run -e BASE=https://staging.erp.example -e SPEC=dms-load-L1.json dms/tests/load/k6-dms.js
 *   k6 run -e BASE=... -e SPEC=... -e VUS=400 -e DURATION=30m dms/tests/load/k6-dms.js
 *
 * Each virtual user is one of the seeded people (Viewer, Contributor or Dept Admin) and does what people do
 * most: open a folder, search (common words, two words, vendor names, numbers, rare words, type, year and field
 * filters), open a file's details, look at the folder checklist and related files, with a few seconds of reading
 * time in between. Only GET requests: nothing is changed.
 * Pass: 95% of searches within 2 s, 95% of everything else within 1 s, fewer than 1% errors. 429 answers
 * (a person's own limit) are counted apart, as "limited", not as errors.
 */
import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { Rate, Counter, Trend } from 'k6/metrics';

const BASE = (__ENV.BASE || 'http://localhost:8000').replace(/\/$/, '');
const SPEC = JSON.parse(open(__ENV.SPEC || 'dms-load-L1.json'));
if (!SPEC.sessions || !SPEC.sessions.length) throw new Error('The spec file has no sessions: run seed.php with --sessions (or --sessions-only).');

export const options = {
  scenarios: {
    people: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '2m', target: Number(__ENV.VUS || 200) },
        { duration: __ENV.DURATION || '30m', target: Number(__ENV.VUS || 200) },
        { duration: '1m', target: 0 },
      ],
      gracefulRampDown: '30s',
    },
  },
  thresholds: {
    'http_req_duration{kind:search}': ['p(95)<2000'],
    'http_req_duration{kind:other}': ['p(95)<1000'],
    errors: ['rate<0.01'],
  },
};

const errors = new Rate('errors');
const limited = new Counter('limited');
const searchHits = new Trend('search_hits');

const pick = (a) => a[Math.floor(Math.random() * a.length)];
const W = SPEC.words;

function get(action, params, kind, sess) {
  const qs = Object.entries(Object.assign({ action }, params)).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
  const r = http.get(`${BASE}/dms_api.php?${qs}`, {
    headers: { Cookie: `PHPSESSID=${sess.sid}`, Accept: 'application/json' },
    tags: { kind, action },
  });
  if (r.status === 429) { limited.add(1); return null; }
  const ok = check(r, { [`${action} 200`]: (x) => x.status === 200 });
  errors.add(!ok);
  if (!ok) return null;
  try { return r.json(); } catch (e) { errors.add(true); return null; }
}

function searchParams() {
  const r = Math.random();
  if (r < 0.30) return { q: pick(W.common) };
  if (r < 0.45) return { q: `${pick(W.common)} ${pick(W.common)}` };
  if (r < 0.60) return { q: pick(W.vendors) };
  if (r < 0.70) return { q: pick(W.places) };
  if (r < 0.78) return { q: pick(W.rare) };
  if (r < 0.86) return { q: '', type: pick(SPEC.types) };
  if (r < 0.93) return { q: '', type: pick(SPEC.types), year: String(2005 + Math.floor(Math.random() * 22)) };
  return { q: pick(W.common), year: String(2005 + Math.floor(Math.random() * 22)) };
}

export default function () {
  const sess = SPEC.sessions[(__VU - 1) % SPEC.sessions.length];
  const ws = SPEC.workspaces[sess.workspace_id];

  group('browse', () => {
    const folder = Math.random() < 0.3 ? ws.root : pick(ws.folders);
    get('list', { workspace_id: sess.workspace_id, folder_id: folder, page: 1 }, 'other', sess);
    if (Math.random() < 0.5) get('checklist', { folder_id: folder }, 'other', sess);
  });
  sleep(2 + Math.random() * 4);

  group('search', () => {
    const p = searchParams();
    if (Math.random() < 0.4) p.workspace_id = sess.workspace_id;
    const r = get('search', p, 'search', sess);
    if (r && r.results) searchHits.add(r.results.length);
  });
  sleep(3 + Math.random() * 5);

  group('open a file', () => {
    const id = pick(ws.docs);
    const d = get('doc', { id }, 'other', sess);
    if (d) get('link_suggest', { id }, 'other', sess);
  });
  sleep(5 + Math.random() * 10);
}
