/*
 * Baukasten für Editor-Profile (System → Editor-Profile, Ansicht system/editor-profiles.php; lädt über _lazy.js).
 *
 * Die Leiste besteht aus Gruppen (zwischen ihnen ein Trenner) und der Ablage „Im Menü ⋯“ (nur Knöpfe). Werkzeuge
 * (Core\EditorProfiles::ITEMS, mit Symbol) kommen per Klick in die markierte Gruppe – schon verwendete wandern dorthin –
 * oder per Ziehen an eine bestimmte Stelle. Tastatur: Werkzeug fokussieren, Alt + ←/→ verschiebt (auch über
 * Gruppengrenzen), Entf/Rücktaste entfernt; Gruppe: Knöpfe ‹ › ✕. Vorlagen ersetzen die Leiste auf einen Schlag.
 * Ergebnis: verstecktes Feld „layout“ = {"toolbar": [[…]], "more": […]}; die Vorschau zeigt die Leiste sofort.
 */
import { icon } from './_rte_icons.js';

const d = document;
const $ = (s, r = d) => r.querySelector(s);
const $$ = (s, r = d) => [...r.querySelectorAll(s)];
const T = k => (window.CMSAdmin?.t ? window.CMSAdmin.t(k) : k);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

export function initBuilder() {
  const root = $('[data-epb]');
  if (!root || root._epb) return;
  root._epb = true;
  const form = root.closest('form');
  const data = JSON.parse($('#epb-data')?.textContent || '{}');
  const cat = Object.fromEntries((data.catalog || []).map(c => [c.key, c]));
  const input = $('[data-epb-value]', root);
  let st = (() => { try { const v = JSON.parse(input.value || '{}'); return { toolbar: v.toolbar || [], more: v.more || [] }; } catch { return { toolbar: [], more: [] }; } })();
  if (!st.toolbar.length) st.toolbar = [[]];
  let sel = 0;   // markierte Gruppe (Zahl) oder 'more'
  const barEl = $('[data-epb-bar]', root), palEl = $('[data-epb-palette]', root);
  const live = d.createElement('p');
  live.className = 'adm-sr';
  live.setAttribute('aria-live', 'polite');
  root.append(live);
  const say = m => { live.textContent = ''; setTimeout(() => { live.textContent = m; }, 30); };
  const lbl = k => cat[k]?.label || k;
  const used = () => new Set([...st.toolbar.flat(), ...st.more]);
  const isMenu = k => cat[k]?.kind === 'menu';

  // ---------------------------------------------------------------- Zustand ändern
  const removeKey = k => {
    st.toolbar = st.toolbar.map(g => g.filter(x => x !== k));
    st.more = st.more.filter(x => x !== k);
  };
  /** Werkzeug k an Ziel (Gruppe g oder 'more') vor Index i einfügen; ein Menü kann nicht in „⋯“ */
  const place = (k, g, i = null) => {
    if (g === 'more' && isMenu(k)) { say(T('Menüs können nicht ins Menü „⋯“ – sie stehen in der Leiste.')); g = Math.max(0, st.toolbar.length - 1); }
    // Index im Ziel vor dem Entfernen bestimmen (Verschieben innerhalb derselben Gruppe)
    const list = g === 'more' ? st.more : st.toolbar[g];
    const was = list.indexOf(k);
    removeKey(k);
    const target = g === 'more' ? st.more : st.toolbar[g];
    let at = i === null ? target.length : i;
    if (was > -1 && i !== null && was < i) at--;
    target.splice(Math.max(0, Math.min(at, target.length)), 0, k);
    sel = g;
  };
  const tidy = () => {
    // leere Gruppen bleiben nur, wenn markiert (Ziel für das nächste Werkzeug)
    st.toolbar = st.toolbar.filter((g, i) => g.length || i === sel);
    if (!st.toolbar.length) st.toolbar = [[]];
    if (typeof sel === 'number' && sel >= st.toolbar.length) sel = st.toolbar.length - 1;
  };
  const commit = (focusKey = null) => {
    tidy();
    input.value = JSON.stringify({ toolbar: st.toolbar.filter(g => g.length), more: st.more });
    render(focusKey);
    preview();
  };

  // ---------------------------------------------------------------- Darstellung
  const chip = (k, g, i) => `<span class="epb-chip${isMenu(k) ? ' epb-chip--menu' : ''}" draggable="true" tabindex="0" data-k="${esc(k)}" data-g="${g}" data-i="${i}"
      aria-label="${esc(lbl(k))}${isMenu(k) ? ' (' + esc(T('Menü')) + ')' : ''}" title="${esc(lbl(k))}">${icon(cat[k]?.icon || 'more', 'rte-icon')}<span class="epb-chip__l">${esc(lbl(k))}</span>${isMenu(k) ? `<span class="epb-chip__caret" aria-hidden="true">${icon('chevron', 'rte-icon')}</span>` : ''}`
    + `<button type="button" class="epb-x" data-x="${esc(k)}" tabindex="-1" aria-label="${esc(T('{name} entfernen').replace('{name}', lbl(k)))}">${icon('close-x', 'rte-icon')}</button></span>`;
  function render(focusKey) {
    barEl.innerHTML = st.toolbar.map((g, gi) => `<div class="epb-group${sel === gi ? ' is-sel' : ''}" role="group" tabindex="-1" data-g="${gi}" aria-label="${esc(T('Gruppe {n}').replace('{n}', gi + 1))}">`
      + `<div class="epb-chips">${g.map((k, i) => chip(k, gi, i)).join('') || `<span class="epb-empty">${esc(T('Werkzeuge hierher'))}</span>`}</div>`
      + `<div class="epb-gtools"><button type="button" data-gmove="-1" aria-label="${esc(T('Gruppe nach links'))}" title="${esc(T('Gruppe nach links'))}"${gi === 0 ? ' disabled' : ''}>${icon('chevron-left', 'rte-icon')}</button>`
      + `<button type="button" data-gmove="1" aria-label="${esc(T('Gruppe nach rechts'))}" title="${esc(T('Gruppe nach rechts'))}"${gi === st.toolbar.length - 1 ? ' disabled' : ''}>${icon('chevron-right', 'rte-icon')}</button>`
      + `<button type="button" data-gdel aria-label="${esc(T('Gruppe entfernen'))}" title="${esc(T('Gruppe entfernen'))}">${icon('close-x', 'rte-icon')}</button></div></div>`).join('')
      + `<button type="button" class="epb-add" data-gadd>${icon('plus', 'rte-icon')}<span>${esc(T('Gruppe hinzufügen'))}</span></button>`
      + `<div class="epb-group epb-group--more${sel === 'more' ? ' is-sel' : ''}" role="group" tabindex="-1" data-g="more" aria-label="${esc(T('Im Menü „⋯“'))}">`
      + `<p class="epb-more-h">${icon('more', 'rte-icon')}<span>${esc(T('Im Menü „⋯“'))}</span></p>`
      + `<div class="epb-chips">${st.more.map((k, i) => chip(k, 'more', i)).join('') || `<span class="epb-empty">${esc(T('Seltenes hierher (nur Knöpfe)'))}</span>`}</div></div>`;
    const u = used();
    const groups = {};
    for (const c of data.catalog || []) (groups[c.group] ||= []).push(c);
    palEl.innerHTML = Object.entries(groups).map(([g, list]) => `<div class="epb-pgroup"><h4>${esc(g)}</h4><div class="epb-tools">`
      + list.map(c => `<button type="button" class="epb-tool${u.has(c.key) ? ' is-used' : ''}${c.optin ? ' is-optin' : ''}" draggable="true" data-tool="${esc(c.key)}" aria-pressed="${u.has(c.key)}"
          title="${esc(c.label)}${c.optin ? ' – ' + esc(T('nur bewusst einschalten')) : ''}">${icon(c.icon, 'rte-icon')}<span>${esc(c.label)}</span>${c.kind === 'menu' ? `<span class="epb-chip__caret" aria-hidden="true">${icon('chevron', 'rte-icon')}</span>` : ''}${u.has(c.key) ? `<span class="epb-ok" aria-hidden="true">${icon('check-mark', 'rte-icon')}</span>` : ''}</button>`).join('')
      + '</div></div>').join('');
    if (focusKey) $(`.epb-chip[data-k="${CSS.escape(focusKey)}"]`, barEl)?.focus();
  }

  // ---------------------------------------------------------------- Klicks
  root.addEventListener('click', async e => {
    const t = e.target;
    const x = t.closest('[data-x]');
    if (x) { const k = x.dataset.x; removeKey(k); commit(); say(T('{name} entfernt').replace('{name}', lbl(k))); return; }
    const tool = t.closest('[data-tool]');
    if (tool) {
      const k = tool.dataset.tool;
      place(k, sel);
      commit();
      say(T('{name} in {where}').replace('{name}', lbl(k)).replace('{where}', sel === 'more' ? T('Menü „⋯“') : T('Gruppe {n}').replace('{n}', sel + 1)));
      return;
    }
    const gm = t.closest('[data-gmove]');
    if (gm) {
      const gi = +gm.closest('[data-g]').dataset.g, to = gi + +gm.dataset.gmove;
      if (to < 0 || to >= st.toolbar.length) return;
      [st.toolbar[gi], st.toolbar[to]] = [st.toolbar[to], st.toolbar[gi]];
      sel = to; commit(); $(`.epb-group[data-g="${to}"] [data-gmove="${gm.dataset.gmove}"]`, barEl)?.focus();
      return;
    }
    if (t.closest('[data-gdel]')) {
      const gi = +t.closest('[data-g]').dataset.g;
      st.toolbar.splice(gi, 1); sel = Math.max(0, gi - 1); commit(); say(T('Gruppe entfernt'));
      return;
    }
    if (t.closest('[data-gadd]')) { st.toolbar.push([]); sel = st.toolbar.length - 1; commit(); say(T('Neue Gruppe – jetzt Werkzeuge anklicken')); return; }
    const tpl = t.closest('[data-epb-tpl]');
    if (tpl) {
      const v = data.templates?.[tpl.dataset.epbTpl];
      if (!v) return;
      const ask = window.CMSAdmin?.bar?.ask;
      if (ask && !(await ask({ title: T('Leiste durch die Vorlage ersetzen?'), ok: T('Ersetzen') }))) return;
      st = { toolbar: JSON.parse(JSON.stringify(v.toolbar || [])), more: [...(v.more || [])] };
      sel = 0; commit(); say(T('Vorlage übernommen'));
      return;
    }
    const g = t.closest('.epb-group');
    if (g) { sel = g.dataset.g === 'more' ? 'more' : +g.dataset.g; $$('.epb-group', barEl).forEach(x => x.classList.toggle('is-sel', x === g)); }
  });

  // ---------------------------------------------------------------- Tastatur
  barEl.addEventListener('keydown', e => {
    const c = e.target.closest('.epb-chip');
    if (!c || e.target !== c) return;
    const k = c.dataset.k, g = c.dataset.g === 'more' ? 'more' : +c.dataset.g, i = +c.dataset.i;
    if (e.key === 'Delete' || e.key === 'Backspace') {
      e.preventDefault();
      const next = c.nextElementSibling?.dataset.k || c.previousElementSibling?.dataset.k;
      removeKey(k); commit(next); say(T('{name} entfernt').replace('{name}', lbl(k)));
      return;
    }
    if (e.altKey && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
      e.preventDefault();
      const dir = e.key === 'ArrowLeft' ? -1 : 1;
      // Reihenfolge aller Plätze: Gruppen nacheinander, dann „⋯“
      const order = [...st.toolbar.map((_, gi) => gi), 'more'];
      const list = g === 'more' ? st.more : st.toolbar[g];
      if ((dir < 0 && i > 0) || (dir > 0 && i < list.length - 1)) {
        list.splice(i, 1); list.splice(i + dir, 0, k);
      } else {
        let oi = order.indexOf(g) + dir;
        while (oi >= 0 && oi < order.length && order[oi] === 'more' && isMenu(k)) oi += dir;
        if (oi < 0 || oi >= order.length) return;
        const to = order[oi];
        removeKey(k);
        const target = to === 'more' ? st.more : st.toolbar[to];
        if (dir > 0) target.unshift(k); else target.push(k);
        sel = to;
      }
      commit(k);
      say(T('{name} verschoben').replace('{name}', lbl(k)));
      return;
    }
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      e.preventDefault();
      const all = $$('.epb-chip', barEl), n = all.indexOf(c) + (e.key === 'ArrowLeft' ? -1 : 1);
      all[n]?.focus();
    }
  });

  // ---------------------------------------------------------------- Ziehen
  let dragKey = null;
  root.addEventListener('dragstart', e => {
    const src = e.target.closest?.('[data-k], [data-tool]');
    if (!src) return;
    dragKey = src.dataset.k || src.dataset.tool;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', 'epb:' + dragKey);
    src.classList.add('is-dragging');
  });
  root.addEventListener('dragend', e => { e.target.closest?.('.is-dragging')?.classList.remove('is-dragging'); $$('.is-drop', barEl).forEach(x => x.classList.remove('is-drop')); dragKey = null; });
  const dropIndex = (grp, x, y) => {
    const chips = $$('.epb-chip', grp);
    for (let i = 0; i < chips.length; i++) {
      const r = chips[i].getBoundingClientRect();
      if (y < r.bottom && (y < r.top || x < r.left + r.width / 2)) return i;
    }
    return chips.length;
  };
  barEl.addEventListener('dragover', e => {
    const grp = e.target.closest('.epb-group');
    if (!grp || !dragKey) return;
    if (grp.dataset.g === 'more' && isMenu(dragKey)) return;
    e.preventDefault();
    $$('.is-drop', barEl).forEach(x => { if (x !== grp) x.classList.remove('is-drop'); });
    grp.classList.add('is-drop');
  });
  barEl.addEventListener('drop', e => {
    const grp = e.target.closest('.epb-group');
    if (!grp || !dragKey) return;
    e.preventDefault();
    const g = grp.dataset.g === 'more' ? 'more' : +grp.dataset.g;
    place(dragKey, g, dropIndex(grp, e.clientX, e.clientY));
    const k = dragKey;
    commit(k);
    say(T('{name} verschoben').replace('{name}', lbl(k)));
  });
  // Ziehen auf „Gruppe hinzufügen“ legt eine neue Gruppe an
  barEl.addEventListener('dragover', e => { if (e.target.closest('[data-gadd]') && dragKey) e.preventDefault(); });
  barEl.addEventListener('drop', e => {
    if (!e.target.closest('[data-gadd]') || !dragKey) return;
    e.preventDefault();
    st.toolbar.push([]);
    const k = dragKey;
    place(k, st.toolbar.length - 1);
    commit(k);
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
    const name = form.querySelector('[name=name]')?.value || location.pathname.split('/').pop() || 'profil';
    const label = form.querySelector('[name=label]')?.value || name;
    const arr = a => '[' + a.map(x => `'${x}'`).join(', ') + ']';
    const { heads } = caps();
    return `'editor_profiles' => [\n    '${name}' => [\n        'label' => '${label.replace(/'/g, "\\'")}',\n        'toolbar' => [${st.toolbar.filter(g => g.length).map(arr).join(', ')}],\n        'more' => ${arr(st.more)},\n`
      + `        'headings' => [${heads.join(', ')}],\n        'styles' => ${!!setting('styles')}, 'listformats' => ${!!setting('listformats')}, 'linkformats' => ${!!setting('linkformats')},\n    ],\n],`;
  };
  function preview() {
    if (!box || !window.CMSAdmin?.Rich?.setProfile) return;
    const { caps: tools, heads } = caps();
    window.CMSAdmin.Rich.setProfile('__preview', { label: '', tools, toolbar: st.toolbar.filter(g => g.length), more: st.more, headings: heads.length ? heads : [2, 3, 4] });
    const old = $('.rte-area', box);
    if (old?._tt) old._tt.destroy();
    box.innerHTML = html0;
    window.CMSAdmin.init(box);
    const php = $('[data-epb-php] code', form);
    if (php) php.textContent = phpOf();
    stored();
  }
  const stored = () => {
    const out = $('[data-epb-stored] code', form);
    const hid = $('input[type=hidden]', box);
    if (out && hid) out.textContent = hid.value || $('.rte-area', box)?._tt?.html || $('.rte-area', box)?.innerHTML || '';
  };
  box?.addEventListener('input', stored);
  form.addEventListener('change', e => { if (e.target.matches('[data-ep-tool]')) preview(); });
  form.addEventListener('input', e => { if (e.target.matches('[name=name],[name=label]')) { const php = $('[data-epb-php] code', form); if (php) php.textContent = phpOf(); } });

  render();
  preview();
}
