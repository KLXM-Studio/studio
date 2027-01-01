/*
 * Rich-Text-Formatierung (Core, Teil von admin.js) – eine Logik für alle Formatierungsleisten:
 * Formularfelder (.rte in Verwaltung, Block-Seitenleiste, Eintrags-Seitenleiste), schwebende Leiste beim direkten Bearbeiten
 * auf der Website (editor.js, _entry_edit.js – Leiste in der Shadow-DOM-Ebene, Text im Theme-Dokument).
 *
 * Leiste: „Stil ▾“ (Normal, Hervorgehoben, Klein, Hinweis-Box, H2–H4, Zitat) · Fett · Kursiv · Marker · „Farbe ▾“ · Link
 *         · Listen · „⋯“ (Hochgestellt, Tiefgestellt, Einrücken, Link entfernen, Formatierung entfernen, Markdown einfügen …) · KI.
 *         Schmale Bildschirme (≤ 560 px): Listen wandern ins Menü „⋯“ (Überlauf).
 * Tastatur: ⌘/Strg+B, +I, +K (Link), +⇧+H (Marker), Alt+F10 (zur Leiste), in Menüs ↑/↓/Pos1/Ende, Esc zurück in den Text.
 * Einfügen: immer als reiner Text – außer der Text sieht eindeutig nach Markdown aus (und die Zwischenablage hat keine echte
 * Formatierung): dann umgewandelt (_markdown.js), mit Hinweis „Als Text einfügen“; ⌘/Strg+Z macht es ebenfalls rückgängig.
 * Ergebnis (Whitelist Core\Sanitizer, keine style-Attribute): <p class="t-lead|t-small|t-note|t-tip|t-warn|t-kicker|t-center">, <span class="c-…">, <mark>, <sup>, <sub>.
 * Farben: auf der Website aus den Theme-Variablen --rt-accent … (Kontrast gegen den echten Hintergrund), in Formularen aus der
 * Palette <script id="cms-rich"> (Core\RichText). Zu geringer Kontrast wird im Farbmenü angezeigt.
 */
import { t } from './_i18n.js';
import { aiBarHtml, aiExec } from './_ai.js';
import { openLinkPicker, normalizeTel } from './_links.js';
import { layerBox, selOf } from './_shadow.js';
import { looksLike, htmlIsPlain, toHtml, openImport, pasteTip, hideTip } from './_markdown.js';
import { esc } from './_html.js';
import { icon } from './_rte_icons.js';
import { lazy } from './_lazy.js';

const d = document;
const $$ = (s, c = d) => [...c.querySelectorAll(s)];

// Absatzstile, Farben, Listen- und Linkformate kommen aus dem Kit (Core\TextFormats → RichText::clientScript, palette().text);
// BASE_STYLES/COLORS nur als Rückfall ohne Konfiguration (gleich den Formaten des Kerns)
const BASE_STYLES = [
  // [Wert, Name im Menü, Kurzname in der Leiste, Erläuterung]
  ['p', 'Normaler Text', 'Normal', ''],
  ['t-lead', 'Hervorgehoben', 'Hervorgeh.', 'Größerer Text, keine Überschrift'],
  ['t-small', 'Klein', 'Klein', 'Kleingedrucktes, Anmerkungen'],
  ['t-note', 'Hinweis-Box', 'Hinweis', 'Abgesetzter Kasten'],
  ['t-tip', 'Tipp-Box', 'Tipp', 'Grüner Kasten für Tipps'],
  ['t-warn', 'Achtung-Box', 'Achtung', 'Kasten für Warnungen'],
  ['t-kicker', 'Dachzeile', 'Dachzeile', 'Kleine Zeile über einer Überschrift'],
  ['t-center', 'Zentriert', 'Zentriert', 'Mittig gesetzter Absatz'],
  ['h2', 'Überschrift H2', 'H2', ''],
  ['h3', 'Zwischenüberschrift H3', 'H3', ''],
  ['h4', 'Unterüberschrift H4', 'H4', ''],
  ['blockquote', 'Zitat', 'Zitat', ''],
];
const COLORS = ['accent', 'muted', 'success', 'warning', 'danger'];
const textCfg = () => palette().text || null;
/** Menü „Absatzstil“: Normal, Absatzstile des Kits, H2–H4, Zitat */
function styleList() {
  const c = textCfg();
  if (!c) return BASE_STYLES;
  return [BASE_STYLES[0], ...c.paragraphs.map(([v, l, sh, h]) => [v, l, sh, h]), ...BASE_STYLES.filter(x => HEADINGS.includes(x[0]) || x[0] === 'blockquote')];
}
/**
 * Menü „Absatzstil“ gegliedert: Normaler Text · Überschriften (H2–H4, Überschriftenstile des Kits) · Text (Hervorgehoben, Klein,
 * Dachzeile, Zentriert …) · Kästen (Hinweis, Tipp, Achtung) · Aus dem Kit (eigene Absatzstile) · Zitat. Leere Abschnitte entfallen.
 */
function styleMenu(prof = profile()) {
  const sec = (label, rows) => rows.length ? `<p class="rte-menu__h" role="presentation">${esc(t(label))}</p>` + rows.join('') : '';
  const it = ([v, label, , hint]) => item('style:' + v, label, { radio: 1, hint, cls: 'rte-mi rte-mi--' + v });
  const c = textCfg(), styles = prof.has('styles');
  const paras = (!styles ? [] : c ? c.paragraphs : BASE_STYLES.filter(x => x[0].startsWith('t-')).map(x => [...x, ['t-note', 't-tip', 't-warn'].includes(x[0]) ? 'box' : 'text']))
    .filter(x => !(x[0] === 't-center' && prof.has('align') && Rich.kind() === 'tiptap'));   // Ausrichtung (Kern, auch für Überschriften) ersetzt den Kit-Stil
  const heads = !prof.has('heading') ? [] : BASE_STYLES.filter(x => HEADINGS.includes(x[0]) && prof.headings.includes(+x[0][1])).map(it)
    .concat(styles ? headStyles().map(([v, label, , hint]) => item('hstyle:' + v, label, { radio: 1, hint: hint || t('Stil der Überschrift'), cls: 'rte-mi rte-mi--' + v })) : []);
  const quote = prof.has('quote') && !prof.inBar?.('quote') ? BASE_STYLES.filter(x => x[0] === 'blockquote').map(it) : [];
  return it(BASE_STYLES[0])
    + sec('Überschriften', heads)
    + sec('Text', paras.filter(x => x[4] === 'text').map(it).concat(quote))
    + sec('Kästen', paras.filter(x => x[4] === 'box').map(it))
    + sec('Aus dem Kit', paras.filter(x => x[4] === 'kit' || x[4] === undefined).map(it));
}
const pStyles = () => styleList().map(x => x[0]).filter(v => v !== 'p' && v !== 'blockquote' && !HEADINGS.includes(v));
const colorNames = () => palette().colors.map(c => c.name);
const headStyles = () => textCfg()?.headings || [];
const listFormats = () => textCfg()?.lists || [['check', 'Häkchen-Liste', 'Häkchen-Liste', '', 'ul']];
const linkFormats = () => textCfg()?.links || [];
// Textauszeichnungen des Kits: [klasse, Name, Kurzname, Erläuterung, Gruppe, Farbkreis, Variable, Schriftstapel]
const inlineFormats = () => textCfg()?.inline || [];
/** Schrift einer Auszeichnung für Vorschau und Formularfelder: Variable des Kits mit Schriftstapel als Rückfall */
const inlineFont = r => (r[6] ? `var(${r[6]}${r[7] ? ', ' + r[7] : ''})` : r[7] || '');
const HEADINGS = ['h2', 'h3', 'h4'];
const MARK = '#010203';   // Hilfsfarbe: execCommand('foreColor') markiert die Auswahl, danach Klasse statt <font>
// E-Mail-, Web-Adressen und Telefonnummern erkennen: markiert + „Link“ → sofort Link; beim Tippen nach Leerzeichen/Satzzeichen/Enter automatisch
const EMAIL = /^[\p{L}\p{N}_.+-]+@[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*\.[\p{L}]{2,}$/iu;
// Umlaut-/IDN-Domains (müller.de) zählen mit – Buchstaben aller Schriften (\p{L})
const URL_RE = /^(?:https?:\/\/[^\s<>"]+|www\.[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)+(?:[/?#][^\s<>"]*)?)$/iu;
const DOMAIN = /^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*\.[\p{L}]{2,}(?:[/?#][^\s<>"]*)?$/iu;   // nur bei Markierung: klxm.de/kit
// Telefon: beginnt mit + oder 0 (auch „(0…)“), Ziffern mit Leerzeichen, / - . ( ) – 6 bis 15 Ziffern (keine Jahreszahlen, Preise o. Ä.)
const TEL = /^(?:\+|00|\(?0)[\d\s/().-]*\d$/;
const TEL_END = /(?:\+|\(?0)[\d\s/().-]*\d$/;
const telOk = v => { const n = v.replace(/\D/g, '').length; return n >= 6 && n <= 15 && !/\d{1,2}\.\d{1,2}\.\d{2,4}$/.test(v) && !/\s{2,}/.test(v); };
const END = /(?:[\p{L}\p{N}_.+-]+@[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*\.[\p{L}]{2,}|https?:\/\/[^\s<>"]+|www\.[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)+(?:[/?#][^\s<>"]*)?)$/iu;
/** Link-Ziel zu einer Adresse im Text (E-Mail → mailto:, www./Domain → https://) – sonst null */
function hrefFor(text, domains = false) {
  const v = String(text || '').trim();
  if (EMAIL.test(v)) return 'mailto:' + v;
  if (URL_RE.test(v)) return /^https?:/i.test(v) ? v : 'https://' + v;
  if (TEL.test(v) && telOk(v)) { const r = normalizeTel(v); if (r.href) return r.href; }
  if (domains && DOMAIN.test(v) && !/^\d+(\.\d+)+$/.test(v)) return 'https://' + v;
  return null;
}
/** Text vor offset im Textknoten auf eine Adresse am Ende prüfen und als Link einpacken (nicht in vorhandenen Links) */
function linkifyBefore(area, node, offset, tel = false, punct = false) {
  if (!node || node.nodeType !== 3 || !area.contains(node)) return false;
  for (let n = node.parentNode; n && n !== area; n = n.parentNode) if (n.tagName === 'A') return false;
  const before = node.data.slice(0, offset).replace(/[\s.,;:!?)\]'"»“]+$/, '');
  let m = before.match(END);
  if (!m && tel) {
    // Längste passende Nummer am Ende (z. B. „Tel. 02841 35656“ → „02841 35656“)
    const t2 = before.match(TEL_END);
    if (t2) { let v = t2[0].replace(/^[\s/.-]+/, ''); while (v && !(TEL.test(v) && telOk(v))) v = v.replace(/^\S+\s*/, ''); if (v) m = [v]; }
  }
  if (!m || /[\w.+@/-]/.test(before.charAt(before.length - m[0].length - 1) || ' ')) return false;
  const href = hrefFor(m[0]); if (!href) return false;
  if (punct && /^https?:/i.test(href)) return false;   // ? : ; ! ) können in Web-Adressen stehen – dort erst bei Leerzeichen/Enter
  const r = d.createRange();
  r.setStart(node, before.length - m[0].length); r.setEnd(node, before.length);
  const a = d.createElement('a'); a.setAttribute('href', href);
  r.surroundContents(a);
  return true;
}
const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
const MOD = isMac ? '⌘' : 'Strg+';
const kbd = (k, shift) => `${MOD}${shift ? (isMac ? '⇧' : 'Umschalt+') : ''}${k}`;
const ariaKeys = (k, shift) => `Meta+${shift ? 'Shift+' : ''}${k} Control+${shift ? 'Shift+' : ''}${k}`;

const rangeIn = area => { const s = selOf(area); if (!s.rangeCount) return null; const r = s.getRangeAt(0); return area.contains(r.commonAncestorContainer) ? r : null; };
const up = (area, test) => { let n = selOf(area).anchorNode; while (n && n !== area) { if (n.nodeType === 1 && test(n)) return n; n = n.parentNode; } return null; };
const unwrap = el => { const p = el.parentNode; if (!p) return; while (el.firstChild) p.insertBefore(el.firstChild, el); el.remove(); };
const colorOf = el => [...el.classList].find(c => /^c-/.test(c))?.slice(2) || '';
const isColor = el => el.tagName === 'SPAN' && !!colorOf(el);

/** node aus einem Vorfahren heben: Vorfahr wird davor/danach geteilt (Farbe/Marker nur für einen Teil entfernen) */
function lift(node, anc) {
  const r = d.createRange();
  r.setStart(anc, 0); r.setEndBefore(node);
  const pre = r.extractContents();
  if (pre.textContent) { const a = anc.cloneNode(false); a.append(pre); anc.before(a); }
  r.setStartAfter(node); r.setEnd(anc, anc.childNodes.length);
  const post = r.extractContents();
  if (post.textContent) { const b = anc.cloneNode(false); b.append(post); anc.after(b); }
  unwrap(anc);
}
/** Liegt jeder sichtbare Text der Auswahl in einem passenden Element? */
function allIn(area, r, test) {
  const w = d.createTreeWalker(r.commonAncestorContainer.nodeType === 1 ? r.commonAncestorContainer : r.commonAncestorContainer.parentNode, NodeFilter.SHOW_TEXT);
  let any = false;
  for (let n = w.nextNode(); n; n = w.nextNode()) {
    if (!r.intersectsNode(n) || !n.textContent.trim()) continue;
    any = true;
    let p = n.parentNode, ok = false;
    while (p && p !== area) { if (p.nodeType === 1 && test(p)) { ok = true; break; } p = p.parentNode; }
    if (!ok) return false;
  }
  return any;
}
/** Auswahl mit Hilfsfarbe markieren → Liste der <font>-Elemente (von execCommand exakt um die Auswahl gelegt) */
function markSelection(area) {
  $$('font', area).forEach(unwrap);
  d.execCommand('styleWithCSS', false, false);
  d.execCommand('foreColor', false, MARK);
  return $$('font', area);
}
function selectNodes(area, nodes) {
  if (!nodes.length) return;
  const r = d.createRange(); r.setStartBefore(nodes[0]); r.setEndAfter(nodes[nodes.length - 1]);
  const s = selOf(area); s.removeAllRanges(); s.addRange(r);
}

// ------------------------------------------------------------------ Palette und Kontrast
let PAL;
function palette() {
  if (PAL === undefined) { try { PAL = JSON.parse(d.getElementById('cms-rich')?.textContent || 'null'); } catch { PAL = null; } }
  return PAL || { colors: COLORS.map(n => ({ name: n, label: n, light: '#555555', dark: '#BBBBBB' })), bg: ['#FFFFFF', '#121212'] };
}
const colorLabel = n => palette().colors.find(c => c.name === n)?.label || n;
function parseColor(s) {
  s = String(s || '').trim();
  let m = s.match(/^#([0-9a-f]{6})$/i);
  if (m) return [0, 2, 4].map(i => parseInt(m[1].slice(i, i + 2), 16)).concat(1);
  m = s.match(/^rgba?\(([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,\s/]+([\d.]+%?))?\)$/);
  if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : parseFloat(m[4]) / (m[4].endsWith('%') ? 100 : 1)];
  m = s.match(/^color\(srgb\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)(?:\s*\/\s*([\d.]+%?))?\)$/);
  if (m) return [m[1] * 255, m[2] * 255, m[3] * 255, m[4] === undefined ? 1 : parseFloat(m[4]) / (m[4].endsWith('%') ? 100 : 1)];
  return null;
}
const lum = c => { const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
let probe = null;
/** Beliebigen CSS-Farbwert (auch var()/color-mix()) in RGB auflösen – Hilfselement in der CMS-Ebene, nicht im Text */
function resolve(css) {
  if (!css) return null;
  const direct = parseColor(css);
  if (direct) return direct;
  if (!probe) { probe = d.createElement('span'); probe.hidden = true; layerBox().append(probe); }
  probe.style.color = ''; probe.style.color = css;
  return parseColor(getComputedStyle(probe).color);
}
/** Hintergrund hinter dem Text (null: Bild dahinter – keine verlässliche Prüfung) */
function bgOf(el) {
  for (let n = el; n; n = n.parentElement || n.getRootNode?.().host || null) {
    if (n.nodeType !== 1) continue;
    const cs = getComputedStyle(n);
    if (cs.backgroundImage && cs.backgroundImage !== 'none' && /url\(/.test(cs.backgroundImage)) return null;
    const c = parseColor(cs.backgroundColor);
    if (c && c[3] > 0.5) return c;
  }
  return [255, 255, 255, 1];
}
const inForm = area => !!area.closest('.rte');
/** Dunkle Darstellung der Verwaltung (Formularfelder) */
function adminDark(area) {
  const c = parseColor(getComputedStyle(area).backgroundColor) || bgOf(area);
  return c ? lum(c) < 0.2 : false;
}
/** Farben + Kontrast für die Leiste: [{name, label, css, ratio, ok}] */
function colorsFor(area) {
  const pal = palette();
  if (inForm(area)) {
    const dark = adminDark(area);
    return pal.colors.map(c => {
      const rl = ratio(parseColor(c.light), parseColor(pal.bg[0])), rd = pal.dark === false ? 21 : ratio(parseColor(c.dark), parseColor(pal.bg[1]));
      const r = Math.min(rl, rd);
      return { name: c.name, label: c.label, css: dark ? c.dark : c.light, ratio: r, ok: r >= 4.5, where: rl < 4.5 ? t('auf hellem Hintergrund') : t('im dunklen Farbschema') };
    });
  }
  const cs = getComputedStyle(area.parentElement || area);
  const bg = bgOf(area);
  return pal.colors.map(c => {
    const v = cs.getPropertyValue('--rt-' + c.name).trim();
    const rgb = /^currentcolor$/i.test(v) ? parseColor(getComputedStyle(area).color) : resolve(v) || parseColor(c.light);
    const r = bg && rgb ? ratio(rgb, bg) : 21;
    return { name: c.name, label: c.label, css: rgb ? `rgb(${rgb.slice(0, 3).map(Math.round).join(' ')})` : c.light, ratio: r, ok: r >= 4.5, where: t('auf diesem Hintergrund') };
  });
}
/** Formularfelder: Palette als Variablen (CSSOM, CSP-konform) – admin.css färbt .c-* damit */
function paintArea(area) {
  if (!inForm(area) || area._rtePainted) return;
  area._rtePainted = true;
  const box = area.closest('.rte');   // am Container: .rte-area schaltet per CSS auf die Dunkel-Werte um
  for (const c of palette().colors) { box.style.setProperty('--rt-' + c.name + '-l', c.light); box.style.setProperty('--rt-' + c.name + '-d', c.dark); }
}

// ------------------------------------------------------------------ Leiste (HTML)
const btn = (cmd, label, title, o = {}) => `<button type="button" data-cmd="${cmd}" aria-label="${esc(t(title))}${o.keys ? ' (' + o.keys + ')' : ''}" title="${esc(t(title))}${o.keys ? ' (' + o.keys + ')' : ''}"`
  + `${o.pressed ? ' aria-pressed="false"' : ''}${o.aria ? ` aria-keyshortcuts="${o.aria}"` : ''}${o.cls ? ` class="${o.cls}"` : ''}>${label}</button>`;
// Erläuterung (hint) nur als Tooltip und für Screenreader (aria-description) – das Menü bleibt kompakt und einzeilig
const item = (cmd, label, o = {}) => `<button type="button" role="${o.radio ? 'menuitemradio' : 'menuitem'}" tabindex="-1" data-cmd="${cmd}"${o.radio ? ' aria-checked="false"' : ''}${o.cls ? ` class="${o.cls}"` : ''}`
  + `${o.hint ? ` title="${esc(t(o.hint))}" aria-description="${esc(t(o.hint))}"` : ''}>`
  + `${o.pre || ''}<span class="rte-mi__t">${esc(t(label))}</span>${o.post || ''}</button>`;
// aria: eigener zugänglicher Name – muss den sichtbaren Text enthalten (WCAG 2.5.3), z. B. „Normal (Absatzstil)“
const menuBtn = (name, label, title, extra = '', aria = '') => `<button type="button" class="rte-mbtn rte-mbtn--${name}" data-menu="${name}" aria-haspopup="menu" aria-expanded="false" aria-controls="" aria-label="${esc(aria || t(title))}" title="${esc(t(title))}">${label}${icon('chevron', 'rte-icon rte-caret')}</button>${extra}`;

/*
 * Editor-Profile (Core\EditorProfiles, JSON cms-rich → profiles): welche Werkzeuge die Leiste zeigt. Ohne Angabe „standard“;
 * ohne Profil-Daten (ältere Seiten) alle Werkzeuge.
 */
const ALL_TOOLS = ['heading', 'styles', 'quote', 'bold', 'italic', 'mark', 'color', 'inline', 'superscript', 'subscript', 'clear', 'bullet', 'ordered',
  'checklist', 'dl', 'listformats', 'link', 'linkformats', 'markdown', 'source', 'ai'];
// Leiste ohne Profil-Daten (ältere Seiten): wie das Kern-Profil „standard“
const STD_BAR = { toolbar: [['style'], ['bold', 'italic', 'mark', 'color', 'inline', 'clear'], ['link'], ['bullet', 'ordered', 'checklist', 'listmenu'], ['superscript', 'subscript'], ['ai']],
  more: ['quote', 'dl', 'markdown', 'note', 'source'] };
function profile(name) {
  const all = palette().profiles;
  const p = all ? (all[name || 'standard'] || all.standard) : null;
  const tools = new Set(p ? p.tools : ALL_TOOLS);
  const toolbar = p?.toolbar || STD_BAR.toolbar, more = p?.more || STD_BAR.more;
  const bar = new Set(toolbar.flat());
  return { name: p ? (all[name] ? name : 'standard') : 'standard', tools, toolbar, more, headings: p?.headings || [2, 3, 4], hints: p ? p.hints !== false : true,
    has: k => tools.has(k), inBar: k => bar.has(k), placed: k => bar.has(k) || more.includes(k) };
}

/*
 * Werkzeuge der Leiste (Core\EditorProfiles::ITEMS): Knöpfe [Befehl, Symbol, Bezeichnung, {pressed, keys, shift, radio}].
 * Menüs (style, color, align, table, media, ai) baut barHtml selbst. Knöpfe stehen in der Leiste oder als Eintrag im Menü „⋯“.
 */
const BUTTONS = {
  undo: ['undo', 'undo', 'Rückgängig', { keys: 'Z' }],
  redo: ['redo', 'redo', 'Wiederholen', { keys: 'Z', shift: 1 }],
  quote: ['style:blockquote', 'quote', 'Zitat', { pressed: 1 }],
  bold: ['bold', 'bold', 'Fett', { pressed: 1, keys: 'B' }],
  italic: ['italic', 'italic', 'Kursiv', { pressed: 1, keys: 'I' }],
  mark: ['mark', 'mark', 'Markieren (Textmarker)', { pressed: 1, keys: 'H', shift: 1 }],
  superscript: ['superscript', 'superscript', 'Hochgestellt', { pressed: 1, radio: 1 }],
  subscript: ['subscript', 'subscript', 'Tiefgestellt', { pressed: 1, radio: 1 }],
  clear: ['paragraph', 'clear', 'Formatierung entfernen', {}],
  bullet: ['insertUnorderedList', 'bullet', 'Aufzählung', { pressed: 1, radio: 1 }],
  ordered: ['insertOrderedList', 'ordered', 'Nummerierte Liste', { pressed: 1, radio: 1 }],
  checklist: ['checklist', 'check', 'Häkchen-Liste', { pressed: 1, radio: 1 }],
  dl: ['dl', 'dl', 'Begriffsliste (Begriff und Erklärung)', { pressed: 1 }],
  indent: ['indent', 'indent', 'Einrücken (Tab)', {}],
  outdent: ['outdent', 'outdent', 'Ausrücken (Umschalt+Tab)', {}],
  link: ['link', 'link', 'Link einfügen oder bearbeiten', { pressed: 1, keys: 'K' }],
  unlink: ['unlink', 'unlink', 'Link entfernen', {}],
  markdown: ['markdown', 'markdown', 'Markdown einfügen …', {}],
  note: ['note', 'note', 'Notiz für die Redaktion einfügen …', {}],
  source: ['source', 'code', 'HTML-Quelltext', { radio: 1 }],
  alignLeft: ['align:left', 'align-left', 'Linksbündig', { pressed: 1, radio: 1 }],
  alignCenter: ['align:center', 'align-center', 'Zentriert', { pressed: 1, radio: 1 }],
  alignRight: ['align:right', 'align-right', 'Rechtsbündig', { pressed: 1, radio: 1 }],
  alignJustify: ['align:justify', 'align-justify', 'Blocksatz', { pressed: 1, radio: 1 }],
};
const ALIGNS = [['left', 'align-left', 'Linksbündig'], ['center', 'align-center', 'Zentriert'], ['right', 'align-right', 'Rechtsbündig'], ['justify', 'align-justify', 'Blocksatz']];
/** Nur mehrzeilig bzw. nur mit Tiptap */
const RICH_ONLY = new Set(['style', 'quote', 'dl', 'listmenu', 'bullet', 'ordered', 'checklist', 'indent', 'outdent', 'table', 'media', 'source', 'align', 'alignLeft', 'alignCenter', 'alignRight', 'alignJustify']);
const TIPTAP_ONLY = new Set(['inline', 'dl', 'table', 'media', 'source', 'align', 'alignLeft', 'alignCenter', 'alignRight', 'alignJustify']);

let uid = 0;
function barHtml(mode, profName) {
  const prof = profile(profName);
  const has = prof.has;
  const tiptap = Rich.kind() === 'tiptap';
  const n = ++uid;
  const sep = '<span class="rte-menu__sep" role="separator"></span>';
  const menu = (name, label, body) => `<div class="rte-menu rte-menu--${name}" role="menu" id="rte-m${n}-${name.split(' ')[0]}" aria-label="${esc(t(label))}" hidden>${body}</div>`;
  const wrapMenu = (name, label, title, body, aria = '') => `<span class="rte-mwrap">${menuBtn(name, label, title, '', aria)}` + menu(name, title, body) + '</span>';
  const ok = k => !(mode === 'inline' && RICH_ONLY.has(k)) && !(TIPTAP_ONLY.has(k) && !tiptap)
    && !(k === 'checklist' && !listFormats().some(l => l[0] === 'check'))
    && !(k === 'source' && mode === 'inline');
  const label = k => k === 'checklist' ? (listFormats().find(l => l[0] === 'check')?.[1] || BUTTONS.checklist[2]) : BUTTONS[k][2];
  const asBtn = k => { const [cmd, ic, , o] = BUTTONS[k]; return btn(cmd, icon(ic), label(k), { pressed: o.pressed, keys: o.keys ? kbd(o.keys, o.shift) : '', aria: o.keys ? ariaKeys(o.keys, o.shift) : '' }); };
  const asItem = k => { const [cmd, ic, , o] = BUTTONS[k]; return item(cmd, label(k), { radio: o.radio, pre: `<span class="rte-mi__i">${icon(ic)}</span>` }); };

  // Menüs
  const menus = {
    style: () => {
      const sm = styleMenu(prof);
      return (sm.match(/data-cmd=/g) || []).length < 2 ? '' : wrapMenu('style', `<span class="rte-style-l">${esc(t('Normal'))}</span>`, 'Absatzstil', sm, `${t('Normal')} (${t('Absatzstil')})`);
    },
    color: () => !colorNames().length ? '' : wrapMenu('color', `<span class="rte-ico-a" aria-hidden="true">${icon('color')}<span class="rte-cbar"></span></span>`, 'Textfarbe',
      colorNames().map(c => item('color:' + c, colorLabel(c), { radio: 1, pre: `<span class="rte-sw" data-sw="${c}" aria-hidden="true"></span>`, post: '<small class="rte-mi__warn" hidden></small>', cls: 'rte-mi rte-mi--c-' + c })).join('')
      + sep + item('color:none', 'Keine Farbe', { pre: '<span class="rte-sw rte-sw--none" aria-hidden="true"></span>' }) + `<p class="rte-menu__note" data-contrast-note hidden></p>`),
    // Textauszeichnung: Gruppen als Überschrift (Formate einer Gruppe ersetzen sich), Farbkreis bzw. Name in der Schrift
    inline: () => {
      const rows = inlineFormats();
      if (!rows.length) return '';
      const groups = new Map();
      rows.forEach(r => { const g = r[4] || ''; if (!groups.has(g)) groups.set(g, []); groups.get(g).push(r); });
      const body = [...groups].map(([g, rs]) => (g && groups.size > 1 ? `<p class="rte-menu__h" role="presentation">${esc(g)}</p>` : '')
        + rs.map(r => item('inline:' + r[0], r[1], { radio: 1, hint: r[3], pre: r[5] ? `<span class="rte-sw" data-isw="${esc(r[0])}" aria-hidden="true"></span>` : '' })).join('')).join(sep);
      const title = groups.size === 1 && [...groups.keys()][0] ? [...groups.keys()][0] : 'Textauszeichnung';
      return wrapMenu('inline', `<span aria-hidden="true">${icon('type')}</span>`, title, body + sep + item('inline:none', 'Keine Auszeichnung', { pre: '<span class="rte-sw rte-sw--none" aria-hidden="true"></span>' }));
    },
    align: () => wrapMenu('align', `<span class="rte-ico-al" aria-hidden="true">${icon('align-left')}</span>`, 'Ausrichtung',
      ALIGNS.map(([v, ic, l]) => item('align:' + v, l, { radio: 1, pre: `<span class="rte-mi__i">${icon(ic)}</span>` })).join('')),
    table: () => {
      const ti = (cmd, l, ic, o = {}) => item('table:' + cmd, l, { ...o, pre: `<span class="rte-mi__i">${icon(ic)}</span>` });
      return wrapMenu('table', icon('table'), 'Tabelle', ti('insert', 'Tabelle einfügen (3 × 3)', 'table') + sep
        + ti('rowBefore', 'Zeile darüber', 'row-add') + ti('rowAfter', 'Zeile darunter', 'row-add')
        + ti('colBefore', 'Spalte links', 'col-add') + ti('colAfter', 'Spalte rechts', 'col-add')
        + ti('merge', 'Zellen verbinden / teilen', 'table') + ti('caption', 'Tabellenüberschrift …', 'caption', { hint: 'Steht über der Tabelle und benennt sie für Screenreader' }) + sep
        + ti('header', 'Erste Zeile als Kopf', 'table', { radio: 1 }) + ti('headerCol', 'Erste Spalte als Kopf', 'table', { radio: 1 })
        + ti('sortable', 'Besucher können sortieren', 'sort', { radio: 1, hint: 'Klick auf einen Spaltenkopf sortiert die Tabelle – braucht eine Kopfzeile' })
        + ti('cards', 'Auf dem Handy als Karten', 'table', { radio: 1, hint: 'Auf schmalen Bildschirmen wird jede Zeile eine Karte mit den Spaltenköpfen als Beschriftung' }) + sep
        + ti('delRow', 'Zeile löschen', 'trash') + ti('delCol', 'Spalte löschen', 'trash') + ti('delete', 'Tabelle löschen', 'trash'));
    },
    media: () => {
      if (!(has('image') || has('video'))) return '';
      const mi = (cmd, l, ic, o = {}) => item('media:' + cmd, l, { ...o, pre: `<span class="rte-mi__i">${icon(ic)}</span>` });
      const ml = has('image') && has('video') ? 'Bild oder Video einfügen …' : has('video') ? 'Video einfügen …' : 'Bild einfügen …';
      return wrapMenu('media', icon('image'), 'Bild oder Video', mi('insert', ml, 'image') + sep
        + mi('align:none', 'Normal (volle Textbreite)', 'image', { radio: 1 }) + mi('align:left', 'Links, Text fließt rechts', 'media-left', { radio: 1 })
        + mi('align:center', 'Zentriert', 'media-center', { radio: 1 }) + mi('align:right', 'Rechts, Text fließt links', 'media-right', { radio: 1 })
        + mi('align:wide', 'Breit (über die Textspalte)', 'media-wide', { radio: 1 }) + sep
        + mi('size:s', 'Klein', 'size', { radio: 1 }) + mi('size:m', 'Mittel', 'size', { radio: 1 }) + mi('size:full', 'Voll', 'size', { radio: 1 }) + sep
        + mi('delete', 'Entfernen', 'trash'));
    },
    ai: () => has('ai') ? aiBarHtml() : '',
    listmenu: () => '<!--listmenu-->',   // erst nach den Listen-Inhalten (unten) eingesetzt
  };
  const render = k => menus[k] ? menus[k]() : BUTTONS[k] ? asBtn(k) : '';

  // Gruppen der Leiste; reine Knopf-Gruppen ab der dritten weichen bei Platzmangel ins Menü „⋯“ (.rte-wide/.rte-narrow)
  const narrow = [];
  const groups = prof.toolbar.map((g, gi) => {
    const keys = g.filter(ok);
    const html = keys.map(k => (k === 'ai' ? '' : render(k))).join('');
    const ai = keys.includes('ai') ? menus.ai() : '';
    if (!html && !ai) return '';
    const buttonsOnly = keys.every(k => BUTTONS[k]);
    if (buttonsOnly && gi >= 2 && html) { narrow.push(...keys); return `<span class="rte-group rte-wide">${html}</span>`; }
    return (html ? `<span class="rte-group">${html}</span>` : '') + ai;
  });

  // Menü „⋯“ in beschrifteten Abschnitten (role=presentation, wie „Absatzstil“): Werkzeuge der Ablage und was zum Kontext
  // gehört (Einrücken, Zählweise, Listen-/Linkformate, Link entfernen). Bei Platzmangel oben die Knöpfe der Leiste.
  const SECTION = { quote: 'Absatz', alignLeft: 'Absatz', alignCenter: 'Absatz', alignRight: 'Absatz', alignJustify: 'Absatz',
    bold: 'Zeichen', italic: 'Zeichen', mark: 'Zeichen', superscript: 'Zeichen', subscript: 'Zeichen', clear: 'Zeichen',
    bullet: 'Liste', ordered: 'Liste', checklist: 'Liste', dl: 'Liste', indent: 'Liste', outdent: 'Liste', link: 'Link', unlink: 'Link',
    undo: 'Extras', redo: 'Extras', markdown: 'Extras', source: 'Extras', note: 'Extras' };
  const secs = { Absatz: [], Zeichen: [], Liste: [], Link: [], Extras: [] };
  const moreKeys = prof.more.filter(k => ok(k) && BUTTONS[k] && !(k === 'quote' && prof.inBar('style') && mode !== 'inline'));
  moreKeys.forEach(k => secs[SECTION[k] || 'Extras'].push(asItem(k)));
  // Listen: Art, Einrücken, Zählweise (Knopfreihe), Startnummer, Formate des Kits – im Listen-Menü oder im Menü „⋯“
  const lists = has('bullet') || has('ordered') || has('checklist');
  const listHtml = [];
  if (mode !== 'inline' && lists) {
    const inMenu = prof.inBar('listmenu');
    if (inMenu) ['bullet', 'ordered', 'checklist'].forEach(k => { if (has(k) && ok(k)) listHtml.push(asItem(k)); });
    if (listHtml.length) listHtml.push(sep);
    ['indent', 'outdent'].forEach(k => { if (!prof.inBar(k)) listHtml.push(asItem(k)); });
    if (has('ordered') && tiptap) {
      listHtml.push(sep,`<div class="rte-mi-row" role="group" aria-label="${esc(t('Zählweise'))}"><span class="rte-mi-row__l" aria-hidden="true">${icon('ordered')}</span>`
        + [['1', 'Zählweise 1, 2, 3'], ['a', 'Zählweise a, b, c'], ['A', 'Zählweise A, B, C'], ['i', 'Zählweise i, ii, iii'], ['I', 'Zählweise I, II, III']]
          .map(([v, l]) => `<button type="button" role="menuitemradio" tabindex="-1" data-cmd="oltype:${v}" aria-checked="false" aria-label="${esc(t(l))}" title="${esc(t(l))}">${v}</button>`).join('')
        + `<button type="button" role="menuitem" tabindex="-1" data-cmd="olstart" class="rte-mi-row__start" title="${esc(t('Startnummer der Liste, z. B. um eine Aufzählung fortzusetzen'))}"><span class="rte-mi__t">${esc(t('Beginnt bei …'))}</span></button></div>`);
    }
    const extraLists = has('listformats') ? listFormats().filter(l => l[0] !== 'check' && (l[4] === 'both' || (l[4] === 'ol' ? has('ordered') : has('bullet')))) : [];
    listHtml.push(...extraLists.map(([v, l, , h, kind]) => item('listfmt:' + v, l, { radio: 1, hint: h, pre: `<span class="rte-mi__i">${icon(kind === 'ol' ? 'ordered' : 'bullet')}</span>` })));
  }
  if (!prof.inBar('listmenu')) secs.Liste.push(...listHtml);
  if (has('link') && !prof.placed('unlink')) secs.Link.push(asItem('unlink'));
  if (has('link') && has('linkformats') && !tiptap) secs.Link.push(...linkFormats().map(([v, l, , h]) => item('linkfmt:' + v, t('Link als {name}', { name: l }), { radio: 1, hint: h, pre: `<span class="rte-mi__i">${icon('link')}</span>` })));
  const head = l => `<p class="rte-menu__h" role="presentation">${esc(t(l))}</p>`;
  if (prof.inBar('listmenu') && listHtml.length) {
    const lm = wrapMenu('list', `<span aria-hidden="true">${icon('list-menu')}</span>`, 'Liste', listHtml.join(''));
    for (let i = 0; i < groups.length; i++) groups[i] = groups[i].replace('<!--listmenu-->', lm);
  }
  const sec = (l, html) => `<div class="rte-menu__sec" role="group" aria-label="${esc(t(l))}">${head(l)}${html}</div>`;
  const filled = Object.entries(secs).filter(([, v]) => v.length);
  const body = (narrow.length ? `<span class="rte-narrow">${sec('Leiste', narrow.map(asItem).join(''))}</span>` : '')
    + filled.map(([l, v]) => sec(l, v.join(''))).join('');
  const cols = filled.reduce((n, [, v]) => n + v.length, 0) > 6 ? ' rte-menu--cols' : '';
  const more = moreKeys.length || Object.values(secs).some(v => v.length) || narrow.length
    ? `<span class="rte-group"><span class="rte-mwrap">${menuBtn('more', icon('more'), 'Weitere Formatierungen')}` + menu('more' + cols, 'Weitere Formatierungen', body) + '</span></span>' : '';
  // Menü „⋯“ vor einer KI-Gruppe am Ende, sonst ans Ende
  const lastAi = groups.length && prof.toolbar[prof.toolbar.length - 1].every(k => k === 'ai');
  return lastAi ? groups.slice(0, -1).join('') + more + groups[groups.length - 1] : groups.join('') + more;
}

// ------------------------------------------------------------------ Menüs
function openMenu(bar, b, area, focus) {
  closeMenus(bar);
  const m = b.parentNode.querySelector('.rte-menu');
  if (!m) return;
  if (area) keepSel(area);
  b.setAttribute('aria-expanded', 'true'); b.setAttribute('aria-controls', m.id);
  m.hidden = false;
  if (b.dataset.menu === 'color' && area) paintColors(bar, area);
  if (b.dataset.menu === 'inline') paintInline(bar);
  if (area) Rich.state(area, bar);
  // Menü im Fenster halten (CSSOM, CSP-konform)
  m.style.left = ''; m.style.right = ''; m.style.maxHeight = ''; m.classList.remove('rte-menu--up');
  // Unten kein Platz (Leiste am Fensterrand): nach oben öffnen, sonst Höhe begrenzen und scrollen
  // Oben verdeckt die Werkzeugleiste der Website bzw. die Kopfleiste der Verwaltung einen Streifen – nicht dorthin öffnen
  const inset = Math.max(0, ...['.cms-bar-host', '#cms-bar', '.adm-tb:not(.is-hidden)'].map(sel => {
    const e = d.querySelector(sel);
    const r = e?.getBoundingClientRect();
    return r && r.height && r.top <= 1 && r.bottom > 0 ? r.bottom : 0;
  }));
  // Unten: klebende Speichern-Leiste der Verwaltung (.adm-savebar) bzw. untere Leiste der Website zählen als belegt
  const floor = Math.min(innerHeight, ...['.adm-savebar', '.cms-bottom-bar'].map(sel => {
    const e = d.querySelector(sel);
    const r = e?.getBoundingClientRect();
    return r && r.height && r.top < innerHeight && r.bottom >= innerHeight - 2 ? r.top : innerHeight;
  }));
  const br = b.getBoundingClientRect(), below = floor - br.bottom - 12, above = br.top - inset - 12;
  if (m.offsetHeight > below) {
    // Lieber nach unten und innen scrollen (verdeckt nur Text des Felds) – nach oben nur, wenn unten kaum Platz ist
    if (below >= 260) m.style.maxHeight = below + 'px';
    else if (above > below) { m.classList.add('rte-menu--up'); if (m.offsetHeight > above) m.style.maxHeight = above + 'px'; }
    else m.style.maxHeight = Math.max(160, below) + 'px';
  }
  const r = m.getBoundingClientRect();
  if (r.right > innerWidth - 8) { m.style.left = 'auto'; m.style.right = '0'; }
  if (m.getBoundingClientRect().left < 8) { m.style.right = 'auto'; m.style.left = (8 - b.getBoundingClientRect().left) + 'px'; }
  if (focus) (m.querySelector('[aria-checked=true]:not([hidden])') || items(m)[0])?.focus();
}
function closeMenus(bar, focusBtn) {
  $$('.rte-menu:not([hidden])', bar).forEach(m => {
    m.hidden = true;
    const b = m.parentNode.querySelector('[data-menu]');
    b?.setAttribute('aria-expanded', 'false');
    if (focusBtn) b?.focus();
  });
}
const items = m => [...m.querySelectorAll('[role^=menuitem]')].filter(i => i.offsetParent !== null && i.getAttribute('aria-disabled') !== 'true');
/** Menü „Textauszeichnung“: Farbkreise und Namen in ihrer Schrift (CSSOM, CSP-konform) */
function paintInline(bar) {
  for (const r of inlineFormats()) {
    const sel = `[data-cmd="inline:${CSS.escape(r[0])}"]`;
    if (r[5]) bar.querySelectorAll(`${sel} .rte-sw`).forEach(s => { s.style.background = r[5]; });
    const f = inlineFont(r);
    if (f) bar.querySelectorAll(`${sel} .rte-mi__t`).forEach(s => { s.style.fontFamily = f; });
  }
}
function paintColors(bar, area) {
  const list = colorsFor(area);
  const bad = list.filter(c => !c.ok);
  for (const c of list) {
    bar.querySelectorAll(`[data-sw="${c.name}"]`).forEach(s => { s.style.background = c.css; });
    const it = bar.querySelector(`[data-cmd="color:${c.name}"]`);
    const w = it?.querySelector('.rte-mi__warn');
    if (w) { w.hidden = c.ok; w.textContent = c.ok ? '' : '⚠ ' + t('Kontrast {r} : 1', { r: c.ratio.toFixed(1).replace('.', ',') }); }
    if (it) it.setAttribute('aria-description', c.ok ? '' : t('Zu wenig Kontrast {where} – nicht für wichtige Informationen verwenden.', { where: c.where }));
  }
  const note = bar.querySelector('[data-contrast-note]');
  if (note) {
    note.hidden = !bad.length;
    note.textContent = bad.length ? t('⚠ Zu wenig Kontrast {where} (unter 4,5 : 1): {list}. Bitte andere Farbe wählen oder im Design anpassen.', { where: bad[0].where, list: bad.map(c => c.label).join(', ') }) : '';
  }
}

// ------------------------------------------------------------------ Auswahl merken (Tastatur in Menüs)
/** Auswahl sichtbar halten, solange ein Dialog den Fokus hat (CSS Custom Highlight, ::highlight(rte-sel)); ohne Unterstützung bleibt es wie bisher */
async function heldSel(area, range, work) {
  const hl = range && !range.collapsed && 'highlights' in CSS && 'Highlight' in window;
  if (hl) CSS.highlights.set('rte-sel', new Highlight(range.cloneRange()));
  try { return await work(); } finally { if (hl) CSS.highlights.delete('rte-sel'); }
}
function keepSel(area) { const r = rangeIn(area); if (r) area._rteRange = r.cloneRange(); }
function restoreSel(area) {
  if (rangeIn(area) || !area._rteRange) return;
  const s = selOf(area); s.removeAllRanges(); s.addRange(area._rteRange);
}

// ------------------------------------------------------------------ Befehle
const Rich = {
  closestList(area) { return up(area, n => n.tagName === 'UL' || n.tagName === 'OL'); },
  blockTag(area) { const n = up(area, n => /^(H2|H3|H4|P|LI|BLOCKQUOTE|DIV)$/.test(n.tagName)); return n ? n.tagName.toLowerCase() : ''; },
  closestQuote(area) { return up(area, n => n.tagName === 'BLOCKQUOTE'); },
  /** Zitat aufheben: Inhalt bleibt, lose Textteile werden zum Absatz */
  unquote(q) {
    const frag = d.createDocumentFragment();
    let p = null;
    [...q.childNodes].forEach(c => {
      const block = c.nodeType === 1 && /^(P|H2|H3|H4|UL|OL|BLOCKQUOTE)$/.test(c.tagName);
      if (block) { p = null; frag.append(c); return; }
      if (!p) { if (c.nodeType === 3 && !c.textContent.trim()) return; p = d.createElement('p'); frag.append(p); }
      p.append(c);
    });
    const first = frag.firstChild;
    q.replaceWith(frag);
    if (first) { const r = d.createRange(); r.selectNodeContents(first); r.collapse(false); const sel = selOf(first); sel.removeAllRanges(); sel.addRange(r); }
  },
  setCheck(ul, on) { ul.classList.toggle('check', on); if (!ul.className) ul.removeAttribute('class'); },
  /** Absätze (p) in der Auswahl */
  paragraphs(area) {
    const r = rangeIn(area);
    let ps = r ? $$('p', area).filter(p => r.intersectsNode(p)) : [];
    const own = up(area, n => n.tagName === 'P');
    if (own && !ps.includes(own)) ps.push(own);
    return ps;
  },
  /** Absatzstil: p (normal), t-lead/t-small/t-note/t-tip/t-warn/t-kicker/t-center, h2–h4, blockquote – erneut wählen hebt auf */
  setStyle(area, s) {
    if (HEADINGS.includes(s)) { d.execCommand('formatBlock', false, Rich.blockTag(area) === s ? 'p' : s); return; }
    if (s === 'blockquote') { const q = Rich.closestQuote(area); if (q) Rich.unquote(q); else d.execCommand('formatBlock', false, 'blockquote'); return; }
    if (Rich.closestList(area)) return;   // Listen behalten ihr Aussehen
    const q = Rich.closestQuote(area);
    if (q) Rich.unquote(q);
    if (HEADINGS.includes(Rich.blockTag(area)) || !Rich.paragraphs(area).length) d.execCommand('formatBlock', false, 'p');
    const ps = Rich.paragraphs(area);
    const P = pStyles(), on = P.includes(s) && !ps.every(p => p.classList.contains(s));
    ps.forEach(p => { P.forEach(c => p.classList.remove(c)); if (on) p.classList.add(s); if (!p.className) p.removeAttribute('class'); });
  },
  /** Überschriftenstil des Kits (Klasse an der Überschrift, erneut wählen hebt auf) */
  setHeadingStyle(area, s) {
    const h = up(area, n => /^H[2-4]$/.test(n.tagName));
    if (!h) return;
    const all = headStyles().map(x => x[0]), on = !h.classList.contains(s);
    all.forEach(c => h.classList.remove(c));
    if (on) h.classList.add(s);
    if (!h.className) h.removeAttribute('class');
  },
  /** Listenformat des Kits (z. B. Schritte): Liste anlegen, falls nötig, dann Klasse setzen (genau eine) bzw. aufheben */
  setListFormat(area, s) {
    const f = listFormats().find(x => x[0] === s);
    if (!f) return;
    let list = Rich.closestList(area);
    const want = f[4] === 'ol' ? 'OL' : 'UL';
    if (!list || (f[4] !== 'both' && list.tagName !== want)) { d.execCommand(want === 'OL' ? 'insertOrderedList' : 'insertUnorderedList'); list = Rich.closestList(area); }
    if (!list) return;
    const on = !list.classList.contains(s);
    listFormats().forEach(x => list.classList.remove(x[0]));
    if (on) list.classList.add(s);
    if (!list.className) list.removeAttribute('class');
  },
  /** Linkformat des Kits (z. B. Button): Klassen am Link setzen bzw. aufheben */
  setLinkFormat(area, s) {
    const a = up(area, n => n.tagName === 'A');
    if (!a) return;
    const on = (a.getAttribute('class') || '').trim() !== s;
    a.removeAttribute('class');
    if (on) a.setAttribute('class', s);
  },
  /** Textfarbe (Klasse c-…) bzw. „none“ */
  color(area, name) {
    const r = rangeIn(area);
    if (!r) return;
    if (r.collapsed) {   // Cursor in gefärbtem Text: ganze Stelle umfärben bzw. Farbe entfernen
      const span = up(area, isColor);
      if (span) { if (name === 'none') unwrap(span); else span.className = 'c-' + name; }
      return;
    }
    const made = [];
    for (const f of markSelection(area)) {
      $$('span', f).filter(isColor).forEach(unwrap);
      for (let a = f.parentNode; a && a !== area; a = a.parentNode) if (a.nodeType === 1 && isColor(a)) { lift(f, a); break; }
      if (name === 'none') { made.push(...f.childNodes); unwrap(f); continue; }
      const s = d.createElement('span'); s.className = 'c-' + name;
      while (f.firstChild) s.append(f.firstChild);
      f.replaceWith(s); made.push(s);
    }
    selectNodes(area, made);
  },
  /** Textmarker an/aus (<mark>) */
  mark(area) {
    const r = rangeIn(area);
    if (!r) return;
    const isMark = n => n.tagName === 'MARK';
    if (r.collapsed) { const m = up(area, isMark); if (m) unwrap(m); return; }
    const remove = allIn(area, r, isMark);
    const made = [];
    for (const f of markSelection(area)) {
      $$('mark', f).forEach(unwrap);
      let anc = null;
      for (let a = f.parentNode; a && a !== area; a = a.parentNode) if (a.nodeType === 1 && isMark(a)) { anc = a; break; }
      if (remove) { if (anc) lift(f, anc); made.push(...f.childNodes); unwrap(f); continue; }
      if (anc) { made.push(...f.childNodes); unwrap(f); continue; }
      const m = d.createElement('mark');
      while (f.firstChild) m.append(f.firstChild);
      f.replaceWith(m); made.push(m);
    }
    selectNodes(area, made);
  },
  /** Link einfügen/bearbeiten/entfernen über die Linkauswahl (_links.js) */
  async link(area) {
    const sel = selOf(area), range = rangeIn(area)?.cloneRange() || null;
    const a = up(area, n => n.tagName === 'A');
    const cur = a ? { href: a.getAttribute('href') || '', ref: a.dataset.link || '', newTab: a.target === '_blank', title: a.title || '', noLightbox: a.dataset.videoLb === 'off' } : null;
    const picked = range && !range.collapsed ? hrefFor(range.toString(), true) : null;
    if (!a && picked) {   // markierte E-Mail- oder Web-Adresse: gleich verlinken (Betreff, neuer Tab o. Ä. später über „Link“)
      Rich.insertLink(area, { href: picked, label: range.toString().trim() }, range);
      area.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }
    const res = await heldSel(area, range, () => openLinkPicker({ mode: 'rich', current: cur, text: range ? range.toString() : '' }));
    area.focus();
    if (range) { sel.removeAllRanges(); sel.addRange(range); }
    if (!res || res.keep && !a) return;
    if (res.remove) { if (a) unwrap(a); else d.execCommand('unlink'); return; }
    Rich.insertLink(area, res, range, a);
  },
  /**
   * Link in ein bearbeitbares Element setzen – gemeinsame Logik für die Linkauswahl und Werkzeuge (CMSAdmin.tools, ctx.insertLink).
   * res: {href, ref (z. B. entry:glossar:12), label (Linktext ohne Markierung), newTab, title, noLightbox (data-video-lb="off")}. range: Auswahl (sonst die aktuelle),
   * a: vorhandener Link zum Ändern. Markierter Text wird zum Link, sonst wird label als neuer Link an der Schreibmarke eingefügt.
   */
  insertLink(area, res, range = null, a = null) {
    if (range) { area.focus({ preventScroll: true }); const sel = selOf(area); sel.removeAllRanges(); sel.addRange(range); }
    else range = rangeIn(area)?.cloneRange() || null;
    a ??= up(area, n => n.tagName === 'A');
    const apply = el => {
      el.setAttribute('href', res.href);
      if (res.ref) el.dataset.link = res.ref; else el.removeAttribute('data-link');
      if (res.newTab) { el.target = '_blank'; el.rel = 'noopener'; } else { el.removeAttribute('target'); el.removeAttribute('rel'); }
      if (res.title) el.title = res.title; else el.removeAttribute('title');
      // Video-Link ohne Lightbox (Core\VideoLinks; Sanitizer erlaubt nur den Wert „off“)
      if (res.noLightbox) el.dataset.videoLb = 'off'; else el.removeAttribute('data-video-lb');
    };
    if (a) { apply(a); return; }
    if (range && !range.collapsed) {
      d.execCommand('createLink', false, res.href);
      const r2 = rangeIn(area);
      const made = $$('a', area).filter(x => x.getAttribute('href') === res.href && (!r2 || r2.intersectsNode(x)));
      made.forEach(apply);
      return;
    }
    // Kein Text markiert: Linktext = Name des Ziels
    if (!range) { const r = d.createRange(); r.selectNodeContents(area); r.collapse(false); const s2 = selOf(area); s2.removeAllRanges(); s2.addRange(r); }
    d.execCommand('insertHTML', false, `<a href="${esc(res.href)}" data-rte-new="1">${esc(res.label || res.href)}</a>`);
    $$('a[data-rte-new]', area).forEach(x => { x.removeAttribute('data-rte-new'); apply(x); });
  },
  /**
   * Markdown an der Schreibmarke einfügen (_markdown.js → nur Tags der Whitelist). Über execCommand('insertHTML'), damit
   * ⌘/Strg+Z es rückgängig macht. mode: 'rich' | 'inline' (nur fett/kursiv/Link/Umbruch).
   */
  insertMarkdown(area, text, mode = area._rteMode || 'rich', range = null) {
    const { html } = toHtml(text, { mode });
    if (!html) return false;
    if (!rangeIn(area)) { const r = d.createRange(); r.selectNodeContents(area); r.collapse(false); const s = selOf(area); s.removeAllRanges(); s.addRange(r); }
    range ??= rangeIn(area)?.cloneRange() || null;
    const before = area.innerHTML;
    const ok = d.execCommand('insertHTML', false, html);
    // Safari: im Shadow DOM (Seitenleiste „Eintrag bearbeiten“) greift execCommand oft nicht – dann direkt an der gemerkten
    // Schreibmarke einfügen (sonst am Ende), damit der Text nicht verloren geht (ohne Rückgängig über ⌘/Strg+Z)
    if (!ok || area.innerHTML === before) {
      const r = range && area.contains(range.startContainer) ? range : (() => { const x = d.createRange(); x.selectNodeContents(area); x.collapse(false); return x; })();
      const frag = r.createContextualFragment(html);
      // Block-Inhalt (Überschrift, Liste) nicht in einen Absatz schachteln: nach dem Absatz der Schreibmarke einsetzen
      const block = r.startContainer.nodeType === 1 && r.startContainer === area ? null : (r.startContainer.nodeType === 1 ? r.startContainer : r.startContainer.parentElement)?.closest('p,h2,h3,h4,li,blockquote');
      if (block && block !== area && area.contains(block) && /<(h\d|ul|ol|p|blockquote)\b/.test(html)) block.after(frag);
      else { r.deleteContents(); r.insertNode(frag); }
    }
    // Browser übertragen beim Einfügen teils berechnete Stile (<span style>, <font>) – nie Teil des Rich-Texts
    $$('[style]', area).forEach(el => el.removeAttribute('style'));
    $$('span:not([class]),font', area).forEach(unwrap);
    area.dispatchEvent(new Event('input', { bubbles: true }));
    return true;
  },
  /** „⋯ → Markdown einfügen …“: Dialog mit Textfeld und Vorschau, danach Einfügen an der gemerkten Schreibmarke */
  async markdown(area) {
    restoreSel(area);
    const range = rangeIn(area)?.cloneRange() || null;
    const mode = area._rteMode || 'rich';
    const res = await openImport({ box: layerBox(), mode, title: t('Markdown einfügen'), returnFocus: area,
      intro: mode === 'inline' ? t('Dieses Feld kennt nur fett, kursiv, Links und Zeilenumbrüche – Überschriften und Listen werden zu Textzeilen.') : '' });
    area.focus();
    if (range) { const s = selOf(area); s.removeAllRanges(); s.addRange(range); }
    area._rteRange = null;
    if (res) Rich.insertMarkdown(area, res.text, mode, range);
  },
  /** Formatierungsbefehl auf ein bearbeitbares Element anwenden */
  async exec(area, cmd) {
    if (area._tt) return ttExec(area, cmd);
    if (cmd === 'undo' || cmd === 'redo') { area.focus(); d.execCommand(cmd); return; }
    if (cmd === 'note') {
      keepSel(area);
      const v = await askText(t('Notiz für die Redaktion'), '', area, t('Sieht nur die Redaktion – z. B. „Bild noch tauschen“. Erscheint unter „Was ist zu tun?“, bis die Notiz entfernt ist.'));
      area.focus(); restoreSel(area);
      if (v && v.trim()) { d.execCommand('insertText', false, ' [# ' + v.trim().replace(/#\]/g, '# ]') + ' #] '); area.dispatchEvent(new Event('input', { bubbles: true })); }
      return;
    }
    if (cmd === 'ai') { aiExec(area); return; }   // KI-Assistent (_ai.js)
    if (cmd === 'markdown') { await Rich.markdown(area); return; }
    restoreSel(area);
    area.focus();
    const list = Rich.closestList(area);
    if (cmd === 'link') await Rich.link(area);
    else if (cmd.startsWith('style:')) Rich.setStyle(area, cmd.slice(6));
    else if (cmd.startsWith('hstyle:')) Rich.setHeadingStyle(area, cmd.slice(7));
    else if (cmd.startsWith('listfmt:')) Rich.setListFormat(area, cmd.slice(8));
    else if (cmd.startsWith('linkfmt:')) Rich.setLinkFormat(area, cmd.slice(8));
    else if (cmd.startsWith('color:')) Rich.color(area, cmd.slice(6));
    else if (cmd === 'mark') Rich.mark(area);
    else if (HEADINGS.includes(cmd) || cmd === 'blockquote') Rich.setStyle(area, cmd);
    else if (cmd === 'paragraph') {
      let guard = 5;
      while (Rich.closestList(area) && guard--) d.execCommand(Rich.closestList(area).tagName === 'OL' ? 'insertOrderedList' : 'insertUnorderedList');
      while (Rich.closestQuote(area) && guard--) Rich.unquote(Rich.closestQuote(area));
      if (area.closest('[data-mode=inline],[data-edit-mode=inline]') === null) d.execCommand('formatBlock', false, 'p');
      d.execCommand('removeFormat');
      d.execCommand('unlink');
      Rich.color(area, 'none');
      const r = rangeIn(area);
      if (r) { $$('mark', area).filter(m => r.intersectsNode(m)).forEach(unwrap); Rich.paragraphs(area).forEach(p => p.removeAttribute('class')); }
    } else if (cmd === 'checklist' || cmd === 'insertUnorderedList') {
      const isCheck = list && list.tagName === 'UL' && list.classList.contains('check');
      if (isCheck) Rich.setCheck(list, false);                                   // Häkchen → Strich
      else if (cmd === 'checklist' && list && list.tagName === 'UL') Rich.setCheck(list, true);
      else {
        d.execCommand('insertUnorderedList');
        if (cmd === 'checklist' && Rich.closestList(area)) Rich.setCheck(Rich.closestList(area), true);
      }
    } else if (cmd === 'indent' || cmd === 'outdent') {
      if (list) d.execCommand(cmd);                                               // nur innerhalb von Listen
    } else d.execCommand(cmd);
    $$('font', area).forEach(unwrap);   // Sicherheitsnetz: Hilfsfarbe nie stehen lassen
    area._rteRange = null;
    area.dispatchEvent(new Event('input', { bubbles: true }));
  },
  /** Zustand der Knöpfe: aria-pressed, Stil-Beschriftung, aktuelle Farbe, Häkchen in Menüs */
  state(area, bar) {
    area._rteBar = bar;
    paintArea(area);
    if (area._tt) { ttState(area, bar); return; }
    const s = selOf(area);
    if (!area.contains(s.anchorNode)) return;
    const list = Rich.closestList(area), check = !!list && list.tagName === 'UL' && list.classList.contains('check');
    const tag = Rich.blockTag(area), q = Rich.closestQuote(area);
    const p = up(area, n => n.tagName === 'P');
    const style = q ? 'blockquote' : HEADINGS.includes(tag) ? tag : (p && pStyles().find(c => p.classList.contains(c))) || 'p';
    const hEl = up(area, n => /^H[2-4]$/.test(n.tagName)), aEl = up(area, n => n.tagName === 'A');
    const color = colorOf(up(area, isColor) || d.createElement('i'));
    const on = c => c === 'insertUnorderedList' ? !!list && list.tagName === 'UL' && !check
      : c === 'insertOrderedList' ? !!list && list.tagName === 'OL'
      : c === 'checklist' ? check
      : c === 'mark' ? !!up(area, n => n.tagName === 'MARK')
      : c === 'link' ? !!up(area, n => n.tagName === 'A')
      : HEADINGS.includes(c) ? tag === c
      : c === 'blockquote' ? !!q
      : c.startsWith('style:') ? c.slice(6) === style
      : c.startsWith('color:') ? c.slice(6) === color
      : c.startsWith('hstyle:') ? !!hEl && hEl.classList.contains(c.slice(7))
      : c.startsWith('listfmt:') ? !!list && list.classList.contains(c.slice(8))
      : c.startsWith('linkfmt:') ? !!aEl && (aEl.getAttribute('class') || '').trim() === c.slice(8)
      : ['bold', 'italic', 'superscript', 'subscript'].includes(c) ? d.queryCommandState(c) : false;
    $$('[aria-pressed]', bar).forEach(b => b.setAttribute('aria-pressed', on(b.dataset.cmd) ? 'true' : 'false'));
    $$('[aria-checked]', bar).forEach(b => b.setAttribute('aria-checked', on(b.dataset.cmd) ? 'true' : 'false'));
    // Stile in Listen nicht möglich (Überschriften/Zitat schon)
    $$('[data-cmd^="style:"]', bar).forEach(b => { if (!/^style:(p|h[2-4]|blockquote)$/.test(b.dataset.cmd)) b.setAttribute('aria-disabled', list ? 'true' : 'false'); });
    $$('[data-cmd^="hstyle:"]', bar).forEach(b => b.setAttribute('aria-disabled', hEl ? 'false' : 'true'));
    $$('[data-cmd^="linkfmt:"]', bar).forEach(b => b.setAttribute('aria-disabled', aEl ? 'false' : 'true'));
    const sb = bar.querySelector('[data-menu=style]');
    if (sb) {
      const st = styleList().find(x => x[0] === style) || BASE_STYLES[0];
      const short = list ? t('Liste') : t(st[2]);
      sb.querySelector('.rte-style-l').textContent = short;
      // sichtbarer Kurztext zuerst (WCAG 2.5.3 Label in Name), dann Stilname
      const long = list ? t('Liste') : t(st[1]);
      sb.setAttribute('aria-label', short + ' (' + t('Absatzstil') + (long !== short ? ': ' + long : '') + ')');
    }
    const cb = bar.querySelector('[data-menu=color]');
    if (cb) {
      const cbar = cb.querySelector('.rte-cbar');
      if (color) { const c = colorsFor(area).find(x => x.name === color); cbar.style.background = c?.css || ''; } else cbar.style.background = '';
      cb.setAttribute('aria-label', t('Textfarbe') + (color ? ': ' + colorLabel(color) : ''));
    }
  },
  barHtml,
  profile,
  /** Profil nur im Browser setzen (Vorschau unter System → Editor-Profile) */
  setProfile(name, def) { const pal = palette(); pal.profiles = { ...(pal.profiles || {}), [name]: def }; },
  /**
   * Leiste verdrahten (Klicks, Menüs, Tastatur, Zustand). getArea() liefert das aktuell bearbeitete Element,
   * after() läuft nach jedem Befehl (z. B. Leiste neu platzieren).
   */
  mount(bar, getArea, after = () => {}) {
    if (bar._rteMounted) return;
    bar._rteMounted = true;
    // Einzeilig halten: passt die Leiste nicht in eine Zeile, wandern die Listen-Knöpfe ins Menü „Weitere“ (.is-tight, wie schmal)
    const fit = () => {
      if (!bar.isConnected || bar.hidden) return;
      bar.classList.remove('is-tight');
      const kids = [...bar.children].filter(c => c.offsetParent !== null || c.getClientRects().length);
      const wrapped = bar.scrollWidth > bar.clientWidth + 1 || (kids.length > 1 && kids[kids.length - 1].offsetTop > kids[0].offsetTop + 4);
      bar.classList.toggle('is-tight', wrapped);
    };
    if ('ResizeObserver' in window) { let busy = false; new ResizeObserver(() => { if (busy) return; busy = true; requestAnimationFrame(() => { fit(); busy = false; }); }).observe(bar); }
    addEventListener('resize', fit, { passive: true });
    requestAnimationFrame(fit);
    bar.addEventListener('mousedown', e => { if (e.target.closest('button')) e.preventDefault(); });   // Auswahl im Text behalten
    bar.addEventListener('click', async e => {
      const area = getArea();
      const mb = e.target.closest('[data-menu]');
      if (mb) {
        if (mb.getAttribute('aria-expanded') === 'true') closeMenus(bar); else openMenu(bar, mb, area, e.detail === 0);
        return;
      }
      const b = e.target.closest('[data-cmd]');
      if (!b || !area || b.getAttribute('aria-disabled') === 'true') return;
      closeMenus(bar);
      await Rich.exec(area, b.dataset.cmd);
      Rich.state(area, bar);
      after();
    });
    bar.addEventListener('keydown', e => {
      const area = getArea();
      const m = e.target.closest('.rte-menu');
      if (m) {
        const list = items(m), i = list.indexOf(e.target);
        const go = n => { e.preventDefault(); list[(n + list.length) % list.length]?.focus(); };
        if (e.key === 'ArrowDown') go(i + 1);
        else if (e.key === 'ArrowUp') go(i - 1);
        else if (e.key === 'Home') go(0);
        else if (e.key === 'End') go(list.length - 1);
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenus(bar, true); }
        else if (e.key === 'Tab') closeMenus(bar);
        return;
      }
      const mb = e.target.closest('[data-menu]');
      if (mb && (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openMenu(bar, mb, area, true); return; }
      // Knöpfe der Leiste: ←/→ wandern, Esc zurück in den Text
      const btns = $$(':scope button:not(.rte-menu button)', bar).filter(b => b.offsetParent !== null);
      const i = btns.indexOf(e.target);
      if (i >= 0 && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) { e.preventDefault(); btns[(i + (e.key === 'ArrowRight' ? 1 : -1) + btns.length) % btns.length].focus(); }
      else if (e.key === 'Escape' && area) { e.preventDefault(); e.stopPropagation(); if (area._tt) area._tt.focus(); else { area.focus(); restoreSel(area); } }
    });
    // Klick außerhalb schließt Menüs
    d.addEventListener('pointerdown', e => { if (!(e.composedPath?.() || []).includes(bar)) closeMenus(bar); }, true);
    d.addEventListener('selectionchange', () => { const a = getArea(); if (a && !bar.hidden && bar.isConnected && a.contains(selOf(a).anchorNode)) Rich.state(a, bar); });
  },
  /** Tastatur: Kürzel, Tab/Umschalt+Tab in Listen, Enter im Inline-Modus = Zeilenumbruch, Einfügen nur als Text */
  bindKeys(area, mode) {
    if (area._rteKeys) return;
    area._rteKeys = true;
    area._rteMode = mode;
    if (area._tt) {
      // Tiptap: Kürzel für Fett, Kursiv, Marker, Listen und Einfügen bringt der Editor mit – hier nur Link und Sprung zur Leiste
      area.addEventListener('keydown', e => {
        const mod = (e.metaKey || e.ctrlKey) && !e.altKey;
        if (mod && !e.shiftKey && e.key.toLowerCase() === 'k') { e.preventDefault(); e.stopPropagation(); ttExec(area, 'link'); }
        else if (e.altKey && e.key === 'F10' && area._rteBar) { e.preventDefault(); area._rteBar.querySelector('button')?.focus(); }
      });
      return;
    }
    area.addEventListener('focus', () => {
      try { d.execCommand('defaultParagraphSeparator', false, 'p'); } catch {}
      // Leeres Feld: mit einem Absatz beginnen (sonst steht die erste Zeile ohne <p> und Stile greifen nicht)
      if (mode !== 'inline' && /^(\s|<br>)*$/.test(area.innerHTML)) {
        area.innerHTML = '<p><br></p>';
        const r = d.createRange(); r.setStart(area.firstChild, 0); r.collapse(true);
        const s = selOf(area); s.removeAllRanges(); s.addRange(r);
      }
    });
    area.addEventListener('keydown', e => {
      const mod = (e.metaKey || e.ctrlKey) && !e.altKey, k = e.key.toLowerCase();
      if (mod && !e.shiftKey && k === 'k') { e.preventDefault(); e.stopPropagation(); keepSel(area); Rich.exec(area, 'link').then(() => area._rteBar && Rich.state(area, area._rteBar)); }
      else if (mod && e.shiftKey && k === 'h') { e.preventDefault(); e.stopPropagation(); Rich.exec(area, 'mark').then(() => area._rteBar && Rich.state(area, area._rteBar)); }
      else if (e.altKey && e.key === 'F10' && area._rteBar) { e.preventDefault(); keepSel(area); area._rteBar.querySelector('button')?.focus(); }
      else if (e.key === 'Tab' && Rich.closestList(area)) { e.preventDefault(); e.stopPropagation(); Rich.exec(area, e.shiftKey ? 'outdent' : 'indent'); }
      else if (e.key === 'Enter' && mode === 'inline') { e.preventDefault(); d.execCommand('insertLineBreak'); }
      // Umschalt+Enter = weicher Umbruch (<br>) – Safari legt sonst einen neuen Absatz an
      else if (e.key === 'Enter' && e.shiftKey && !e.isComposing) { e.preventDefault(); d.execCommand('insertLineBreak'); }
      else if (e.key === 'Enter' && !e.shiftKey) {
        // „Hervorgehoben“ ist ein Einstieg: der nächste Absatz ist wieder normal
        setTimeout(() => { const p = up(area, n => n.tagName === 'P'); if (p && p.classList.contains('t-lead') && !p.textContent.trim()) { p.removeAttribute('class'); area.dispatchEvent(new Event('input', { bubbles: true })); } }, 0);
      }
    });
    // Getippte E-Mail- oder Web-Adresse verlinken, sobald danach Leerzeichen, Satzzeichen oder Enter folgt (Strg+Z macht es nicht rückgängig – Link entfernen über „Link“)
    area.addEventListener('input', e => {
      const ch = e.inputType === 'insertText' ? (e.data || '') : '';
      const enter = e.inputType === 'insertParagraph' || e.inputType === 'insertLineBreak';
      // Telefonnummern enthalten Leerzeichen: erst prüfen, wenn danach ein Wort beginnt („… 35656 o“), ein Satzzeichen oder Enter folgt
      const sel0 = selOf(area), n0 = sel0.anchorNode;
      const wordAfterSpace = /^[^\d\s+/().-]$/.test(ch) && n0?.nodeType === 3 && /\s$/.test(n0.data.slice(0, sel0.anchorOffset - ch.length));
      const tel = enter || /^[,;:!?]$/.test(ch) || wordAfterSpace;
      if (/^[\s,;:!?)]$/.test(ch) || enter || wordAfterSpace) {
        const sel = selOf(area); if (!sel.rangeCount) return;
        let node = sel.anchorNode, off = sel.anchorOffset;
        if (e.inputType === 'insertText') { if (node?.nodeType !== 3) return; off -= (e.data || '').length; }
        else {
          // Enter: Adresse steht am Ende des vorigen Blocks bzw. vor dem <br>
          const blk = e.inputType === 'insertParagraph' ? (up(area, n => /^(P|LI|H[1-6]|DIV)$/.test(n.tagName))?.previousElementSibling) : null;
          const scope = blk || (node.nodeType === 3 ? node.parentNode : node);
          const w = d.createTreeWalker(scope, NodeFilter.SHOW_TEXT); let last = null;
          if (blk) { while (w.nextNode()) last = w.currentNode; }
          else { const br = sel.anchorNode.nodeType === 3 ? sel.anchorNode.previousSibling : sel.anchorNode.childNodes[off - 1]; last = br?.previousSibling?.nodeType === 3 ? br.previousSibling : null; }
          if (!last) return; node = last; off = last.data.length;
        }
        const r = sel.getRangeAt(0).cloneRange();
        if (linkifyBefore(area, node, off, tel, /^[,;:!?)]$/.test(ch))) { sel.removeAllRanges(); sel.addRange(r); }
      }
    });
    area.addEventListener('paste', e => {
      e.preventDefault();
      const cd = e.clipboardData || window.clipboardData, text = cd.getData('text/plain');
      hideTip();
      // Eindeutiges Markdown ohne echte Formatierung in der Zwischenablage: umwandeln, Hinweis bietet „Als Text einfügen“
      if (looksLike(text) && htmlIsPlain(cd.getData('text/html')) && Rich.insertMarkdown(area, text, mode)) {
        pasteTip(layerBox(), () => { area.focus(); d.execCommand('undo'); d.execCommand('insertText', false, text); area.dispatchEvent(new Event('input', { bubbles: true })); });
        return;
      }
      d.execCommand('insertText', false, text);
    });
  },
};

/*
 * Tiptap (Zweig „tiptap“, resources/js/admin-tiptap.mjs): gleiche Leiste, Kit-Stile und -Farben, Linkauswahl und KI;
 * der Editor dahinter ist Tiptap statt contenteditable mit execCommand. Rich.attach(area, mode, onChange) legt ihn an.
 */
const markdownPaste = (text, mode, html) => (looksLike(text) && htmlIsPlain(html) ? toHtml(text, { mode }).html || null : null);
async function ttExec(area, cmd) {
  const tt = area._tt;
  if (cmd === 'ai') { aiExec(area); return; }
  if (cmd === 'link') {
    const cur = tt.currentLink();
    const text = tt.selectedText();
    const picked = !cur && text ? hrefFor(text, true) : null;
    if (picked) { tt.setLink({ href: picked, label: text.trim() }); return; }
    const res = await heldSel(area, rangeIn(tt.editor.view.dom), () => openLinkPicker({ mode: 'rich', current: cur, text }));
    tt.focus();
    if (!res || (res.keep && !cur)) return;
    tt.setLink(res);
  } else if (cmd === 'markdown') {
    const mode = tt.mode === 'inline' ? 'inline' : 'rich';
    const res = await openImport({ box: layerBox(), mode, title: t('Markdown einfügen'), returnFocus: area,
      intro: mode === 'inline' ? t('Dieses Feld kennt nur fett, kursiv, Links und Zeilenumbrüche – Überschriften und Listen werden zu Textzeilen.') : '' });
    tt.focus();
    if (res) { const { html } = toHtml(res.text, { mode }); if (html) tt.insertHtml(html); }
  } else if (cmd === 'media:insert') {
    const tools = profile(area.closest('.rte')?.dataset.profile ?? area.dataset.editProfile ?? area.dataset.entryProfile).tools;
    const kind = tools.has('image') && tools.has('video') ? 'visual' : tools.has('video') ? 'visual' : 'image';
    const m = await window.CMSMedia?.pick(kind);
    tt.focus();
    if (!m) return;
    if ((m.kind === 'video' && !tools.has('video')) || (m.kind !== 'video' && !tools.has('image'))) {
      window.CMSAdmin?.toast?.(m.kind === 'video' ? t('Videos sind in diesem Feld nicht vorgesehen.') : t('Bilder sind in diesem Feld nicht vorgesehen.'), 'error');
      return;
    }
    tt.insertMedia(m);
  } else if (cmd === 'source') {
    toggleSource(area);
    return;
  } else if (cmd === 'note') {
    const v = await askText(t('Notiz für die Redaktion'), '', area, t('Sieht nur die Redaktion – z. B. „Bild noch tauschen“. Erscheint unter „Was ist zu tun?“, bis die Notiz entfernt ist.'));
    tt.focus();
    if (v && v.trim()) tt.editor.chain().focus().insertContent(' [# ' + v.trim().replace(/#\]/g, '# ]').replace(/[&<>]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c])) + ' #] ').run();
  } else if (cmd === 'table:caption') {
    const v = await askText(t('Tabellenüberschrift'), tt.state().tableCaption || '', area, t('Kurz sagen, was die Tabelle zeigt – leer lassen für keine Überschrift.'));
    tt.focus();
    if (v !== null) tt.exec('table:caption:' + v);
  } else if (cmd === 'olstart') {
    const n = await askNumber(t('Liste beginnt bei'), tt.state().olStart || 1, area);
    tt.focus();
    if (n) tt.exec('olstart:' + n);
  } else if (cmd.startsWith('linkfmt:')) tt.setLinkFormat(cmd.slice(8));
  else tt.exec(cmd);
  if (area._rteBar) Rich.state(area, area._rteBar);
}
/*
 * Link-Blase (Tiptap): Cursor in einem Link → kleine Leiste darunter mit Ziel (öffnet in neuem Tab), „Bearbeiten“ (Linkauswahl)
 * und „Link entfernen“. Eine Blase für alle Felder, in der Ebene (Verwaltung: body, Website: Shadow DOM).
 */
let bubble = null;
const shortUrl = h => String(h || '').replace(/^https?:\/\/(www\.)?/, '').replace(/^mailto:/, '').replace(/^tel:/, '').replace(/\/$/, '');
function hideBubble(area) {
  if (bubble && (!area || bubble._area === area)) { bubble.hidden = true; bubble._area = null; }
}
function linkBubble(area, st) {
  const tt = area._tt;
  const ed = tt.editor;
  if (!st.link || !ed.state.selection.empty || !ed.isFocused) { hideBubble(area); return; }
  if (!bubble) {
    bubble = d.createElement('div');
    bubble.className = 'rte-bubble';
    bubble.setAttribute('role', 'toolbar');
    bubble.setAttribute('aria-label', t('Link'));
    bubble.hidden = true;
    layerBox().append(bubble);
    bubble.addEventListener('mousedown', e => { if (!e.target.closest('a')) e.preventDefault(); });   // Fokus bleibt im Text
    bubble.addEventListener('click', e => {
      const b = e.target.closest('[data-bcmd]');
      const a = bubble._area;
      if (!b || !a) return;
      if (!b.dataset.bcmd.startsWith('linkfmt:')) hideBubble();   // Format umschalten: Blase bleibt (zeigt den neuen Zustand)
      ttExec(a, b.dataset.bcmd).then(() => { if (b.dataset.bcmd.startsWith('linkfmt:')) linkBubble(a, a._tt.state()); });
    });
    addEventListener('scroll', () => { if (bubble._area) linkBubble(bubble._area, bubble._area._tt.state()); }, { passive: true });
  }
  const cur = tt.currentLink() || {};
  const href = cur.href || '';
  const shown = cur.ref && /^page:/.test(cur.ref) ? t('Seite') + ': ' + shortUrl(href) : shortUrl(href);
  // Linkformate des Kits (z. B. „Button“) als Umschalter in der Blase – wenn das Profil sie erlaubt
  const fmts = profile(area.closest('.rte')?.dataset.profile ?? area.dataset.editProfile ?? area.dataset.entryProfile).has('linkformats') ? linkFormats() : [];
  const key = href + '|' + fmts.map(f => f[0]).join(',');
  if (bubble._href !== key) {
    bubble.innerHTML = `<a class="rte-bubble__url" href="${esc(href)}" target="_blank" rel="noopener" title="${esc(t('In neuem Tab öffnen'))}: ${esc(href)}">${esc(shown || t('(ohne Ziel)'))}</a>`
      + `<button type="button" data-bcmd="link" title="${esc(t('Link bearbeiten'))} (${kbd('K')})">${icon('link')}<span>${esc(t('Bearbeiten'))}</span></button>`
      + (fmts.length ? '<span class="rte-bubble__sep" aria-hidden="true"></span>' + fmts.map(([v, l, sh, h]) => `<button type="button" data-bcmd="linkfmt:${esc(v)}" aria-pressed="false" title="${esc(t('Link als {name}', { name: l }))}${h ? ' – ' + esc(h) : ''}">${esc(sh || l)}</button>`).join('') + '<span class="rte-bubble__sep" aria-hidden="true"></span>' : '')
      + `<button type="button" data-bcmd="unlink" aria-label="${esc(t('Link entfernen'))}" title="${esc(t('Link entfernen'))}">${icon('unlink')}</button>`;
    bubble._href = key;
  }
  bubble.querySelectorAll('[data-bcmd^="linkfmt:"]').forEach(b => b.setAttribute('aria-pressed', st.linkClass === b.dataset.bcmd.slice(8) ? 'true' : 'false'));
  bubble._area = area;
  bubble.hidden = false;
  const c = ed.view.coordsAtPos(ed.state.selection.from);
  const w = bubble.offsetWidth, h = bubble.offsetHeight;
  let top = c.bottom + 8;
  if (top + h > innerHeight - 8) top = c.top - h - 8;
  // Website: Ebene liegt absolut im Dokument (Shadow-Host oben links) → Dokument-Koordinaten; Verwaltung: body, ebenfalls absolut
  bubble.style.top = (top + scrollY) + 'px';
  bubble.style.left = (Math.max(8, Math.min(c.left - 12, innerWidth - w - 8)) + scrollX) + 'px';
}
/*
 * HTML-Quelltext (Werkzeug „source“): Textfeld statt Editor; zurück übernimmt der Editor den Quelltext (was er nicht kennt,
 * fällt weg – wie beim Speichern). Nur in Formularfeldern (.rte).
 */
const BLOCKS_RE = /<\/(p|h[2-4]|li|blockquote|ul|ol|table|thead|tbody|tr|caption)>|<(ul|ol|table|thead|tbody|tr)(\s[^>]*)?>|<br>/g;
const prettyHtml = h => String(h || '').replace(BLOCKS_RE, m => m + '\n').replace(/\n(<\/?(ul|ol|thead|tbody|table)\b)/g, '\n$1').replace(/\n{2,}/g, '\n').trim();
function toggleSource(area) {
  const box = area.closest('.rte');
  if (!box) return;
  const bar = area._rteBar;
  let ta = box.querySelector('.rte-source');
  if (!ta) {
    ta = d.createElement('textarea');
    ta.className = 'rte-source';
    ta.spellcheck = false;
    ta.setAttribute('aria-label', t('HTML-Quelltext'));
    // Beim Verlassen übernehmen – so speichert auch ein Formular, das im Quelltext abgeschickt wird
    ta.addEventListener('change', () => area._tt.setHtml(ta.value.replace(/\n/g, ''), true));
    area.after(ta);
  }
  const on = !box.classList.contains('is-source');
  if (on) {
    ta.value = prettyHtml(area._tt.html);
    ta.hidden = false;
    ta.style.minHeight = Math.max(160, area.offsetHeight) + 'px';
    area.hidden = true;
    box.classList.add('is-source');
    ta.focus();
  } else {
    area._tt.setHtml(ta.value.replace(/\n/g, ''), true);
    ta.hidden = true;
    area.hidden = false;
    box.classList.remove('is-source');
    area._tt.focus();
  }
  // Leiste: im Quelltext nur „Weitere“ (zurück) bedienbar
  if (bar) {
    $$('button', bar).forEach(b => { if (!b.closest('.rte-menu--more') && b.dataset.menu !== 'more') b.disabled = on; });
    bar.querySelector('[data-cmd=source]')?.setAttribute('aria-checked', on ? 'true' : 'false');
  }
}
/** Kleiner Dialog mit Zahlenfeld (Startnummer einer Liste) – Ergebnis Zahl oder null */
function askNumber(label, value, returnFocus) {
  return new Promise(resolve => {
    const dlg = d.createElement('dialog');
    dlg.className = 'adm-dialog adm-dialog--small rte-numdlg';
    dlg.innerHTML = `<form method="dialog"><label class="rte-numdlg__l">${esc(label)} <input type="number" min="1" max="100000" step="1" value="${+value || 1}" required></label>`
      + `<p class="rte-numdlg__b"><button type="button" class="adm-btn" value="cancel">${esc(t('Abbrechen'))}</button> <button class="adm-btn adm-btn--primary" value="ok">${esc(t('Übernehmen'))}</button></p></form>`;
    layerBox().append(dlg);
    const inp = dlg.querySelector('input');
    let res = null;
    dlg.querySelector('[value=cancel]').addEventListener('click', () => dlg.close());
    dlg.querySelector('form').addEventListener('submit', () => { res = Math.max(1, parseInt(inp.value, 10) || 1); });
    dlg.addEventListener('close', () => { dlg.remove(); returnFocus?.focus?.(); resolve(res); });
    dlg.showModal();
    inp.select();
  });
}
/*
 * Bild-Leiste (Tiptap): Bild/Video gewählt → Leiste darunter mit Ausrichtung, Größe, Bildunterschrift, Austauschen, Entfernen.
 */
let mbubble = null;
const MEDIA_ALIGNS = [['none', 'image', 'Normal (volle Textbreite)'], ['left', 'media-left', 'Links, Text fließt rechts'], ['center', 'media-center', 'Zentriert'],
  ['right', 'media-right', 'Rechts, Text fließt links'], ['wide', 'media-wide', 'Breit (über die Textspalte)']];
const MEDIA_SIZES = [['s', 'Klein'], ['m', 'Mittel'], ['full', 'Voll']];
function hideMediaBubble(area) {
  if (mbubble && (!area || mbubble._area === area)) { mbubble.hidden = true; mbubble._area = null; }
}
function mediaBubble(area, st) {
  const tt = area._tt;
  if (!st.media || !tt.editor.isFocused) { hideMediaBubble(area); return; }
  if (!mbubble) {
    mbubble = d.createElement('div');
    mbubble.className = 'rte-bubble rte-bubble--media';
    mbubble.setAttribute('role', 'toolbar');
    mbubble.setAttribute('aria-label', t('Bild formatieren'));
    mbubble.hidden = true;
    mbubble.innerHTML = MEDIA_ALIGNS.map(([v, ic, l]) => `<button type="button" data-bcmd="media:align:${v}" aria-pressed="false" aria-label="${esc(t(l))}" title="${esc(t(l))}">${icon(ic)}</button>`).join('')
      + '<span class="rte-bubble__sep" aria-hidden="true"></span>'
      + MEDIA_SIZES.map(([v, l]) => `<button type="button" data-bcmd="media:size:${v}" aria-pressed="false" title="${esc(t('Größe: {size}', { size: t(l) }))}">${esc(t(l))}</button>`).join('')
      + '<span class="rte-bubble__sep" aria-hidden="true"></span>'
      + `<button type="button" data-bcmd="media:caption" aria-pressed="false" title="${esc(t('Bildunterschrift'))}">${icon('caption')}<span>${esc(t('Unterschrift'))}</span></button>`
      + `<button type="button" data-bcmd="media:replace" aria-label="${esc(t('Austauschen'))}" title="${esc(t('Austauschen'))}">${icon('replace')}</button>`
      + `<button type="button" data-bcmd="media:delete" aria-label="${esc(t('Entfernen'))}" title="${esc(t('Entfernen'))}">${icon('trash')}</button>`;
    layerBox().append(mbubble);
    mbubble.addEventListener('mousedown', e => e.preventDefault());
    mbubble.addEventListener('click', async e => {
      const b = e.target.closest('[data-bcmd]');
      const a = mbubble._area;
      if (!b || !a) return;
      const cmd = b.dataset.bcmd;
      if (cmd === 'media:caption') {
        const cur = a._tt.state().mediaCaption || '';
        const v = await askText(t('Bildunterschrift'), cur, a, t('Leer lassen für keine Unterschrift. Der Alternativtext kommt aus der Mediathek.'));
        a._tt.focus();
        if (v !== null) a._tt.setMedia({ caption: v.trim().slice(0, 300) });
      } else if (cmd === 'media:replace') {
        const prof = profile(a.closest('.rte')?.dataset.profile ?? a.dataset.editProfile ?? a.dataset.entryProfile);
        const m = await window.CMSMedia?.pick(prof.has('video') ? 'visual' : 'image');
        a._tt.focus();
        if (m && ((m.kind === 'video' && prof.has('video')) || (m.kind !== 'video' && prof.has('image')))) a._tt.setMedia({ id: +m.id, kind: m.kind === 'video' ? 'video' : 'image', thumb: m.thumb || '', alt: m.alt || '' });
      } else {
        a._tt.exec(cmd);
      }
      if (a._rteBar) Rich.state(a, a._rteBar); else mediaBubble(a, a._tt.state());
    });
    addEventListener('scroll', () => { if (mbubble._area) mediaBubble(mbubble._area, mbubble._area._tt.state()); }, { passive: true });
  }
  mbubble._area = area;
  mbubble.hidden = false;
  $$('[data-bcmd^="media:align:"]', mbubble).forEach(b => b.setAttribute('aria-pressed', (st.mediaAlign || 'none') === b.dataset.bcmd.slice(12) ? 'true' : 'false'));
  $$('[data-bcmd^="media:size:"]', mbubble).forEach(b => {
    b.setAttribute('aria-pressed', (st.mediaSize || 'full') === b.dataset.bcmd.slice(11) ? 'true' : 'false');
    b.disabled = st.mediaAlign === 'wide';
  });
  mbubble.querySelector('[data-bcmd="media:caption"]').setAttribute('aria-pressed', st.mediaCaption ? 'true' : 'false');
  const r = tt.mediaRect();
  if (!r) return;
  const w = mbubble.offsetWidth, h = mbubble.offsetHeight;
  let top = r.bottom + 8;
  if (top + h > innerHeight - 8) top = Math.max(8, r.top - h - 8);
  mbubble.style.top = (top + scrollY) + 'px';
  mbubble.style.left = (Math.max(8, Math.min(r.left + r.width / 2 - w / 2, innerWidth - w - 8)) + scrollX) + 'px';
}
/*
 * Kontextmenü (Tiptap): Rechtsklick, Kontextmenü-Taste oder Umschalt+F10 in einer Tabelle, auf einem Bild, in einem Link oder
 * in einer Liste zeigt die passenden Befehle an der Stelle – dieselben Einträge wie die Menüs der Leiste (role=menu, Pfeile,
 * Esc). Anderswo bleibt das Menü des Browsers (Rechtschreibung).
 */
let ctx = null;
function closeCtx(focus) {
  if (!ctx || ctx.hidden) return;
  ctx.hidden = true;
  const a = ctx._area;
  ctx._area = null;
  if (focus && a?._tt) a._tt.focus();
}
function openCtx(area, x, y) {
  const tt = area._tt, bar = area._rteBar;
  if (!tt || !bar) return false;
  const st = tt.state();
  const menuOf = n => bar.querySelector(`.rte-menu--${n}`);
  let html = '', label = '';
  if (st.media && menuOf('media')) { html = menuOf('media').innerHTML; label = t('Bild oder Video'); }
  else if (st.table && menuOf('table')) { html = menuOf('table').innerHTML; label = t('Tabelle'); }
  else if (st.link) {
    label = t('Link');
    html = item('link', 'Link bearbeiten …', { pre: `<span class="rte-mi__i">${icon('link')}</span>` }) + item('unlink', 'Link entfernen', { pre: `<span class="rte-mi__i">${icon('unlink')}</span>` })
      + (profile(area.closest('.rte')?.dataset.profile ?? area.dataset.editProfile ?? area.dataset.entryProfile).has('linkformats') && linkFormats().length
        ? '<span class="rte-menu__sep" role="separator"></span>' + linkFormats().map(([v, l, , h]) => item('linkfmt:' + v, t('Link als {name}', { name: l }), { radio: 1, hint: h, pre: `<span class="rte-mi__i">${icon('link')}</span>` })).join('') : '');
  } else if (st.list && menuOf('list')) { html = menuOf('list').innerHTML; label = t('Liste'); }
  if (!html) return false;
  if (!ctx) {
    ctx = d.createElement('div');
    ctx.className = 'rte-bar rte-ctx';
    ctx.innerHTML = '<div class="rte-menu" role="menu"></div>';
    ctx.hidden = true;
    layerBox().append(ctx);
    const m = ctx.firstChild;
    m.addEventListener('mousedown', e => e.preventDefault());
    m.addEventListener('click', async e => {
      const b = e.target.closest('[data-cmd]');
      const a = ctx._area;
      if (!b || !a || b.getAttribute('aria-disabled') === 'true') return;
      closeCtx(false);
      await Rich.exec(a, b.dataset.cmd);
      if (a._rteBar) Rich.state(a, a._rteBar);
    });
    m.addEventListener('keydown', e => {
      const list = items(m), i = list.indexOf(e.target);
      const go = n => { e.preventDefault(); list[(n + list.length) % list.length]?.focus(); };
      if (e.key === 'ArrowDown') go(i + 1);
      else if (e.key === 'ArrowUp') go(i - 1);
      else if (e.key === 'Home') go(0);
      else if (e.key === 'End') go(list.length - 1);
      else if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); closeCtx(true); }
    });
    d.addEventListener('mousedown', e => { if (ctx && !ctx.hidden && !e.composedPath().includes(ctx)) closeCtx(false); }, true);
    addEventListener('scroll', () => closeCtx(false), { passive: true });
    addEventListener('resize', () => closeCtx(false));
  }
  const m = ctx.firstChild;
  m.innerHTML = html;
  m.setAttribute('aria-label', label);
  ctx._area = area;
  ctx.hidden = false;
  ttState(area, ctx);   // Zustände (gesperrt, gewählt) wie in der Leiste
  // Lage: an der Stelle, im Fenster gehalten (Ebene: Verwaltung body, Website Shadow DOM – Dokument-Koordinaten)
  const w = ctx.offsetWidth, h = ctx.offsetHeight;
  const left = Math.max(8, Math.min(x, innerWidth - w - 8)), top = Math.max(8, Math.min(y, innerHeight - h - 8));
  ctx.style.left = (left + scrollX) + 'px';
  ctx.style.top = (top + scrollY) + 'px';
  (items(m)[0])?.focus();
  return true;
}
/** Kleiner Dialog mit Textfeld – Ergebnis Text oder null (Abbrechen) */
function askText(label, value, returnFocus, hint = '') {
  return new Promise(resolve => {
    const dlg = d.createElement('dialog');
    const MAX = 300;
    const uid = 'rte-txt-' + Math.random().toString(36).slice(2, 8);
    dlg.className = 'adm-dialog adm-dialog--small rte-numdlg rte-txtdlg';
    // Volle Breite, Hinweis und Zähler am Feld (aria-describedby)
    dlg.innerHTML = `<form method="dialog"><label class="rte-numdlg__l" for="${uid}">${esc(label)}</label>`
      + `<input id="${uid}" class="rte-txtdlg__in" type="text" maxlength="${MAX}" value="${esc(value || '')}" aria-describedby="${uid}-h ${uid}-n" autocomplete="off">`
      + `<p class="rte-txtdlg__meta"><span id="${uid}-h">${esc(hint)}</span><span id="${uid}-n" class="rte-txtdlg__n" aria-live="polite"></span></p>`
      + `<p class="rte-numdlg__b"><button type="button" class="adm-btn" value="cancel">${esc(t('Abbrechen'))}</button> <button class="adm-btn adm-btn--primary" value="ok">${esc(t('Übernehmen'))}</button></p></form>`;
    layerBox().append(dlg);
    const inp = dlg.querySelector('input');
    const n = dlg.querySelector('.rte-txtdlg__n');
    const count = () => { n.textContent = t('{n} / {max} Zeichen', { n: inp.value.length, max: MAX }); };
    inp.addEventListener('input', count);
    count();
    let res = null;
    dlg.querySelector('[value=cancel]').addEventListener('click', () => dlg.close());
    dlg.querySelector('form').addEventListener('submit', () => { res = inp.value; });
    dlg.addEventListener('close', () => { dlg.remove(); returnFocus?.focus?.(); resolve(res); });
    dlg.showModal();
    inp.select();
  });
}
function ttState(area, bar) {
  const st = area._tt.state();
  linkBubble(area, st);
  mediaBubble(area, st);
  const style = st.quote ? 'blockquote' : st.heading || (pStyles().includes(st.paragraphClass) ? st.paragraphClass : 'p');
  const inList = !!st.list;
  const has = (list, c) => String(list || '').split(/\s+/).includes(c);
  const on = c => c === 'insertUnorderedList' ? st.list === 'UL' && !st.check
    : c === 'insertOrderedList' ? st.list === 'OL'
    : c === 'checklist' ? st.check
    : c === 'dl' ? !!st.dl
    : c === 'mark' ? st.mark
    : c === 'link' ? st.link
    : HEADINGS.includes(c) ? st.heading === c
    : c === 'blockquote' ? st.quote
    : c.startsWith('style:') ? c.slice(6) === style
    : c.startsWith('color:') ? c.slice(6) === st.color
    : c.startsWith('inline:') ? (st.inline || []).includes(c.slice(7))
    : c.startsWith('hstyle:') ? !!st.heading && has(st.headingClass, c.slice(7))
    : c.startsWith('listfmt:') ? inList && has(st.listClass, c.slice(8))
    : c.startsWith('linkfmt:') ? st.link && st.linkClass === c.slice(8)
    : ['bold', 'italic', 'superscript', 'subscript'].includes(c) ? !!st[c] : false;
  $$('[aria-pressed]', bar).forEach(b => b.setAttribute('aria-pressed', on(b.dataset.cmd) ? 'true' : 'false'));
  $$('[aria-checked]', bar).forEach(b => b.setAttribute('aria-checked', on(b.dataset.cmd) ? 'true' : 'false'));
  $$('[data-cmd^="style:"]', bar).forEach(b => { if (!/^style:(p|h[2-4]|blockquote)$/.test(b.dataset.cmd)) b.setAttribute('aria-disabled', inList ? 'true' : 'false'); });
  $$('[data-cmd^="hstyle:"]', bar).forEach(b => b.setAttribute('aria-disabled', st.heading ? 'false' : 'true'));
  $$('[data-cmd^="linkfmt:"]', bar).forEach(b => b.setAttribute('aria-disabled', st.link ? 'false' : 'true'));
  // Ausrichtung: Knöpfe/Menü zeigen die des aktuellen Absatzes; Symbol des Menüs folgt
  $$('[data-cmd^="align:"]', bar).forEach(b => {
    const v = b.dataset.cmd.slice(6);
    b.setAttribute('aria-disabled', st.align ? 'false' : 'true');
    if (b.hasAttribute('aria-pressed')) b.setAttribute('aria-pressed', st.align === v ? 'true' : 'false');
    if (b.hasAttribute('aria-checked')) b.setAttribute('aria-checked', st.align === v ? 'true' : 'false');
  });
  const alb = bar.querySelector('[data-menu=align] .rte-ico-al');
  if (alb && st.align) alb.innerHTML = icon('align-' + st.align);
  // Bild/Video: Ausrichtung und Entfernen nur bei gewähltem Bild
  $$('[data-cmd^="media:"]', bar).forEach(b => {
    const c = b.dataset.cmd;
    b.setAttribute('aria-disabled', c === 'media:insert' ? 'false' : st.media ? 'false' : 'true');
    if (c.startsWith('media:align:')) b.setAttribute('aria-checked', st.media && (st.mediaAlign || 'none') === c.slice(12) ? 'true' : 'false');
    if (c.startsWith('media:size:')) b.setAttribute('aria-checked', st.media && (st.mediaSize || 'full') === c.slice(11) ? 'true' : 'false');
  });
  // Nummerierte Liste: Zählweise/Startnummer nur in einer nummerierten Liste
  $$('[data-cmd^="oltype:"], [data-cmd="olstart"]', bar).forEach(b => {
    b.setAttribute('aria-disabled', st.olType ? 'false' : 'true');
    if (b.dataset.cmd.startsWith('oltype:')) b.setAttribute('aria-checked', st.olType === b.dataset.cmd.slice(7) ? 'true' : 'false');
  });
  const os = bar.querySelector('[data-cmd="olstart"] .rte-mi__t');
  if (os) os.textContent = st.olType && st.olStart > 1 ? t('Beginnt bei {n} …', { n: st.olStart }) : t('Beginnt bei …');
  // Tabelle: Befehle nur in einer Tabelle; Einfügen nicht in einer Tabelle
  $$('[data-cmd^="table:"]', bar).forEach(b => b.setAttribute('aria-disabled', (b.dataset.cmd === 'table:insert') === !!st.table ? 'true' : 'false'));
  const tcls = String(st.tableClass || '').split(/\s+/);
  [['table:header', !!st.headerRow], ['table:sortable', tcls.includes('t-sortable')], ['table:cards', tcls.includes('t-cards')], ['table:headerCol', false]]
    .forEach(([c, v]) => bar.querySelector(`[data-cmd="${c}"]`)?.setAttribute('aria-checked', v ? 'true' : 'false'));
  const sb = bar.querySelector('[data-menu=style]');
  if (sb) {
    const sx = styleList().find(x => x[0] === style) || BASE_STYLES[0];
    const short = inList ? t('Liste') : t(sx[2]);
    sb.querySelector('.rte-style-l').textContent = short;
    const long = inList ? t('Liste') : t(sx[1]);
    sb.setAttribute('aria-label', short + ' (' + t('Absatzstil') + (long !== short ? ': ' + long : '') + ')');
  }
  const cb = bar.querySelector('[data-menu=color]');
  if (cb) {
    const cbar = cb.querySelector('.rte-cbar');
    if (st.color) { const c = colorsFor(area).find(x => x.name === st.color); cbar.style.background = c?.css || ''; } else cbar.style.background = '';
    cb.setAttribute('aria-label', t('Textfarbe') + (st.color ? ': ' + colorLabel(st.color) : ''));
  }
}
/*
 * Formate wie auf der Website (Core\TextFormats 'css' und 'inline'):
 *  - Formularfelder der Verwaltung: Kit-CSS der Formate in @scope (.rte-area) samt Design-Variablen des Kits, Schriften der
 *    Textauszeichnungen mit Schriftstapel als Rückfall – als eigenes Stylesheet (CSSOM), einmal je Dokument
 *  - Website (Bearbeiten an Ort und Stelle): Kit-CSS der Formate nachladen, falls die Seite es noch nicht hat (z. B. erste Auszeichnung)
 */
let formatsReady = false;
function prepareFormats(area) {
  if (formatsReady) return;
  formatsReady = true;
  const pal = palette(), url = pal.css || '';
  if (!inForm(area)) {
    const path = url.split('?')[0];
    if (url && ![...d.querySelectorAll('link[rel=stylesheet]')].some(l => (l.getAttribute('href') || '').split('?')[0] === path)) {
      const l = d.createElement('link'); l.rel = 'stylesheet'; l.href = url; d.head.append(l);
    }
    return;
  }
  const vars = Object.entries(pal.vars || {}).filter(([k]) => /^--[\w-]+$/.test(k)).map(([k, v]) => `${k}:${String(v).replace(/[;{}]/g, '')}`).join(';');
  const fonts = inlineFormats().filter(r => inlineFont(r)).map(r => `.rte-area .${CSS.escape(r[0])}{font-family:${inlineFont(r)}}`).join('\n');
  const add = css => { try { const sh = new CSSStyleSheet(); sh.replaceSync(css); d.adoptedStyleSheets = [...d.adoptedStyleSheets, sh]; } catch {} };
  if (vars || fonts) add((vars ? `.rte{${vars}}\n` : '') + fonts);
  if (url) fetch(url).then(r => (r.ok ? r.text() : '')).then(css => { if (css) add(`@scope (.rte-area) {\n${css.replace(/@import[^;]*;/g, '')}\n}`); }).catch(() => {});
}
/*
 * Schreibhinweise (Barrierefreiheit) unter einem Textfeld: vage Linktexte („hier“, „mehr“), übersprungene Überschriften-Ebenen,
 * leere Überschriften, Tabellen ohne Kopfzeile. Nur Hinweise – nichts wird verhindert. Das Feld beginnt bei H2 (H1 ist der Seitentitel).
 */
const VAGUE_LINKS = /^(hier|hier klicken|klicken sie hier|klick hier|mehr|mehr erfahren|mehr lesen|mehr infos|weiter|weiterlesen|link|details|here|click here|more|read more|learn more|this link)$/i;
function a11yFindings(root) {
  const out = [];
  const vague = [...new Set([...root.querySelectorAll('a')].map(a => a.textContent.replace(/\s+/g, ' ').trim().replace(/[.:!…»>→]+$/u, '')).filter(x => VAGUE_LINKS.test(x)))];
  if (vague.length) out.push(t('Linktext sagt nicht, wohin er führt: „{t}“ – besser das Ziel nennen (z. B. „Preisliste als PDF“).').replace('{t}', vague.join('“, „')));
  let last = 1;
  const skipped = [], empty = [];
  root.querySelectorAll('h2, h3, h4').forEach(h => {
    const l = +h.tagName[1];
    if (!h.textContent.trim()) empty.push('H' + l);
    if (l > last + 1) skipped.push(`H${last} → H${l}`);
    last = l;
  });
  if (skipped.length) out.push(t('Überschriften-Ebene übersprungen ({t}) – Ebenen der Reihe nach verwenden.').replace('{t}', skipped.join(', ')));
  if (empty.length) out.push(t('Leere Überschrift ({t}) – Text ergänzen oder als normalen Absatz setzen.').replace('{t}', empty.join(', ')));
  const noHead = [...root.querySelectorAll('table')].filter(tb => !tb.querySelector('tr')?.querySelector('th')).length;
  if (noHead) out.push(t('Tabelle ohne Kopfzeile – im Tabellen-Menü „Erste Zeile als Kopf“ wählen, damit Screenreader die Spalten benennen.'));
  return out;
}
function a11yHints(area, tt) {
  const box = d.createElement('div');
  box.className = 'rte-hints';
  box.hidden = true;
  (area.closest('.rte') || area).after(box);
  let timer = 0;
  const paint = () => {
    const list = a11yFindings(tt.editor.view.dom);
    box.hidden = !list.length;
    box.innerHTML = list.length ? `<span class="rte-hints__t">${esc(t('Hinweise zur Barrierefreiheit'))}</span><ul>${list.map(x => `<li>${esc(x)}</li>`).join('')}</ul>` : '';
  };
  tt.editor.on('update', () => { clearTimeout(timer); timer = setTimeout(paint, 600); });
  tt.editor.on('destroy', () => { clearTimeout(timer); box.remove(); });
  paint();
}
Rich.a11yFindings = a11yFindings;
/** Tiptap an ein Feld hängen (Formularfelder: admin.js initRte). onChange(html) bei jeder Änderung. */
Rich.attach = async (area, mode, onChange, o = {}) => {
  const m = await lazy('admin-tiptap');
  if (!m.create) return null;
  // Editor-Profil: am Formularfeld (.rte data-profile), Seitenfeld (data-edit-profile) bzw. Eintragsfeld (data-entry-profile)
  const prof = profile(o.profile ?? area.closest('.rte')?.dataset.profile ?? area.dataset.editProfile ?? area.dataset.entryProfile);
  prepareFormats(area);
  const tt = m.create(area, { mode, onChange, markdown: markdownPaste, mount: !!o.mount, html: o.html, label: o.label, tools: [...prof.tools], headings: prof.headings,
    inline: inlineFormats().map(r => [r[0], r[4]]),
    autoHref: text => hrefFor(text),
    // Wie bisher: nach umgewandeltem Markdown bietet ein Hinweis „Als Text einfügen“
    onMarkdownPaste: text => pasteTip(layerBox(), () => { tt.editor.commands.undo(); tt.editor.chain().focus().insertContent(text.replace(/[&<>]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c])).replace(/\r?\n/g, '<br>')).run(); }),
    onSelection: () => { if (area._rteBar) Rich.state(area, area._rteBar); } });
  // Schreibhinweise zur Barrierefreiheit unter dem Feld (nur Formularfelder; Profil-Schalter „hints“)
  if (!o.mount && mode !== 'inline' && prof.hints) a11yHints(area, tt);
  if (o.onFocus) tt.editor.on('focus', o.onFocus);
  if (o.onBlur) tt.editor.on('blur', o.onBlur);
  tt.editor.on('blur', () => setTimeout(() => { if (!tt.editor.isDestroyed && !tt.editor.isFocused) { hideBubble(area); hideMediaBubble(area); } }, 150));
  tt.editor.on('selectionUpdate', () => { if (!area._rteBar) { const st = tt.state(); linkBubble(area, st); mediaBubble(area, st); } });
  tt.editor.on('destroy', () => { hideBubble(area); hideMediaBubble(area); closeCtx(false); });
  // Kontextmenü: Rechtsklick bzw. Kontextmenü-Taste / Umschalt+F10 (an der Schreibmarke)
  const dom = tt.editor.view.dom;
  dom.addEventListener('contextmenu', e => {
    if (e.clientX || e.clientY) {
      const pos = tt.editor.view.posAtCoords({ left: e.clientX, top: e.clientY });
      // Rechtsklick außerhalb der Auswahl: Schreibmarke dorthin (Bild: Bild auswählen)
      const sel = tt.editor.state.selection;
      if (pos && (pos.pos < sel.from || pos.pos > sel.to)) {
        const node = pos.inside >= 0 ? tt.editor.state.doc.nodeAt(pos.inside) : null;
        if (node?.type.name === 'cmsMedia') tt.editor.commands.setNodeSelection(pos.inside); else tt.editor.commands.setTextSelection(pos.pos);
      }
    }
    const c = tt.editor.view.coordsAtPos(tt.editor.state.selection.from);
    const x = e.clientX || c.left, y = e.clientY || c.bottom + 4;
    if (openCtx(area, x, y)) e.preventDefault();
  });
  dom.addEventListener('keydown', e => {
    if ((e.key === 'F10' && e.shiftKey) || e.key === 'ContextMenu') {
      const c = tt.editor.view.coordsAtPos(tt.editor.state.selection.from);
      if (openCtx(area, c.left, c.bottom + 4)) { e.preventDefault(); e.stopPropagation(); }
    }
  });
  return tt;
};
/** Welcher Editor? Immer Tiptap – nur data-editor="classic" (Konfiguration 'editor' => 'classic', Notschalter für den Übergang) nimmt den bisherigen */
Rich.kind = () => ((d.querySelector('script[data-editor]')?.dataset.editor || d.documentElement.dataset.editor) === 'classic' ? '' : 'tiptap');

export { Rich };
