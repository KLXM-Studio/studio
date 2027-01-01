<?php
declare(strict_types=1);

namespace Core;

/**
 * Rich-Text-Whitelist.
 *  - inline:  <b> <strong> <i> <em> <a href> <br> <mark> <sup> <sub> <span class="c-…">
 *  - block:   zusätzlich <p> <ul> <ol> <li> <h2> <h3> <h4> <blockquote> <dl> <dt> <dd> (Begriffsliste)
 * href nur https:, http: (wird zu https:), mailto:, tel:, #anker, /interne-pfade.
 *
 * Rich-Text-Stile (Klassenvertrag für Themes, Handbuch → Technik → „Rich-Text-Stile“) – nur genau diese Werte:
 *  - <p class="t-lead|t-small|t-note|t-tip|t-warn|t-kicker|t-center">   Hervorgehoben (größer, keine Überschrift), Klein,
 *                                        Hinweis-Box, Tipp-Box, Achtung-Box, Dachzeile, Zentriert
 *  - <span class="c-accent|c-muted|c-success|c-warning|c-danger">   begrenzte Textfarben (Farben liefert das Theme); dazu Textauszeichnungen des Kits (TextFormats inline, z. B. ff-head)
 *  - <ul class="check">                   Häkchen-Liste
 * Links: href (s. o.), optional title, target="_blank" nur zusammen mit rel="noopener" (Option „In neuem Tab öffnen“),
 * data-link="page:12" | "page:12#anker" | "entry:{tabelle}:{id}" | "media:{id}" | "media:{id}:viewer" = stabiler Verweis
 * (Core\Links): Bei der Ausgabe wird href daraus neu berechnet – Links überleben geänderte Adressen.
 * style-, on…- und alle anderen Attribute fallen immer weg.
 */
final class Sanitizer
{
    private const INLINE = ['b', 'strong', 'i', 'em', 'a', 'br', 'mark', 'sup', 'sub', 'span'];
    private const BLOCK  = ['p', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote', 'dl', 'dt', 'dd'];
    /** Tabellen (nur mit Editor-Profil „Tabelle“ speicherbar; die Ausgabe kennt sie immer) */
    public const TABLE = ['table', 'caption', 'thead', 'tbody', 'tr', 'th', 'td'];
    /** Bild/Video der Mediathek im Text (nur mit Editor-Profil „Bild“/„Video“): <figure data-media="ID" data-kind> mit Vorschau-<img> */
    public const MEDIA = ['figure', 'img'];
    /** Ausrichtung von Bildern/Videos im Text */
    public const MEDIA_ALIGN = ['left', 'center', 'right', 'wide'];
    /** Größe von Bildern/Videos im Text (rt-size-s ≈ ein Drittel, rt-size-m ≈ die Hälfte; ohne = volle Breite) */
    public const MEDIA_SIZE = ['s', 'm'];
    /** Klassen an <table>: t-sortable (Besucher sortieren Spalten), t-cards (schmale Bildschirme: Zeilen als Karten) */
    public const TABLE_CLASSES = ['t-sortable', 't-cards'];
    /** Erlaubte Absatz-Stile (<p class="…">) */
    public const P_CLASSES = ['t-lead', 't-small', 't-note', 't-tip', 't-warn', 't-kicker', 't-center'];
    /** Neuere Absatz-Stile: Kits ohne eigene Regeln bekommen die neutrale Vorlage css/rich-extra.css (Core\Theme::conditionalCss) */
    public const P_EXTRA = ['t-tip', 't-warn', 't-kicker', 't-center'];
    /** Erlaubte Textfarben (<span class="c-…">) */
    public const COLORS = ['accent', 'muted', 'success', 'warning', 'danger'];
    /** Tags/Klassen, für die Themes Zusatz-CSS brauchen (conditional_css „@rich“, Core\Theme::conditionalCss) */
    private static bool $styled = false;
    private static bool $extra = false;
    private static bool $aligned = false;
    /** Ausrichtung an Absätzen und Überschriften (zusätzlich zum Absatzstil): ta-center, ta-right, ta-justify (links = ohne) */
    public const ALIGN = ['ta-center', 'ta-right', 'ta-justify'];

    /** Wurden in dieser Anfrage Rich-Text-Stile (h2–h4, Zitat, t-*, c-*, mark, sup/sub) ausgegeben? */
    public static function styled(): bool
    {
        return self::$styled;
    }

    /** Wurde Ausrichtung (ALIGN) ausgegeben? → css/rich-align.css */
    public static function aligned(): bool
    {
        return self::$aligned;
    }

    /** Wurden neuere Absatz-Stile (P_EXTRA) ausgegeben? */
    public static function extra(): bool
    {
        return self::$extra;
    }

    /** Regeln des Editor-Profils (Core\EditorProfiles::rules) während clean(); null = alles laut Kit */
    private static ?array $rules = null;

    /** $profile: Editor-Profil des Felds (Core\EditorProfiles) – entfernt, was das Profil nicht erlaubt */
    public static function inline(?string $html, ?string $profile = null): string
    {
        return self::withProfile($profile, fn() => self::clean((string) $html, self::INLINE));
    }

    public static function block(?string $html, ?string $profile = null): string
    {
        return self::withProfile($profile, fn() => self::clean((string) $html, array_merge(self::INLINE, self::BLOCK, self::TABLE, self::MEDIA)));
    }

    private static function withProfile(?string $profile, \Closure $fn): string
    {
        if ($profile === null || $profile === '') return $fn();
        $prev = self::$rules;
        self::$rules = EditorProfiles::rules($profile);
        try {
            return $fn();
        } finally {
            self::$rules = $prev;
        }
    }

    /**
     * Gültige http(s)-Adresse? Auch mit Umlaut-/IDN-Domain (https://müller.de): der Host wird für die Prüfung nach Punycode
     * gewandelt (filter_var kennt nur ASCII); gespeichert bleibt die Adresse, wie sie eingegeben wurde.
     */
    public static function validHttpUrl(string $url): bool
    {
        if (!preg_match('~^https?://[^\s/$.?#][^\s]*$~iu', $url)) return false;
        if (filter_var($url, FILTER_VALIDATE_URL)) return true;
        // Host selbst herauslösen – parse_url zerlegt Mehrbyte-Zeichen (ß → „_“)
        $host = preg_match('~^https?://(?:[^@/?#]*@)?([^/?#:]+)~iu', $url, $hm) ? $hm[1] : '';
        if ($host === '' || !preg_match('~[^\x00-\x7F]~', $host) || !function_exists('idn_to_ascii')) return false;
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) return false;
        // Pfad/Abfrage mit Umlauten ebenfalls zulassen: nur für die Prüfung prozentkodieren
        $test = preg_replace_callback('~[^\x00-\x7F]+~', fn($m) => rawurlencode($m[0]), str_replace($host, $ascii, $url));
        return (bool) filter_var($test, FILTER_VALIDATE_URL);
    }

    public static function safeHref(string $href): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '') {
            return null;
        }
        if (preg_match('~^(#[\w\-]*|/(?![/\x5c])[^\s\x5c]*)$~u', $href)) {   // lokal: nicht „//host“ und nie „\“ (Browser: „/\host“ = fremde Website)
            return $href;
        }
        if (preg_match('~^(mailto:|tel:)[^\s<>"]+$~i', $href)) {
            return $href;
        }
        if (preg_match('~^https?://[^\s<>"]+$~i', $href)) {
            return preg_replace('~^http://~i', 'https://', $href);
        }
        return null;
    }

    private static function clean(string $html, array $allowed): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        if (!str_contains($html, '<') && !str_contains($html, '&')) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        $root = $doc->getElementById('__r') ?? $doc->documentElement;
        self::normalizeLists($doc, $root);
        if (self::$rules !== null) $allowed = array_values(array_intersect($allowed, self::$rules['tags']));

        return self::walk($root, $allowed);
    }

    /**
     * Browser-Editoren erzeugen teils ungültige Listen:
     *  - <ul> direkt in <ul> (Einrücken) → in den vorherigen <li> verschieben
     *  - <ul>/<ol>/<h2>–<h4>/<blockquote> innerhalb von <p> → <p> auflösen
     */
    private static function normalizeLists(\DOMDocument $doc, \DOMElement $root): void
    {
        $xp = new \DOMXPath($doc);
        foreach (iterator_to_array($xp->query('.//ul/ul | .//ul/ol | .//ol/ul | .//ol/ol', $root)) as $list) {
            $prev = $list->previousSibling;
            while ($prev && !($prev instanceof \DOMElement)) {
                $prev = $prev->previousSibling;
            }
            if ($prev instanceof \DOMElement && strtolower($prev->tagName) === 'li') {
                $prev->appendChild($list);
            } else {
                $li = $doc->createElement('li');
                $list->parentNode->replaceChild($li, $list);
                $li->appendChild($list);
            }
        }
        foreach (iterator_to_array($xp->query('.//p[ul or ol or h2 or h3 or h4 or blockquote or dl or p]', $root)) as $p) {
            while ($p->firstChild) {
                $p->parentNode->insertBefore($p->firstChild, $p);
            }
            $p->parentNode->removeChild($p);
        }
    }

    private static function walk(\DOMNode $node, array $allowed): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'template'], true)) {
                continue;
            }
            // div/span → Inhalt übernehmen; div als Absatz
            if ($tag === 'div' && in_array('p', $allowed, true)) {
                $inner = self::walk($child, $allowed);
                $out .= $inner === '' ? '' : '<p>' . $inner . '</p>';
                continue;
            }
            // Bild/Video der Mediathek: nur als <figure data-media> (stabiler Verweis), sonst ganz weg – kein fremdes <img>
            if ($tag === 'figure' || $tag === 'img') {
                if ($tag === 'figure' && in_array('figure', $allowed, true)) $out .= self::mediaFigure($child);
                continue;
            }
            // Tabelle nicht erlaubt (Profil): jede Zeile wird ein Absatz, Zellen mit „ · “ getrennt
            if ($tag === 'tr' && !in_array('tr', $allowed, true)) {
                $cells = [];
                foreach ($child->childNodes as $c) if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['td', 'th'], true)) $cells[] = trim(strip_tags(self::walk($c, array_diff($allowed, ['p'])), '<b><i><a><mark><sup><sub><span><br>'));
                $cells = array_filter($cells, fn($c) => $c !== '');
                if ($cells) $out .= in_array('p', $allowed, true) ? '<p>' . implode(' · ', $cells) . '</p>' : implode(' · ', $cells) . ' ';
                continue;
            }
            // Begriff/Erklärung außerhalb einer Begriffsliste → Absatz
            if (($tag === 'dt' || $tag === 'dd') && !($child->parentNode instanceof \DOMElement && strtolower($child->parentNode->tagName) === 'dl')) {
                $inner = self::walk($child, $allowed);
                if (trim($inner) !== '') $out .= in_array('p', $allowed, true) ? '<p>' . $inner . '</p>' : $inner . ' ';
                continue;
            }
            // Versteckte Zusätze der Ausgabe (RichText::a11y, z. B. „öffnet in neuem Tab“) nie als Inhalt übernehmen
            if ($tag === 'span' && in_array(RichText::A11Y_CLASS, preg_split('~\s+~', $child->getAttribute('class')) ?: [], true)) continue;
            if (!in_array($tag, $allowed, true)) {
                $inner = self::walk($child, $allowed);
                // Profil ohne Überschriften/Listen: Überschrift und Listenpunkt werden zum Absatz (Text bleibt getrennt)
                if (self::$rules !== null && in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'dt', 'dd'], true) && in_array('p', $allowed, true)) {
                    $out .= trim($inner) === '' ? '' : (str_contains($inner, '<p') ? $inner : '<p>' . $inner . '</p>');
                } else {
                    $out .= $inner;
                }
                continue;
            }
            if ($tag === 'br') {
                $out .= '<br>';
                continue;
            }
            $inner = self::walk($child, $allowed);
            if ($tag === 'a') {
                $out .= self::anchor($child, $inner);
                continue;
            }
            if ($tag === 'strong') $tag = 'b';
            if ($tag === 'em') $tag = 'i';
            if ($inner === '' && !in_array($tag, ['li', 'td', 'th'], true)) {
                continue;
            }
            if (in_array($tag, self::TABLE, true)) {
                // Ganz leere Zeilen (z. B. Tab in der letzten Zelle) und leere Tabellen fallen weg
                if (in_array($tag, ['tr', 'thead', 'tbody', 'table'], true) && trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \u{A0}\t\n\r") === '') continue;
                $out .= self::tableTag($child, $tag, $inner);
                continue;
            }
            $cls = self::classOf($tag, $child->getAttribute('class'));
            // Ausrichtung zusätzlich zum Stil (Editor-Profil: Fähigkeit „align“)
            if (in_array($tag, ['p', 'h2', 'h3', 'h4'], true) && (self::$rules === null || in_array('align', self::$rules['caps'] ?? [], true))) {
                $al = array_values(array_intersect(preg_split('~\s+~', trim($child->getAttribute('class'))) ?: [], self::ALIGN))[0] ?? null;
                if ($al !== null) { $cls = $cls !== null ? $cls . ' ' . $al : $al; self::$aligned = true; }
            }
            if ($tag === 'span') {
                // Nur Textfarben aus der Liste – sonst bleibt nur der Inhalt
                $out .= $cls === null ? $inner : '<span class="' . $cls . '">' . $inner . '</span>';
                if ($cls !== null) self::$styled = true;
                continue;
            }
            if ($cls !== null || in_array($tag, ['h2', 'h3', 'h4', 'blockquote', 'mark', 'sup', 'sub', 'dl'], true)) {
                self::$styled = true;
                if ($tag === 'dl') self::$extra = true;   // neutrale Vorlage css/rich-extra.css für Kits ohne eigene Regeln
                if ($cls !== null && in_array(explode(' ', $cls)[0], self::P_EXTRA, true)) self::$extra = true;
            }
            // Nummerierte Liste: Zählweise (type 1/a/A/i/I, ohne CSS) und Startnummer
            $olAttr = '';
            if ($tag === 'ol') {
                $ty = $child->getAttribute('type');
                if (in_array($ty, ['a', 'A', 'i', 'I'], true)) $olAttr .= ' type="' . $ty . '"';
                $st = (int) $child->getAttribute('start');
                if ($st > 1) $olAttr .= ' start="' . min(100000, $st) . '"';
            }
            // Listen mit Format (list-style: none in den Kit-Stilen): role="list", sonst verlieren einige Screenreader die Listen-Semantik
            $out .= $cls !== null ? "<$tag class=\"$cls\"$olAttr" . (in_array($tag, ['ul', 'ol'], true) ? ' role="list"' : '') . ">$inner</$tag>" : "<$tag$olAttr>$inner</$tag>";
        }
        return $out;
    }

    /** <figure data-media="ID" data-kind="image|video" class="rt-media rt-left|rt-right|rt-wide"><img src alt></figure> */
    private static function mediaFigure(\DOMElement $f): string
    {
        $id = (int) $f->getAttribute('data-media');
        $kind = $f->getAttribute('data-kind') === 'video' ? 'video' : 'image';
        if ($id <= 0) return '';
        if (self::$rules !== null && !in_array($kind, self::$rules['media'] ?? [], true)) return '';
        preg_match('~\brt-(left|center|right|wide)\b~', $f->getAttribute('class'), $m);
        $align = in_array($m[1] ?? '', self::MEDIA_ALIGN, true) ? ' rt-' . $m[1] : '';
        preg_match('~\brt-size-(s|m)\b~', $f->getAttribute('class'), $sm);
        $size = isset($sm[1]) && $align !== ' rt-wide' ? ' rt-size-' . $sm[1] : '';
        $capEl = $f->getElementsByTagName('figcaption')->item(0);
        $cap = $capEl ? mb_substr(trim((string) preg_replace('~\s+~u', ' ', $capEl->textContent)), 0, 300) : '';
        $img = $f->getElementsByTagName('img')->item(0);
        // Vorschau im Editor: nur lokale Adresse (die Website gibt das Bild aus der Mediathek aus)
        $src = $img ? (string) $img->getAttribute('src') : '';
        $src = $src !== '' && preg_match('~^/(?![/\\\\])[^\s"<>]*$~', $src) ? $src : '';
        $alt = $img ? mb_substr(trim((string) preg_replace('~\s+~u', ' ', $img->getAttribute('alt'))), 0, 300) : '';
        self::$styled = true;
        return '<figure class="rt-media' . $align . $size . '" data-media="' . $id . '" data-kind="' . $kind . '"><img src="' . htmlspecialchars($src, ENT_QUOTES) . '" alt="' . htmlspecialchars($alt, ENT_QUOTES) . '">'
            . ($cap !== '' ? '<figcaption>' . htmlspecialchars($cap, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</figcaption>' : '') . '</figure>';
    }

    /** Tabellen-Elemente: Klassen nur an <table> (TABLE_CLASSES, mehrere), colspan/rowspan > 1 an Zellen */
    private static function tableTag(\DOMElement $el, string $tag, string $inner): string
    {
        $attr = '';
        if ($tag === 'table') {
            $ok = self::$rules !== null && (self::$rules['classes'])('table') === [] ? [] : self::TABLE_CLASSES;
            $cls = array_values(array_intersect(preg_split('~\s+~', trim($el->getAttribute('class'))) ?: [], $ok));
            if ($cls) $attr = ' class="' . implode(' ', $cls) . '"';
            self::$styled = true;
        }
        if ($tag === 'td' || $tag === 'th') {
            foreach (['colspan', 'rowspan'] as $a) {
                $n = (int) $el->getAttribute($a);
                if ($n > 1) $attr .= ' ' . $a . '="' . min(50, $n) . '"';
            }
            // Eine einzelne Zeile im Feld ohne <p> (Tiptap schreibt <td><p>…</p></td>)
            if (preg_match('~^<p>((?:(?!</?p[ >]).)*)</p>$~s', $inner, $m)) $inner = $m[1];
        }
        return "<$tag$attr>$inner</$tag>";
    }

    /** Erlaubte Klasse eines Elements (genau ein Wert aus der Whitelist) oder null */
    private static function classOf(string $tag, string $class): ?string
    {
        $tokens = preg_split('~\s+~', trim($class)) ?: [];
        // Erlaubte Klassen aus den Textformaten des Kits (Core\TextFormats – dieselbe Quelle wie die Formatierungsleiste)
        $allowed = TextFormats::allowed($tag);
        $only = self::$rules !== null ? (self::$rules['classes'])($tag) : null;   // Editor-Profil
        if ($only !== null) $allowed = array_values(array_intersect($allowed, $only));
        foreach ($tokens as $t) {
            if (in_array($t, $allowed, true)) return $t;
        }
        return null;
    }

    /** <a>: href (sicher), stabiler Verweis data-link, optional title und „neuer Tab“ */
    private static function anchor(\DOMElement $a, string $inner): string
    {
        $ref = trim($a->getAttribute('data-link'));
        $ref = Links::isRef($ref) ? $ref : '';
        $href = $ref !== '' ? (self::refHref($ref) ?? self::safeHref($a->getAttribute('href'))) : self::safeHref($a->getAttribute('href'));
        if ($href === null) {
            return $inner;
        }
        $title = trim((string) preg_replace('~\s+~u', ' ', $a->getAttribute('title')));
        $blank = strtolower(trim($a->getAttribute('target'))) === '_blank';
        // Linkformat des Kits (z. B. „btn btn--primary“ = Button) – nur genau eine erlaubte Kombination
        $lc = trim((string) preg_replace('~\s+~', ' ', $a->getAttribute('class')));
        $linkCls = TextFormats::allowed('a');
        if (self::$rules !== null && ($only = (self::$rules['classes'])('a')) !== null) $linkCls = array_values(array_intersect($linkCls, $only));
        $lc = $lc !== '' && in_array($lc, $linkCls, true) ? $lc : '';
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '"' . ($lc !== '' ? ' class="' . htmlspecialchars($lc, ENT_QUOTES) . '"' : '')
            . ($ref !== '' ? ' data-link="' . htmlspecialchars($ref, ENT_QUOTES) . '"' : '')
            . ($title !== '' ? ' title="' . htmlspecialchars(mb_substr($title, 0, 200), ENT_QUOTES) . '"' : '')
            . ($blank ? ' target="_blank" rel="noopener"' : '')
            // Video-Link ohne Lightbox (Core\VideoLinks, Linkauswahl „Ohne Lightbox öffnen“) – nur der Wert „off“
            . (strtolower(trim($a->getAttribute('data-video-lb'))) === 'off' ? ' data-video-lb="off"' : '')
            . (preg_match('~^media:\d+$~', $ref) ? ' download' : '')   // Datei-Link „Download“ (PDF „Anzeigen“: media:ID:viewer)
            . self::pdfAttrs($ref) . '>' . $inner . '</a>';
    }

    /** PDF der Mediathek: beide Ziele für die Auswahl „Anzeigen | Herunterladen“ auf der Website (Core\PdfLinks) */
    private static function pdfAttrs(string $ref): string
    {
        if (!str_starts_with($ref, 'media:')) return '';
        try {
            return PdfLinks::attrsForRef($ref);
        } catch (\Throwable) {
            return '';
        }
    }

    /** Aktuelle Adresse eines Verweises (null: Ziel fehlt oder keine Datenbank → href bleibt) */
    private static function refHref(string $ref): ?string
    {
        try {
            $h = Links::href($ref);
            return $h !== null ? self::safeHref($h) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
