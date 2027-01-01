/*
 * Tiptap-Editor für Rich-Text (lädt bei Bedarf, _lazy.js: lazy('admin-tiptap')).
 *
 * Gleiches HTML wie der bisherige Editor (_rte.js) und die Whitelist Core\Sanitizer – bestehende Inhalte bleiben unverändert:
 *   <p class="t-…">, <h2>–<h4> (mit Kit-Klasse), <blockquote>, <ul class="check|…">, <ol class="…" start>, <li>,
 *   <strong>/<b>, <em>/<i>, <mark>, <sup>, <sub>, <span class="c-…">, <a href data-link title target rel data-video-lb class>, <br>.
 * Modi: 'rich' (Absätze, Listen, Überschriften) und 'inline' (eine Zeile: fett, kursiv, Marker, Farbe, Link, Umbruch –
 * z. B. Überschriften und Titel mit Hervorhebung).
 *
 * Die Leiste, Menüs, Kit-Stile und -Farben, Linkauswahl und KI bleiben in _rte.js; sie rufen über area._tt (Adapter unten)
 * die Befehle dieses Editors auf.
 */
import { Editor, Extension, Mark, Node, mergeAttributes } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { Focus } from '@tiptap/extensions';
import Document from '@tiptap/extension-document';
import Highlight from '@tiptap/extension-highlight';
import Subscript from '@tiptap/extension-subscript';
import Superscript from '@tiptap/extension-superscript';
import Link from '@tiptap/extension-link';
import { Table, TableRow, TableHeader, TableCell } from '@tiptap/extension-table';
import { Plugin, PluginKey, Selection } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { DOMSerializer } from '@tiptap/pm/model';

// Klassen an Absätzen, Überschriften und Listen (Kit-Formate: Core\TextFormats) – genau ein Attribut „class“.
// Option alignCenter: Kit-Stil „Zentriert“ (t-center) wird zur Ausrichtung (Profil mit Werkzeug „Ausrichtung“)
const Classes = Extension.create({
  name: 'cmsClasses',
  addOptions() { return { alignCenter: false }; },
  addGlobalAttributes() {
    const conv = this.options.alignCenter;
    return [{
      types: ['paragraph', 'heading', 'bulletList', 'orderedList', 'table'],
      attributes: {
        class: {
          default: null,
          // ohne Ausrichtung (ta-*): die hat ein eigenes Attribut
          parseHTML: el => (el.getAttribute('class') || '').split(/\s+/).filter(c => c && !c.startsWith('ta-') && !(conv && c === 't-center')).join(' ') || null,
          renderHTML: a => (a.class ? { class: a.class } : {}),
        },
      },
    }, {
      // Ausrichtung (Werkzeug „Ausrichtung“): Klasse ta-center|ta-right|ta-justify zusätzlich zum Stil des Kits
      types: ['paragraph', 'heading'],
      attributes: {
        align: {
          default: null,
          parseHTML: el => ([...el.classList].find(c => /^ta-(center|right|justify)$/.test(c)) || '').slice(3) || (conv && el.classList.contains('t-center') ? 'center' : null),
          renderHTML: a => (a.align ? { class: 'ta-' + a.align } : {}),
        },
      },
    }];
  },
});

// Textfarbe des Kits: <span class="c-accent"> (nur Namen, nie Farbwerte)
const TextColor = Mark.create({
  name: 'textColor',
  addAttributes() {
    return { color: { default: null, parseHTML: el => [...el.classList].find(c => c.startsWith('c-'))?.slice(2) || null, renderHTML: () => ({}) } };
  },
  parseHTML() {
    return [{ tag: 'span', getAttrs: el => ([...el.classList].some(c => c.startsWith('c-')) ? null : false) }];
  },
  renderHTML({ mark }) {
    return ['span', { class: 'c-' + mark.attrs.color }, 0];
  },
});

// Textauszeichnung des Kits (Core\TextFormats 'inline', z. B. Schrift „Überschriften“): <span class="ff-head">. Mehrere Marken
// nebeneinander (excludes ''), damit Gruppen kombinierbar sind – derselben Gruppe ersetzt setInline() (Befehl inline:…).
const InlineStyle = Mark.create({
  name: 'inlineStyle',
  excludes: '',
  addOptions() { return { classes: [] }; },
  addAttributes() {
    return { cls: { default: null, parseHTML: el => [...el.classList].find(c => this.options.classes.includes(c)) || null, renderHTML: () => ({}) } };
  },
  parseHTML() {
    return [{ tag: 'span', consuming: false, getAttrs: el => ([...el.classList].some(c => this.options.classes.includes(c)) ? null : false) }];
  },
  renderHTML({ mark }) {
    return ['span', { class: mark.attrs.cls }, 0];
  },
});

// Link mit stabilem Verweis (data-link = page:12 …), Titel, neuer Tab, Video-Lightbox aus, Link-Format (Klasse)
const CmsLink = Link.extend({
  addAttributes() {
    const keep = (name, attr = name) => ({ default: null, parseHTML: el => el.getAttribute(attr), renderHTML: a => (a[name] ? { [attr]: a[name] } : {}) });
    return {
      href: { default: null, parseHTML: el => el.getAttribute('href') },
      target: keep('target'),
      rel: keep('rel'),
      title: keep('title'),
      class: keep('class'),
      dataLink: keep('dataLink', 'data-link'),
      videoLb: keep('videoLb', 'data-video-lb'),
    };
  },
}).configure({ openOnClick: false, autolink: true, linkOnPaste: false, defaultProtocol: 'https', HTMLAttributes: { target: null, rel: null, class: null } });

// Einzeilig: Text direkt im Element (kein Absatz – z. B. in einer Überschrift), Enter = Zeilenumbruch
const OneLine = Document.extend({ content: 'inline*' });
const InlineKeys = Extension.create({
  name: 'cmsInlineKeys',
  addKeyboardShortcuts() {
    return { Enter: () => this.editor.commands.setHardBreak(), 'Shift-Enter': () => this.editor.commands.setHardBreak() };
  },
});
// Mehrzeilig: Umschalt+Enter = weicher Umbruch; „Hervorgehoben“ ist ein Einstieg – der nächste Absatz ist wieder normal
const RichKeys = Extension.create({
  name: 'cmsRichKeys',
  addKeyboardShortcuts() {
    return {
      'Shift-Enter': () => this.editor.commands.setHardBreak(),
      'Mod-Shift-h': () => !!this.editor.commands.toggleHighlight?.(),   // nur mit Werkzeug „Markieren“ (Profil)
      // Enter in einer leeren Zeile mit Absatzstil (Hinweis, Tipp, Achtung, Hervorgehoben …) beendet den Stil – so kommt man
      // aus einer Box wieder heraus; nach „Hervorgehoben“ ist schon die nächste Zeile normal (Einstieg)
      Enter: () => {
        const { $from, empty } = this.editor.state.selection;
        const p = $from.parent;
        if (!empty || p.type.name !== 'paragraph' || !p.attrs.class) return false;
        if (!p.content.size) return this.editor.commands.updateAttributes('paragraph', { class: null });
        if (p.attrs.class === 't-lead' && $from.parentOffset === p.content.size) {
          return this.editor.chain().splitBlock().updateAttributes('paragraph', { class: null }).run();
        }
        return false;
      },
    };
  },
});

/*
 * Website (Seiteneditor in Editor.js): Editor.js markiert die Absätze im Feld mit data-empty="true|false". ProseMirror
 * hält das für eine fremde Änderung und zeichnet den Absatz neu – Editor.js markiert erneut: Endlosschleife. Die
 * Knotenansicht hier rendert wie gewohnt (toDOM), lässt aber genau diese Markierung durchgehen.
 */
const FOREIGN_ATTRS = ['data-empty'];
/*
 * Redaktionsnotizen [# … #] (Core\EditorNotes): im Text hervorgehoben, davor ein Knopf „Notiz“ – er öffnet denselben Dialog wie
 * im bisherigen Editor (_notes.js: „Als Text übernehmen“ / „Notiz löschen“). Nur Dekoration: der gespeicherte Text bleibt gleich.
 */
const NOTE_RE = /\[#[\s ][\s\S]*?#\]/g;
const notesKey = new PluginKey('cmsNotes');
function noteRanges(doc) {
  const out = [];
  doc.descendants((node, pos) => {
    if (!node.isTextblock) return true;
    // Text des Absatzes mit Zuordnung Zeichen → Dokumentposition (Text kann über Marken verteilt sein)
    let text = '';
    const map = [];
    node.forEach((child, off) => {
      if (child.isText) { for (let i = 0; i < child.text.length; i++) map.push(pos + 1 + off + i); text += child.text; }
      else { map.push(-1); text += '￼'; }
    });
    for (const m of text.matchAll(NOTE_RE)) {
      const a = map[m.index], b = map[m.index + m[0].length - 1];
      if (a >= 0 && b >= 0) out.push({ from: a, to: b + 1, text: m[0].replace(/^\[#[\s ]*/, '').replace(/\s*#\]$/, '') });
    }
    return false;
  });
  return out;
}
const Notes = Extension.create({
  name: 'cmsNotes',
  addProseMirrorPlugins() {
    const editor = this.editor;
    const build = doc => DecorationSet.create(doc, noteRanges(doc).flatMap(r => [
      Decoration.widget(r.from, () => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'cms-note-tt__btn';
        b.contentEditable = 'false';
        b.textContent = window.CMSAdmin?.t ? window.CMSAdmin.t('Notiz') : 'Notiz';
        b.dataset.noteFrom = r.from;
        return b;
      }, { side: -1, key: 'n' + r.from + ':' + r.text }),
      Decoration.inline(r.from, r.to, { class: 'cms-note-tt', title: r.text }),
    ]));
    return [new Plugin({
      key: notesKey,
      state: { init: (_, s) => build(s.doc), apply: (tr, old) => (tr.docChanged ? build(tr.doc) : old) },
      props: {
        decorations: s => notesKey.getState(s),
        handleDOMEvents: {
          mousedown: (view, e) => (e.target.closest?.('.cms-note-tt__btn') ? (e.preventDefault(), true) : false),
          click: (view, e) => {
            const btn = e.target.closest?.('.cms-note-tt__btn');
            if (!btn) return false;
            e.preventDefault();
            const from = +btn.dataset.noteFrom;
            const r = noteRanges(view.state.doc).find(x => x.from === from);
            if (!r || !window.CMSNotes?.pick) return true;
            window.CMSNotes.pick(r.text).then(res => {
              if (!res) return;
              const cur = noteRanges(editor.state.doc).find(x => x.from === from);
              if (!cur) return;
              const tr = editor.state.tr;
              if (res === 'text') tr.insertText(cur.text, cur.from, cur.to); else tr.delete(cur.from, cur.to);
              editor.view.dispatch(tr);
              editor.commands.focus();
            });
            return true;
          },
        },
      },
    })];
  },
});

const ForeignMarks = Extension.create({
  name: 'cmsForeignMarks',
  addProseMirrorPlugins() {
    const view = node => {
      const { dom, contentDOM } = DOMSerializer.renderSpec(document, node.type.spec.toDOM(node));
      return { dom, contentDOM, ignoreMutation: m => m.type === 'attributes' && FOREIGN_ATTRS.includes(m.attributeName) };
    };
    const types = ['paragraph', 'heading', 'blockquote', 'listItem', 'bulletList', 'orderedList'].filter(t => this.editor.schema.nodes[t]);
    return [new Plugin({ props: { nodeViews: Object.fromEntries(types.map(t => [t, view])) } })];
  },
});

/**
 * Erweiterungen je Modus und Editor-Profil (tools: Werkzeuge aus Core\EditorProfiles; null = alle). Was das Profil nicht
 * erlaubt, kennt der Editor gar nicht – auch nicht per Tastenkürzel oder Einfügen (der Server entfernt es ohnehin).
 */
/*
 * Bild/Video aus der Mediathek (Werkzeuge „image“/„video“ im Profil, ab Werk aus): Block ohne Text, gespeichert als
 * <figure class="rt-media [rt-left|rt-right|rt-wide]" data-media="ID" data-kind="image|video"><img src="Vorschau" alt></figure>.
 * Die Website gibt daraus Bild bzw. Player aus der Mediathek aus (Core\RichText::media) – Alt-Text aus der Mediathek.
 */
/* Tabelle mit Überschrift (<caption>, Attribut caption): im Editor nicht direkt bearbeitbar – über „Tabellenüberschrift …“ */
const CmsTable = Table.extend({
  addAttributes() {
    return { ...this.parent?.(), caption: { default: '', parseHTML: el => el.querySelector(':scope > caption')?.textContent.trim() || '', rendered: false } };
  },
  renderHTML(props) {
    const r = this.parent(props);
    const cap = props.node.attrs.caption;
    if (!cap || !Array.isArray(r) || r[0] !== 'table') return r;
    return [r[0], r[1], ['caption', { contenteditable: 'false' }, cap], ...r.slice(2)];
  },
});

const CmsMedia = Node.create({
  name: 'cmsMedia',
  group: 'block',
  atom: true,
  draggable: true,
  selectable: true,
  addAttributes() {
    return {
      id: { default: null, parseHTML: el => +el.getAttribute('data-media') || null, renderHTML: a => ({ 'data-media': a.id }) },
      kind: { default: 'image', parseHTML: el => (el.getAttribute('data-kind') === 'video' ? 'video' : 'image'), renderHTML: a => ({ 'data-kind': a.kind }) },
      align: { default: null, parseHTML: el => (el.className.match(/\brt-(left|center|right|wide)\b/) || [])[1] || null,
        renderHTML: a => ({ class: 'rt-media' + (a.align ? ' rt-' + a.align : '') + (a.size && a.align !== 'wide' ? ' rt-size-' + a.size : '') }) },
      size: { default: null, parseHTML: el => (el.className.match(/\brt-size-(s|m)\b/) || [])[1] || null, rendered: false },
      caption: { default: '', parseHTML: el => el.querySelector('figcaption')?.textContent.trim() || '', rendered: false },
      thumb: { default: '', parseHTML: el => el.querySelector('img')?.getAttribute('src') || '', rendered: false },
      alt: { default: '', parseHTML: el => el.querySelector('img')?.getAttribute('alt') || '', rendered: false },
    };
  },
  parseHTML() { return [{ tag: 'figure[data-media]' }]; },
  renderHTML({ node, HTMLAttributes }) {
    const img = ['img', { src: node.attrs.thumb || '', alt: node.attrs.alt || '' }];
    return node.attrs.caption ? ['figure', HTMLAttributes, img, ['figcaption', {}, node.attrs.caption]] : ['figure', HTMLAttributes, img];
  },
  // Ansicht im Editor: fehlt die Vorschau oder ist sie veraltet (Cache-Name), holt sie die aktuelle aus der Mediathek –
  // nur die Anzeige, der gespeicherte Text bleibt unverändert
  addNodeView() {
    return ({ node }) => {
      const dom = document.createElement('figure');
      const img = document.createElement('img');
      const cap = document.createElement('figcaption');
      const paint = n => {
        dom.className = 'rt-media' + (n.attrs.align ? ' rt-' + n.attrs.align : '') + (n.attrs.size && n.attrs.align !== 'wide' ? ' rt-size-' + n.attrs.size : '');
        cap.textContent = n.attrs.caption || '';
        if (n.attrs.caption) dom.append(cap); else cap.remove();
        dom.dataset.media = n.attrs.id;
        dom.dataset.kind = n.attrs.kind;
        img.alt = n.attrs.alt || '';
      };
      // Kandidaten der Reihe nach: Vorschau, Poster, groß, Original – erst danach „fehlt“
      let queue = null;
      const fresh = () => {
        if (queue) { const next = queue.shift(); if (next) img.src = next; else dom.classList.add('is-missing'); return; }
        queue = [];
        Promise.resolve(window.CMSMedia?.api?.detail?.(node.attrs.id)).then(j => {
          queue = [j?.thumb, j?.poster, j?.large, j?.kind === 'image' ? j?.url : null].filter((v, i, a) => v && a.indexOf(v) === i && v !== img.getAttribute('src'));
          if (j && !img.alt) img.alt = j.alt || '';
          fresh();
        }).catch(() => dom.classList.add('is-missing'));
      };
      img.addEventListener('error', fresh);
      paint(node);
      if (node.attrs.thumb) img.src = node.attrs.thumb; else fresh();
      dom.prepend(img);
      return {
        dom,
        update(n) { if (n.type.name !== 'cmsMedia' || n.attrs.id !== node.attrs.id) return false; paint(n); return true; },
        ignoreMutation: () => true,
      };
    };
  },
});

/*
 * Begriffsliste <dl><dt>Begriff</dt><dd>Erklärung</dd></dl> (Werkzeug „dl“). Enter: nach dem Begriff folgt eine Erklärung, nach der
 * Erklärung ein neuer Begriff; Enter in einer leeren Zeile beendet die Liste. Tab wechselt Begriff ↔ Erklärung.
 */
const DescTerm = Node.create({
  name: 'descTerm', content: 'inline*', defining: true,
  parseHTML() { return [{ tag: 'dt' }]; },
  renderHTML({ HTMLAttributes }) { return ['dt', mergeAttributes(HTMLAttributes), 0]; },
});
const DescDetails = Node.create({
  name: 'descDetails', content: 'inline*', defining: true,
  parseHTML() { return [{ tag: 'dd' }]; },
  renderHTML({ HTMLAttributes }) { return ['dd', mergeAttributes(HTMLAttributes), 0]; },
});
const DescList = Node.create({
  name: 'descList', group: 'block', content: '(descTerm | descDetails)+',
  parseHTML() { return [{ tag: 'dl' }]; },
  renderHTML({ HTMLAttributes }) { return ['dl', mergeAttributes(HTMLAttributes), 0]; },
  addKeyboardShortcuts() {
    const ed = this.editor;
    const item = () => { const p = ed.state.selection.$from.parent; return ['descTerm', 'descDetails'].includes(p.type.name) ? p : null; };
    return {
      Enter: () => {
        const it = item();
        if (!it || !ed.state.selection.empty) return false;
        const { $from } = ed.state.selection;
        const s = ed.schema;
        if (!it.content.size) {
          // Leere Zeile: Liste verlassen – Zeile entfernen, Absatz nach der Liste
          const listPos = $from.before($from.depth - 1), list = $from.node($from.depth - 1);
          const after = listPos + list.nodeSize;
          let tr = ed.state.tr;
          if (list.childCount === 1) tr = tr.replaceWith(listPos, after, s.nodes.paragraph.create());
          else tr = tr.delete($from.before(), $from.after()).insert(after - it.nodeSize, s.nodes.paragraph.create());
          const target = list.childCount === 1 ? listPos + 1 : after - it.nodeSize + 1;
          tr = tr.setSelection(Selection.near(tr.doc.resolve(target)));
          ed.view.dispatch(tr.scrollIntoView());
          return true;
        }
        // Teilen mit dem Typ der nächsten Zeile in einem Schritt (Begriff → Erklärung → Begriff …)
        const next = it.type.name === 'descTerm' ? s.nodes.descDetails : s.nodes.descTerm;
        ed.view.dispatch(ed.state.tr.split($from.pos, 1, [{ type: next }]).scrollIntoView());
        return true;
      },
      Tab: () => { const it = item(); if (!it) return false; return ed.commands.setNode(it.type.name === 'descTerm' ? 'descDetails' : 'descTerm'); },
      'Shift-Tab': () => { const it = item(); if (!it) return false; return ed.commands.setNode(it.type.name === 'descTerm' ? 'descDetails' : 'descTerm'); },
    };
  },
});

function extensions(mode, mount = false, tools = null, headings = [2, 3, 4], inlineCls = []) {
  const inline = mode === 'inline';
  const has = k => !tools || tools.includes(k);
  const ul = has('bullet') || has('checklist'), ol = has('ordered');
  const levels = has('heading') ? headings.filter(l => [2, 3, 4].includes(l)) : [];
  return [
    StarterKit.configure({
      document: inline ? false : undefined,
      heading: inline || !levels.length ? false : { levels },
      blockquote: inline || !has('quote') ? false : undefined,
      bulletList: inline || !ul ? false : undefined,
      orderedList: inline || !ol ? false : undefined,
      listItem: inline || !(ul || ol) ? false : undefined,
      listKeymap: inline || !(ul || ol) ? false : undefined,
      bold: has('bold') ? undefined : false,
      italic: has('italic') ? undefined : false,
      code: false, codeBlock: false, strike: false, underline: false, horizontalRule: false, link: false, trailingNode: false,
    }),
    ...(inline ? [OneLine, InlineKeys] : [RichKeys]),
    Classes.configure({ alignCenter: has('align') && !!tools }),
    // Absatz mit dem Cursor: .has-focus (Etikett „Hervorgehoben“/„Klein“ nur dort, admin.css)
    Focus.configure({ className: 'has-focus', mode: 'shallowest' }),
    Notes,
    ...(has('color') ? [TextColor] : []),
    ...(has('inline') && inlineCls.length ? [InlineStyle.configure({ classes: inlineCls })] : []),
    ...(has('link') ? [CmsLink] : []),
    ...(has('mark') ? [Highlight.configure({ multicolor: false })] : []),
    ...(has('subscript') ? [Subscript] : []),
    ...(has('superscript') ? [Superscript] : []),
    // Tabellen nur mit Werkzeug „Tabelle“ im Profil (ab Werk aus); Breiten ziehen gibt es nicht – die Website legt sie fest
    ...(!inline && tools && (tools.includes('image') || tools.includes('video')) ? [CmsMedia] : []),
    ...(!inline && has('dl') && tools ? [DescList, DescTerm, DescDetails] : []),
    ...(!inline && tools && tools.includes('table') ? [CmsTable.configure({ resizable: false, allowTableNodeSelection: false }), TableRow, TableHeader, TableCell] : []),
    ...(mount ? [ForeignMarks] : []),
  ];
}

/**
 * HTML des Editors im Format von Studio (Einzeiler ohne <p>-Hülle; leer = ''). Listenpunkte wie bisher ohne Absatz:
 * <li>Text</li> bzw. <li>Text<ul>…</ul></li> (Tiptap schreibt <li><p>Text</p></li>; weitere Absätze im Punkt → <br>).
 */
function htmlOf(editor, mode) {
  if (editor.isEmpty) return '';
  let html = editor.getHTML();
  if (mode === 'inline') return html.replace(/^<p[^>]*>/, '').replace(/<\/p>$/, '').replace(/(<br>)+$/, '');
  if (!html.includes('<li>') && !html.includes('<table')) return html;
  const t = document.createElement('template');
  t.innerHTML = html;
  // Tabellen: ohne colgroup/style (Breiten legt die Website fest), Zellen mit einer Zeile ohne <p>, colspan/rowspan nur > 1
  t.content.querySelectorAll('table').forEach(tb => {
    tb.querySelectorAll('colgroup').forEach(c => c.remove());
    tb.querySelectorAll('caption').forEach(c => c.removeAttribute('contenteditable'));
    tb.removeAttribute('style');
    tb.querySelectorAll('td, th').forEach(c => {
      ['colspan', 'rowspan'].forEach(k => { if (+c.getAttribute(k) <= 1) c.removeAttribute(k); });
      c.removeAttribute('colwidth');
      c.removeAttribute('style');
      const ps = [...c.children];
      if (ps.length === 1 && ps[0].tagName === 'P' && c.childNodes.length === 1) ps[0].replaceWith(...ps[0].childNodes);
    });
  });
  t.content.querySelectorAll('li').forEach(li => {
    let first = true;
    [...li.children].filter(c => c.tagName === 'P').forEach(p => {
      if (!first) p.before(document.createElement('br'));
      p.replaceWith(...p.childNodes);
      first = false;
    });
  });
  return t.innerHTML;
}

/**
 * Editor in einem Element anlegen. el: Container (bisher contenteditable) – bekommt die Tiptap-Fläche als Kind.
 * opts: { mode: 'rich'|'inline', html, onChange(html), markdown(text, mode) → html|null (Einfügen von Markdown), autofocus }
 * Rückgabe: Adapter (el._tt) für _rte.js.
 */
export function create(el, opts = {}) {
  const mode = opts.mode === 'inline' ? 'inline' : 'rich';
  const start = opts.html ?? el.innerHTML;
  el.removeAttribute('contenteditable');
  // mount: das Element selbst wird die Editorfläche (Website: Gestaltung des Kits bleibt, kein zusätzlicher Container);
  // sonst legt Tiptap die Fläche als Kind an (Formularfelder)
  if (!opts.mount) el.innerHTML = '';
  const editor = new Editor({
    element: opts.mount ? { mount: el } : el,
    injectCSS: false,   // CSP der Website: keine <style>-Elemente – Regeln in admin.css / editor.css
    extensions: extensions(mode, !!opts.mount, opts.tools || null, opts.headings || [2, 3, 4], (opts.inline || []).map(r => r[0])),
    content: start,
    editorProps: {
      attributes: { class: 'tt-area' + (mode === 'inline' ? ' tt-inline' : ''), role: 'textbox', 'aria-multiline': mode === 'inline' ? 'false' : 'true', ...(opts.label ? { 'aria-label': opts.label } : {}) },
      // Getippte Telefonnummer verlinken, sobald danach Leerzeichen, Satzzeichen folgen (wie der bisherige Editor; Web- und
      // E-Mail-Adressen verlinkt die Link-Erweiterung selbst) – opts.autoHref(text) → 'tel:…' | null
      handleTextInput(view, from, to, text) {
        if (!opts.autoHref || !/^[\s,;:!?)]$/.test(text) || !editor.schema.marks.link) return false;
        const $f = view.state.doc.resolve(from);
        if (editor.schema.marks.link.isInSet($f.marks())) return false;
        const before = $f.parent.textBetween(Math.max(0, $f.parentOffset - 40), $f.parentOffset, '\ufffc');
        const m = before.match(/(?:\+|\(?0)[\d\s/().-]*\d$/);
        if (!m) return false;
        let v = m[0].replace(/^[\s/.-]+/, '');
        let href = null;
        while (v && !(href = opts.autoHref(v))?.startsWith('tel:')) { v = v.replace(/^\S+\s*/, ''); href = null; }
        if (!href || /[\w+@/-]/.test(before.charAt(before.length - v.length - 1) || ' ')) return false;
        const tr = view.state.tr.addMark(from - v.length, from, editor.schema.marks.link.create({ href })).insertText(text, from, to);
        view.dispatch(tr);
        return true;
      },
      // Einfügen: reiner Text – außer eindeutiges Markdown (wie bisher, _markdown.js über opts.markdown)
      handlePaste(view, event) {
        const cd = event.clipboardData;
        if (!cd) return false;
        const text = cd.getData('text/plain');
        const html = cd.getData('text/html');
        // Tabellen aus Excel, Word, Numbers … als Tabelle übernehmen, wenn das Profil Tabellen erlaubt (Tiptap filtert auf das Schema)
        if (html && /<table[\s>]/i.test(html) && editor.schema.nodes.table) return false;
        // Begriffslisten (z. B. aus Word oder einer Website) als Begriffsliste übernehmen, wenn das Profil sie erlaubt
        if (html && /<dl[\s>]/i.test(html) && editor.schema.nodes.descList) return false;
        const md = opts.markdown?.(text, mode, html);
        if (md) { editor.chain().focus().insertContent(md).run(); opts.onMarkdownPaste?.(text); return true; }
        editor.chain().focus().insertContent(text.replace(/[&<>]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c])).replace(/\r?\n/g, mode === 'inline' ? '<br>' : '<br>')).run();
        return true;
      },
    },
    onUpdate: () => opts.onChange?.(htmlOf(editor, mode)),
    onSelectionUpdate: () => opts.onSelection?.(),
    onFocus: () => opts.onSelection?.(),
  });
  if (opts.autofocus) editor.commands.focus('end');
  const ch = () => editor.chain().focus();
  // Textauszeichnungen: aktive Klassen an der Schreibmarke; setInline(cls) ersetzt Klassen derselben Gruppe (opts.inline: [[klasse, gruppe], …]),
  // erneut gewählt = entfernen, 'none' = alle Auszeichnungen weg. Bei leerer Auswahl über die gespeicherten Marken (gilt fürs Weitertippen).
  const groupOf = Object.fromEntries((opts.inline || []).map(([c, g]) => [c, g || c]));
  const activeInline = () => {
    const type = editor.schema.marks.inlineStyle;
    if (!type) return [];
    const { state } = editor, { from, to, empty, $from } = state.selection;
    let marks = state.storedMarks || $from.marks();
    // Auswahl: Marken des ersten Textes darin (am Absatzanfang kennt $from.marks() sie nicht)
    if (!empty && !state.storedMarks) {
      let found = null;
      state.doc.nodesBetween(from, to, n => { if (found) return false; if (n.isText) { found = n.marks; return false; } return true; });
      if (found) marks = found;
    }
    return marks.filter(m => m.type === type).map(m => m.attrs.cls);
  };
  const setInline = cls => {
    const type = editor.schema.marks.inlineStyle;
    if (!type) return false;
    const off = cls !== 'none' && activeInline().includes(cls);
    const same = c => cls === 'none' || (groupOf[c] ?? c) === (groupOf[cls] ?? cls);
    return ch().command(({ tr, state }) => {
      const { from, to, empty, $from } = tr.selection;
      if (empty) {
        const marks = (state.storedMarks || $from.marks()).filter(m => !(m.type === type && same(m.attrs.cls)));
        tr.setStoredMarks(off || cls === 'none' ? marks : [...marks, type.create({ cls })]);
        return true;
      }
      state.doc.nodesBetween(from, to, node => { node.marks.forEach(m => { if (m.type === type && same(m.attrs.cls)) tr.removeMark(from, to, m); }); });
      if (!off && cls !== 'none') tr.addMark(from, to, type.create({ cls }));
      return true;
    }).run();
  };
  const listNode = () => (editor.isActive('bulletList') ? 'bulletList' : editor.isActive('orderedList') ? 'orderedList' : null);
  const listClass = () => { const n = listNode(); return n ? editor.getAttributes(n).class || '' : ''; };
  const hasClass = (cls, name) => String(editor.getAttributes(name).class || '').split(/\s+/).includes(cls);

  // Tabellen (Werkzeug „Tabelle“): Kopfzeile = erste Zeile aus <th>
  const rowIsHeader = () => {
    const { $from } = editor.state.selection;
    for (let dpt = $from.depth; dpt > 0; dpt--) {
      const n = $from.node(dpt);
      if (n.type.name === 'table') { const r = n.firstChild; return !!r && r.childCount > 0 && [...Array(r.childCount).keys()].every(i => r.child(i).type.name === 'tableHeader'); }
    }
    return false;
  };
  const tableCmd = c => {
    if (!editor.schema.nodes.table) return false;
    const toggleCls = cls => {
      const cur = (editor.getAttributes('table').class || '').split(/\s+/).filter(Boolean);
      const next = cur.includes(cls) ? cur.filter(x => x !== cls) : [...cur, cls];
      return ch().updateAttributes('table', { class: next.join(' ') || null }).run();
    };
    switch (c) {
      case 'insert': return ch().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
      case 'rowBefore': return ch().addRowBefore().run();
      case 'rowAfter': return ch().addRowAfter().run();
      case 'colBefore': return ch().addColumnBefore().run();
      case 'colAfter': return ch().addColumnAfter().run();
      case 'delRow': return ch().deleteRow().run();
      case 'delCol': return ch().deleteColumn().run();
      case 'header': return ch().toggleHeaderRow().run();
      case 'headerCol': return ch().toggleHeaderColumn().run();
      case 'merge': return ch().mergeOrSplit().run();
      case 'sortable': return toggleCls('t-sortable');
      case 'cards': return toggleCls('t-cards');
      case 'delete': return ch().deleteTable().run();
    }
    if (c.startsWith('caption:')) return ch().updateAttributes('table', { caption: c.slice(8).trim().slice(0, 200) }).run();
    return false;
  };
  // Begriffsliste an/aus: Absätze der Auswahl werden abwechselnd Begriff/Erklärung; in der Liste → wieder Absätze
  const toggleDl = () => {
    const s = editor.schema;
    if (!s.nodes.descList) return false;
    const { state } = editor;
    const { $from, $to } = state.selection;
    let d = $from.depth;
    while (d > 0 && $from.node(d).type !== s.nodes.descList) d--;
    if (d > 0) {
      const list = $from.node(d), pos = $from.before(d);
      const paras = [];
      list.forEach(n => paras.push(s.nodes.paragraph.create(null, n.content)));
      editor.view.dispatch(state.tr.replaceWith(pos, pos + list.nodeSize, paras));
      editor.commands.focus();
      return true;
    }
    const range = $from.blockRange($to);
    if (!range) return false;
    const items = [];
    let ok = true;
    for (let i = range.startIndex; i < range.endIndex; i++) {
      const n = range.parent.child(i);
      if (n.type !== s.nodes.paragraph && n.type !== s.nodes.heading) { ok = false; break; }
      items.push((items.length % 2 ? s.nodes.descDetails : s.nodes.descTerm).create(null, n.content));
    }
    if (!ok || !items.length) return false;
    if (items.length === 1) items.push(s.nodes.descDetails.create());
    const tr = state.tr.replaceWith(range.start, range.end, s.nodes.descList.create(null, items));
    editor.view.dispatch(tr);
    editor.commands.focus();
    return true;
  };
  const adapter = {
    editor, mode,
    get html() { return htmlOf(editor, mode); },
    /** Gewähltes Bild/Video ändern (Bildunterschrift, Austauschen) */
    setMedia(attrs) {
      if (!editor.isActive('cmsMedia')) return false;
      return ch().updateAttributes('cmsMedia', attrs).run();
    },
    /** Lage des gewählten Bilds (Bild-Leiste) */
    mediaRect() {
      const { from } = editor.state.selection;
      const n = editor.view.nodeDOM(from);
      return n?.getBoundingClientRect?.() || null;
    },
    /** Bild/Video einfügen (m aus CMSMedia.pick: id, kind, thumb, alt) */
    insertMedia(m) {
      if (!editor.schema.nodes.cmsMedia || !m?.id) return false;
      return ch().insertContent({ type: 'cmsMedia', attrs: { id: +m.id, kind: m.kind === 'video' ? 'video' : 'image', thumb: m.thumb || '', alt: m.alt || '' } }).run();
    },
    setHtml(html, emit = false) { editor.commands.setContent(html, { emitUpdate: emit }); },
    focus() { editor.commands.focus(); },
    destroy() { editor.destroy(); },
    selectedText() { const { from, to } = editor.state.selection; return editor.state.doc.textBetween(from, to, ' '); },
    /** Zustand für die Leiste (dieselben Fragen wie _rte.js an das DOM) */
    state() {
      const lc = listClass();
      const para = editor.isActive('paragraph') ? editor.getAttributes('paragraph').class || '' : '';
      const heading = [2, 3, 4].find(l => editor.isActive('heading', { level: l }));
      const attr = (n, a) => (editor.schema.marks[n] || editor.schema.nodes[n] ? editor.getAttributes(n)[a] || '' : '');   // Profil: Mark fehlt evtl.
      return {
        list: listNode() === 'bulletList' ? 'UL' : listNode() === 'orderedList' ? 'OL' : '',
        listClass: lc,
        check: listNode() === 'bulletList' && lc.split(/\s+/).includes('check'),
        quote: editor.isActive('blockquote'),
        dl: !!editor.schema.nodes.descList && editor.isActive('descList'),
        heading: heading ? 'h' + heading : '',
        headingClass: heading ? attr('heading', 'class') : '',
        paragraphClass: para,
        bold: editor.isActive('bold'), italic: editor.isActive('italic'), mark: editor.isActive('highlight'),
        superscript: editor.isActive('superscript'), subscript: editor.isActive('subscript'),
        link: editor.isActive('link'), linkClass: attr('link', 'class'),
        table: !!editor.schema.nodes.table && editor.isActive('table'), tableClass: attr('table', 'class'), tableCaption: attr('table', 'caption'),
        media: !!editor.schema.nodes.cmsMedia && editor.isActive('cmsMedia'), mediaAlign: editor.schema.nodes.cmsMedia ? attr('cmsMedia', 'align') : '',
        mediaSize: editor.schema.nodes.cmsMedia ? attr('cmsMedia', 'size') : '', mediaCaption: editor.schema.nodes.cmsMedia ? attr('cmsMedia', 'caption') : '',
        align: editor.isActive('heading') ? attr('heading', 'align') || 'left' : editor.isActive('paragraph') ? attr('paragraph', 'align') || 'left' : '',
        olType: editor.isActive('orderedList') ? attr('orderedList', 'type') || '1' : '', olStart: editor.isActive('orderedList') ? +(editor.getAttributes('orderedList').start || 1) : 0,
        headerRow: !!editor.schema.nodes.table && editor.isActive('table') && rowIsHeader(),
        color: attr('textColor', 'color'),
        inline: activeInline(),
      };
    },
    /** Befehle der Leiste (data-cmd aus _rte.js) */
    exec(cmd) {
      try {
        return this._run(cmd);
      } catch (e) {
        if (e instanceof TypeError) return false;   // Befehl gehört zu einem Werkzeug, das das Profil nicht hat
        throw e;
      }
    },
    _run(cmd) {
      if (cmd === 'bold') return ch().toggleBold().run();
      if (cmd === 'italic') return ch().toggleItalic().run();
      if (cmd === 'mark') return ch().toggleHighlight().run();
      if (cmd === 'superscript') return ch().unsetSubscript().toggleSuperscript().run();
      if (cmd === 'subscript') return ch().unsetSuperscript().toggleSubscript().run();
      if (cmd === 'unlink') return ch().extendMarkRange('link').unsetLink().run();
      if (cmd.startsWith('inline:')) return setInline(cmd.slice(7));
      if (cmd.startsWith('color:')) {
        const c = cmd.slice(6);
        return c === 'none' ? ch().unsetMark('textColor').run() : ch().setMark('textColor', { color: c }).run();
      }
      if (mode === 'inline') {
        if (cmd === 'paragraph') return ch().unsetAllMarks().run();
        return false;
      }
      if (cmd.startsWith('style:') || /^h[2-4]$/.test(cmd) || cmd === 'blockquote') {
        const s = cmd.startsWith('style:') ? cmd.slice(6) : cmd;
        if (s === 'blockquote') return editor.isActive('blockquote') ? ch().lift('blockquote').run() : ch().setParagraph().wrapIn('blockquote').run();
        let c = ch();
        if (editor.isActive('blockquote')) c = c.lift('blockquote');
        if (/^h[2-4]$/.test(s)) return c.setHeading({ level: Number(s[1]) }).updateAttributes('heading', { class: null }).run();
        return c.setParagraph().updateAttributes('paragraph', { class: s === 'p' ? null : s }).run();
      }
      if (cmd.startsWith('hstyle:')) {
        const cls = cmd.slice(7);
        return ch().updateAttributes('heading', { class: hasClass(cls, 'heading') ? null : cls }).run();
      }
      if (cmd === 'insertOrderedList') return ch().toggleOrderedList().run();
      if (cmd === 'insertUnorderedList' || cmd === 'checklist') {
        const st = this.state();
        if (st.check) return ch().updateAttributes('bulletList', { class: null }).run();                 // Häkchen → Strich
        if (cmd === 'checklist' && st.list === 'UL') return ch().updateAttributes('bulletList', { class: 'check' }).run();
        if (st.list === 'UL') return ch().toggleBulletList().run();
        const c = ch().toggleBulletList();
        return cmd === 'checklist' ? c.updateAttributes('bulletList', { class: 'check' }).run() : c.run();
      }
      if (cmd.startsWith('listfmt:')) {
        const n = listNode();
        if (!n) return false;
        const cls = cmd.slice(8);
        return ch().updateAttributes(n, { class: hasClass(cls, n) ? null : cls }).run();
      }
      if (cmd.startsWith('table:')) return tableCmd(cmd.slice(6));
      if (cmd === 'dl') return toggleDl();
      if (cmd.startsWith('align:')) { const v = cmd.slice(6); const a = v === 'left' ? null : v; return ch().updateAttributes('paragraph', { align: a }).updateAttributes('heading', { align: a }).run(); }
      if (cmd === 'undo') return ch().undo().run();
      if (cmd === 'redo') return ch().redo().run();
      if (cmd.startsWith('media:align:')) { const a = cmd.slice(12); return editor.isActive('cmsMedia') && ch().updateAttributes('cmsMedia', { align: a === 'none' ? null : a }).run(); }
      if (cmd === 'media:delete') return editor.isActive('cmsMedia') && ch().deleteSelection().run();
      if (cmd.startsWith('media:size:')) { const v = cmd.slice(11); return editor.isActive('cmsMedia') && ch().updateAttributes('cmsMedia', { size: v === 'full' ? null : v }).run(); }
      if (cmd.startsWith('oltype:')) return editor.isActive('orderedList') && ch().updateAttributes('orderedList', { type: cmd.slice(7) === '1' ? null : cmd.slice(7) }).run();
      if (cmd.startsWith('olstart:')) return editor.isActive('orderedList') && ch().updateAttributes('orderedList', { start: Math.max(1, parseInt(cmd.slice(8), 10) || 1) }).run();
      if (cmd === 'indent') return ch().sinkListItem('listItem').run();
      if (cmd === 'outdent') return ch().liftListItem('listItem').run();
      if (cmd === 'paragraph') {
        let c = ch().unsetAllMarks();
        while (editor.isActive('bulletList') || editor.isActive('orderedList')) { if (!editor.chain().focus().liftListItem('listItem').run()) break; }
        if (editor.isActive('blockquote')) c = c.lift('blockquote');
        return c.setParagraph().updateAttributes('paragraph', { class: null }).run();
      }
      return false;
    },
    /** Link-Format (Klasse des Links), wie „Link als Button“ */
    setLinkFormat(cls) {
      const cur = editor.getAttributes('link').class || '';
      const { from, to, empty } = editor.state.selection;
      // ganzen Link umformatieren, danach die Schreibmarke wie vorher (Link-Blase bleibt sichtbar)
      const c = ch().extendMarkRange('link').updateAttributes('link', { class: cur === cls ? null : cls });
      return (empty ? c.setTextSelection(from) : c.setTextSelection({ from, to })).run();
    },
    /** Aktueller Link für die Linkauswahl (gleiche Form wie _rte.js) */
    currentLink() {
      if (!editor.isActive('link')) return null;
      const a = editor.getAttributes('link');
      return { href: a.href || '', ref: a.dataLink || '', newTab: a.target === '_blank', title: a.title || '', noLightbox: a.videoLb === 'off' };
    },
    /** Link setzen bzw. einfügen – res aus openLinkPicker: { href, ref, newTab, title, noLightbox, label, remove } */
    setLink(res) {
      if (!res) return;
      if (res.remove) { ch().extendMarkRange('link').unsetLink().run(); return; }
      const attrs = { href: res.href, dataLink: res.ref || null, target: res.newTab ? '_blank' : null, rel: res.newTab ? 'noopener' : null,
        title: res.title || null, videoLb: res.noLightbox ? 'off' : null, class: editor.getAttributes('link').class || null };
      const { empty } = editor.state.selection;
      if (editor.isActive('link')) { ch().extendMarkRange('link').setLink(attrs).run(); return; }
      if (!empty) { ch().setLink(attrs).run(); return; }
      const label = (res.label || res.href).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
      ch().insertContent({ type: 'text', text: res.label || res.href, marks: [{ type: 'link', attrs }] }).run();
      void label;
    },
    /** HTML an der Schreibmarke einfügen (Markdown-Dialog, KI) */
    insertHtml(html) { return ch().insertContent(html).run(); },
  };
  el._tt = adapter;
  return adapter;
}
