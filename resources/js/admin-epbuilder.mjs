/*
 * Baukasten für Editor-Profile (System → Editor-Profile, Ansicht system/editor-profiles.php; lädt über _lazy.js).
 *
 * Die Leiste erscheint so, wie sie im Editor aussieht: Symbolknöpfe, zwischen den Gruppen ein senkrechter Trenner, rechts
 * „⋯“ mit dem aufgeklappten Menü darunter. Alles per Ziehen:
 *  - Werkzeug aus der Liste oder aus der Leiste an eine Stelle ziehen (Markierung zeigt die Einfügestelle)
 *  - auf einen Trenner bzw. ans Ende ziehen → neue Gruppe; Baustein „Trenner“ zwischen zwei Knöpfe ziehen → Gruppe teilen
 *  - zurück in die Werkzeugliste ziehen → entfernen (auch ✕ beim Zeigen/Fokus oder Entf)
 * Klick auf ein Werkzeug der Liste hängt es an die zuletzt angeklickte Gruppe (bzw. ins Menü „⋯“) an.
 * Tastatur: Pfeile wandern durch die Leiste, Alt + ←/→ verschiebt (auch über Gruppen und ins Menü), Alt + Enter beginnt
 * hinter dem Knopf eine neue Gruppe, Entf entfernt. Ergebnis: verstecktes Feld „layout“ = {"toolbar": [[…]], "more": […]}.
 */
import { icon } from './_rte_icons.js';

const d = document;
const $ = (s, r = d) => r.querySelector(s);
const $$ = (s, r = d) => [...r.querySelectorAll(s)];
const T = (k, p = {}) => { let s = window.CMSAdmin?.t ? window.CMSAdmin.t(k) : k; for (const [a, b] of Object.entries(p)) s = s.replace('{' + a + '}', b); return s; };
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const SEP = '|';   // Baustein „Trenner“ der Werkzeugliste

export function initBuilder() {
  const root = $('[data-epb]');
  if (!root || root._epb) return;
  root._epb = true;
  const form = root.closest('form');
  const data = JSON.parse($('#epb-data')?.textContent || '{}');
  const cat = Object.fromEntries((data.catalog || []).map(c => [c.key, c]));
  const input = $('[data-epb-value]', root);
  let st = (() => { try { const v = JSON.parse(input.value || '{}'); return { toolbar: v.toolbar || [], more: v.more || [] }; } catch { return { toolbar: [], more: [] }; } })();
  let sel = Math.max(0, st.toolbar.length - 1);   // Gruppe für Klicks in der Werkzeugliste (Zahl oder 'more')
  const barEl = $('[data-epb-bar]', root), palEl = $('[data-epb-palette]', root);
  const live = d.createElement('p');
  live.className = 'adm-sr';
  live.setAttribute('aria-live', 'polite');
  root.append(live);
  const say = m => { live.textContent = ''; setTimeout(() => { live.textContent = m; }, 30); };
  const lbl = k => (k === SEP ? T('Trenner') : cat[k]?.label || k);
  const isMenu = k => cat[k]?.kind === 'menu';
  const used = () => new Set([...st.toolbar.flat(), ...st.more]);

  // ---------------------------------------------------------------- Zustand
  const removeKey = k => { st.toolbar = st.toolbar.map(g => g.filter(x => x !== k)); st.more = st.more.filter(x => x !== k); };
  const listOf = g => (g === 'more' ? st.more : st.toolbar[g]);
  /** k an Ziel g ('more' oder Gruppe) vor Index i; Menüs können nicht ins Menü „⋯“ */
  const place = (k, g, i = null) => {
    if (g === 'more' && isMenu(k)) { say(T('Menüs können nicht ins Menü „⋯“ – sie stehen in der Leiste.')); g = Math.max(0, st.toolbar.length - 1); i = null; }
    const was = listOf(g)?.indexOf(k) ?? -1;
    removeKey(k);
    const target = listOf(g);
    let at = i === null ? target.length : i;
    if (was > -1 && i !== null && was < i) at--;
    target.splice(Math.max(0, Math.min(at, target.length)), 0, k);
    sel = g;
  };
  /** neue Gruppe an Position gi (davor) mit k */
  const newGroup = (k, gi) => { removeKey(k); st.toolbar.splice(gi, 0, [k]); sel = gi; };
  /** Gruppe g vor Index i teilen */
  const split = (g, i) => { if (g === 'more' || i <= 0 || i >= st.toolbar[g].length) return false; st.toolbar.splice(g + 1, 0, st.toolbar[g].splice(i)); sel = g + 1; return true; };
  const commit = focusKey => {
    // leere Gruppen fallen weg, Auswahl bleibt gültig
    const before = st.toolbar.length;
    st.toolbar = st.toolbar.filter(g => g.length);
    if (typeof sel === 'number') sel = Math.min(sel, Math.max(0, st.toolbar.length - 1));
    if (before !== st.toolbar.length && typeof sel === 'number' && !st.toolbar.length) sel = 0;
    input.value = JSON.stringify({ toolbar: st.toolbar, more: st.more });
    render(focusKey);
    preview();
  };

  // ---------------------------------------------------------------- Darstellung: Leiste wie im Editor
  const btnHtml = (k, g, i) => `<span class="epb-it${isMenu(k) ? ' epb-it--menu' : ''}${g === sel ? ' is-selg' : ''}" role="listitem" draggable="true" tabindex="-1" data-k="${esc(k)}" data-g="${g}" data-i="${i}"
      aria-label="${esc(lbl(k))}${isMenu(k) ? ' (' + esc(T('Menü')) + ')' : ''}" title="${esc(lbl(k))}">${icon(cat[k]?.icon || 'more', 'rte-icon')}${isMenu(k) ? icon('chevron', 'rte-icon rte-caret') : ''}`
    + `<button type="button" class="epb-x" data-x="${esc(k)}" tabindex="-1" aria-label="${esc(T('{name} entfernen', { name: lbl(k) }))}">${icon('close-x', 'rte-icon')}</button></span>`;
  const rowHtml = (k, i) => `<span class="epb-row" role="listitem" draggable="true" tabindex="-1" data-k="${esc(k)}" data-g="more" data-i="${i}" aria-label="${esc(lbl(k))}">${icon(cat[k]?.icon || 'more', 'rte-icon')}<span>${esc(lbl(k))}</span>`
    + `<button type="button" class="epb-x" data-x="${esc(k)}" tabindex="-1" aria-label="${esc(T('{name} entfernen', { name: lbl(k) }))}">${icon('close-x', 'rte-icon')}</button></span>`;
  function render(focusKey) {
    const parts = [];
    st.toolbar.forEach((g, gi) => {
      if (gi > 0) parts.push(`<span class="epb-sep" data-sep="${gi}" title="${esc(T('Hierher ziehen: neue Gruppe'))}" aria-hidden="true"></span>`);
      parts.push(`<span class="epb-g${gi === sel ? ' is-sel' : ''}" role="group" data-g="${gi}" aria-label="${esc(T('Gruppe {n}', { n: gi + 1 }))}">${g.map((k, i) => btnHtml(k, gi, i)).join('')}</span>`);
    });
    parts.push(`<span class="epb-sep epb-sep--end" data-sep="${st.toolbar.length}" title="${esc(T('Hierher ziehen: neue Gruppe'))}" aria-hidden="true"><span>${esc(T('neue Gruppe'))}</span></span>`);
    // Rahmen so breit wie die Leiste: das Menü „⋯“ steht rechtsbündig darunter (wie aufgeklappt)
    barEl.innerHTML = `<div class="epb-frame"><div class="epb-strip" role="list" aria-label="${esc(T('Werkzeugleiste'))}">${parts.join('')}`
      + `<span class="epb-more${sel === 'more' ? ' is-sel' : ''}" data-g="more" aria-hidden="true">${icon('more', 'rte-icon')}${icon('chevron', 'rte-icon rte-caret')}</span></div>`
      + `<div class="epb-menu${sel === 'more' ? ' is-sel' : ''}" role="group" data-g="more" aria-label="${esc(T('Im Menü „⋯“'))}"><p class="epb-menu__h">${esc(T('Im Menü „⋯“'))}</p>`
      + `<div class="epb-menu__list" role="list">${st.more.map(rowHtml).join('') || `<span class="epb-empty">${esc(T('Seltenes hierher ziehen (nur Knöpfe)'))}</span>`}</div></div></div>`;
    // ein Tabstopp für die ganze Leiste (Roving Tabindex)
    const all = $$('.epb-it, .epb-row', barEl);
    const f = (focusKey && all.find(x => x.dataset.k === focusKey)) || all[0];
    if (f) f.tabIndex = 0;
    if (focusKey && f) f.focus();
    const u = used();
    const groups = {};
    for (const c of data.catalog || []) (groups[c.group] ||= []).push(c);
    palEl.innerHTML = `<div class="epb-pgroup"><h4>${esc(T('Aufbau'))}</h4><div class="epb-tools"><button type="button" class="epb-tool epb-tool--sep" draggable="true" data-tool="${SEP}" title="${esc(T('Zwischen zwei Knöpfe ziehen teilt die Gruppe; Klick beginnt eine neue Gruppe am Ende'))}">`
      + `<span class="epb-sepicon" aria-hidden="true"></span><span>${esc(T('Trenner'))}</span></button></div></div>`
      + Object.entries(groups).map(([g, list]) => `<div class="epb-pgroup"><h4>${esc(g)}</h4><div class="epb-tools">`
        + list.map(c => `<button type="button" class="epb-tool${u.has(c.key) ? ' is-used' : ''}${c.optin ? ' is-optin' : ''}" draggable="true" data-tool="${esc(c.key)}" aria-pressed="${u.has(c.key)}"
            title="${esc(c.label)}${c.optin ? ' – ' + esc(T('nur bewusst einschalten')) : ''}">${icon(c.icon, 'rte-icon')}<span>${esc(c.label)}</span>${c.kind === 'menu' ? icon('chevron', 'rte-icon rte-caret') : ''}${u.has(c.key) ? `<span class="epb-ok" aria-hidden="true">${icon('check-mark', 'rte-icon')}</span>` : ''}</button>`).join('')
        + '</div></div>').join('');
  }

  // ---------------------------------------------------------------- Klicks
  root.addEventListener('click', async e => {
    const t = e.target;
    const x = t.closest('[data-x]');
    if (x) { const k = x.dataset.x; removeKey(k); commit(); say(T('{name} entfernt', { name: lbl(k) })); return; }
    const tool = t.closest('[data-tool]');
    if (tool) {
      const k = tool.dataset.tool;
      if (k === SEP) { sel = st.toolbar.length; st.toolbar.push([]); render(); say(T('Neue Gruppe am Ende – jetzt Werkzeuge anklicken')); return; }
      if (typeof sel === 'number' && !st.toolbar[sel]) st.toolbar[sel] = [];
      place(k, sel);
      commit();
      say(T('{name} in {where}', { name: lbl(k), where: sel === 'more' ? T('Menü „⋯“') : T('Gruppe {n}', { n: sel + 1 }) }));
      return;
    }
    const tpl = t.closest('[data-epb-tpl]');
    if (tpl) {
      const v = data.templates?.[tpl.dataset.epbTpl];
      if (!v) return;
      const ask = window.CMSAdmin?.bar?.ask;
      if (ask && !(await ask({ title: T('Leiste durch die Vorlage ersetzen?'), ok: T('Ersetzen') }))) return;
      st = { toolbar: JSON.parse(JSON.stringify(v.toolbar || [])), more: [...(v.more || [])] };
      sel = Math.max(0, st.toolbar.length - 1); commit(); say(T('Vorlage übernommen'));
      return;
    }
    const g = t.closest('[data-g]');
    if (g && barEl.contains(g)) {
      sel = g.dataset.g === 'more' ? 'more' : +g.dataset.g;
      $$('.is-sel', barEl).forEach(n => n.classList.remove('is-sel'));
      $$(`[data-g="${sel}"]`, barEl).forEach(n => { if (n.matches('.epb-g, .epb-menu, .epb-more')) n.classList.add('is-sel'); });
      if (sel === 'more') $('.epb-more', barEl)?.classList.add('is-sel');
    }
  });

  // ---------------------------------------------------------------- Tastatur
  barEl.addEventListener('keydown', e => {
    const c = e.target.closest('.epb-it, .epb-row');
    if (!c || e.target !== c) return;
    const k = c.dataset.k, g = c.dataset.g === 'more' ? 'more' : +c.dataset.g, i = +c.dataset.i;
    const all = $$('.epb-it, .epb-row', barEl);
    const go = n => { const t = all[Math.max(0, Math.min(all.length - 1, n))]; if (!t) return; all.forEach(a => { a.tabIndex = -1; }); t.tabIndex = 0; t.focus(); };
    if (e.key === 'Delete' || e.key === 'Backspace') {
      e.preventDefault();
      const n = all.indexOf(c), next = (all[n + 1] || all[n - 1])?.dataset.k;
      removeKey(k); commit(next); say(T('{name} entfernt', { name: lbl(k) }));
      return;
    }
    if (e.altKey && e.key === 'Enter' && g !== 'more') {
      e.preventDefault();
      if (split(g, i + 1)) { commit(k); say(T('Neue Gruppe nach {name}', { name: lbl(k) })); }
      return;
    }
    if (e.altKey && (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
      e.preventDefault();
      const dir = e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 1;
      const list = listOf(g);
      if ((dir < 0 && i > 0) || (dir > 0 && i < list.length - 1)) {
        list.splice(i, 1); list.splice(i + dir, 0, k);
      } else {
        const order = [...st.toolbar.map((_, gi) => gi), 'more'];
        let oi = order.indexOf(g) + dir;
        while (oi >= 0 && oi < order.length && order[oi] === 'more' && isMenu(k)) oi += dir;
        if (oi < 0 || oi >= order.length) return;
        const to = order[oi];
        removeKey(k);
        const target = listOf(to);
        if (dir > 0) target.unshift(k); else target.push(k);
        sel = to;
      }
      commit(k);
      say(T('{name} verschoben', { name: lbl(k) }));
      return;
    }
    const n = all.indexOf(c);
    if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { e.preventDefault(); go(n - 1); }
    else if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { e.preventDefault(); go(n + 1); }
    else if (e.key === 'Home') { e.preventDefault(); go(0); }
    else if (e.key === 'End') { e.preventDefault(); go(all.length - 1); }
  });

  // ---------------------------------------------------------------- Ziehen
  let dragKey = null;
  const clearMarks = () => $$('[data-drop]', barEl).forEach(x => x.removeAttribute('data-drop'));
  root.addEventListener('dragstart', e => {
    const src = e.target.closest?.('[data-k], [data-tool]');
    if (!src) return;
    dragKey = src.dataset.k || src.dataset.tool;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', 'epb:' + dragKey);
    src.classList.add('is-dragging');
    root.classList.add('is-dragging');
  });
  // Aufräumen – auch beim Ablegen selbst: das gezogene Element verschwindet beim Neuzeichnen, dann kommt kein dragend
  const endDrag = () => { root.classList.remove('is-dragging'); $$('.is-dragging', root).forEach(x => x.classList.remove('is-dragging')); clearMarks(); palEl.classList.remove('is-drop'); dragKey = null; };
  root.addEventListener('dragend', endDrag);
  d.addEventListener('drop', () => setTimeout(endDrag, 0));
  /** Ziel unter dem Zeiger: {type: 'item', g, i, side} | {type: 'sep', gi} | {type: 'group-end', g} */
  const target = e => {
    const sep = e.target.closest('.epb-sep');
    if (sep) return { type: 'sep', gi: +sep.dataset.sep, el: sep };
    const it = e.target.closest('.epb-it, .epb-row');
    if (it) {
      const r = it.getBoundingClientRect();
      const vertical = it.classList.contains('epb-row');
      const after = vertical ? e.clientY > r.top + r.height / 2 : e.clientX > r.left + r.width / 2;
      const g = it.dataset.g === 'more' ? 'more' : +it.dataset.g;
      return { type: 'item', g, i: +it.dataset.i + (after ? 1 : 0), side: after ? 'after' : 'before', el: it };
    }
    const grp = e.target.closest('.epb-g, .epb-menu, .epb-more');
    if (grp) return { type: 'group-end', g: grp.dataset.g === 'more' ? 'more' : +grp.dataset.g, el: grp };
    if (e.target.closest('.epb-strip')) return { type: 'sep', gi: st.toolbar.length, el: $('.epb-sep--end', barEl) };
    return null;
  };
  barEl.addEventListener('dragover', e => {
    if (!dragKey) return;
    const tg = target(e);
    if (!tg) return;
    if (dragKey === SEP && tg.type !== 'item') return;
    if (tg.g === 'more' && (isMenu(dragKey) || dragKey === SEP)) return;
    e.preventDefault();
    clearMarks();
    tg.el?.setAttribute('data-drop', tg.type === 'item' ? tg.side : 'on');
  });
  barEl.addEventListener('dragleave', e => { if (!barEl.contains(e.relatedTarget)) clearMarks(); });
  barEl.addEventListener('drop', e => {
    if (!dragKey) return;
    const tg = target(e);
    if (!tg) return;
    e.preventDefault();
    const k = dragKey;
    if (k === SEP) {
      if (tg.type === 'item' && split(tg.g, tg.i)) { commit(); say(T('Gruppe geteilt')); }
      return;
    }
    if (tg.type === 'sep') newGroup(k, tg.gi);
    else if (tg.type === 'item') place(k, tg.g, tg.i);
    else place(k, tg.g);
    commit(k);
    say(T('{name} verschoben', { name: lbl(k) }));
  });
  // Zurück in die Werkzeugliste ziehen = entfernen
  palEl.addEventListener('dragover', e => { if (dragKey && dragKey !== SEP && used().has(dragKey)) { e.preventDefault(); palEl.classList.add('is-drop'); } });
  palEl.addEventListener('dragleave', e => { if (!palEl.contains(e.relatedTarget)) palEl.classList.remove('is-drop'); });
  palEl.addEventListener('drop', e => {
    if (!dragKey || !used().has(dragKey)) return;
    e.preventDefault();
    const k = dragKey;
    removeKey(k); commit(); say(T('{name} entfernt', { name: lbl(k) }));
  });

  // ---------------------------------------------------------------- Vorschau
  const box = $('[data-ep-preview]', form);
  const html0 = box?.innerHTML || '';
  const setting = n => form.querySelector(`input[type=checkbox][name="${n}"]`)?.checked;
  const caps = () => {
    const it = new Set([...st.toolbar.flat(), ...st.more]);
    const heads = $$('input[name="headings[]"]:checked', form).map(i => +i.value);
    const media = $$('input[name="media[]"]:checked', form).map(i => i.value);
    const c = [];
    if (it.has('style')) { if (heads.length) c.push('heading'); if (setting('styles')) c.push('styles'); }
    if (['align', 'alignLeft', 'alignCenter', 'alignRight', 'alignJustify'].some(k => it.has(k))) c.push('align');
    ['quote', 'bold', 'italic', 'mark', 'color', 'superscript', 'subscript', 'clear', 'bullet', 'ordered', 'checklist', 'link', 'table', 'markdown', 'source', 'ai'].forEach(k => { if (it.has(k)) c.push(k); });
    if (it.has('listmenu')) c.push('bullet', 'ordered');
    if (it.has('unlink') && !it.has('link')) c.push('link');
    if (setting('listformats') && (it.has('bullet') || it.has('ordered') || it.has('listmenu'))) c.push('listformats');
    if (setting('linkformats') && it.has('link')) c.push('linkformats');
    if (it.has('media')) c.push(...(media.length ? media : ['image']));
    return { caps: [...new Set(c)], heads };
  };
  const phpOf = () => {
    const name = form.querySelector('[name=name]')?.value || decodeURIComponent(location.pathname.split('/').pop() || 'profil');
    const label = form.querySelector('[name=label]')?.value || name;
    const arr = a => '[' + a.map(x => `'${x}'`).join(', ') + ']';
    const { heads } = caps();
    return `'editor_profiles' => [\n    '${name}' => [\n        'label' => '${label.replace(/'/g, "\\'")}',\n        'toolbar' => [${st.toolbar.map(arr).join(', ')}],\n        'more' => ${arr(st.more)},\n`
      + `        'headings' => [${heads.join(', ')}],\n        'styles' => ${!!setting('styles')}, 'listformats' => ${!!setting('listformats')}, 'linkformats' => ${!!setting('linkformats')},\n    ],\n],`;
  };
  const stored = () => {
    const out = $('[data-epb-stored] code', form);
    const hid = $('input[type=hidden]', box);
    if (out && hid) out.textContent = hid.value || $('.rte-area', box)?._tt?.html || $('.rte-area', box)?.innerHTML || '';
  };
  function preview() {
    if (!box || !window.CMSAdmin?.Rich?.setProfile) return;
    const { caps: tools, heads } = caps();
    window.CMSAdmin.Rich.setProfile('__preview', { label: '', tools, toolbar: st.toolbar, more: st.more, headings: heads.length ? heads : [2, 3, 4] });
    const old = $('.rte-area', box);
    if (old?._tt) old._tt.destroy();
    box.innerHTML = html0;
    window.CMSAdmin.init(box);
    const php = $('[data-epb-php] code', form);
    if (php) php.textContent = phpOf();
    stored();
  }
  box?.addEventListener('input', stored);
  form.addEventListener('change', e => { if (e.target.matches('[data-ep-tool]')) preview(); });
  form.addEventListener('input', e => { if (e.target.matches('[name=name],[name=label]')) { const php = $('[data-epb-php] code', form); if (php) php.textContent = phpOf(); } });

  render();
  preview();
}
