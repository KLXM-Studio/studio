/*
 * „Adresse auch anpassen?“ – Rückfrage, wenn sich der Titel einer Seite oder eines Eintrags ändert (Core, Teil von admin.js
 * und der Seiteneinstellungen auf der Website). Ohne Rückfrage liefen Titel und Adresse sonst still auseinander.
 *
 *  - Nie veröffentlicht und Adresse stammt noch aus dem Titel: Adresse wird still mitgeführt (es gibt noch keine Links).
 *  - Sonst: Hinweis am Titelfeld (beim Verlassen des Feldes, kein Popup) mit „Anpassen“ und „Beibehalten“ – samt Folgen:
 *    Weiterleitung (Website live, automatische Weiterleitungen an), Bruch alter Links, Anzahl der Unterseiten.
 *  - Von Hand gewählte Adresse (≠ Adresse aus dem bisherigen Titel): Rückfrage trotzdem, „Beibehalten“ ist vorausgewählt.
 *  - „Beibehalten“ gilt, bis sich der Titel erneut ändert.
 *
 * attachSlugSuggest({ title, slug, published, autoRedirect, children, prefix, tr, kind })
 *   title/slug: Eingabefelder; tr(key, params) → Text (Schlüssel siehe TEXT); kind: 'page' | 'entry'.
 * Für Formulare der Verwaltung: initSlugSuggest(root) liest data-slug-suggest (JSON) am Adressfeld.
 */
import { esc } from './_html.js';
import { t } from './_i18n.js';

/** Wie Core\Pages::slugify (Umlaute ausgeschrieben, Akzente entfernt) – der Server bereinigt endgültig */
export const slugify = s => String(s).toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
  .replace(/[’'´`]/g, '').replace(/ł/g, 'l').replace(/ø/g, 'o').replace(/æ/g, 'ae').replace(/œ/g, 'oe').replace(/đ/g, 'd')
  .normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

export const TEXT = {
  ask: 'Adresse auch anpassen?',
  apply: 'Anpassen',
  keep: 'Beibehalten',
  redirect: 'Die alte Adresse leitet automatisch weiter.',
  break: 'Achtung: Unter der alten Adresse ist die Seite danach nicht mehr erreichbar – alte Links funktionieren nicht mehr.',
  breakEntry: 'Achtung: Unter der alten Adresse ist der Eintrag danach nicht mehr erreichbar – alte Links funktionieren nicht mehr.',
  children: 'Ändert auch die Adressen von {n} Unterseiten.',
  child: 'Ändert auch die Adresse der Unterseite.',
  manual: 'Die jetzige Adresse wurde von Hand gewählt.',
  done: 'Adresse angepasst – wirksam mit „Speichern“.',
};

export function attachSlugSuggest({ title, slug, published = false, autoRedirect = false, children = 0, prefix = '', tr = null, kind = 'page' }) {
  if (!title || !slug || title.dataset.slugSuggest) return;
  title.dataset.slugSuggest = '1';
  const T = tr || ((k, p) => t(TEXT[k], p));
  const startSlug = slug.value.trim();
  let lastTitle = title.value;                // Titel, zu dem die Adresse zuletzt passte bzw. entschieden wurde
  let declined = null;                         // „Beibehalten“ für diesen Titel
  const box = document.createElement('div');
  box.className = 'slug-suggest';
  box.setAttribute('role', 'status');
  box.hidden = true;
  title.insertAdjacentElement('afterend', box);

  const hide = () => { box.hidden = true; box.innerHTML = ''; };
  const set = v => { slug.value = v; slug.dispatchEvent(new Event('input', { bubbles: true })); };

  function check() {
    const want = slugify(title.value);
    const cur = slug.value.trim();
    if (!want || want === cur || title.value === declined) { if (want === cur) hide(); return; }
    const fromTitle = cur === '' || cur === slugify(lastTitle) || cur === startSlug && startSlug === slugify(lastTitle);
    // Noch nie online und Adresse folgt dem Titel: still mitführen
    if (!published && fromTitle) { if (cur !== '') set(want); lastTitle = title.value; hide(); return; }
    const notes = [];
    if (!fromTitle) notes.push(T('manual'));
    if (published) notes.push(autoRedirect ? T('redirect') : T(kind === 'entry' ? 'breakEntry' : 'break'));
    if (children > 0) notes.push(children === 1 ? T('child') : T('children', { n: children }));
    box.innerHTML = `<p class="slug-suggest__q"><strong>${esc(T('ask'))}</strong>
      <span class="slug-suggest__path"><code>${esc(prefix + cur)}</code> → <code>${esc(prefix + want)}</code></span></p>
      ${notes.length ? `<p class="slug-suggest__note">${notes.map(esc).join(' ')}</p>` : ''}
      <p class="slug-suggest__act">
        <button type="button" class="adm-btn adm-btn--small${fromTitle ? ' adm-btn--primary' : ''}" data-sg-apply>${esc(T('apply'))}</button>
        <button type="button" class="adm-btn adm-btn--small${fromTitle ? '' : ' adm-btn--primary'}" data-sg-keep>${esc(T('keep'))}</button></p>`;
    box.hidden = false;
    box.querySelector('[data-sg-apply]').addEventListener('click', () => {
      set(want); lastTitle = title.value; declined = null;
      box.innerHTML = `<p class="slug-suggest__note">${esc(T('done'))}</p>`;
      slug.focus();
    });
    box.querySelector('[data-sg-keep]').addEventListener('click', () => { declined = title.value; hide(); title.focus(); });
  }
  title.addEventListener('change', check);
  slug.addEventListener('input', e => { if (e.isTrusted) hide(); });   // Adresse selbst bearbeitet: keine Rückfrage mehr dazu
}

/** Formulare der Verwaltung: <input id="slug" data-slug-suggest='{"title":"#title","published":true,…}'> */
export function initSlugSuggest(root = document) {
  root.querySelectorAll('[data-slug-suggest]').forEach(slug => {
    let o = {};
    try { o = JSON.parse(slug.dataset.slugSuggest || '{}'); } catch { return; }
    const form = slug.form || root;
    const title = o.title ? form.querySelector(o.title) : null;
    attachSlugSuggest({ title, slug, published: !!o.published, autoRedirect: !!o.autoRedirect, children: +o.children || 0, prefix: o.prefix || '', kind: o.kind || 'page' });
  });
}
