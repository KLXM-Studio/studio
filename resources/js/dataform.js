/*
 * Formular (Datentabelle) auf der Website – ohne Abhängigkeiten.
 * Bedingungen (anzeigen / Pflicht wenn), Proof-of-Work des Spamschutzes (wie die Online-Anfragen), Absenden ohne Neuladen
 * mit Fehlerübersicht und Fehlern am Feld. Ohne JavaScript sendet das Formular klassisch an /formular/{tabelle}.
 * Nach dem Absenden: Ereignis „dff:sent“ (detail = Antwort des Servers) am Formular – für Erweiterungen mit eigenem Formular.
 */
import { conditions } from './_conditions.js';
import { groups } from './_group.js';
import { legalDialogs } from './_legal.js';

legalDialogs();   // „Datenschutzhinweise“ im Dialog statt neuem Tab

const enc = new TextEncoder();
async function solve(token, bits) {
  if (!bits || !crypto.subtle) return '';
  const full = bits >> 3, mask = 0xff << (8 - (bits & 7)) & 0xff;
  for (let n = 0; ; n += 256) {
    const res = await Promise.all(Array.from({ length: 256 }, (_, i) => crypto.subtle.digest('SHA-256', enc.encode(token + ':' + (n + i)))));
    for (let i = 0; i < 256; i++) {
      const b = new Uint8Array(res[i]);
      if (b.subarray(0, full).every(x => !x) && !(b[full] & mask)) return String(n + i);
    }
  }
}

document.querySelectorAll('form[data-dff]').forEach(form => {
  const el = form.elements, q = s => form.querySelector(s), sum = q('[data-dff-summary]'), btn = q('[type=submit]');
  const done = form.nextElementSibling;
  let ready;
  groups(form);
  conditions(form, JSON.parse(form.dataset.cond || '{}'));
  // Datums-/Zeitauswahl (Core\DatetimePicker): Modul erst laden, wenn das Formular ein solches Feld hat
  if (form.dataset.dt && form.querySelector('input[type=date],input[type=time],input[type=datetime-local]')) {
    try { const dt = JSON.parse(form.dataset.dt); import(dt.js).then(m => m.enhance(form, dt)).catch(() => {}); } catch {}
  }
  const prep = () => ready ||= (async () => {
    let token = el._token.value, diff = +(el._difficulty?.value || 0), wait = 0;
    if (!token) {
      const t0 = Date.now();
      const c = await (await fetch(form.action + '/challenge', { headers: { Accept: 'application/json' }, credentials: 'omit' })).json();
      token = el._token.value = c.token; diff = c.difficulty;
      wait = t0 + (+c.minSeconds || 0) * 1000 + 500;   // Mindest-Ausfüllzeit des Spamschutzes – ein frisches Token sofort gesendet gälte als Bot
    }
    // Token aus dem HTML (beim Aufbau der Seite erzeugt): Mindestzeit ab Seitenaufruf abwarten – sonst hielte der Spamschutz
    // schnelle Menschen (Autofill) für Bots und verwürfe die Einsendung still
    else wait = Date.now() + (+form.dataset.min || 0) * 1000 + 500 - performance.now();
    el._pow.value = await solve(token, diff);
    if (wait > Date.now()) await new Promise(r => setTimeout(r, wait - Date.now()));
  })();
  form.addEventListener('focusin', prep, { once: true });
  // IBAN in Vierergruppen
  form.addEventListener('change', e => {
    const t = e.target;
    if (t.hasAttribute('data-iban')) t.value = t.value.replace(/\s+/g, '').toUpperCase().replace(/(.{4})(?!$)/g, '$1 ');
    // Datei: Größe sofort prüfen (Typ und Größe prüft der Server ohnehin am Inhalt)
    if (t.type === 'file' && t.dataset.maxBytes) {
      const p = t.closest('[data-cf]')?.querySelector('.dff-err'), big = [...t.files].some(f => f.size > +t.dataset.maxBytes);
      if (p) { p.textContent = big ? t.dataset.tooLarge : ''; p.hidden = !big; }
      big ? t.setAttribute('aria-invalid', 'true') : t.removeAttribute('aria-invalid');
    }
  });
  // Prüfung beim Verlassen eines Feldes (E-Mail, Webadresse, Telefon) – ergänzt https://, entfernt „mailto:“/Leerzeichen,
  // erkennt Tippfehler bei bekannten E-Mail-Anbietern; der Server prüft beim Absenden mit denselben Regeln
  const TX = JSON.parse(form.dataset.texts || '{}');
  const MAIL = ['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'web.de', 't-online.de', 'outlook.com', 'outlook.de',
    'hotmail.com', 'hotmail.de', 'live.de', 'yahoo.com', 'yahoo.de', 'icloud.com', 'me.com', 'posteo.de', 'freenet.de', 'aol.com', 'mail.de', 'arcor.de', 'online.de', 'mailbox.org'];
  const dist = (a, b) => {   // Levenshtein, früh abbrechen
    if (Math.abs(a.length - b.length) > 2) return 3;
    let p = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) {
      const c = [i];
      for (let j = 1; j <= b.length; j++) c[j] = Math.min(p[j] + 1, c[j - 1] + 1, p[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
      p = c;
    }
    return p[b.length];
  };
  const fieldErr = (box, msg) => {
    const p = box.querySelector('.dff-err'), i = box.querySelector('input');
    if (!p) return;
    p.textContent = msg || ''; p.hidden = !msg;
    msg ? i?.setAttribute('aria-invalid', 'true') : i?.removeAttribute('aria-invalid');
  };
  // typing = true (Eingabe): nur einen bestehenden Fehler entfernen, sobald der Wert passt – nichts umschreiben, kein neuer Fehler.
  // So verschiebt sich das Formular nicht erst beim Klick auf „Absenden“ (der Klick ginge sonst ins Leere).
  const clearErr = box => {
    fieldErr(box, '');
    const o = open.find(o => o.box === box);
    if (o) dropOpen(o);
  };
  const live = (i, typing) => {
    const box = i.closest('[data-cf]');
    if (!box || i.readOnly) return;
    if (typing && !box.querySelector('.dff-err:not([hidden])')) return;
    let v = i.value.trim(), msg = '';
    if (!typing) box.querySelector('.dff-hint')?.remove();
    const label = nameOf(box);
    if (i.type === 'url' && v) {
      v = v.replace(/^http:\/\//i, 'https://');
      if (!/^[a-z][a-z0-9+.-]*:/i.test(v) && /^(\/\/)?[^\s\/@:]+\.[^\s\/@:]{2,}([:\/?#]\S*)?$/u.test(v)) v = 'https://' + v.replace(/^\/+/, '');
      let ok = false;
      try { const u = new URL(v); ok = u.protocol === 'https:' && u.hostname.includes('.'); } catch {}
      if (!ok) msg = (TX.url || '').replace('{label}', label);
    } else if (i.type === 'email' && v) {
      v = v.replace(/^mailto:/i, '').replace(/\s+/g, '');
      const at = v.lastIndexOf('@');
      if (at > 0) v = v.slice(0, at) + '@' + v.slice(at + 1).toLowerCase();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@.]{2,}$/.test(v)) msg = (TX.email || '').replace('{label}', label);
      else {
        const dom = v.slice(at + 1), best = MAIL.includes(dom) ? null : MAIL.find(d => dist(dom, d) === 1) || MAIL.find(d => dist(dom, d) === 2 && dom.length > 6);
        if (best && TX.typo && !typing) {
          const fix = v.slice(0, at) + '@' + best, h = document.createElement('p'), b = document.createElement('button');
          h.className = 'dff-hint'; b.type = 'button'; b.textContent = TX.typo.replace('{v}', fix);
          b.addEventListener('click', () => { i.value = fix; h.remove(); i.focus(); });
          h.append(b);
          box.querySelector('.dff-err')?.before(h);
        }
      }
    } else if (i.type === 'tel' && v) {
      if (!/^[+\d][\d\s\/()\-–.]{3,}$/u.test(v)) msg = (TX.tel || '').replace('{label}', label);
    } else return;
    if (typing) { if (!msg) clearErr(box); return; }
    if (v !== i.value) i.value = v;
    msg ? fieldErr(box, msg) : clearErr(box);
  };
  const LIVE = 'input[type=url],input[type=email],input[type=tel]';
  form.addEventListener('focusout', e => { if (e.target.matches?.(LIVE)) live(e.target, false); });
  form.addEventListener('input', e => { if (e.target.matches?.(LIVE)) live(e.target, true); });

  // Kompakte Fehleranzeige, wenn das Kit sie per CSS einschaltet (resources/css/_dataform-errors.css):
  // Feldnamen als Chips, schwebender Knopf „Noch n offen · Nächstes ↓“, Zähler sinkt beim Ausfüllen.
  const compact = getComputedStyle(form).getPropertyValue('--dff-errors').trim() === 'compact';
  const T = JSON.parse(form.dataset.texts || '{}'), fmt = (s, n) => (s || '').replace('{n}', n);
  let open = [], next, sumSeen = false, formSeen = false;
  const nameOf = box => {
    const l = box.querySelector('label,legend')?.cloneNode(true);
    l?.querySelectorAll('.dff-req,input').forEach(x => x.remove());
    return l?.textContent.replace(/\s+/g, ' ').trim() || '';
  };
  const filled = box => {
    const ins = [...box.querySelectorAll('input:not([type=hidden]),select,textarea')];
    const checks = ins.filter(i => i.type === 'checkbox' || i.type === 'radio');
    return checks.length ? checks.some(i => i.checked) : ins.every(i => i.type === 'file' ? i.files.length : i.value.trim() !== '');
  };
  let fieldMode = false;   // Übersicht zeigt Feldfehler (sonst eine allgemeine Meldung, z. B. „ausgebucht“ – die bleibt stehen)
  const update = () => {
    const n = open.length;
    if (compact && fieldMode) sum.firstChild.textContent = n ? fmt(n === 1 ? T.one : T.many, n) : T.done;
    if (!next) return;
    next.firstChild.textContent = fmt(T.open, n) + ' · ' + T.next + ' ↓';
    next.hidden = !n || sumSeen || !formSeen;
  };
  if (compact && 'IntersectionObserver' in window) {
    next = Object.assign(document.createElement('button'), { type: 'button', className: (btn?.className || '') + ' dff-next', hidden: true });
    next.append('');
    form.append(next);
    new IntersectionObserver(es => es.forEach(x => { x.target === sum ? sumSeen = x.isIntersecting : formSeen = x.isIntersecting; }) || update()).observe(sum);
    new IntersectionObserver(es => { formSeen = es[0].isIntersecting; update(); }).observe(form);
    next.addEventListener('click', () => {
      if (!open.length) return;
      // nach dem Feld mit Fokus, sonst das erste unterhalb des oberen Fensterrands; am Ende wieder von vorn
      const pos = form.contains(document.activeElement) && document.activeElement !== next ? document.activeElement : null;
      const i = open.findIndex(o => pos ? pos.compareDocumentPosition(o.box) & Node.DOCUMENT_POSITION_FOLLOWING && !o.box.contains(pos) : o.box.getBoundingClientRect().top > 8);
      const o = open[i < 0 ? 0 : i];
      o.input?.focus({ preventScroll: true });
      o.box.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    });
    // Ausgefüllt → Fehler am Feld und Chip verschwinden (der Server prüft beim nächsten Absenden ohnehin alles)
    // Beim Tippen (nicht erst beim Verlassen) – sonst verschiebt sich das Formular genau beim Klick auf „Absenden“
    const resolve = e => {
      const o = open.find(o => o.box.contains(e.target));
      if (!o || (o.req && !filled(o.box))) return;
      if (o.box.querySelector(LIVE)) return;   // E-Mail, Webadresse, Telefon: prüft live() mit den Regeln des Servers
      dropOpen(o);
    };
    form.addEventListener('input', resolve);
    form.addEventListener('change', resolve);
  }
  function dropOpen(o) {
    o.box.querySelector('.dff-err').hidden = true;
    o.box.querySelectorAll('[aria-invalid]').forEach(i => i.removeAttribute('aria-invalid'));
    o.li.remove();
    open = open.filter(x => x !== o);
    const more = sum.querySelector('.dff-more button'), rest = open.length - 3;
    if (more) rest > 0 ? more.textContent = fmt(T.more, rest) : more.parentNode.remove();
    update();
  }
  const show = (msg, errors = {}) => {
    form.querySelectorAll('.dff-err').forEach(p => { p.hidden = true; p.textContent = ''; });
    form.querySelectorAll('[aria-invalid]').forEach(i => i.removeAttribute('aria-invalid'));
    const ul = sum.querySelector('ul');
    ul.textContent = '';
    ul.className = compact ? 'dff-chips' : '';
    open = [];
    for (const [n, m] of Object.entries(errors)) {
      const box = q(`[data-cf="${n}"],[data-ef="${n}"]`), p =box?.querySelector('.dff-err'), input = box?.querySelector('input,select,textarea');
      if (!p) continue;
      p.textContent = m; p.hidden = false;
      input?.setAttribute('aria-invalid', 'true');
      ul.insertAdjacentHTML('beforeend', '<li><a></a></li>');
      const li = ul.lastChild;
      Object.assign(li.firstChild, { href: '#' + (input?.id || box.id), textContent: compact && nameOf(box) || m, title: m });
      open.push({ box, input, li, req: box.matches('.dff-f--req,.is-req') });
    }
    if (compact && open.length > 3) {
      ul.classList.add('is-short');
      ul.insertAdjacentHTML('beforeend', '<li class="dff-more"><button type="button"></button></li>');
      const b = ul.lastChild.firstChild;
      b.textContent = fmt(T.more, open.length - 3);
      b.addEventListener('click', () => { ul.classList.remove('is-short'); ul.querySelector('li:nth-child(4) a')?.focus(); });
    }
    sum.firstChild.textContent = msg;
    fieldMode = open.length > 0;
    if (open.length) update();
    sum.hidden = false;
    sum.focus();
  };
  const hp = form.querySelector('.dff-hp input');
  const send = async () => {
    await prep();
    if (hp) hp.value = '';   // Lockfeld: füllt nur Autofill bzw. Bots ohne JavaScript – ein Mensch mit JavaScript bleibt nie daran hängen
    return (await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'omit' })).json();
  };
  form.addEventListener('submit', async e => {
    e.preventDefault();
    btn.disabled = true; btn.setAttribute('aria-busy', 'true');
    try {
      let res = await send();
      // Token abgelaufen (z. B. Formular lange offen): neues holen und einmal selbst erneut senden – nichts geht verloren
      if (!res.ok && res.retry) { ready = null; el._token.value = ''; res = await send(); }
      if (res.ok) {
        form.hidden = true;
        done.firstChild.textContent = form.dataset.success || res.message;
        done.hidden = false; done.focus();
        form.dispatchEvent(new CustomEvent('dff:sent', { bubbles: true, detail: res }));   // z. B. Buchungskalender: Verfügbarkeit neu laden
        return;
      }
      show(res.message || form.dataset.check, res.errors);
      if (res.renew || !res.errors) { ready = null; el._token.value = ''; }   // Token verbraucht oder abgelaufen → neues holen
    } catch {
      show(form.dataset.failed);
    } finally { btn.disabled = false; btn.removeAttribute('aria-busy'); }
  });
});
