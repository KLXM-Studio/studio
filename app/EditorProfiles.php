<?php
declare(strict_types=1);

namespace Core;

/**
 * Editor-Profile: wie die Werkzeugleiste eines Felds mit formatiertem Text aussieht und welches HTML es speichern darf.
 *
 * Quellen (spätere überschreiben frühere mit gleichem Namen):
 *  1. Kern: standard (alles wie bisher), einfach, minimal
 *  2. Kit: theme.php 'editor_profiles' => ['news' => ['label' => 'Meldungen', 'toolbar' => [['bold', 'italic'], ['link']]]]
 *  3. Erweiterungen: EditorProfiles::register('name', [...]) in boot
 *  4. Verwaltung (System → Editor-Profile, Baukasten): Website-Einstellung sys.editor_profiles – auch angepasste Kern-Profile
 *
 * Ein Profil:
 *   toolbar   Gruppen der Leiste in Reihenfolge, je eine Liste von Werkzeugen (ITEMS), z. B. [['style'], ['bold', 'italic']]
 *   more      Werkzeuge im Menü „⋯“ (nur Knöpfe, keine Menüs); „Zitat“ dort erscheint im Menü „Absatzstil“, wenn es eines gibt
 *   headings  Ebenen im Menü „Absatzstil“ (2–4), styles: Absatz-/Überschriftenstile des Kits im selben Menü
 *   listformats / linkformats: Formate des Kits für Listen bzw. Links (Menü „⋯“), media: ['image', 'video'] für „Bild/Video“
 * Ältere Angaben 'tools' => ['bold', …] werden in eine Leiste umgerechnet.
 *
 * Erlaubt ist, was in der Leiste steht (tools(), Fähigkeiten): Core\Sanitizer entfernt beim Speichern alles andere – der
 * Text bleibt (nicht erlaubte Überschriften und Listenpunkte werden zu Absätzen). Felder wählen ihr Profil mit
 * 'profile' => 'einfach'; ohne Angabe gilt „standard“. Tabellen, Bilder und Videos sind ab Werk in keinem Profil.
 */
final class EditorProfiles
{
    public const SETTING = 'sys.editor_profiles';
    public const DEFAULT = 'standard';

    /**
     * Werkzeuge der Leiste: Schlüssel → [Bezeichnung, Bereich, Art (button|menu), nur mehrzeilig, Symbol (resources/js/_rte_icons.js)]
     */
    public const ITEMS = [
        'undo'        => ['Rückgängig', 'Verlauf', 'button', false, 'undo'],
        'redo'        => ['Wiederholen', 'Verlauf', 'button', false, 'redo'],
        'style'       => ['Absatzstil', 'Absatz & Formate', 'menu', true, 'style'],
        'quote'       => ['Zitat', 'Absatz & Formate', 'button', true, 'quote'],
        'align'       => ['Ausrichtung', 'Ausrichtung', 'menu', true, 'align-left'],
        'alignLeft'   => ['Linksbündig', 'Ausrichtung', 'button', true, 'align-left'],
        'alignCenter' => ['Zentriert', 'Ausrichtung', 'button', true, 'align-center'],
        'alignRight'  => ['Rechtsbündig', 'Ausrichtung', 'button', true, 'align-right'],
        'alignJustify' => ['Blocksatz', 'Ausrichtung', 'button', true, 'align-justify'],
        'bold'        => ['Fett', 'Zeichen', 'button', false, 'bold'],
        'italic'      => ['Kursiv', 'Zeichen', 'button', false, 'italic'],
        'mark'        => ['Markieren', 'Zeichen', 'button', false, 'mark'],
        'color'       => ['Textfarbe', 'Zeichen', 'menu', false, 'color'],
        'inline'      => ['Textauszeichnung (Schrift u. a. des Kits)', 'Zeichen', 'menu', false, 'type'],
        'superscript' => ['Hochgestellt', 'Zeichen', 'button', false, 'superscript'],
        'subscript'   => ['Tiefgestellt', 'Zeichen', 'button', false, 'subscript'],
        'clear'       => ['Formatierung entfernen', 'Zeichen', 'button', false, 'clear'],
        'bullet'      => ['Aufzählung', 'Listen', 'button', true, 'bullet'],
        'ordered'     => ['Nummerierte Liste', 'Listen', 'button', true, 'ordered'],
        'checklist'   => ['Häkchen-Liste', 'Listen', 'button', true, 'check'],
        'dl'          => ['Begriffsliste (Begriff und Erklärung)', 'Listen', 'button', true, 'dl'],
        'listmenu'    => ['Listen-Menü (Art, Einrücken, Zählweise, Formate)', 'Listen', 'menu', true, 'list-menu'],
        'indent'      => ['Einrücken', 'Listen', 'button', true, 'indent'],
        'outdent'     => ['Ausrücken', 'Listen', 'button', true, 'outdent'],
        'link'        => ['Link', 'Einfügen', 'button', false, 'link'],
        'unlink'      => ['Link entfernen', 'Einfügen', 'button', false, 'unlink'],
        'table'       => ['Tabelle', 'Einfügen', 'menu', true, 'table'],
        'media'       => ['Bild / Video', 'Einfügen', 'menu', true, 'image'],
        'markdown'    => ['Markdown einfügen', 'Extras', 'button', false, 'markdown'],
        'note'        => ['Notiz für die Redaktion', 'Extras', 'button', false, 'note'],
        'source'      => ['HTML-Quelltext', 'Extras', 'button', true, 'code'],
        'ai'          => ['KI-Assistent', 'Extras', 'menu', false, 'ai'],
    ];
    /** Nie ab Werk eingeschaltet – nur per Profil durch einen Admin */
    public const OPT_IN = ['table', 'media'];

    /**
     * Fähigkeiten (was gespeichert werden darf) – abgeleitet aus Leiste und Einstellungen; Grundlage für Sanitizer und Tiptap.
     * Ältere Namen für 'tools'.
     */
    public const CAPS = ['heading', 'styles', 'quote', 'align', 'bold', 'italic', 'mark', 'color', 'inline', 'superscript', 'subscript', 'clear', 'bullet',
        'ordered', 'checklist', 'dl', 'listformats', 'link', 'linkformats', 'table', 'image', 'video', 'markdown', 'source', 'ai'];

    /** @var array<string, array> von Erweiterungen */
    private static array $registered = [];
    private static ?array $cache = null;

    /** Profil einer Erweiterung anmelden (boot.php) */
    public static function register(string $name, array $def): void
    {
        self::$registered[self::key($name)] = $def + ['origin' => 'extension'];
        self::$cache = null;
    }

    /** Vorlagen des Baukastens (auch Kern-Profile) */
    public static function templates(): array
    {
        return [
            'minimal' => ['toolbar' => [['bold', 'italic', 'clear'], ['link']], 'more' => []],
            'standard' => ['toolbar' => [['style', 'align'], ['bold', 'italic', 'mark', 'color', 'inline', 'clear'], ['link'], ['bullet', 'ordered', 'checklist', 'listmenu'], ['superscript', 'subscript'], ['ai']],
                'more' => ['quote', 'dl', 'markdown', 'note', 'source'], 'styles' => true, 'listformats' => true, 'linkformats' => true],
            'alles' => ['toolbar' => [['undo', 'redo'], ['style', 'quote', 'align'], ['bold', 'italic', 'mark', 'color', 'inline', 'clear'], ['link', 'unlink'],
                ['bullet', 'ordered', 'checklist', 'listmenu'], ['table', 'media'], ['ai']],
                'more' => ['dl', 'superscript', 'subscript', 'markdown', 'note', 'source'], 'styles' => true, 'listformats' => true, 'linkformats' => true, 'media' => ['image', 'video']],
        ];
    }

    /** Eingebaute Profile des Kerns */
    public static function core(): array
    {
        $t = self::templates();
        return [
            'standard' => ['label' => __('Standard'), 'description' => __('Alle Formate des Kits – wie bisher.')] + $t['standard'],
            'einfach' => ['label' => __('Einfach'), 'description' => __('Fett, kursiv, Links und Listen.'),
                'toolbar' => [['bold', 'italic', 'clear'], ['link'], ['bullet', 'ordered', 'listmenu']], 'more' => ['markdown', 'note']],
            'minimal' => ['label' => __('Minimal'), 'description' => __('Nur fett, kursiv und Links.')] + $t['minimal'],
        ];
    }

    /** Alle Profile (normalisiert), Name → Profil mit origin core|kit|extension|custom und overridden */
    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;
        $out = [];
        $add = function (array $list, string $origin) use (&$out) {
            foreach ($list as $name => $def) {
                if (!is_array($def)) continue;
                $name = self::key((string) $name);
                if ($name === '') continue;
                $base = $out[$name] ?? null;
                // Überschreiben: neue Leiste ersetzt die alte ganz (nicht zusammenführen)
                $p = self::normalize($def + array_diff_key($base ?? [], isset($def['toolbar']) || isset($def['tools']) ? ['toolbar' => 1, 'more' => 1, 'tools' => 1] : []), $name);
                $p['origin'] = $base['origin'] ?? ($def['origin'] ?? $origin);
                $p['overridden'] = $base !== null && $origin === 'custom';
                $out[$name] = $p;
            }
        };
        $add(self::core(), 'core');
        try {
            $add((array) (app()->theme->def['editor_profiles'] ?? []), 'kit');
        } catch (\Throwable) {
        }
        $add(self::$registered, 'extension');
        $add(self::stored(), 'custom');
        return self::$cache = $out;
    }

    /** Profil nach Name; unbekannt → standard */
    public static function get(?string $name): array
    {
        $all = self::all();
        return $all[self::key((string) $name)] ?? $all[self::DEFAULT];
    }

    /** In der Verwaltung angelegte/angepasste Profile */
    public static function stored(): array
    {
        try {
            $v = app()->settings->get(self::SETTING, []);
        } catch (\Throwable) {
            return [];
        }
        return is_array($v) ? $v : [];
    }

    /** Profil speichern (Verwaltung) */
    public static function save(string $name, array $def): string
    {
        $name = self::key($name);
        if ($name === '') throw new \InvalidArgumentException(__('Bitte einen Namen angeben.'));
        $list = self::stored();
        $list[$name] = self::export(self::normalize($def, $name));
        app()->settings->set(self::SETTING, $list);
        self::$cache = null;
        return $name;
    }

    /** Gespeicherte Form eines Profils (Export, Einstellung) */
    public static function export(array $p): array
    {
        return ['label' => $p['label'], 'description' => $p['description'], 'toolbar' => $p['toolbar'], 'more' => $p['more'], 'headings' => $p['headings'],
            'styles' => $p['styles'], 'listformats' => $p['listformats'], 'linkformats' => $p['linkformats'], 'media' => $p['media'], 'hints' => $p['hints']];
    }

    /** Eigenes Profil löschen bzw. angepasstes Kern-/Kit-Profil zurücksetzen */
    public static function remove(string $name): void
    {
        $list = self::stored();
        unset($list[self::key($name)]);
        app()->settings->set(self::SETTING, $list);
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** Name eines Profils: klein, a–z 0–9 . _ - */
    public static function key(string $name): string
    {
        return substr((string) preg_replace('~[^a-z0-9._-]+~', '-', strtolower(trim($name))), 0, 60);
    }

    /** Ältere Angabe 'tools' (Fähigkeiten) → Leiste in fester Reihenfolge */
    public static function fromTools(array $tools): array
    {
        $has = fn(string $t) => in_array($t, $tools, true);
        $groups = [
            array_values(array_filter([($has('heading') || $has('styles')) ? 'style' : null, $has('align') ? 'align' : null])),
            array_values(array_filter(['bold', 'italic', 'mark', 'color', 'inline', 'clear'], $has)),
            $has('link') ? ['link'] : [],
            array_values(array_filter(['bullet', 'ordered', 'checklist'], $has)),
            array_values(array_filter([$has('table') ? 'table' : null, $has('image') || $has('video') ? 'media' : null])),
            $has('ai') ? ['ai'] : [],
        ];
        return [
            'toolbar' => array_values(array_filter($groups)),
            'more' => array_values(array_filter(['quote', 'dl', 'superscript', 'subscript', 'markdown', 'source'], $has)),
            'styles' => $has('styles'), 'listformats' => $has('listformats'), 'linkformats' => $has('linkformats'),
            'media' => array_values(array_filter(['image', 'video'], $has)),
        ];
    }

    /** Werte prüfen: nur bekannte Werkzeuge, jedes höchstens einmal; „⋯“ nur Knöpfe; Überschriften 2–4 */
    public static function normalize(array $def, string $name = ''): array
    {
        if (!isset($def['toolbar']) && isset($def['tools'])) $def = self::fromTools(array_map('strval', (array) $def['tools'])) + $def;
        $seen = [];
        $toolbar = [];
        foreach ((array) ($def['toolbar'] ?? []) as $g) {
            $row = [];
            foreach ((array) $g as $it) {
                $it = (string) $it;
                if (!isset(self::ITEMS[$it]) || isset($seen[$it])) continue;
                $seen[$it] = true;
                $row[] = $it;
            }
            if ($row) $toolbar[] = $row;
        }
        $more = [];
        foreach ((array) ($def['more'] ?? []) as $it) {
            $it = (string) $it;
            if (!isset(self::ITEMS[$it]) || isset($seen[$it]) || self::ITEMS[$it][2] !== 'button') continue;
            $seen[$it] = true;
            $more[] = $it;
        }
        $heads = array_values(array_intersect([2, 3, 4], array_map('intval', (array) ($def['headings'] ?? [2, 3, 4]))));
        $media = array_values(array_intersect(['image', 'video'], array_map('strval', (array) ($def['media'] ?? ['image', 'video']))));
        $p = [
            'name' => $name,
            'label' => trim((string) ($def['label'] ?? '')) ?: $name,
            'description' => trim((string) ($def['description'] ?? '')),
            'toolbar' => $toolbar,
            'more' => $more,
            'headings' => $heads,
            'styles' => (bool) ($def['styles'] ?? true),
            'listformats' => (bool) ($def['listformats'] ?? true),
            'linkformats' => (bool) ($def['linkformats'] ?? true),
            // Schreibhinweise zur Barrierefreiheit unter dem Editor (vage Linktexte, übersprungene Überschriften …)
            'hints' => (bool) ($def['hints'] ?? true),
            'media' => $media ?: ['image'],
        ];
        $p['tools'] = self::caps($p);
        return $p;
    }

    /** Alle Werkzeuge eines Profils (Leiste + „⋯“) */
    public static function items(array $p): array
    {
        return array_merge(array_merge(...($p['toolbar'] ?: [[]])), $p['more']);
    }

    /** Fähigkeiten aus Leiste und Einstellungen (CAPS) */
    public static function caps(array $p): array
    {
        $it = array_flip(self::items($p));
        $c = [];
        if (isset($it['style'])) {
            if ($p['headings']) $c[] = 'heading';
            if ($p['styles']) $c[] = 'styles';
        }
        foreach (['quote', 'bold', 'italic', 'mark', 'color', 'inline', 'superscript', 'subscript', 'clear', 'bullet', 'ordered', 'checklist', 'dl', 'link', 'table', 'markdown', 'source', 'ai'] as $k) {
            if (isset($it[$k])) $c[] = $k;
        }
        // Listen-Menü allein: Aufzählung und nummerierte Liste über das Menü
        if (isset($it['listmenu'])) array_push($c, 'bullet', 'ordered');
        if (array_intersect_key($it, array_flip(['align', 'alignLeft', 'alignCenter', 'alignRight', 'alignJustify']))) $c[] = 'align';
        if (isset($it['unlink']) && !isset($it['link'])) $c[] = 'link';   // „Link entfernen“ allein: vorhandene Links bleiben
        if ($p['listformats'] && (isset($it['bullet']) || isset($it['ordered']) || isset($it['listmenu']))) $c[] = 'listformats';
        if ($p['linkformats'] && isset($it['link'])) $c[] = 'linkformats';
        if (isset($it['media'])) foreach ($p['media'] as $m) $c[] = $m;
        return array_values(array_intersect(self::CAPS, $c));
    }

    /** Hat das Profil die Fähigkeit? */
    public static function has(array $p, string $cap): bool
    {
        return in_array($cap, $p['tools'], true);
    }

    /** Für die Werkzeugleiste (JSON cms-rich): Name → {label, tools (Fähigkeiten), toolbar, more, headings} */
    public static function client(): array
    {
        $out = [];
        foreach (self::all() as $name => $p) {
            $out[$name] = ['label' => $p['label'], 'tools' => $p['tools'], 'toolbar' => $p['toolbar'], 'more' => $p['more'], 'headings' => $p['headings'], 'hints' => $p['hints']];
        }
        return $out;
    }

    /** Für den Baukasten: Werkzeuge mit Bezeichnung, Bereich, Art, Symbol */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::ITEMS as $k => [$label, $group, $kind, $richOnly, $icon]) {
            $out[] = ['key' => $k, 'label' => __($label), 'group' => __($group), 'kind' => $kind, 'rich' => $richOnly, 'icon' => $icon, 'optin' => in_array($k, self::OPT_IN, true)];
        }
        return $out;
    }

    /**
     * Regeln für Core\Sanitizer: erlaubte Tags und Klassen je Tag.
     * @return array{tags: list<string>, classes: \Closure(string): ?list<string>, media: list<string>, caps: list<string>}
     */
    public static function rules(?string $name): array
    {
        $p = self::get($name);
        $h = fn(string $t) => self::has($p, $t);
        $tags = ['br', 'p'];
        if ($h('bold')) array_push($tags, 'b', 'strong');
        if ($h('italic')) array_push($tags, 'i', 'em');
        if ($h('mark')) $tags[] = 'mark';
        if ($h('superscript')) $tags[] = 'sup';
        if ($h('subscript')) $tags[] = 'sub';
        if ($h('color') || $h('inline')) $tags[] = 'span';
        if ($h('link')) $tags[] = 'a';
        if ($h('heading')) foreach ($p['headings'] as $l) $tags[] = 'h' . $l;
        if ($h('quote')) $tags[] = 'blockquote';
        $ul = $h('bullet') || $h('checklist');
        if ($ul) $tags[] = 'ul';
        if ($h('ordered')) $tags[] = 'ol';
        if ($ul || $h('ordered')) $tags[] = 'li';
        if ($h('dl')) array_push($tags, 'dl', 'dt', 'dd');
        if ($h('table')) array_push($tags, ...Sanitizer::TABLE);
        $media = array_values(array_filter(['image', 'video'], $h));
        if ($media) array_push($tags, ...Sanitizer::MEDIA);
        // Klassen: null = wie Kit (TextFormats), sonst nur diese
        $classes = function (string $tag) use ($h): ?array {
            return match (true) {
                $tag === 'p' || in_array($tag, ['h2', 'h3', 'h4'], true) => $h('styles') ? null : [],
                // Textfarben (c-…) mit „Textfarbe“, Textauszeichnungen des Kits mit „Textauszeichnung“
                $tag === 'span' => [...($h('color') ? array_keys(TextFormats::active()['colors']) : []), ...($h('inline') ? array_keys(TextFormats::active()['inline']) : [])],
                $tag === 'table' => $h('table') ? null : [],
                $tag === 'a' => $h('linkformats') ? null : [],
                $tag === 'ul' || $tag === 'ol' => array_values(array_filter(TextFormats::allowed($tag),
                    fn($c) => $c === 'check' ? $h('checklist') : $h('listformats'))),
                default => [],
            };
        };
        return ['tags' => $tags, 'classes' => $classes, 'media' => $media, 'caps' => $p['tools']];
    }
}
