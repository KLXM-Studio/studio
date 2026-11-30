<?php
declare(strict_types=1);

namespace Core;

/**
 * Editor-Profile: welche Werkzeuge ein Feld mit formatiertem Text zeigt und welches HTML es speichern darf.
 *
 * Quellen (spätere überschreiben frühere mit gleichem Namen):
 *  1. Kern: standard (alles wie bisher), einfach, minimal
 *  2. Kit: theme.php 'editor_profiles' => ['news' => ['label' => 'Meldungen', 'tools' => ['bold', 'italic', 'link']]]
 *  3. Erweiterungen: EditorProfiles::register('name', [...]) in boot
 *  4. Verwaltung (System → Editor-Profile): Website-Einstellung sys.editor_profiles – auch angepasste Kern-Profile
 *
 * Felder wählen ihr Profil mit 'profile' => 'einfach' (Formularfelder, Blockfelder, Datenfelder); ohne Angabe gilt
 * „standard“. Die Leiste zeigt nur die Werkzeuge des Profils, Core\Sanitizer entfernt beim Speichern alles andere
 * (Text bleibt erhalten: nicht erlaubte Überschriften und Listenpunkte werden zu Absätzen).
 *
 * Tabellen, Bilder und Videos sind ab Werk in keinem Profil – nur wenn ein Admin ein Profil entsprechend ändert.
 */
final class EditorProfiles
{
    public const SETTING = 'sys.editor_profiles';
    public const DEFAULT = 'standard';

    /** Werkzeuge: Schlüssel → [Bezeichnung, Gruppe, nur Absatzmodus (nicht im Einzeiler), verfügbar] */
    public const TOOLS = [
        'heading'     => ['Überschriften', 'Absatz', true, true],
        'styles'      => ['Absatzstile des Kits (Hervorgehoben, Kästen …)', 'Absatz', true, true],
        'quote'       => ['Zitat', 'Absatz', true, true],
        'bold'        => ['Fett', 'Zeichen', false, true],
        'italic'      => ['Kursiv', 'Zeichen', false, true],
        'mark'        => ['Markieren (Textmarker)', 'Zeichen', false, true],
        'color'       => ['Textfarbe', 'Zeichen', false, true],
        'superscript' => ['Hochgestellt', 'Zeichen', false, true],
        'subscript'   => ['Tiefgestellt', 'Zeichen', false, true],
        'clear'       => ['Formatierung entfernen', 'Zeichen', false, true],
        'bullet'      => ['Aufzählung', 'Listen', true, true],
        'ordered'     => ['Nummerierte Liste', 'Listen', true, true],
        'checklist'   => ['Häkchen-Liste', 'Listen', true, true],
        'listformats' => ['Listenformate des Kits', 'Listen', true, true],
        'link'        => ['Link', 'Einfügen', false, true],
        'linkformats' => ['Linkformate des Kits (z. B. Button)', 'Einfügen', false, true],
        'table'       => ['Tabelle', 'Einfügen', true, true],
        'image'       => ['Bild aus der Mediathek', 'Einfügen', true, true],
        'video'       => ['Video aus der Mediathek', 'Einfügen', true, true],
        'markdown'    => ['Markdown einfügen', 'Extras', false, true],
        'source'      => ['HTML-Quelltext', 'Extras', true, true],
        'ai'          => ['KI-Assistent', 'Extras', false, true],
    ];
    /** Nie ab Werk eingeschaltet – nur per Profil durch einen Admin */
    public const OPT_IN = ['table', 'image', 'video'];

    /** @var array<string, array> von Erweiterungen */
    private static array $registered = [];
    private static ?array $cache = null;

    /** Profil einer Erweiterung anmelden (boot.php) */
    public static function register(string $name, array $def): void
    {
        self::$registered[self::key($name)] = $def + ['origin' => 'extension'];
        self::$cache = null;
    }

    /** Eingebaute Profile des Kerns */
    public static function core(): array
    {
        $all = array_values(array_diff(array_keys(self::TOOLS), self::OPT_IN));
        return [
            'standard' => ['label' => __('Standard'), 'description' => __('Alle Formate des Kits – wie bisher.'), 'tools' => $all],
            'einfach' => ['label' => __('Einfach'), 'description' => __('Fett, kursiv, Links und Listen.'), 'tools' => ['bold', 'italic', 'link', 'bullet', 'ordered', 'clear', 'markdown']],
            'minimal' => ['label' => __('Minimal'), 'description' => __('Nur fett, kursiv und Links.'), 'tools' => ['bold', 'italic', 'link', 'clear']],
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
                $p = self::normalize($def + ($base ?? []), $name);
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
        $p = self::normalize($def, $name);
        $list = self::stored();
        $list[$name] = ['label' => $p['label'], 'description' => $p['description'], 'tools' => $p['tools'], 'headings' => $p['headings']];
        app()->settings->set(self::SETTING, $list);
        self::$cache = null;
        return $name;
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

    /** Werte prüfen: nur bekannte Werkzeuge (Reihenfolge wie TOOLS), Überschriften 2–4 */
    public static function normalize(array $def, string $name = ''): array
    {
        $tools = array_values(array_intersect(array_keys(self::TOOLS), array_map('strval', (array) ($def['tools'] ?? []))));
        // Noch nicht verfügbare Werkzeuge bleiben gespeichert (wirken, sobald es sie gibt), erscheinen aber nicht in der Leiste
        $heads = array_values(array_intersect([2, 3, 4], array_map('intval', (array) ($def['headings'] ?? [2, 3, 4]))));
        return [
            'name' => $name,
            'label' => trim((string) ($def['label'] ?? '')) ?: $name,
            'description' => trim((string) ($def['description'] ?? '')),
            'tools' => $tools,
            'headings' => $heads ?: [2, 3, 4],
        ];
    }

    /** Hat das Profil das Werkzeug (und gibt es das Werkzeug schon)? */
    public static function has(array $p, string $tool): bool
    {
        return in_array($tool, $p['tools'], true) && (self::TOOLS[$tool][3] ?? false);
    }

    /** Für die Werkzeugleiste (JSON cms-rich): Name → {label, tools, headings} – nur verfügbare Werkzeuge */
    public static function client(): array
    {
        $out = [];
        foreach (self::all() as $name => $p) {
            $out[$name] = ['label' => $p['label'], 'tools' => array_values(array_filter($p['tools'], fn($t) => self::TOOLS[$t][3])), 'headings' => $p['headings']];
        }
        return $out;
    }

    /**
     * Regeln für Core\Sanitizer: erlaubte Tags und Klassen je Tag.
     * @return array{tags: list<string>, classes: \Closure(string): ?list<string>, media: list<string>}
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
        if ($h('color')) $tags[] = 'span';
        if ($h('link')) $tags[] = 'a';
        if ($h('heading')) foreach ($p['headings'] as $l) $tags[] = 'h' . $l;
        if ($h('quote')) $tags[] = 'blockquote';
        $ul = $h('bullet') || $h('checklist');
        if ($ul) $tags[] = 'ul';
        if ($h('ordered')) $tags[] = 'ol';
        if ($ul || $h('ordered')) $tags[] = 'li';
        if ($h('table')) array_push($tags, ...Sanitizer::TABLE);
        $media = array_values(array_filter(['image', 'video'], $h));
        if ($media) array_push($tags, ...Sanitizer::MEDIA);
        // Klassen: null = wie Kit (TextFormats), sonst nur diese
        $classes = function (string $tag) use ($h): ?array {
            return match (true) {
                $tag === 'p' || in_array($tag, ['h2', 'h3', 'h4'], true) => $h('styles') ? null : [],
                $tag === 'span' => null,
                $tag === 'table' => $h('table') ? null : [],
                $tag === 'a' => $h('linkformats') ? null : [],
                $tag === 'ul' || $tag === 'ol' => array_values(array_filter(TextFormats::allowed($tag),
                    fn($c) => $c === 'check' ? $h('checklist') : $h('listformats'))),
                default => [],
            };
        };
        return ['tags' => $tags, 'classes' => $classes, 'media' => $media];
    }
}
