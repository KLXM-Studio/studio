<?php
declare(strict_types=1);

namespace Core;

/**
 * Rich-Text-Stile für die Formatierungsleiste (resources/js/_rte.js): Namen der Stile und die Farbpalette des aktiven Themes.
 *
 * Klassenvertrag (Core\Sanitizer): <p class="t-lead|t-small|t-note|t-tip|t-warn|t-kicker|t-center">, <span class="c-accent|c-muted|c-success|c-warning|c-danger">,
 * <mark>, <sup>, <sub>. Das Aussehen bestimmt das Theme (CSS, am besten in einer Datei mit conditional_css „@rich“).
 *
 * Palette (nur Vorschau in der Verwaltung und Kontrastprüfung – auf der Website misst die Leiste die echten Theme-Farben):
 *   accent  ← Design-Token „accent_ink“ bzw. „accent“ (hell/dunkel), muted ← „muted“, Hintergrund ← „background“
 *   success/warning/danger: Kern-Werte mit AA-Kontrast auf hellen bzw. dunklen Flächen
 * Themes können jede Farbe überschreiben: theme.php → 'rich_text' => ['colors' => ['success' => ['#1A7F37', '#6FD69A']], 'background' => ['#FFFFFF', '#101010']]
 */
final class RichText
{
    private const DEFAULTS = [
        'accent' => ['#0F6E68', '#5DCABE'],
        'muted' => ['#59616B', '#A3ABB5'],
        'success' => ['#1A7240', '#6FD69A'],
        'warning' => ['#8A4B00', '#F2C063'],
        'danger' => ['#B42318', '#FF9A8F'],
    ];

    /** @return array{colors: list<array{name: string, label: string, light: string, dark: string}>, bg: array{0: string, 1: string}} */
    public static function palette(): array
    {
        $over = (array) ((app()->theme->def['rich_text'] ?? [])['colors'] ?? []);
        $tok = function (array $names): ?array {
            $t = Design::tokens();
            foreach ($names as $n) {
                if (($t[$n]['type'] ?? '') !== 'color') continue;
                $v = Design::values();
                $light = Design::color($v[$n] ?? $t[$n]['default'] ?? null);
                if ($light) return [$light, Design::color($v[$n . '@dark'] ?? $t[$n]['dark'] ?? null) ?? $light];
            }
            return null;
        };
        $auto = ['accent' => $tok(['accent_ink', 'accent']), 'muted' => $tok(['muted'])];
        // Farben = Textformate des Kits (Core\TextFormats, Gruppe colors, Klassen c-…); Werte aus rich_text, Design-Token gleichen Namens
        // (z. B. „secondary“) bzw. den Vorgaben des Kerns
        $colors = [];
        foreach (TextFormats::active()['colors'] as $cls => $f) {
            if (!str_starts_with($cls, 'c-')) continue;
            $name = substr($cls, 2);
            $def = self::DEFAULTS[$name] ?? ['#555555', '#BBBBBB'];
            $pair = isset($over[$name]) ? array_values((array) $over[$name]) : ($auto[$name] ?? $tok([$name . '_ink', $name]) ?? $def);
            $light = Design::color($pair[0] ?? null) ?? $def[0];
            $colors[] = ['name' => $name, 'label' => __($f['label']), 'light' => $light, 'dark' => Design::color($pair[1] ?? null) ?? $def[1]];
        }
        $bgOver = (array) ((app()->theme->def['rich_text'] ?? [])['background'] ?? []);
        $bg = $bgOver ? [Design::color($bgOver[0] ?? null) ?? '#FFFFFF', Design::color($bgOver[1] ?? null) ?? '#121212'] : ($tok(['background']) ?? ['#FFFFFF', '#121212']);
        // Ohne dunkles Farbschema des Themes: nur hell prüfen; Dunkel-Werte dienen nur der Vorschau im dunklen Verwaltungs-Look
        $hasDark = !empty(Design::def()['dark']) || !empty((app()->theme->def['rich_text'] ?? [])['dark']);
        if (!$hasDark) {
            foreach ($colors as &$c) if ($c['dark'] === $c['light']) $c['dark'] = self::mix($c['light'], 0.5);
            unset($c);
        }
        return ['colors' => $colors, 'bg' => $bg, 'dark' => $hasDark, 'country' => country_code(), 'text' => TextFormats::editorConfig(), 'profiles' => EditorProfiles::client(),
            // Kit-CSS der Formate + Design-Variablen (Vorschau in Formularfeldern der Verwaltung, _rte.js prepareFormats)
            'css' => TextFormats::cssUrl(), 'vars' => TextFormats::cssUrl() !== null ? TextFormats::designVars() : []];
    }

    /** Farbe mit Weiß mischen (Vorschau im dunklen Verwaltungs-Look) */
    private static function mix(string $hex, float $white): string
    {
        $c = array_map(fn($i) => hexdec(substr($hex, $i, 2)), [1, 3, 5]);
        return sprintf('#%02X%02X%02X', ...array_map(fn($v) => (int) round($v + (255 - $v) * $white), $c));
    }

    /** Bezeichnungen der Farben (Oberfläche) */
    public static function labels(): array
    {
        return ['accent' => __('Akzent'), 'muted' => __('Gedämpft'), 'success' => __('Grün (Erfolg)'), 'warning' => __('Orange (Achtung)'), 'danger' => __('Rot (Warnung)')];
    }

    /**
     * Tabellen im formatierten Text für Besucher aufbereiten (nach Core\Sanitizer, bei jeder Ausgabe):
     *  - Rahmen <div class="rt-table" role="region" tabindex="0"> – breite Tabellen scrollen waagerecht, per Tastatur erreichbar
     *  - erste Zeile nur aus <th> → <thead>, Spaltenköpfe mit scope="col", Zeilenköpfe (erste Zelle <th>) mit scope="row"
     *  - t-sortable: data-ncss-sort (NativeCSS table-sort.js, Merkmal '@tablesort')
     *  - t-cards: data-label je Zelle (Spaltenkopf) – auf schmalen Bildschirmen wird jede Zeile eine Karte (css/rich-table.css)
     * Lädt css/rich-table.css über das Merkmal '@richtable' (Core\Theme::conditionalCss; ein Kit ersetzt sie mit eigener Datei).
     */
    /** Ausgabe für Besucher: Tabellen (tables) und Bilder/Videos der Mediathek (media) aufbereiten */
    public static function enhance(string $html): string
    {
        return self::a11y(self::media(self::tables($html)));
    }

    /** Klasse der versteckten Zusätze aus a11y() – Core\Sanitizer entfernt solche Elemente samt Inhalt beim Speichern */
    public const A11Y_CLASS = 'rt-a11y';

    /**
     * Barrierefreie Links für Besucher (nach Core\Sanitizer, bei jeder Ausgabe; nicht beim Bearbeiten, weil der Website-Editor
     * die Ausgabe als Inhalt übernimmt):
     *  - target="_blank": rel="noopener" und versteckt „(öffnet in neuem Tab)“ im Linknamen
     *  - Datei der Mediathek (data-link="media:ID"): versteckt Dateityp und Größe im Linknamen, z. B. „(PDF, 1,2 MB)“ –
     *    entfällt, wenn der Linktext den Typ schon nennt
     * Die Texte kommen aus den Website-Texten (lt(), Sprache der Seite), Zahlen aus fmt() (Dezimaltrennzeichen der Sprache).
     */
    public static function a11y(string $html, ?bool $editing = null): string
    {
        if (!str_contains($html, '<a ')) return $html;
        try {
            if ($editing ?? (is_editing() || app()->entryEdit)) return $html;
        } catch (\Throwable) {
        }
        return preg_replace_callback('~<a\s([^>]*)>(.*?)</a>~s', function (array $m): string {
            [$all, $attrs, $inner] = $m;
            if (str_contains($inner, self::A11Y_CLASS)) return $all;
            $add = [];
            $text = html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('~\bdata-link="media:(\d+)(?::viewer)?"~', $attrs, $mm)) {
                try {
                    $media = Media::find((int) $mm[1]);
                } catch (\Throwable) {
                    $media = null;
                }
                if ($media) {
                    $type = Media::typeLabel((string) $media['mime']);
                    $size = (int) ($media['size'] ?? 0) > 0 ? fmt()->bytes((int) $media['size']) : '';
                    if (!preg_match('~\b' . preg_quote($type, '~') . '\b~iu', $text)) $add[] = $size !== '' ? $type . ', ' . $size : $type;
                    elseif ($size !== '' && !preg_match('~\d\s*(KB|MB|GB)\b~i', $text)) $add[] = $size;
                }
            }
            if (preg_match('~\btarget="_blank"~', $attrs)) {
                if (!preg_match('~\brel="[^"]*\bnoopener\b~', $attrs)) {
                    $attrs = preg_match('~\brel="~', $attrs) ? (string) preg_replace('~\brel="~', 'rel="noopener ', $attrs, 1) : $attrs . ' rel="noopener"';
                }
                $add[] = trim(lt('(öffnet in neuem Tab)'), '() ');
            }
            if (!$add) return $all;
            return '<a ' . $attrs . '>' . $inner . '<span class="sr-only ' . self::A11Y_CLASS . '"> (' . htmlspecialchars(implode('; ', $add), ENT_QUOTES) . ')</span></a>';
        }, $html) ?? $html;
    }

    /**
     * <figure data-media="ID" data-kind> → Bild aus der Mediathek (<picture>, Alt-Text der Mediathek) bzw. Video-Player mit
     * Textspuren (Core\MediaTracks). Fehlt die Datei, fällt die Figur weg. Lädt css/rich-media.css (Merkmal '@richmedia').
     */
    public static function media(string $html): string
    {
        if (!str_contains($html, 'data-media=')) return $html;
        $used = false;
        $out = preg_replace_callback('~<figure class="rt-media( rt-(?:left|center|right|wide))?( rt-size-(?:s|m))?" data-media="(\d+)" data-kind="(image|video)">(.*?)</figure>~s', function ($m) use (&$used) {
            // Leere optionale Gruppen liefert preg_replace_callback als '' (nicht null)
            $align = trim($m[1]);
            $size = trim($m[2]);
            $cap = preg_match('~<figcaption>(.*?)</figcaption>~s', $m[5], $cm) ? $cm[1] : '';
            $m = [$m[0], $m[1], $m[3], $m[4]];
            try {
                $media = Media::find((int) $m[2]);
            } catch (\Throwable) {
                $media = null;
            }
            if (!$media) return '';
            $sizes = $size === 'rt-size-s' ? '(min-width: 40em) 33vw, 100vw' : (in_array($align, ['rt-left', 'rt-right'], true) || $size === 'rt-size-m' ? '(min-width: 40em) 50vw, 100vw' : '(min-width: 60em) 60rem, 100vw');
            $inner = $m[3] === 'video' && str_starts_with((string) $media['mime'], 'video/') ? MediaTracks::player($media, ['class' => 'rt-media__video'])
                : Media::pictureOf($media, $sizes);
            if ($inner === '') return '';
            // Alt-Text wiederholt nur die Bildunterschrift → alt="" (Screenreader lesen sonst zweimal dasselbe)
            $capText = trim((string) preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags($cap), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($capText !== '' && $m[3] === 'image') {
                $inner = (string) preg_replace_callback('~\salt="([^"]*)"~', fn($a) => mb_strtolower(trim(html_entity_decode($a[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === mb_strtolower($capText) ? ' alt=""' : $a[0], $inner);
            }
            $used = true;
            return '<figure class="rt-media' . ($align !== '' ? ' ' . $align : '') . ($size !== '' ? ' ' . $size : '') . '">' . $inner
                . ($cap !== '' ? '<figcaption>' . $cap . '</figcaption>' : '') . '</figure>';
        }, $html) ?? $html;
        if ($used) {
            try {
                app()->theme->markUsed('@richmedia');
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    public static function tables(string $html): string
    {
        if (!str_contains($html, '<table')) return $html;
        $doc = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        $root = $doc->getElementById('__r');
        if (!$root) return $html;
        $xp = new \DOMXPath($doc);
        $sort = false;
        foreach (iterator_to_array($xp->query('.//table', $root)) as $t) {
            /** @var \DOMElement $t */
            if ($t->parentNode instanceof \DOMElement && str_contains(' ' . $t->parentNode->getAttribute('class') . ' ', ' rt-table ')) continue;
            $cls = ' ' . $t->getAttribute('class') . ' ';
            // Kopfzeile: erste Zeile nur aus <th> und noch kein <thead>
            $thead = $xp->query('./thead', $t)->item(0);
            $first = $xp->query('./tbody/tr[1] | ./tr[1]', $t)->item(0);
            if (!$thead && $first && $xp->query('./td', $first)->length === 0 && $xp->query('./th', $first)->length > 0) {
                $thead = $doc->createElement('thead');
                $t->insertBefore($thead, $t->firstChild instanceof \DOMElement && $t->firstChild->tagName === 'caption' ? $t->firstChild->nextSibling : $t->firstChild);
                $thead->appendChild($first);
            }
            $heads = [];
            if ($thead) {
                foreach ($xp->query('./tr[1]/th', $thead) as $th) {
                    /** @var \DOMElement $th */
                    $th->setAttribute('scope', 'col');
                    $span = max(1, (int) $th->getAttribute('colspan'));
                    for ($i = 0; $i < $span; $i++) $heads[] = trim(preg_replace('~\s+~u', ' ', $th->textContent) ?? '');
                }
            }
            foreach ($xp->query('./tbody/tr | ./tr', $t) as $tr) {
                $col = 0;
                foreach ($tr->childNodes as $c) {
                    if (!$c instanceof \DOMElement) continue;
                    if ($c->tagName === 'th' && $col === 0) $c->setAttribute('scope', 'row');
                    if (str_contains($cls, ' t-cards ') && isset($heads[$col]) && $heads[$col] !== '') $c->setAttribute('data-label', $heads[$col]);
                    $col += max(1, (int) $c->getAttribute('colspan'));
                }
            }
            if (str_contains($cls, ' t-sortable ') && $thead) {
                $t->setAttribute('data-ncss-sort', '');
                $sort = true;
            }
            $cap = $xp->query('./caption', $t)->item(0);
            $wrap = $doc->createElement('div');
            $wrap->setAttribute('class', 'rt-table' . (str_contains($cls, ' t-cards ') ? ' rt-table--cards' : ''));
            $wrap->setAttribute('role', 'region');
            $wrap->setAttribute('tabindex', '0');
            $wrap->setAttribute('aria-label', $cap ? trim($cap->textContent) : __('Tabelle'));
            $t->parentNode->replaceChild($wrap, $t);
            $wrap->appendChild($t);
        }
        try {
            app()->theme->markUsed('@richtable', $sort ? '@tablesort' : '');
        } catch (\Throwable) {
        }
        $out = '';
        foreach ($root->childNodes as $n) $out .= $doc->saveHTML($n);
        return $out;
    }

    /** <script type="application/json" id="cms-rich"> für Verwaltung und Werkzeugleiste der Website */
    public static function clientScript(): string
    {
        try {
            $p = self::palette();
        } catch (\Throwable) {
            return '';
        }
        return '<script type="application/json" id="cms-rich">' . json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }
}
