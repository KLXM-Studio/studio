// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit assets/backend.js (scanner, MIT, © KLXM Crossmedia GmbH)
//
// Cookie scanner of consent_kit_base: collects the NAMES (never values) of cookies, localStorage and sessionStorage
// plus external script/iframe/request hosts on a page of the own website and posts them to the host's endpoint
// (Http::scan → Scanner::report). No inline code, no style attributes – loaded as a module file:
//
//   <div data-consent-scan="/consent/scan" data-labels='{…Scanner::labels()…}' data-token="…optional CSRF token…">
//     <input data-consent-scan-url value="/">  <button type="button" data-consent-scan-start>…</button>
//     <div data-consent-scan-result></div>
//   </div>
//   <script type="module" src="…/assets/js/consent-scan.mjs"></script>
//
// The page is loaded in a hidden same-origin iframe. The result is dispatched as event „consentkit:scan“ (detail =
// answer of the endpoint) on the root element; when no listener calls preventDefault(), a plain table is rendered
// (classes table/alert of the admin, ck-scan-known|assignable|unknown per row).

const TYPES = { cookie: 1, local_storage: 1, session_storage: 1 };

/** Names of cookies and storage entries plus external hosts of a window (same origin) */
export async function collect(win = window) {
  const entries = [];
  const store = win.cookieStore ? await win.cookieStore.getAll().catch(() => null) : null;
  if (store) {
    // Cookie Store API: expiry and domain, still no value
    for (const c of store) entries.push({ name: c.name, type: 'cookie', days: c.expires ? (c.expires - Date.now()) / 864e5 : 0, host: c.domain || '' });
  } else {
    for (const part of win.document.cookie.split(';')) {
      const name = part.split('=')[0].trim();
      if (name) entries.push({ name: safeDecode(name), type: 'cookie', days: null, host: '' });
    }
  }
  for (const [area, type] of [['localStorage', 'local_storage'], ['sessionStorage', 'session_storage']]) {
    try {
      const s = win[area];
      for (let i = 0; i < s.length; i++) entries.push({ name: s.key(i), type });
    } catch (e) { /* storage blocked */ }
  }

  const own = win.location.host;
  const hosts = new Map();
  const add = (src, kind) => {
    let u;
    try { u = new URL(src, win.location.href); } catch (e) { return; }
    if (!/^https?:$/.test(u.protocol) || u.host === own) return;
    hosts.set(kind + ':' + u.hostname, { host: u.hostname, kind });
  };
  for (const s of win.document.querySelectorAll('script[src]')) add(s.src, 'script');
  for (const f of win.document.querySelectorAll('iframe[src]')) add(f.src, 'frame');
  const kinds = { script: 'script', iframe: 'frame', xmlhttprequest: 'connect', fetch: 'connect', beacon: 'connect', img: 'img' };
  for (const r of win.performance?.getEntriesByType?.('resource') || []) {
    if (kinds[r.initiatorType]) add(r.name, kinds[r.initiatorType]);
  }

  return { entries: entries.filter((e) => TYPES[e.type]).slice(0, 500), hosts: [...hosts.values()].slice(0, 200) };
}

/** Load a page of this website in a hidden iframe, wait for late tags, collect */
export async function collectPage(url, wait = 3000) {
  const target = new URL(url, location.href);
  if (target.origin !== location.origin) throw new Error('cross-origin');
  const frame = document.createElement('iframe');
  frame.hidden = true;
  frame.setAttribute('aria-hidden', 'true');
  frame.tabIndex = -1;
  frame.src = target.href;
  document.body.append(frame);
  try {
    await new Promise((resolve, reject) => {
      frame.addEventListener('load', resolve, { once: true });
      setTimeout(() => reject(new Error('timeout')), 20000);
    });
    await new Promise((resolve) => setTimeout(resolve, wait));
    return await collect(frame.contentWindow);
  } finally {
    frame.remove();
  }
}

/** Collect (current window or the page at url) and post to the endpoint; resolves with the answer */
export async function scan({ endpoint, url = null, wait = 3000, token = '' }) {
  const found = url ? await collectPage(url, wait) : await collect(window);
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
  if (token) headers['X-CSRF-Token'] = token;
  const res = await fetch(endpoint, {
    method: 'POST', credentials: 'same-origin', headers,
    body: JSON.stringify({ page: url ? new URL(url, location.href).pathname : location.pathname, ...found }),
  });
  const data = await res.json();
  if (!res.ok || !data.ok) throw new Error(data.error || 'HTTP ' + res.status);
  // the measured durations stay in the browser's answer for the table
  return data;
}

function safeDecode(s) {
  try { return decodeURIComponent(s); } catch (e) { return s; }
}

/* ------------------------------------------------------------------ default rendering (DOM only, no innerHTML) */

function el(tag, attrs = {}, ...children) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
  for (const c of children) if (c !== null && c !== undefined && c !== '') n.append(c);
  return n;
}

function alertBox(kind, text) {
  return el('div', { class: 'alert alert-' + kind, role: 'status' }, text);
}

function duration(days, L) {
  if (days === null || days === undefined) return '–';
  if (days <= 0) return L.session || '';
  const pick = (v, unit) => (L['d_' + unit] || '{n}').replace('{n}', String(Math.max(1, Math.round(v))));
  if (days < 1 / 24) return pick(days * 1440, 'minutes');
  if (days < 2) return pick(days * 24, 'hours');
  if (days < 60) return pick(days, 'days');
  if (days < 350) return pick(days / 30.44, 'months');
  return pick(days / 365.25, 'years');
}

function render(out, data, L) {
  out.replaceChildren();
  if (!data.entries.length && !data.hosts.length) {
    out.append(alertBox('info', L.none || ''));
    return;
  }
  if (data.entries.length) {
    const body = el('tbody');
    for (const e of data.entries) {
      const result = el('td', {}, L[e.status] || e.status);
      if (e.service) result.append(' · ', e.service.name);
      if (e.service && !e.service.active && e.service.key !== '_consent') result.append(el('br'), L.inactive || '');
      if (e.deviates) result.append(el('br'), el('strong', {}, L.deviates || ''));
      if (!e.service && e.preset) result.append(el('br'), (L.new_service || '') + ': ' + e.preset);
      if (e.catalog) result.append(el('br'), el('small', {}, [e.catalog.platform, e.catalog.category, e.catalog.retention].filter(Boolean).join(' · ')));
      body.append(el('tr', { class: 'ck-scan-' + e.status }, el('td', {}, el('code', {}, e.name)), el('td', {}, L['type_' + e.type] || e.type), el('td', {}, duration(e.measured, L)), result));
    }
    out.append(el('table', { class: 'table' }, el('thead', {}, el('tr', {}, el('th', {}, L.col_name || ''), el('th', {}, L.col_type || ''), el('th', {}, L.col_duration || ''), el('th', {}, L.col_result || ''))), body));
  }
  if (data.hosts.length) {
    const body = el('tbody');
    for (const h of data.hosts) {
      const result = el('td', {}, L[h.status] || h.status);
      if (h.service) result.append(' · ', h.service.name);
      else if (h.preset) result.append(' · ', (L.new_service || '') + ': ' + h.preset);
      body.append(el('tr', { class: 'ck-scan-' + h.status }, el('td', {}, el('code', {}, h.host)), el('td', {}, L['type_' + h.kind] || h.kind), result));
    }
    out.append(el('h3', {}, L.hosts || ''), el('table', { class: 'table' }, el('thead', {}, el('tr', {}, el('th', {}, L.col_host || ''), el('th', {}, L.col_type || ''), el('th', {}, L.col_result || ''))), body));
  }
}

function bind(root) {
  let L = {};
  try { L = JSON.parse(root.dataset.labels || '{}'); } catch (e) { /* defaults */ }
  const out = root.querySelector('[data-consent-scan-result]');
  const start = root.querySelector('[data-consent-scan-start]');
  const input = root.querySelector('[data-consent-scan-url]');
  start?.addEventListener('click', async () => {
    const url = input ? input.value : null;
    if (url) {
      let t = null;
      try { t = new URL(url, location.href); } catch (e) { /* invalid */ }
      if (!t || t.origin !== location.origin) {
        out?.replaceChildren(alertBox('warning', L.cross_origin || ''));
        return;
      }
    }
    start.disabled = true;
    root.setAttribute('aria-busy', 'true');
    out?.replaceChildren(el('p', {}, L.running || '…'));
    try {
      const data = await scan({ endpoint: root.dataset.consentScan, url, wait: Number(root.dataset.wait || 3000), token: root.dataset.token || '' });
      const ev = new CustomEvent('consentkit:scan', { detail: data, cancelable: true, bubbles: true });
      if (root.dispatchEvent(ev) && out) render(out, data, L);
    } catch (e) {
      out?.replaceChildren(alertBox('danger', L.failed || String(e)));
    } finally {
      start.disabled = false;
      root.removeAttribute('aria-busy');
    }
  });
}

if (typeof document !== 'undefined') {
  for (const root of document.querySelectorAll('[data-consent-scan]')) bind(root);
}
