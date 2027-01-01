<?php
declare(strict_types=1);

namespace Core;

/**
 * Kit-System (Klassenname „Theme“ bleibt aus Kompatibilitätsgründen; Pfade liefert Core\Kit).
 *
 *   kits/{name}/theme.php          Definition (Blöcke, Einstellungs-Schema, Formulare, Hintergründe); kit.php geht ebenso
 *   kits/{name}/templates/         layout.php, page.php, form-page.php, error.php, partials/
 *   kits/{name}/fragments/         eigene Fassungen überschreibbarer Kern-Fragmente (Core\Fragments)
 *   kits/{name}/blocks/{type}.php  Renderer je Blocktyp
 *   kits/{name}/seed.php           Startinhalte (Seiten + Einstellungen)
 *   public/assets/kits/{name}/     öffentliche Assets (CSS, JS, Bilder) – Ablage: Core\PublicPaths
 *
 * Der Core kennt keine praxisspezifischen Inhalte – ein neues Projekt = neues Kit.
 */
final class Theme
{
    public readonly string $name;
    public readonly string $path;
    public readonly array $def;
    /** @var array<string, string> Kit und Eltern-Kits (theme.php → 'extends'), nächstes zuerst: [name => Ordner] – Core\Kit::chain() */
    public readonly array $chain;
    private array $blocks = [];

    /** Universelle Block-Tunes (Abschnitts-Optionen) */
    public const TUNES = [
        'background' => 'white', 'anchor' => '', 'visible' => true, 'showInNav' => false, 'navLabel' => '',
        'spaceTop' => 'normal', 'spaceBottom' => 'normal', 'divider' => false,
        // Inhaltsbreite des Abschnitts (Stufen aus Theme::sectionWidths, Klasse sw-{wert}) – nur wenn das Kit sie anbietet
        'width' => 'normal',
        // Füllung (Innenabstand) der Kästen im Abschnitt – Karten, Boxen, Wissen-Karte (Klasse fill-{wert}, Kit-Vertrag)
        'fill' => 'normal',
        'height' => 'auto', 'bgImage' => null, 'overlay' => 'none', 'align' => 'center', 'row' => '',
        // Glossar (Core\Glossary): in diesem Abschnitt keine Begriffe markieren
        'noGlossary' => false,
        // Website-Suche (Core\Search\Documents): Abschnitt nicht durchsuchen – auch alle Blöcke in seinen Spalten
        'noSearch' => false,
        // Einblend-Effekt beim Hereinscrollen – Schlüssel aus theme.php → 'reveal' (nur wenn das Kit Effekte anbietet), '' = keiner
        'reveal' => '',
    ];

    /**
     * Veraltet – Blöcke nebeneinander jetzt mit dem Block „Layout“ (Core\Layout); nur noch Darstellung alter Inhalte bis zur Umstellung
     * (php bin/console layout:migrate-rows). Tune „row“: Breite des Blocks in Zwölfteln; auto = teilt sich den Rest mit dem ersten Block der Reihe.
     * Der erste Block einer Reihe hat keine eigene Breite (er bekommt den Rest).
     */
    public const ROW_WIDTHS = ['auto' => null, '1-2' => 6, '1-3' => 4, '2-3' => 8, '1-4' => 3, '3-4' => 9];

    /** Wurde beim Rendern eine Reihe ausgegeben? (→ css/rows.css) */
    private bool $rowCss = false;

    /** Wurde beim Rendern ein Abschnitt mit Vollbild-Höhe oder Hintergrundbild ausgegeben? (→ css/sections.css) */
    private bool $sectionCss = false;
    /** Kern-Fragment „video-embed“ wurde gerendert → neutrale Grundlage css/embed.css (needEmbedCss) */
    private bool $embedCss = false;

    /** Beim Rendern gemeldete Merkmale (markUsed), z. B. '@table' oder 'video:@player' – laden Dateien aus conditional_css */
    private array $marks = [];

    /** @var list<array{0: string, 1: string}> Eigene Stylesheets der Kits der Kette (theme.php → 'css'): [Kit, Pfad], Eltern zuerst */
    private array $kitCss = [];

    /** Erster sichtbarer Block der Seite schon vergeben (Block::isFirst) – einmal je Anfrage */
    private bool $firstSeen = false;

    public function __construct(string $name)
    {
        $name = Kit::clean($name) ?: (string) array_key_first(self::available());
        $path = Kit::dir($name);
        $def = Kit::definitionFile($path);
        if ($def === null) {
            throw new \RuntimeException("Kit '$name' nicht gefunden");
        }
        $this->name = $name;
        $this->path = $path;
        // Kit-Paket (Upload/Composer) ohne veröffentlichte Assets (z. B. nach composer install ohne kits:publish): einmal nachholen
        if (!is_dir(Kit::publicDir($name)) && in_array(Kit::source($name), ['upload', 'composer'], true)) KitPackages::publish($name);
        $this->chain = Kit::chain($name);
        // Vererbung: Definitionen von den Eltern her zusammenführen (Kind gewinnt)
        $merged = [];
        foreach (array_reverse($this->chain, true) as $k => $dir) {
            $own = (array) require (string) Kit::definitionFile($dir);
            // Eigene Stylesheets je Kit der Kette ('css' => ['css/brand.css']): ergänzen sich, Eltern zuerst (Theme::kitStylesheets)
            foreach ((array) ($own['css'] ?? []) as $css) {
                if (is_string($css) && preg_match('~^[\w./-]+\.css$~', $css) && !str_contains($css, '..')) $this->kitCss[] = [(string) $k, ltrim($css, '/')];
            }
            unset($own['css']);
            $merged = self::mergeDefinition($merged, $own);
        }
        $this->def = $merged;

        foreach ($this->def['blocks'] ?? [] as $type => $b) {
            $this->blocks[$type] = $b + ['type' => $type, 'fields' => [], 'label' => $type];
            $this->blocks[$type]['fields'] = self::downloadFields($this->blocks[$type]['fields']);
        }
        // Kern-Blöcke (Datenliste, Datensatz-Felder) – Theme kann sie abschalten oder die Ausgabe überschreiben
        if ($this->def['core_blocks'] ?? true) {
            foreach (require ROOT . '/app/Blocks/blocks.php' as $type => $b) {
                // Kit überschreibt einen Kern-Block: Kontext der Blockauswahl (Picker::fits) gilt weiter, außer das Kit setzt einen eigenen
                if (isset($this->blocks[$type], $b['context']) && !array_key_exists('context', $this->blocks[$type])) $this->blocks[$type]['context'] = $b['context'];
                $this->blocks[$type] ??= $b + ['type' => $type, 'fields' => [], 'label' => $type, 'core' => true];
            }
        }
        // Layout (Spalten, Core\Layout): in jedem Kit, außer theme.php → 'layout' => false
        if (($this->def['layout'] ?? true) !== false) {
            $this->blocks[Layout::TYPE] ??= Layout::definition() + ['type' => Layout::TYPE];
        }
        // Eigene Blöcke der Website (Block-Designer, Core\Blocks\Custom): freigegebene Fassungen als Typ cblk_{schlüssel}
        foreach (Blocks\Custom::definitions() as $type => $b) {
            if (isset($b['background']) && !isset($this->backgrounds()[$b['background']])) unset($b['background']);
            $this->blocks[$type] ??= $b + ['type' => $type, 'label' => $type];
        }
        // Bildunterschrift und Bildnachweis stehen im Formular direkt am Medium – auch in Kind-Kits, Erweiterungen und Wiederholungen
        foreach ($this->blocks as $type => $b) {
            if (empty($b['custom'])) $this->blocks[$type]['fields'] = self::captionFields((array) ($b['fields'] ?? []));
        }
        // Video-Links in der Lightbox (Core\VideoLinks): an Link-Feldern „Ohne Lightbox öffnen“ – nur bei eingeschalteter Einstellung
        if (VideoLinks::on()) {
            foreach ($this->blocks as $type => $b) $this->blocks[$type]['fields'] = VideoLinks::blockFields((array) ($b['fields'] ?? []));
        }
        // Einstieg mit Quelle „Felder des Eintrags“ (Core\Blocks\EntryHero): Felder „Quelle“ + Zuordnung am Hero jedes Kits (mit Titel und Bild)
        if (isset($this->blocks['hero'])) $this->blocks['hero'] = Blocks\EntryHero::decorate($this->blocks['hero']);
        // Einstieg als Slider (Core\Blocks\HeroSlider): Abschnitt „Slider“ am Hero jedes Kits (mit Titel) – Standard aus
        if (isset($this->blocks['hero'])) $this->blocks['hero'] = Blocks\HeroSlider::decorate($this->blocks['hero']);
        // Listen-Vorlagen (Core\Blocks\ListTemplates): Feld „Vorlage“ für Blöcke mit 'list_template' => true (Kern-Datenliste, Kopien in Kits)
        foreach ($this->blocks as $type => $b) {
            if (Blocks\ListTemplates::supports($b)) $this->blocks[$type] = Blocks\ListTemplates::decorate($b, (string) $type);
        }
        // Standardwerte der Theme-Einstellungen registrieren
        app()->settings->registerDefaults(Fields::defaults($this->settingsFields()));
    }

    /**
     * Definition eines Kind-Kits auf die des Eltern-Kits legen: Werte des Kinds ersetzen die der Eltern; blocks, conditional_css
     * (Stylesheets und Skripte), backgrounds und fragments werden je Schlüssel zusammengeführt (null entfernt einen Eintrag der Eltern).
     * 'design_defaults' => ['accent' => '#0F766E', 'background' => ['default' => '#fff', 'dark' => '#111']] setzt Standardwerte
     * des geerbten Designs (design.php), ohne es zu kopieren.
     */
    public static function mergeDefinition(array $parent, array $child): array
    {
        if (!$parent) return self::applyDesignDefaults($child);
        $out = array_replace($parent, $child);
        if (isset($child['description']) && !isset($child['description_en'])) unset($out['description_en']);   // nicht die Beschreibung der Eltern
        foreach (['blocks', 'conditional_css', 'backgrounds', 'fragments'] as $k) {
            if (isset($parent[$k]) || isset($child[$k])) {
                $out[$k] = array_filter(array_replace((array) ($parent[$k] ?? []), (array) ($child[$k] ?? [])), fn($v) => $v !== null);
            }
        }
        // Design-Vorlagen des Kind-Kits (theme.php → 'design_presets' => ['name' => ['label', 'description', 'values']]) stehen vor denen
        // der Eltern; gleicher Name ersetzt die Vorlage der Eltern
        if (isset($child['design_presets']) && is_array($child['design_presets'])) {
            $out['design']['presets'] = array_replace($child['design_presets'], array_diff_key((array) ($out['design']['presets'] ?? []), $child['design_presets']));
            unset($out['design_presets']);
        }
        // Einstellungsformular „Website“: Gruppen je id ergänzen bzw. ersetzen (Kind-Kit bringt nur seine eigenen Gruppen mit)
        if (isset($parent['settings'], $child['settings'])) {
            $groups = [];
            foreach ((array) ($parent['settings']['groups'] ?? []) as $g) $groups[(string) ($g['id'] ?? count($groups))] = $g;
            foreach ((array) ($child['settings']['groups'] ?? []) as $g) $groups[(string) ($g['id'] ?? 'g' . count($groups))] = $g;
            $out['settings'] = array_replace((array) $parent['settings'], (array) $child['settings'], ['groups' => array_values($groups)]);
        }
        // Textformate (Core\TextFormats): je Gruppe ergänzen statt ersetzen – false im Kind-Kit entfernt ein geerbtes Format
        if (isset($parent['text']) || isset($child['text'])) {
            $out['text'] = [];
            foreach (TextFormats::GROUPS as $g) {
                if (isset($parent['text'][$g]) || isset($child['text'][$g])) $out['text'][$g] = array_replace((array) ($parent['text'][$g] ?? []), (array) ($child['text'][$g] ?? []));
            }
            // Design-Schriften (Liste oder Name => Bezeichnung) und Format-CSS: das Kind ersetzt die Angabe des Eltern-Kits
            foreach (['design', 'css'] as $k) {
                if (array_key_exists($k, (array) ($child['text'] ?? []))) $out['text'][$k] = $child['text'][$k];
                elseif (isset($parent['text'][$k])) $out['text'][$k] = $parent['text'][$k];
            }
        }
        return self::applyDesignDefaults(self::extendBlocks($out, (array) ($child['block_extend'] ?? [])));
    }

    /**
     * Geerbte Blöcke ergänzen statt ersetzen (theme.php → 'block_extend' => ['media_text' => ['variants' => ['morph' => '…'],
     * 'variant_help' => [...], 'fields' => [ … ]]]): variants, variant_help, uses und assets werden je Schlüssel zusammengeführt,
     * fields angehängt (gleicher Name ersetzt das Feld der Eltern), alles andere ersetzt. Unbekannte Typen werden ignoriert.
     */
    private static function extendBlocks(array $def, array $ext): array
    {
        unset($def['block_extend']);
        foreach ($ext as $type => $add) {
            if (!is_array($add) || !isset($def['blocks'][$type]) || !is_array($def['blocks'][$type])) continue;
            $b = $def['blocks'][$type];
            foreach ($add as $k => $v) {
                if (in_array($k, ['variants', 'variant_help', 'variant_previews', 'uses', 'assets'], true)) {
                    $b[$k] = array_replace((array) ($b[$k] ?? []), (array) $v);
                } elseif ($k === 'fields') {
                    $fields = (array) ($b['fields'] ?? []);
                    foreach ((array) $v as $f) {
                        $i = array_search($f['name'] ?? null, array_column($fields, 'name'), true);
                        if ($i === false) $fields[] = $f; else $fields[$i] = $f;
                    }
                    $b['fields'] = $fields;
                } else {
                    $b[$k] = $v;
                }
            }
            $def['blocks'][$type] = $b;
        }
        return $def;
    }

    private static function applyDesignDefaults(array $def): array
    {
        $set = (array) ($def['design_defaults'] ?? []);
        if (!$set || !is_array($def['design']['groups'] ?? null)) return $def;
        foreach ($def['design']['groups'] as &$g) {
            foreach ((array) ($g['tokens'] ?? []) as $i => $t) {
                if (!array_key_exists($t['name'] ?? '', $set)) continue;
                $v = $set[$t['name']];
                if (is_array($v)) $g['tokens'][$i] = array_replace($t, array_intersect_key($v, ['default' => 1, 'dark' => 1]));
                else $g['tokens'][$i]['default'] = $v;
            }
        }
        unset($g, $def['design_defaults']);
        $def['design']['emit_defaults'] = true;   // Standardwerte weichen vom CSS des Eltern-Kits ab → Design-Datei immer ausgeben (Design::head)
        return $def;
    }

    /**
     * Funktion eines Kits nach Namenskonvention {kit}_{suffix} (z. B. fluid_html_class, fluid_title, fluid_link) – zuerst die des
     * Kits, dann die der Eltern-Kits; null = keine. Ein Kind-Kit braucht so keine eigene functions.php mit Weiterleitungen.
     */
    public function kitFunction(string $suffix): ?string
    {
        foreach (array_keys($this->chain) as $k) {
            if (function_exists($fn = preg_replace('~[^a-z0-9_]~', '_', strtolower($k)) . '_' . $suffix)) return $fn;
        }
        return null;
    }

    /** Klassen je Kit der Kette, z. B. prefixClasses('cms-partners--t-') → 'cms-partners--t-meinkit cms-partners--t-fluid' */
    public function prefixClasses(string $prefix): string
    {
        return implode(' ', array_map(fn($k) => $prefix . $k, array_keys($this->chain)));
    }

    /** Erste vorhandene Datei im Kit oder seinen Eltern-Kits (relativ zum Kit-Ordner, z. B. 'templates/search.php'); null = keine */
    public function file(string $rel): ?string
    {
        $rel = ltrim(str_replace('..', '', $rel), '/');
        foreach ($this->chain as $dir) {
            if (is_file($dir . '/' . $rel)) return $dir . '/' . $rel;
        }
        return null;
    }

    /** Alle vorhandenen Fassungen einer Datei, Eltern zuerst (z. B. Sprachdateien, die sich ergänzen) */
    public function files(string $rel): array
    {
        $rel = ltrim(str_replace('..', '', $rel), '/');
        return array_values(array_filter(array_map(fn($d) => $d . '/' . $rel, array_reverse(array_values($this->chain))), 'is_file'));
    }

    /** Passt das Theme zur Core-Version? (theme.php → 'requires' => '>=1.0') */
    public function compatible(): bool
    {
        $req = trim((string) ($this->def['requires'] ?? ''));
        if ($req === '' || !preg_match('~^(>=|>|<=|<|=|==)?\s*([\d.]+)$~', $req, $m)) return true;
        return version_compare(CMS_VERSION, $m[2], ($m[1] ?? '') ?: '>=');
    }

    public static function available(): array
    {
        $out = [];
        // Label ohne Ausführen der Datei lesen (Kits können gleichnamige Helfer definieren); Ordner über Core\Kit
        foreach (Kit::all() as $name => $dir) {
            $f = (string) Kit::definitionFile($dir);
            $out[$name] = preg_match("~^    'label'\s*=>\s*'([^']+)'~m", (string) file_get_contents($f), $m) ? $m[1] : $name;
        }
        return $out;
    }

    public function label(): string
    {
        return $this->def['label'] ?? $this->name;
    }

    /**
     * $fn mit einem anderen Kit als aktivem Kit ausführen (app()->theme), ohne die Website umzustellen – für Vorschauen (Kit-Designer,
     * Kit-Auswahl). Optional mit Design-Werten nur für diesen Aufruf ($values → Design::override). Danach gelten wieder Kit, Design-Zustand
     * (gespeicherte Werte, Vorschau-Werte) und app()->currentPage von vorher – auch bei Fehlern. Gespeicherte Design-Werte des anderen
     * Kits liest Design::values() wie üblich aus design.{kit}; nichts wird geschrieben. Die Standardwerte der Kit-Einstellungen, die ein
     * neu erzeugtes Kit registriert, gelten nur während des Aufrufs.
     * @template T
     * @param callable(Theme): T $fn  bekommt das Kit
     * @return T
     */
    public static function withKit(string|self $kit, callable $fn, ?array $values = null): mixed
    {
        $app = app();
        $saved = $app->theme;
        $page = $app->currentPage;
        $defaults = $app->settings->defaultsState();
        $theme = $kit instanceof self ? $kit : ($kit === $saved->name ? $saved : new self($kit));
        $state = Design::state(['values' => null, 'override' => null, 'preloaded' => []]);
        $app->theme = $theme;
        try {
            if ($values !== null) Design::override($values);
            return $fn($theme);
        } finally {
            $app->theme = $saved;
            $app->currentPage = $page;
            $app->settings->defaultsState($defaults);
            Design::state($state);
        }
    }

    /**
     * Downloads-Block der Kits (Felder source manual|collection, collection, files[…file]): Sammlung und Dateiliste nur je nach
     * „Quelle“ zeigen, Sammlung mit allen Dateien (nicht nur Bildern) wählen, „Dateien auswählen …“ legt je Datei eine Zeile an.
     * Zentral, damit alle Kits es haben, ohne ihre theme.php zu ändern; eigene Angaben des Kits gehen vor.
     */
    private static function downloadFields(array $fields): array
    {
        $by = array_column($fields, null, 'name');
        $src = $by['source'] ?? null;
        if (!$src || ($src['type'] ?? '') !== 'select' || !isset($src['options']['manual'], $src['options']['collection'])
            || ($by['collection']['type'] ?? '') !== 'collection' || ($by['files']['type'] ?? '') !== 'repeater') return $fields;
        $fileSub = array_values(array_filter((array) ($by['files']['fields'] ?? []), fn($x) => ($x['type'] ?? '') === 'file'))[0]['name'] ?? null;
        foreach ($fields as &$f) {
            if (($f['name'] ?? '') === 'collection') $f += ['show_if' => ['source' => ['collection']], 'kind' => 'file'];
            if (($f['name'] ?? '') === 'files') {
                $f += ['show_if' => ['source' => ['manual', '']]];
                if ($fileSub) $f += ['pick_many' => $fileSub];
            }
        }
        return $fields;
    }

    /**
     * Felder der Unterschrift (caption, caption_credit, credit) hinter das vorhergehende Bild- oder Dateifeld ziehen: Einstellungen
     * dazwischen (Format, Ausrichtung …) und Wiederholungen rücken dahinter. Textfelder und Zwischenüberschriften sind die Grenze;
     * ohne Medium davor bleibt die Reihenfolge. Auch in Wiederholungen.
     */
    public static function captionFields(array $fields): array
    {
        $fields = array_values($fields);
        foreach ($fields as &$f) {
            if (is_array($f['fields'] ?? null)) $f['fields'] = self::captionFields($f['fields']);
        }
        unset($f);
        $isCap = function (int $i) use (&$fields): bool { return in_array($fields[$i]['name'] ?? '', ['caption', 'caption_credit', 'credit'], true); };
        $isMedia = function (int $i) use (&$fields): bool { return in_array($fields[$i]['type'] ?? '', ['media', 'file', 'hotspots'], true); };
        $option = ['select', 'bool', 'number', 'repeater', 'color', 'choice'];
        for ($i = 1; $i < count($fields); $i++) {
            if (!$isCap($i) || $isCap($i - 1) || $isMedia($i - 1)) continue;
            $at = $i - 1;
            while ($at >= 0 && !$isCap($at) && !$isMedia($at) && in_array($fields[$at]['type'] ?? '', $option, true)) $at--;
            // Grenze: das Medium selbst, eine schon stehende Unterschrift oder ein kurzes Textfeld hinter dem Medium („Vorher“/„Nachher“)
            if ($at < 0 || !($isCap($at) || $isMedia($at) || ($fields[$at]['type'] ?? '') === 'text' && array_filter(range(0, $at), $isMedia))) continue;
            $cap = array_splice($fields, $i, 1);
            array_splice($fields, $at + 1, 0, $cap);
        }
        return $fields;
    }

    public function blocks(): array
    {
        return $this->blocks;
    }

    /** Blöcke einer Erweiterung hinzufügen (Theme-Blöcke gleichen Namens haben Vorrang) */
    public function addBlocks(array $defs, string $dir, string $extension): void
    {
        foreach ($defs as $type => $b) {
            $this->blocks[$type] ??= $b + ['type' => $type, 'fields' => [], 'label' => $type, 'dir' => $dir, 'extension' => $extension];
        }
    }

    public function block(string $type): ?array
    {
        return $this->blocks[$type] ?? null;
    }

    /**
     * Darf der Block in einer Spalte eines Layouts stehen? theme.php → blocks → {typ} → 'nestable' => true | false | ['variante', …]
     * (nur diese Varianten). Markiert das Kit keinen Block, gelten Layout::DEFAULT_NESTABLE. Layouts, Blöcke mit eigener Hülle
     * ('raw') und nicht einfügbare Typen nie. $variant = '' prüft nur den Typ.
     */
    public function nestable(string $type, string $variant = ''): bool
    {
        $v = $this->nestableVariants($type);
        return $v === true || (is_array($v) && ($variant === '' || in_array($variant, $v, true)));
    }

    /** true = alle Varianten, Liste = nur diese Varianten, false = nicht verschachtelbar */
    public function nestableVariants(string $type): bool|array
    {
        $def = $this->blocks[$type] ?? null;
        if (!$def || $type === Layout::TYPE || !empty($def['raw'])) return false;
        static $marked = [];
        // Nur Blöcke des Kits zählen – ein Erweiterungs-Block mit eigener Angabe (z. B. 'nestable' => false) darf die
        // Standardliste des Kits nicht abschalten
        $marked[$this->name] ??= (bool) array_filter($this->blocks, fn($b) => array_key_exists('nestable', $b) && empty($b['core']) && empty($b['custom']) && empty($b['extension']));
        $n = $def['nestable'] ?? (!$marked[$this->name] && empty($def['core']) && in_array($type, Layout::DEFAULT_NESTABLE, true));
        if (is_array($n)) {
            $n = array_values(array_filter(array_map('strval', $n), fn($v) => isset($def['variants'][$v])));
            return $n ?: false;
        }
        return (bool) $n;
    }

    /** Gruppen des zentralen Einstellungsformulars (Titel vom Theme) */
    public function settingsGroups(): array
    {
        // Hinweisbalken: Zeitraum und Darstellung ergänzt der Core (Core\Notice)
        // … und unter „Darstellung“ die Video-Lightbox (Core\VideoLinks)
        return VideoLinks::extendGroups(Notice::extendGroups($this->def['settings']['groups'] ?? []));
    }

    public function settingsTitle(): string
    {
        return __((string) ($this->def['settings']['title'] ?? 'Website'));
    }

    public function settingsFields(): array
    {
        $out = [];
        foreach ($this->settingsGroups() as $g) {
            foreach ($g['fields'] as $f) {
                $out[] = $f;
            }
        }
        return $out;
    }

    public function forms(): array
    {
        return $this->def['forms'] ?? [];
    }

    public function backgrounds(): array
    {
        return $this->def['backgrounds'] ?? ['white' => 'Weiß'];
    }

    /**
     * Einblend-Effekte, die das Kit für Abschnitte anbietet (theme.php → 'reveal' => ['fade' => ['label' => 'Sanft einblenden',
     * 'class' => '…', 'attr' => 'data-…']]). Ohne Angabe gibt es die Abschnitts-Option nicht.
     * @return array<string, array{label: string, class: string, attr?: string}>
     */
    public function revealOptions(): array
    {
        $out = [];
        foreach ((array) ($this->def['reveal'] ?? []) as $k => $o) {
            if (is_array($o) && isset($o['label'], $o['class']) && preg_match('/^[a-z0-9_-]+$/', (string) $k)) {
                $out[(string) $k] = ['label' => (string) $o['label'], 'class' => (string) $o['class']] + (isset($o['attr']) && preg_match('/^data-[a-z0-9-]+$/', (string) $o['attr']) ? ['attr' => (string) $o['attr']] : []);
            }
        }
        return $out;
    }

    /**
     * Beim Rendern melden, dass die Seite etwas braucht, das sich nicht am Blocktyp ablesen lässt – z. B. '@table' (eine Tabelle),
     * '@reveal' (ein Einblend-Effekt), '@bg-{Schlüssel}' (Abschnitts-Hintergrund, meldet der Kern) oder 'video:@player' (eigene
     * Videodatei statt YouTube). Dateien in conditional_css mit
     * diesem Schlüssel laden dann mit (Inhalt wird vor den Stylesheets und Skripten gerendert).
     */
    public function markUsed(string ...$keys): void
    {
        foreach ($keys as $k) if ($k !== '') $this->marks[$k] = true;
    }

    /** Gemeldete Merkmale (markUsed) */
    public function marks(): array
    {
        return array_keys($this->marks);
    }

    public function sanitizeTunes(array $t, array $def = []): array
    {
        $out = self::TUNES;
        $bgs = $this->backgrounds();
        $out['background'] = isset($t['background'], $bgs[$t['background']]) ? $t['background'] : ($def['background'] ?? array_key_first($bgs));
        $anchor = trim((string) ($t['anchor'] ?? ''));
        $out['anchor'] = $anchor === '' ? '' : Pages::slugify($anchor);
        $out['visible'] = !isset($t['visible']) || filter_var($t['visible'], FILTER_VALIDATE_BOOL);
        $out['showInNav'] = filter_var($t['showInNav'] ?? false, FILTER_VALIDATE_BOOL);
        $out['navLabel'] = mb_substr(strip_tags((string) ($t['navLabel'] ?? '')), 0, 40);
        $sp = array_keys($this->spacing());
        $out['spaceTop'] = in_array($t['spaceTop'] ?? '', $sp, true) ? $t['spaceTop'] : 'normal';
        $out['spaceBottom'] = in_array($t['spaceBottom'] ?? '', $sp, true) ? $t['spaceBottom'] : 'normal';
        $out['width'] = isset($this->sectionWidths()[$t['width'] ?? '']) ? (string) $t['width'] : 'normal';
        $out['fill'] = isset($this->fills()[$t['fill'] ?? '']) ? (string) $t['fill'] : 'normal';
        $out['divider'] = filter_var($t['divider'] ?? false, FILTER_VALIDATE_BOOL);
        // Vollbild-Abschnitt, Hintergrundbild mit Abdunkelung/Aufhellung, vertikale Ausrichtung
        $out['height'] = ($t['height'] ?? '') === 'screen' ? 'screen' : 'auto';
        $out['bgImage'] = (int) ($t['bgImage'] ?? 0) > 0 ? (int) $t['bgImage'] : null;
        $out['overlay'] = in_array($t['overlay'] ?? '', ['light', 'dark'], true) ? $t['overlay'] : 'none';
        $out['align'] = in_array($t['align'] ?? '', ['top', 'bottom'], true) ? $t['align'] : 'center';
        // Neben den vorigen Block stellen: '' = eigener Abschnitt, sonst Breite (auto, 1-2, 1-3, 2-3, 1-4, 3-4); true = auto
        $row = ($t['row'] ?? '') === true ? 'auto' : (string) ($t['row'] ?? '');
        $out['row'] = array_key_exists($row, self::ROW_WIDTHS) ? $row : '';
        $out['noGlossary'] = filter_var($t['noGlossary'] ?? false, FILTER_VALIDATE_BOOL);
        $out['noSearch'] = filter_var($t['noSearch'] ?? false, FILTER_VALIDATE_BOOL);
        $out['reveal'] = isset($this->revealOptions()[(string) ($t['reveal'] ?? '')]) ? (string) $t['reveal'] : '';
        return $out;
    }

    // ------------------------------------------------------------------ Rendering

    public function render(string $template, array $vars = []): string
    {
        $file = (string) $this->file('templates/' . $template . '.php');
        if ($file === '') {
            throw new \RuntimeException("Template '$template' fehlt im Kit '{$this->name}'");
        }
        // Eigene Stylesheets der Kits (theme.php → 'css'): im Layout nach dem Grund-, Options- und Block-CSS (Liste $extraCss) und vor
        // der Design-Datei der Website; andere ganze Seiten (Fehler, Wartung, offline) bekommen sie vor </head>
        $own = $this->kitStylesheets();
        if ($own && $template === 'layout') $vars['extraCss'] = [...(array) ($vars['extraCss'] ?? []), ...$own];
        $html = self::capture($file, $vars);
        if ($own && $template !== 'layout' && !str_contains($html, (string) $own[0]) && ($i = stripos($html, '</head>')) !== false) {
            $html = substr($html, 0, $i) . implode('', array_map(fn($u) => '<link rel="stylesheet" href="' . e($u) . '">' . "\n", $own)) . substr($html, $i);
        }
        // Ganze Seite (Layout): Stylesheet für angepasste Bilder nur bei Bedarf einbinden, im Bearbeiten-Modus immer (Core\ImageFx)
        // Bild im Rahmen (Core\ImageFit): Stylesheet + erzeugte Regeln (Farben, unscharfer Hintergrund) ebenso
        return str_contains($html, '</head>') ? ImageFit::inject(ImageFx::inject($html, app()->editing), app()->editing) : $html;
    }

    public static function capture(string $__file, array $__vars): string
    {
        extract($__vars, EXTR_SKIP);  // nosemgrep: klxm-no-extract – Template-Renderer: Variablen aus dem Code, EXTR_SKIP
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /**
     * Fragment rendern (Core\Fragments): Nur-Kern-Fragmente (video-embed, editor, toolbar) immer aus dem Kern,
     * überschreibbare nach der Suchreihenfolge project/overrides/kits/{kit}/fragments → kits/{kit}/fragments →
     * kits/{kit}/templates/partials → app/Views/fragments. Kit-eigene Partials (header, footer, section …) wie bisher.
     */
    public function partial(string $name, array $vars = []): string
    {
        $html = Fragments::render($name, $vars, $this->name);
        // Redaktions-Werkzeugleiste (nur angemeldet): in ein eigenes Shadow DOM, damit Kit-CSS nicht hineinwirkt
        return $name === 'toolbar' ? self::toolbarHost($html) : $html;
    }

    /**
     * Werkzeugleiste als Declarative Shadow DOM (<template shadowrootmode="open">, resources/js/_shadow.js rüstet
     * ältere Browser nach). Stylesheet per <link> (CSP). Alles nach <!--cms-bar-end--> (Hinweiszeile, Konfiguration)
     * bleibt im Dokument. data-cms-css: Stylesheets für weitere Schatten-Wurzeln (Seitenleiste, Dialoge, Block-Leisten).
     */
    public static function toolbarHost(string $html): string
    {
        if (trim($html) === '' || str_contains($html, 'cms-bar-host')) return $html;
        [$bar, $rest] = array_pad(explode('<!--cms-bar-end-->', $html, 2), 2, '');
        $user = app()->auth->user();
        $theme = in_array($user['appearance'] ?? '', ['light', 'dark'], true) ? $user['appearance'] : '';
        $css = ['admin' => asset('css/admin.shadow.css'), 'ui' => asset('css/editor.shadow.css')];
        return '<div class="cms-bar-host adm-ui"' . ($theme !== '' ? ' data-theme="' . e($theme) . '"' : '') . Accent::attrs($user) . UiScale::attrs($user)
            . ' data-lang="' . e(I18n::locale()) . '"' . DatetimePicker::adminAttr()   // Sprache der Verwaltung + Datumsauswahl (resources/js/admin.js)
            . ' data-cms-css="' . json_attr($css) . '" data-icons="' . e(Icons::sprite()) . '"'
            . (($icoTopics = Icons::enabledTopics()) ? ' data-icons-topics="' . e(implode(' ', $icoTopics)) . '"' : '') . '><template shadowrootmode="open">'
            . '<link rel="stylesheet" href="' . e($css['ui']) . '">' . trim($bar) . '</template></div>' . "\n" . ltrim($rest)
            . \Core\AI\Assist::clientScript()   // KI-Assistent (resources/js/_ai.js) – leer ohne Recht „ai.use“ bzw. KI
            . RichText::clientScript();   // Formatierungsleiste: Stile und Farbpalette des Kits (resources/js/_rte.js)
    }

    public function renderBlocks(array $blocks): string
    {
        // Erweiterungen lösen Blöcke vor der Ausgabe auf (Extension::blocksResolve, Zweck „render“) – z. B. gemeinsame Bausteine;
        // im Bearbeiten-Modus nicht (dort Vorschau je Block, EditorController::preview, Zweck „preview“)
        if (!app()->editing) $blocks = Extensions::resolveBlocks($blocks, ['page' => app()->currentPage, 'draft' => false, 'purpose' => 'render']);
        // Detailseite: „Inhaltsblöcke des Eintrags“ (entry_blocks) → Blöcke des Eintrags als eigene Abschnitte (Core\Data\EntryBlocks);
        // im Seiten-Editor bleibt der Block stehen (Vorschau, app/Blocks/entry_blocks.php)
        if (!app()->editing) {
            foreach ($blocks as $i => $b) {
                if (($b['type'] ?? '') !== 'entry_blocks') continue;
                $eb = ($b['tunes']['section']['visible'] ?? true) === false ? [] : \Core\Data\EntryBlocks::forContext((array) ($b['data'] ?? []));
                if (app()->contentSlot) return $this->renderBlocks(array_slice($blocks, 0, $i)) . \Core\Data\EntryBlocks::SLOT . $this->renderBlocks(array_slice($blocks, $i + 1));
                // Kontext für Datenlisten im Eintrag (Filter „aufgerufener Eintrag“, Ausschluss, Rekursionsschutz): Core\Data\EntryBlocks::within
                $ectx = app()->entry;
                $mid = $eb ? ($ectx ? \Core\Data\EntryBlocks::within($ectx['table'], $ectx['entry'], fn() => $this->renderBlocks($eb)) : $this->renderBlocks($eb)) : '';
                if ($mid !== '' && ($attr = \Core\Data\EntryBlocks::editAttr((array) ($b['data'] ?? []))) !== '') $mid = '<div class="eb-entry"' . $attr . '>' . $mid . '</div>';
                return $this->renderBlocks(array_slice($blocks, 0, $i)) . $mid . $this->renderBlocks(array_slice($blocks, $i + 1));
            }
        }
        $html = '';
        $prev = null;
        $row = [];   // laufende Reihe: erster Block = Kopf (Abschnitt), weitere mit Tune „row“
        foreach ($blocks as $i => $b) {
            $block = $this->makeBlock($b, $prev, $blocks[$i + 1] ?? null);
            if (!$block || (!$block->tune('visible') && !app()->editing)) {
                continue;
            }
            if ($block->inRow()) {
                if ($row && $this->rowable($row[0]) && $this->rowable($block)) {
                    $row[] = $block;
                    StructuredData::collect($block);
                    $prev = $block;
                    continue;
                }
                // Erster Block der Seite (bzw. nach einem Block mit eigener Hülle): Option wird ignoriert
                $block = $block->withTunes(['row' => '']);
            }
            $html .= $this->emitRow($row);
            // Erster sichtbarer Block der Seite (Block::isFirst): sein erstes Bild lädt sofort und mit Vorrang (Media::$autoEager)
            if (!$this->firstSeen && !app()->editing) {
                $block->first = true;
                $this->firstSeen = true;
            }
            $row = [$block];
            StructuredData::collect($block);   // schema.org-Daten des Blocks (theme.php → 'jsonld')
            $prev = $block;
        }
        return $html . $this->emitRow($row);
    }

    /** Reihe ausgeben – beim ersten Block der Seite mit Vorrang für sein erstes Bild (Media::$autoEager) */
    private function emitRow(array $row): string
    {
        $lead = !empty($row[0]) && $row[0]->first;
        if ($lead) Media::$autoEager = 1;
        try {
            return $this->renderRow($row);
        } finally {
            if ($lead) Media::$autoEager = 0;
        }
    }

    /** Unterstützt das Kit Reihen (theme.php → 'rows' => false schaltet sie ab) – und rendert der Block keine eigene Hülle? */
    public function rowable(Block $block): bool
    {
        return ($this->def['rows'] ?? true) !== false && empty($block->def['raw']);
    }

    /**
     * Reihe „Blöcke nebeneinander“ ausgeben: ein Abschnitt mit den Optionen des ersten Blocks (Hintergrund, Anker, Abstände,
     * Hintergrundbild …), darin <div class="wrap sec-row"> mit einer Zelle je Block (Inhalt ohne eigenen Abschnitt).
     * Weitere Blöcke: eigener Hintergrund ≠ dem der Reihe → Karte (bg-{name}, sec-row__cell--card); Sprungmarke an der Zelle;
     * Abstände, Trennlinie, Vollbild und Hintergrundbild gelten nur vom ersten Block. Ein einzelner Block → renderBlock().
     */
    public function renderRow(array $row): string
    {
        if (count($row) < 2) {
            return $row ? $this->renderBlock($row[0]) : '';
        }
        $lead = $row[0];
        $lead->rowLead = true;
        $this->rowCss = true;
        if ($lead->tunes['height'] === 'screen' || $lead->tunes['bgImage']) {
            $this->sectionCss = true;
        }
        $spans = self::rowSpans(array_map(fn(Block $b) => $b->tunes['row'], $row));
        $cells = '';
        foreach ($row as $i => $b) {
            $inner = $this->renderInner($b);
            if ($inner === null || (trim($inner) === '' && !app()->editing)) continue;
            $cls = ['sec-row__cell', 'sec-row__cell--w' . $spans[$i], 'sec--' . str_replace('_', '-', $b->type)];
            if ($b->variant()) $cls[] = 'v-' . $b->variant();
            $id = '';
            if ($i === 0) {
                $cls[] = 'sec-row__cell--lead';
            } else {
                // Karte: eigener Hintergrund; „sec“ dazu, weil viele Kits Fläche/Schriftfarbe nur an .sec.bg-* setzen (Variablen)
                if ($b->bg() !== $lead->bg()) { array_push($cls, 'sec', 'sec-row__cell--card', 'bg-' . $b->bg()); $this->markUsed('@bg-' . $b->bg()); }
                if (!$b->tunes['visible']) $cls[] = 'is-hidden-block';
                if ($b->tunes['anchor'] !== '') $id = ' id="' . e($b->domId()) . '"';
            }
            $vd = isset(self::$vdiff[$b->id]) ? ' data-vdiff="' . e(self::$vdiff[$b->id]) . '"' : '';
            $cells .= '<div' . $id . $vd . ' class="' . e(implode(' ', $cls)) . '">' . $inner . "</div>\n";
        }
        $wrap = (string) ($this->def['rows']['wrap'] ?? 'wrap');
        $html = $this->render('partials/section', ['b' => $lead, 'inner' => '<div class="' . e(trim($wrap . ' sec-row')) . '">' . "\n" . $cells . '</div>']);
        return EditorNotes::$show ? EditorNotes::decorate($html) : $html;
    }

    /**
     * Spaltenanteile einer Reihe (Zwölftel als flex-grow): feste Breiten wie gewählt, „auto“ und der erste Block teilen den Rest.
     * @param string[] $widths Tune „row“ je Block (erster wird als auto gewertet)
     * @return int[]
     */
    public static function rowSpans(array $widths): array
    {
        $fixed = 0; $autos = 0;
        foreach (array_values($widths) as $i => $w) {
            $n = $i === 0 ? null : (self::ROW_WIDTHS[$w] ?? null);
            $n === null ? $autos++ : $fixed += $n;
        }
        $share = $autos ? max(2, intdiv(max(0, 12 - $fixed), $autos)) : 0;
        $out = [];
        foreach (array_values($widths) as $i => $w) {
            $out[] = $i === 0 ? $share : (self::ROW_WIDTHS[$w] ?? $share);
        }
        return $out;
    }

    public function makeBlock(array $b, ?Block $prev = null, ?array $next = null): ?Block
    {
        $def = $this->block((string) ($b['type'] ?? ''));
        if (!$def) {
            return null;
        }
        $data = array_replace(Fields::defaults($def['fields']), is_array($b['data'] ?? null) ? $b['data'] : []);
        // Gewählte Listen-Vorlage: ihre Darstellung über die Blockdaten legen (ohne Vorlage unverändert, Core\Blocks\ListTemplates)
        if (!empty($def['list_template']) && ($data['template'] ?? '') !== '') {
            $data = Blocks\ListTemplates::resolve($data, $def, $def['type']);
        }
        if (app()->entry) {
            $data = self::bindEntry($data, $def['fields']);
        }
        // Redaktionsnotizen [# … #] (Core\EditorNotes): für Besucher vor dem Rendern entfernen – kein Kit muss etwas tun
        if (!EditorNotes::$show) {
            $data = EditorNotes::stripData($data);
        }
        if (!empty($def['variants']) && empty($data['variant'])) {
            $data['variant'] = array_key_first($def['variants']);
        }
        $tunes = $this->sanitizeTunes($b['tunes']['section'] ?? [], $def);
        // Einstieg mit Quelle „Felder des Eintrags“: Bild, Titel, Dachzeile, Text aus dem aufgerufenen Eintrag (Core\Blocks\EntryHero) –
        // Kit-Renderer bekommen normale Blockdaten
        if (app()->entry && ($data['source'] ?? '') === Blocks\EntryHero::SOURCE) {
            $data = Blocks\EntryHero::apply($data, $def, (bool) $tunes['visible']);
        }
        return new Block((string) ($b['id'] ?? uniqid()), $def['type'], $data, $tunes, $def, $prev);
    }

    /**
     * Detailseiten-Vorlagen: Platzhalter {{feld}} in Textfeldern und „@feld“ in Bild-/Dateifeldern
     * mit den Werten des aufgerufenen Eintrags füllen.
     */
    private static function bindEntry(array $data, array $fields): array
    {
        $types = array_column($fields, null, 'name');
        // Feldbindungen aus dem Editor: Blockfeld ← Datensatz-Feld (ohne Datensatz bleibt der eingetragene Wert)
        $ctx = app()->entry;
        foreach ((array) ($data['_bind'] ?? []) as $field => $source) {
            if (isset($types[$field]) && is_string($source) && $source !== '') {
                $data[$field] = \Core\Data\Entries::bindValue($ctx['table'], $ctx['entry'], $source, $types[$field]['type']);
            }
        }
        foreach ($data as $k => $v) {
            $f = $types[$k] ?? null;
            if (is_string($v)) {
                if ($f && in_array($f['type'], ['media', 'file'], true) && str_starts_with($v, '@')) {
                    $ctx = app()->entry;
                    $data[$k] = $ctx['entry'][substr($v, 1)] ?? null;
                } elseif (str_contains($v, '{{')) {
                    $data[$k] = \Core\Data\Entries::replaceTokens($v, in_array($f['type'] ?? '', ['richtext', 'inline'], true));
                }
            } elseif (is_array($v) && ($f['type'] ?? '') === 'repeater') {
                foreach ($v as $i => $item) {
                    if (is_array($item)) $data[$k][$i] = self::bindEntry($item, $f['fields'] ?? []);
                }
            }
        }
        return $data;
    }

    /** Versionen-Vorschau (Admin\VersionsController, ?mark=1): Block-ID → 'new' | 'changed' – als data-vdiff am äußersten Element */
    public static array $vdiff = [];

    /**
     * Vorschau eines Blocks im Editor (Seitenstart und EditorController::preview): Erweiterungen lösen ihn auf (Extension::blocksResolve,
     * Zweck „preview“, Entwurf). Ein aufgelöster Block anderen Typs ist nicht direkt bearbeitbar (seine Felder gehören z. B. dem Original
     * eines gemeinsamen Bausteins) – data-edit-Attribute entfallen. null = unbekannter Typ.
     */
    public function previewBlock(array $b): ?string
    {
        $res = Extensions::resolveBlocks([$b], ['page' => app()->currentPage, 'draft' => true, 'purpose' => 'preview']);
        $show = (is_array($res[0] ?? null) && isset($res[0]['type'])) ? $res[0] + ['id' => $b['id'] ?? null] : $b;
        $block = $this->makeBlock($show) ?? $this->makeBlock($b);
        if (!$block) return null;
        $html = $this->renderBlock($block);
        if (($show['type'] ?? '') !== ($b['type'] ?? '')) $html = (string) preg_replace('~\sdata-edit(?:-mode|-label)?="[^"]*"~', '', $html);
        return $html;
    }

    public function renderBlock(Block $block): string
    {
        $html = $this->renderBlockHtml($block);
        // Editor: Links in die Verwaltung für Inhalte, die nicht auf der Seite gepflegt werden (Core\Blocks\AdminLinks)
        return app()->editing && $block->parent === null ? Blocks\AdminLinks::template($block) . $html : $html;
    }

    private function renderBlockHtml(Block $block): string
    {
        // Einstieg als Slider (Core\Blocks\HeroSlider): Folien um den Hero des Kits legen – null bei nur einer Folie (wie bisher)
        if (!empty($block->data['slider']) && Blocks\HeroSlider::active($block) && ($slider = Blocks\HeroSlider::render($this, $block)) !== null) return $slider;
        $inner = $this->renderInner($block);
        if ($inner === null) {
            return app()->editing ? '<p>Renderer für „' . e($block->type) . '“ fehlt.</p>' : '';
        }
        // Block ohne Ausgabe (z. B. leere Liste mit „ausblenden, wenn leer“): kein leerer Abschnitt mit Hintergrund
        if (trim($inner) === '' && !app()->editing) return '';
        // Video-Links: Buttons mit „Ohne Lightbox öffnen“ kennzeichnen (Core\VideoLinks; Einstellung aus = unverändert)
        if (!app()->editing) $inner = VideoLinks::optOut($inner, $block->data);
        if (app()->editing && $block->parent === null && $block->inRow() && $this->rowable($block)) {
            // Editor (Vorschau je Block): Block „neben dem vorigen“ schon als Zelle einer Reihe – Hintergrund/Abstände der Reihe
            // und „Karte ja/nein“ setzt editor.js (layoutRows) nach dem ersten Block der Reihe
            $this->rowCss = true;
            $cls = ['sec-row__cell', 'sec-row__cell--w12', 'sec--' . str_replace('_', '-', $block->type), 'sec', 'sec-row__cell--card', 'bg-' . $block->bg()];
            if ($block->variant()) $cls[] = 'v-' . $block->variant();
            $html = '<section id="' . e($block->domId()) . '" class="sec sec--row-preview bg-' . e($block->bg()) . '" data-row-bg="' . e($block->bg()) . '">'
                . '<div class="' . e(trim((string) ($this->def['rows']['wrap'] ?? 'wrap') . ' sec-row')) . '"><div class="' . e(implode(' ', $cls)) . '">' . $inner . '</div></div></section>';
            return EditorNotes::$show ? EditorNotes::decorate($html) : $html;
        }
        $html = !empty($block->def['raw']) ? $inner   // Block rendert seinen Abschnitt selbst
            : $this->render('partials/section', ['b' => $block, 'inner' => $inner]);
        // Abschnitts-Option „Glossar-Begriffe hier nicht markieren“: Kennzeichen am äußersten Element (Core\Glossary\Annotator)
        if (!empty($block->tunes['noGlossary']) && !app()->editing) {
            $html = (string) preg_replace('~^(\s*<[a-zA-Z][a-zA-Z0-9-]*)(?=[\s>/])~', '$1 data-glossary="off"', $html, 1);
        }
        // Detailseite im Bearbeiten-Modus: an das Bildfeld des Eintrags gebundenes Bild (Einstieg) → „Bild ändern …“ (Core\Data\EntryEdit)
        if (!app()->editing && app()->entryEdit && ($sm = \Core\Data\EntryEdit::sectionMedia($block)) !== '') {
            $html = (string) preg_replace('~^(\s*<[a-zA-Z][a-zA-Z0-9-]*)(?=[\s>/])~', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $sm), $html, 1);
        }
        if (isset(self::$vdiff[$block->id])) {
            $html = (string) preg_replace('~^(\s*<[a-zA-Z][a-zA-Z0-9-]*)(?=[\s>/])~', '$1 data-vdiff="' . e(self::$vdiff[$block->id]) . '"', $html, 1);
        }
        // Redaktion (Bearbeiten-Modus, Entwurfsansicht): Notizen als Hinweis „Notiz: …“ (Core\EditorNotes)
        return EditorNotes::$show ? EditorNotes::decorate($html) : $html;
    }

    /** Inhalt eines Blocks ohne Abschnitts-Hülle (Block-Vorlage des Kits, Kern-Block, Erweiterung, eigener Block); null = kein Renderer */
    public function renderInner(Block $block): ?string
    {
        $file = (string) $this->file('blocks/' . $block->type . '.php');
        if (!is_file($file) && !empty($block->def['core'])) {
            $file = ROOT . '/app/Blocks/' . $block->type . '.php';
        }
        if (!is_file($file) && !empty($block->def['dir'])) {
            $file = $block->def['dir'] . '/' . $block->type . '.php';   // Block einer Erweiterung
        }
        $custom = !empty($block->def['custom']);   // eigener Block: sichere Vorlagensprache statt PHP-Datei
        if (!$custom && !is_file($file)) {
            return null;
        }
        if ($block->tunes['height'] === 'screen' || $block->tunes['bgImage']) {
            $this->sectionCss = true;
        }
        // Bild anpassen je Einbindung (data._fx, Core\ImageFx): gilt für Bilder, die dieser Block selbst ausgibt
        ImageFx::enter($block->data);
        ImageFit::enter($block->data, $block->def['fields'] ?? []);   // Bild im Rahmen je Einbindung (data._fit je Feldpfad, Core\ImageFit)
        try {
            $html = $custom ? Blocks\Custom::render($block) : self::capture($file, ['b' => $block, 'd' => $block->data]);
            // Einstieg mit Quelle „Eintrag“ im Wissensbereich: Kapitelnummer als Plakette vor dem Titel (Core\Blocks\EntryHero::badge)
            return !empty($block->data['_kn_badge']) ? Blocks\EntryHero::badge($html, (string) $block->data['_kn_badge']) : $html;
        } finally {
            ImageFit::leave();
            ImageFx::leave();
        }
    }

    /** Öffentliche Adresse einer Theme-Schrift ohne Versions-Parameter (muss exakt der URL im CSS entsprechen) */
    public function fontUrl(string $path): string
    {
        return Kit::url($this->name, $path);
    }

    /**
     * <link rel="preload"> für die wichtigsten Schnitte (theme.php → 'fonts' → 'preload', Dateien des Kits) und für
     * Kit-Schriften mit 'preload' in design.fonts (vom Schriften-Manager installiert, Core\Design::preloads)
     */
    public function fontPreloads(): string
    {
        $h = Design::preloads();
        foreach ((array) ($this->def['fonts']['preload'] ?? []) as $f) {
            $h .= '<link rel="preload" href="' . e($this->fontUrl($f)) . '" as="font" type="font/woff2" crossorigin>' . "\n";
        }
        return $h;
    }

    /** TTF für den App-Icon-Generator (theme.php → 'fonts' → 'icon', relativ zum Theme-Ordner) */
    public function iconFont(): ?string
    {
        $f = (string) ($this->def['fonts']['icon'] ?? '');
        // 'fontsource:{id}:{stärke}' – TTF wird beim ersten Bedarf geladen (Core\Pdf::ttf), sonst Datei des Kits
        if (preg_match('~^fontsource:([a-z0-9-]+)(?::([1-9]00))?$~', $f, $m)) return Pdf::ttf($m[1], $m[2] ?? '700');
        return $f !== '' ? $this->file($f) : null;
    }

    public function asset(string $path): string
    {
        // Darstellungs-Varianten eines Kits (theme.php → 'asset_variant' => callable(string $pfad): string), z. B. eigener Satz
        // Stylesheets für „Klassisch“ – nur wenn die Ersatzdatei existiert
        if (is_callable($cb = $this->def['asset_variant'] ?? null) && ($alt = (string) $cb($path)) !== '' && $alt !== $path
            && $this->assetKit($alt) !== null) $path = $alt;
        $kit = $this->assetKit($path) ?? $this->name;   // Vererbung: Datei des nächsten Kits, das sie mitbringt
        $file = Kit::publicDir($kit) . '/' . ltrim($path, '/');
        $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : CMS_VERSION;
        return Kit::url($kit, $path) . '?v=' . $v;
    }

    /**
     * Eigene Stylesheets der Kits dieser Kette (theme.php → 'css' => ['css/brand.css', …], Pfade in public/assets/kits/{kit}/):
     * zusätzlich zum CSS des Eltern-Kits, ohne dessen css/site.css zu ersetzen. Jedes Kit der Kette steuert seine Liste bei
     * (Eltern zuerst, dann das Kind), fehlende Dateien fallen weg. Wie 'css' im Kit von REDAXO fluid.
     * @return list<string> Adressen mit Versions-Parameter
     */
    public function kitStylesheets(): array
    {
        $out = [];
        foreach ($this->kitCss as [$kit, $path]) {
            $file = Kit::publicDir($kit) . '/' . $path;
            if (is_file($file)) $out[] = Kit::url($kit, $path) . '?v=' . substr(md5((string) filemtime($file)), 0, 8);
        }
        return array_values(array_unique($out));
    }

    /** Angaben 'css' der Kits der Kette, auch ohne gebaute Datei (kit:check): list<[Kit, Pfad]> */
    public function kitStylesheetEntries(): array
    {
        return $this->kitCss;
    }

    /** Bringt das Kit (oder ein Eltern-Kit) die öffentliche Datei mit (public/assets/kits/{name}/…)? */
    public function hasAsset(string $path): bool
    {
        return $this->assetKit($path) !== null;
    }

    /** Name des nächsten Kits in der Kette mit dieser öffentlichen Datei */
    private function assetKit(string $path): ?string
    {
        foreach (array_keys($this->chain) as $k) {
            if (is_file(Kit::publicDir($k) . '/' . ltrim($path, '/'))) return $k;
        }
        return null;
    }

    /**
     * Das Fragment „video-embed“ meldet sich beim Rendern: die Seite zählt dann als „hat Video“ – die Video-Stile des Kits laden
     * (conditional_css mit 'video') auch ohne Block „Video“ (Felder, Inhaltsblöcke des Eintrags, Erweiterungen).
     */
    public function needEmbedCss(): void
    {
        $this->embedCss = true;
    }

    /** Gestaltet irgendein Stylesheet des Kits das Video-Fragment (.vembed)? Dann bleibt die Kern-Grundlage css/embed.css weg. */
    private function stylesEmbed(): bool
    {
        static $memo = [];
        if (!isset($memo[$this->name])) {
            $memo[$this->name] = false;
            foreach (array_merge(...array_map(fn($k) => glob(Kit::publicDir($k) . '/css/*.css') ?: [], array_keys($this->chain))) as $f) {
                if (basename($f) !== 'embed.css' && str_contains((string) file_get_contents($f), '.vembed')) { $memo[$this->name] = true; break; }
            }
        }
        return $memo[$this->name];
    }

    /**
     * Stylesheets, die für die übergebenen Blocktypen zusätzlich nötig sind (null = alle).
     * Pseudo-Typ „@rich“ in conditional_css: Datei lädt, sobald die Seite Rich-Text-Stile ausgibt (Überschriften, Zitat,
     * t-lead/t-small/t-note, Textfarben c-*, mark, sup/sub – Core\Sanitizer::styled(); Inhalt vorher rendern).
     */
    public function conditionalCss(?array $types): array
    {
        if ($types !== null) $types = $this->withUses($types);
        if ($types !== null && Sanitizer::styled()) $types[] = '@rich';
        // Stelle: Bewerbung (job_apply) ist ein Formular wie „Formular (Datentabelle)“ – gleiche Stile (Kern und Kit)
        if ($types !== null && array_intersect(['job_apply', 'entry_inquiry'], $types)) $types[] = 'data_form';   // auch „Anfrage zum Eintrag“
        // Live-Galerie nutzt das Markup der Bildergalerie (cms-gallery) – gleiche Stile (Kern und Kit)
        if ($types !== null && in_array('live_gallery', $types, true)) $types[] = 'gallery';
        // Highlights (Core\Data\Featured) nutzen die Karten der Datenliste – gleiche Stile (Kern und Kit), dazu css/highlights.css
        $highlights = $types === null || in_array('highlights', $types, true) || in_array('related', $types, true) || in_array('topic', $types, true);   // „Passend dazu“, „Zum Thema“ wie Highlights
        if ($types !== null && $highlights) $types[] = 'data_list';
        if ($types !== null && $this->embedCss) $types[] = 'video';
        $out = [];
        // Kern-Blöcke: Theme-Stylesheet css/data.css bevorzugt, sonst das neutrale aus dem Kern
        if ($types === null || array_intersect(['data_list', 'data_fields'], $types)) {
            $out[] = $this->hasAsset('css/data.css') ? $this->asset('css/data.css') : asset('css/data.css');
        }
        // Feld „Medien + Text“ in Datentabellen (Core\MediaText): eigene Stile, dazu die der Medien-Blöcke (Großansicht, Slider)
        $mediaText = ($types === null || array_intersect(['data_list', 'data_fields'], $types)) && \Core\Data\Tables::usesType('mediatext');
        // Medien-Blöcke (Galerie, Slider, Stapelkarten) und Abschnitte mit Vollbild/Hintergrundbild – ebenso überschreibbar
        if ($types === null || $mediaText || array_intersect(['gallery', 'slideshow', 'stack_cards'], $types)) {
            $out[] = $this->coreCss('media.css');
        }
        if ($mediaText) $out[] = $this->coreCss('mediatext.css');
        // Bildunterschriften (Core\Blocks\Caption): Blöcke mit einzeln stehendem Bild
        if ($types === null || array_intersect(['media_text', 'tabs', 'scrolly', 'hotspots'], $types)) $out[] = $this->coreCss('caption.css');
        if ($highlights) $out[] = $this->coreCss('highlights.css');
        // Kombifelder (Core\Combo: Ansprechperson, Fragen & Antworten, Adresse, Downloads) – Kit kann css/combo.css mitbringen
        if (($types === null || array_intersect(['data_list', 'data_fields'], $types)) && array_filter(\Core\Combo::TYPES, fn($c) => \Core\Data\Tables::usesType($c))) $out[] = $this->coreCss('combo.css');
        // Vor / Zurück auf Detailseiten (Kern-Block entry_nav) – Kit kann css/entry-nav.css mitbringen
        if ($types === null || in_array('entry_nav', $types, true)) $out[] = $this->coreCss('entry-nav.css');
        // Wissensbereich (Core\Data\Knowledge): Rahmen der Detailseite ('@knowledge') bzw. Suche/Filter/Kapitel der Datenliste ('@kfilter')
        // – nur über den Kit-Vertrag --kit-*; ein Kit kann css/knowledge.css bzw. css/list-filter.css mitbringen. Nicht beim Bearbeiten.
        if (($types !== null && in_array('@knowledge', $types, true)) || ($types === null && \Core\Data\Knowledge::$framed)) $out[] = $this->coreCss('knowledge.css');   // auch im Modus „Bearbeiten“
        // Merkmale meldet erst das Rendern – beim Bearbeiten ($types === null) kommen Blöcke nachträglich als Vorschau: immer laden
        if ($types === null || in_array('@kfilter', $types, true)) $out[] = $this->coreCss('list-filter.css');
        // Netzwerk: „In deiner Nähe“ (Core\Data\Nearby::form) und Herkunft (Core\Data\Network::originNote) – Kit kann css/nearby.css mitbringen
        if ($types === null || in_array('@nearby', $types, true)) $out[] = $this->coreCss('nearby.css');
        // Termin-Aktionen (Block event_actions; Fragment event-actions meldet sich auch aus „Datensatz-Felder“) – Kit kann css/event-actions.css mitbringen
        if ($types === null || in_array('event_actions', $types, true)) $out[] = $this->coreCss('event-actions.css');
        // Kalender-Blöcke (Monatsübersicht, Nächste Termine) – Theme kann css/calendar.css mitbringen
        if ($types === null || array_intersect(['calendar', 'upcoming'], $types)) {
            $out[] = $this->coreCss('calendar.css');
        }
        // Formular (Datentabelle) – Theme kann css/dataform.css mitbringen
        if ($types === null || in_array('data_form', $types, true)) {
            $out[] = $this->coreCss('dataform.css');
        }
        // Anfrage zum Eintrag: gesperrtes Feld „Anfrage zu“, Knopf (Core\Data\Inquiries) – Kit kann css/inquiry.css mitbringen
        if ($types === null || in_array('entry_inquiry', $types, true)) {
            $out[] = $this->coreCss('inquiry.css');
        }
        // Stellenangebote: Eckdaten + gesperrtes Feld „Stelle“ (Core\Data\Jobs) – Kit kann css/jobs.css mitbringen
        if ($types === null || array_intersect(['job_facts', 'job_apply'], $types)) {
            $out[] = $this->coreCss('jobs.css');
        }
        // Kennzahlen mit Skala – Variablen --dial-* aus dem Theme, oder eigene css/dials.css
        if (($types === null || in_array('dials', $types, true)) && !empty($this->blocks['dials']['core'])) {
            $out[] = $this->coreCss('dials.css');
        }
        // Interaktives Bild (Kern-Block hotspots; Feldtyp „Markierungen“ in Datenliste/Datensatz-Feldern) – Variablen --hs-* aus den
        // --kit-*-Farben, oder eigene css/hotspots.css des Kits
        if ($types === null || in_array(Hotspots::TYPE, $types, true)
            || (array_intersect(['data_list', 'data_fields'], $types) && \Core\Data\Tables::usesType(Hotspots::TYPE))) $out[] = $this->coreCss('hotspots.css');
        // Personen (Kern-Block people) – Kit kann css/people.css mitbringen
        // … auch in Inhaltsblöcken von Einträgen (entry_blocks, z. B. Ansprechpersonen je Gruppe)
        if ($types === null || array_intersect(['people', 'entry_blocks'], $types)) $out[] = $this->coreCss('people.css');
        // Unterseiten (Kern-Block subpages) – Variablen --sp-* aus dem Kit, oder eigene css/subpages.css
        if (($types === null || in_array('subpages', $types, true)) && isset($this->blocks['subpages'])) $out[] = $this->coreCss('subpages.css');
        // Partner & Logos – Variablen --partners-* aus dem Kit, oder eigene css/partners.css
        if (($types === null || in_array('partners', $types, true)) && !empty($this->blocks['partners']['core'])) {
            $out[] = $this->coreCss('partners.css');
        }
        // 404-Vorschläge (Seite „Nicht gefunden“, Core\NotFound) – auch mit eigenem Renderer des Kits (Kästen aus NotFound::boxes);
        // Variablen --nf-* oder eigene css/notfound.css
        if ($types === null || in_array('not_found', $types, true)) {
            $out[] = $this->coreCss('notfound.css');
        }
        // Neuere Absatz-Stile (Tipp, Achtung, Dachzeile, Zentriert) – neutrale Vorlage mit Null-Spezifität, Kit-Regeln gewinnen;
        // eigene css/rich-extra.css des Kits ersetzt sie
        if ($types === null || Sanitizer::extra()) {
            $out[] = $this->coreCss('rich-extra.css');
        }
        // Ausrichtung im formatierten Text (ta-center/-right/-justify, Editor-Profil „Ausrichtung“)
        if ($types === null || Sanitizer::aligned()) {
            $out[] = $this->coreCss('rich-align.css');
        }
        if ($types === null || $this->sectionCss) {
            $out[] = $this->coreCss('sections.css');
        }
        // Sortierbare Tabellen (Datenliste → „Spalten sortierbar“, Merkmal '@tablesort'; nicht im Editor) – eigene css/table-sort.css des Kits ersetzt sie
        if ($types !== null && in_array('@tablesort', $types, true)) $out[] = $this->coreCss('table-sort.css');
        // Tabellen im formatierten Text (Core\RichText::tables, Merkmal '@richtable') – eigene css/rich-table.css des Kits ersetzt sie
        if ($types === null || in_array('@richtable', $types, true)) $out[] = $this->coreCss('rich-table.css');
        // Bilder/Videos im formatierten Text (Core\RichText::media, Merkmal '@richmedia')
        if ($types === null || in_array('@richmedia', $types, true)) $out[] = $this->coreCss('rich-media.css');
        // Einstieg als Slider (Merkmal '@heroslider', Core\Blocks\HeroSlider) – eigene css/hero-slider.css des Kits ersetzt sie
        if ($types !== null && in_array('@heroslider', $types, true)) $out[] = $this->coreCss('hero-slider.css');
        // Video (Zwei-Klick-Lösung): neutrale Grundlage nur für Kits ohne eigene Stile für .vembed – eigene css/embed.css ersetzt sie
        if (($types === null || in_array('video', $types, true)) && ($this->hasAsset('css/embed.css') || !$this->stylesEmbed())) {
            $out[] = $this->coreCss('embed.css');
        }
        // Blöcke nebeneinander (Tune „row“) – Variablen --row-gap, --row-stack, --row-align, --row-card-pad, --row-card-radius
        // oder eigene css/rows.css des Kits
        if (($types === null && ($this->def['rows'] ?? true) !== false) || $this->rowCss) {
            $out[] = $this->coreCss('rows.css');
        }
        // Layout (Spalten, Core\Layout) – Variablen --lay-gap*, --lay-stack, --lay-stack-tablet, --lay-item-gap, --lay-card-* oder css/layout.css des Kits
        if (($types === null && isset($this->blocks[Layout::TYPE])) || ($types !== null && in_array(Layout::TYPE, $types, true))) {
            $out[] = $this->coreCss('layout.css');
        }
        // Glossar (Block „Glossar“; Hinweise im Text bindet Core\Glossary\Glossary::page ein) – Kern + optional css/glossary.css des Kits
        if (($types === null || in_array('glossary', $types, true)) && Features::on('glossary', false)) {
            array_push($out, ...Glossary\Glossary::stylesheets(true));
        }
        foreach ($this->def['conditional_css'] ?? [] as $file => $needs) {
            if (str_ends_with($file, '.css') && ($types === null || array_intersect($needs, $types))) {
                $out[] = $this->asset($file);
            }
        }
        // Eigene Blöcke: statische CSS-Datei je Block (Medienordner), Lightbox braucht die Kern-Styles media.css
        $cb = Blocks\Custom::assets($types);
        if ($cb['media']) $out[] = $this->coreCss('media.css');
        return array_values(array_unique(array_merge($out, $cb['css'])));
    }

    /**
     * Blocktypen um das ergänzen, was eine Variante zusätzlich nutzt: theme.php → blocks → {typ} → 'uses' => ['variante' => ['dials', …]]
     * (z. B. Einstieg „Kennzahlen“ → Stylesheet der Kern-Kennzahlen). Erwartet Einträge „typ:variante“ in $types.
     */
    private function withUses(array $types): array
    {
        $types = [...$types, ...array_keys($this->marks)];
        foreach ($types as $t) {
            if (!is_string($t) || !str_contains($t, ':')) continue;
            [$type, $variant] = explode(':', $t, 2);
            foreach ((array) ($this->blocks[$type]['uses'][$variant] ?? []) as $u) $types[] = (string) $u;
        }
        return array_values(array_unique($types));
    }

    /** Adresse eines Kern-Stylesheets, das ein Skript nachlädt (z. B. Core\VideoLinks) – das Kit kann es mit css/{datei} ersetzen */
    public function coreStylesheet(string $file): string
    {
        return $this->coreCss($file);
    }

    /** Kern-Stylesheet – oder die gleichnamige Datei des Kits (public/assets/kits/{name}/css/…), falls vorhanden */
    public function coreCss(string $file): string
    {
        return $this->hasAsset('css/' . $file) ? $this->asset('css/' . $file) : asset('css/' . $file);
    }

    /** Skripte, die nur für bestimmte Blocktypen geladen werden */
    public function conditionalJs(array $types): array
    {
        $types = $this->withUses($types);
        $out = [];
        // Kern-Skript für sortierbare Tabellen (Datenliste → „Spalten sortierbar“; Komponente von NativeCSS, resources/js/table-sort.js)
        // – für jedes Kit, nur mit Merkmal '@tablesort'
        if (in_array('@tablesort', $types, true)) $out[] = asset('js/table-sort.js');
        // Wissensbereich: Kapitelmenü als Schublade (Telefon, Modus „Fokus“), mitlaufende Abschnitte – Kern-Skript für jedes Kit
        if (in_array('@knowledge', $types, true)) $out[] = asset('js/knowledge.js');
        // Einstieg als Slider: Wechsel, Steuerung, Wischen (Kern-Skript für jedes Kit, nur mit Merkmal '@heroslider')
        if (in_array('@heroslider', $types, true)) $out[] = asset('js/hero-slider.js');
        foreach ($this->def['conditional_css'] ?? [] as $file => $needs) {
            if (str_ends_with($file, '.js') && array_intersect($needs, $types)) {
                $out[] = $this->asset($file);
            }
        }
        return $out;
    }

    /**
     * Skripte, die auch im Seiten-Editor laufen dürfen (theme.php → 'editor_js' => ['js/b-loop.js', …]). Sonst lädt der Editor
     * bewusst keine Kit-Skripte (sie könnten Klicks und Eingaben abfangen). Gedacht für Videos, Animationen u. Ä., die Blöcke
     * auch nach dem Neuzeichnen einrichten (Ereignis cms:block-preview).
     */
    public function editorJs(): array
    {
        $out = [];
        foreach ((array) ($this->def['editor_js'] ?? []) as $file) {
            if (is_string($file) && str_ends_with($file, '.js') && !str_contains($file, '..')) $out[] = $this->asset($file);
        }
        return $out;
    }

    /** Navigation aus Blöcken der Startseite mit Tune „showInNav“ */
    public function navigation(): array
    {
        // Landing-Domain (Core\Landings): Abschnitte der Einstiegsseite statt der Startseite
        $home = Landings::current()?->root() ?? Pages::home();
        if (!$home) {
            return [];
        }
        $current = app()->currentPage;
        $onHome = $current && (int) $current['id'] === (int) $home['id'];
        $items = [];
        foreach (Pages::blocks($home, app()->editing || (app()->auth->check() && $onHome)) as $b) {
            $t = $b['tunes']['section'] ?? [];
            if (!empty($t['showInNav']) && !empty($t['anchor']) && ($t['visible'] ?? true)) {
                $items[] = [
                    'id' => $t['anchor'],
                    'href' => ($onHome ? '' : url('/')) . '#' . $t['anchor'],
                    'label' => $t['navLabel'] ?: strip_tags((string) ($b['data']['title_strong'] ?? $t['anchor'])),
                ];
            }
        }
        return $items;
    }

    /** Editor-Konfiguration (für Editor.js-Tools) */
    /** Optionen (Wert → Beschriftung) eines Auswahlfelds für das Ziehen im Editor */
    private function dragOptions(array $def, string $field): array
    {
        foreach ((array) ($def['fields'] ?? []) as $f) if (($f['name'] ?? '') === $field) return (array) ($f['options'] ?? []);
        return [];
    }

    /**
     * Füllung (Innenabstand) der sichtbaren Kästen eines Abschnitts in Stufen – Klasse fill-{wert} am Abschnitt (normal = ohne).
     * Kits setzen damit ihre Kasten-Innenabstände (fluid: --f-pad), der Kern die Karte im Wissensbereich (--kn-fill). Der Editor
     * zeigt den Greifer nur, wo sich sichtbar etwas ändert.
     * @return array<string, string>
     */
    public function fills(): array
    {
        return ['compact' => __('Kompakt'), 'normal' => __('Normal'), 'large' => __('Großzügig'), 'xl' => __('Sehr groß')];
    }

    /**
     * Inhaltsbreite eines Abschnitts in Stufen (Klassen sw-narrow, sw-wide, sw-full am Abschnitt; normal = ohne Klasse) – nur, wenn
     * das Kit sie anbietet (theme.php → 'section_width' => true und CSS für .sw-* > .wrap). Leer = keine Breiten-Greifer.
     * @return array<string, string>
     */
    public function sectionWidths(): array
    {
        return empty($this->def['section_width']) ? [] : ['narrow' => __('Schmal'), 'normal' => __('Normal'), 'wide' => __('Breit'), 'full' => __('Volle Breite')];
    }

    /**
     * Abstände eines Abschnitts (oben/unten) – Stufen statt Pixel, damit es im Design bleibt. „Groß“ bzw. „Sehr groß“ nur, wenn das
     * Kit sie anbietet (theme.php → 'space_large' => true, Klassen pt-large/pb-large; 'space_xl' => true, Klassen pt-xl/pb-xl).
     */
    public function spacing(): array
    {
        return ['none' => __('Kein'), 'small' => __('Klein'), 'normal' => __('Normal')] + (!empty($this->def['space_large']) ? ['large' => __('Groß')] : [])
            + (!empty($this->def['space_large']) && !empty($this->def['space_xl']) ? ['xl' => __('Sehr groß')] : []);
    }

    /**
     * Wie oft jeder Blocktyp auf dieser Website vorkommt (veröffentlichte Fassung, sonst Entwurf; auch in Spalten des Layouts) –
     * für „Häufig verwendet“ in der Blockauswahl. [typ => Anzahl], absteigend.
     */
    public static function blockUsage(): array
    {
        $count = [];
        $walk = function (array $blocks) use (&$walk, &$count): void {
            foreach ($blocks as $b) {
                if (!is_array($b) || !is_string($b['type'] ?? null)) continue;
                $count[$b['type']] = ($count[$b['type']] ?? 0) + 1;
                foreach ((array) ($b['data']['columns'] ?? []) as $col) if (is_array($col)) $walk((array) ($col['blocks'] ?? []));
            }
        };
        try {
            foreach (app()->db->fetchAll("SELECT COALESCE(NULLIF(content_published, ''), content_draft) AS c FROM pages") as $r) {
                $j = json_decode((string) $r['c'], true);
                if (is_array($j)) $walk((array) ($j['blocks'] ?? $j));
            }
        } catch (\Throwable) {
        }
        arsort($count);
        return $count;
    }

    /** Konfiguration des Editors; $page = bearbeitete Seite (Blockauswahl nach Kontext, Core\Blocks\Picker::fits) */
    public function editorConfig(?array $page = null): array
    {
        $blocks = [];
        $context = $page !== null ? Blocks\Picker::context($page) : null;
        $previews = Blocks\Picker::previews($this, $this->blocks);   // Blockauswahl: Vorschaugrafiken (optional, Core\Blocks\Picker)
        // Rollenrechte an Blöcken (Core\BlockGuard): erlaubte Blöcke, Stufe der Gestaltung – ohne Anmeldung (Vorschau, Tests) wie bisher
        $role = isset(app()->auth) && app()->auth->user() ? app()->auth->role() : null;
        $level = $role ? BlockGuard::level($role) : 'full';
        foreach ($this->blocks as $type => $b) {
            // Formular einer Datentabelle im Block (Knopf „Felder bearbeiten“, resources/js/_form_fields.js): 'formfields' => Feldname,
            // sonst das erste Tabellen-Feld, das Formular-Tabellen anbietet ('type' => 'datatable', 'inbox' => true – z. B. data_form, contact)
            $ff = $b['formfields'] ?? null;
            if ($ff === null) {
                foreach ($b['fields'] as $f) {
                    if (($f['type'] ?? '') === 'datatable' && !empty($f['inbox']) && !empty($f['name'])) { $ff = (string) $f['name']; break; }
                }
            }
            $blocks[$type] = [
                'label' => $b['label'], 'icon' => $b['icon'] ?? '▦', 'ico' => Icons::resolve((string) ($b['icon'] ?? '▦')), 'group' => $b['group'] ?? 'Inhalt',
                'fields' => $b['fields'], 'variants' => $b['variants'] ?? null,
                'central' => $b['central'] ?? null, 'background' => $b['background'] ?? 'white',
                'help' => $b['help'] ?? null,
                'description' => Blocks\Picker::description($b), 'preview' => $previews[$type] ?? null,   // Blockauswahl (beides optional)
                'insertable' => ($role ? Permissions::allowsBlock($role, $type) : Features::allowsBlock($type)) && ($b['insertable'] ?? true)   // zurückgezogene eigene Blöcke: nicht einfügbar
                    && ($context === null || Blocks\Picker::fits($b, $context)),             // z. B. „Datensatz-Felder“ nur in Detailseiten-Vorlagen
                // Typ nicht unter den „Erlaubten Blöcken“ der Rolle: bestehende Blöcke sichtbar, verschiebbar, aber nicht änderbar/löschbar
                'guarded' => $role !== null && BlockGuard::protection($role, ['type' => $type]) === 'type',
                'listed' => ($b['listed'] ?? true) !== false,   // false: nicht in der Blockauswahl, nur über Vorlagen (Extension::blockPresets)
                'formfields' => $ff ?: null,
                'raw' => !empty($b['raw']),   // eigene Abschnitts-Hülle → nicht „neben den vorigen Block“
                'nestable' => $this->nestableVariants($type),   // in einer Spalte des Layouts erlaubt (true | Varianten | false)
                // Mit der Maus ziehen (editor.js decorateDrags): Auswahlfeld + Zielelement + Klasse je Wert – theme.php → blocks → {typ} → 'drags'
                'drags' => array_values(array_filter(array_map(fn($g) => is_array($g) && isset($g['field'], $g['target'], $g['class']) ? $g + ['options' => $this->dragOptions($b, (string) $g['field'])] : null, (array) ($b['drags'] ?? [])))),
            ];
        }
        // rows: nur noch Darstellung alter Reihen (Tune row) – die Option ist im Editor abgeschafft (Block „Layout“)
        return ['blocks' => $blocks, 'usage' => self::blockUsage(), 'backgrounds' => $this->backgrounds(), 'rows' => ($this->def['rows'] ?? true) !== false, 'spacing' => $this->spacing(), 'widths' => $this->sectionWidths(), 'fills' => $this->fills(),
            // Vorlagen der Erweiterungen (Extension::blockPresets) – vorbelegte Blöcke in der Blockauswahl
            'presets' => Extensions::blockPresets(array_keys(array_filter($blocks, fn($b) => !empty($b['insertable'])))),
            'layout' => isset($this->blocks[Layout::TYPE]) ? ['presets' => Layout::PRESETS] : null,
            'glossary' => Features::on('glossary', false),   // Abschnitts-Option „Glossar-Begriffe hier nicht markieren“
            // Gestaltung (Core\BlockGuard): full = auch sperren/entsperren und gesperrte Blöcke ändern; basic = Variante + Abschnitts-Optionen;
            // none = nur Inhalte. designTunes: Abschnitts-Optionen, die als Gestaltung gelten (im Editor ausgegraut)
            'design' => $level, 'designTunes' => BlockGuard::DESIGN_TUNES,
            // Abschnitts-Option „Einblend-Effekt“ – nur wenn das Kit Effekte anbietet (theme.php → 'reveal')
            'reveal' => array_map(fn($o) => $o['label'], $this->revealOptions()) ?: null];
    }
}
