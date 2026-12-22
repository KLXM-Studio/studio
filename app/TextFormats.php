<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * Textformate des Rich-Texts aus dem Kit – EINE Quelle für die Formatierungsleiste (resources/js/_rte.js, über RichText::clientScript)
 * und die Ausgabe (Core\Sanitizer: erlaubte Klassen je Element). Editor und Sanitizer können so nicht auseinanderlaufen; Klassen
 * eines anderen Kits fallen bei der Ausgabe weg, der Text bleibt.
 *
 * theme.php → 'text' (optional, je Gruppe; Kind-Kits erben je Gruppe per array_replace, false entfernt ein geerbtes Format):
 *   'text' => [
 *     'paragraphs' => ['t-lead' => 'Hervorgehoben', 't-quote' => ['label' => 'Großes Zitat', 'hint' => 'Eingerückt, kursiv']],
 *     'headings'   => ['h-display' => 'Groß (Blickfang)'],          // für jede Überschrift (H2–H4), die Ebene bleibt
 *     'colors'     => ['c-accent' => 'Akzentfarbe', 'c-secondary' => 'Zweite Markenfarbe', 'c-muted' => false],
 *     'lists'      => ['check' => ['label' => 'Häkchen-Liste', 'list' => 'ul'], 'steps' => ['label' => 'Schritte', 'list' => 'ol']],
 *     'links'      => ['btn btn--primary' => 'Button', 'btn btn--secondary' => 'Zweiter Button'],
 *     'inline'     => ['tx-brand' => ['label' => 'Markenname', 'group' => 'Auszeichnung', 'swatch' => 'var(--b-a)']],   // <span class="…">
 *     'design'     => ['font_head' => 'Wie Überschriften', 'font_mono'],   // Schriften des Style-Editors als Textauszeichnung (Gruppe „Schrift“, Klasse ff-head …; ohne Namen die Bezeichnung des Tokens)
 *     'css'        => 'css/text-formats.css',       // Kit-CSS der Formate – die Verwaltung zeigt Formate damit wie auf der Website
 *   ]
 * Textauszeichnungen (inline): Formate derselben Gruppe ('group') ersetzen sich gegenseitig (eine Schrift, eine Hervorhebung je Text),
 * verschiedene Gruppen lassen sich kombinieren. 'swatch' = Farbkreis im Menü (#hex, rgb()/hsl(), var(--x)). Schriften aus 'design'
 * zeigen auf die Variable des Tokens – ändert sich das Design, ändert sich der Text mit; gespeichert wird nur die Klasse.
 * Das Kit gestaltet die Klassen selbst (z. B. .ff-head{font-family:var(--f-font-head)} in der Datei aus 'css', geladen mit '@rich').
 * Ohne Angabe gelten die Formate des Kerns (BASE, wie bisher: t-*, c-*, Häkchen-Liste). Nur Klassen, die das Kit-CSS gestaltet.
 */
final class TextFormats
{
    public const GROUPS = ['paragraphs', 'headings', 'colors', 'lists', 'links', 'inline'];
    /** Farbkreis: #hex, rgb()/hsl() mit Zahlen, var(--name) – nie beliebiges CSS */
    private const SWATCH = '~^(#[0-9a-f]{3,8}|(?:rgb|hsl)a?\([0-9.,%\s/]+\)|var\(--[a-z0-9_-]{1,40}\))$~i';

    /** Klassenname(n): einzelne Klasse; bei Links auch mehrere durch Leerzeichen („btn btn--primary“) */
    private const CLS = '~^[a-z][a-z0-9_-]{0,40}(?: [a-z][a-z0-9_-]{0,40}){0,3}$~';

    private static ?array $memo = null;
    /** Für den Selbsttest: andere Kit-Angabe 'text' statt der des aktiven Kits (null = Kit) */
    private static ?array $override = null;
    private static string $memoKey = '';

    /** Formate des Kerns (Stand vor den Kit-Formaten – bestehende Inhalte bleiben gültig) */
    public static function base(): array
    {
        return [
            'paragraphs' => [
                't-lead' => ['label' => 'Hervorgehoben', 'short' => 'Hervorgeh.', 'hint' => 'Größerer Text, keine Überschrift'],
                't-small' => ['label' => 'Klein', 'hint' => 'Kleingedrucktes, Anmerkungen'],
                't-note' => ['label' => 'Hinweis-Box', 'short' => 'Hinweis', 'hint' => 'Abgesetzter Kasten'],
                't-tip' => ['label' => 'Tipp-Box', 'short' => 'Tipp', 'hint' => 'Grüner Kasten für Tipps'],
                't-warn' => ['label' => 'Achtung-Box', 'short' => 'Achtung', 'hint' => 'Kasten für Warnungen'],
                't-kicker' => ['label' => 'Dachzeile', 'hint' => 'Kleine Zeile über einer Überschrift'],
                't-center' => ['label' => 'Zentriert', 'hint' => 'Mittig gesetzter Absatz'],
            ],
            'headings' => [],
            'colors' => array_combine(array_map(fn($c) => 'c-' . $c, Sanitizer::COLORS), array_map(fn($c) => ['label' => RichText::labels()[$c] ?? $c], Sanitizer::COLORS)),
            'lists' => ['check' => ['label' => 'Häkchen-Liste', 'list' => 'ul']],
            'links' => [],
        ];
    }

    /**
     * Aktive Formate des Kits: [gruppe => [klasse => ['label', 'short', 'hint', 'list']]] – normalisiert, ungültige Einträge entfallen.
     * @return array<string, array<string, array{label: string, short: string, hint: string, list: string, group?: string, swatch?: string, token?: string, var?: string}>>
     */
    public static function active(?array $def = null): array
    {
        $def ??= self::$override ?? (array) (app()->theme->def['text'] ?? []);
        $key = md5(serialize($def));
        if (self::$memo !== null && self::$memoKey === $key) return self::$memo;
        self::$memoKey = $key;
        return self::$memo = self::merge(self::base(), self::withDesign($def));
    }

    /**
     * 'design' => [Token-Namen]: Schriften des Style-Editors als Textauszeichnungen (Gruppe „Schrift“), Klasse ff-{name ohne font_}.
     * Eigene Angaben unter 'inline' gehen vor (gleiche Klasse überschreibt, false entfernt).
     */
    private static function withDesign(array $def): array
    {
        // Liste ['font_head'] oder mit eigener Bezeichnung ['font_head' => 'Wie Überschriften']
        $names = [];
        foreach ((array) ($def['design'] ?? []) as $k => $v) {
            if (is_int($k) && is_string($v)) $names[$v] = '';
            elseif (is_string($k)) $names[$k] = is_string($v) ? $v : '';
        }
        if (!$names) return $def;
        $tokens = Design::tokens();
        $auto = [];
        foreach ($names as $n => $label) {
            $t = $tokens[$n] ?? null;
            if (!$t || ($t['type'] ?? '') !== 'font' || empty($t['var'])) continue;
            $auto[self::designClass($n)] = ['label' => $label !== '' ? $label : (string) ($t['label'] ?? $n), 'group' => 'Schrift', 'token' => $n, 'var' => (string) $t['var']];
        }
        $def['inline'] = array_replace($auto, (array) ($def['inline'] ?? []));
        return $def;
    }

    /** Klasse einer Design-Schrift: font_head → ff-head */
    public static function designClass(string $token): string
    {
        return 'ff-' . trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower((string) preg_replace('~^font_?~', '', $token))), '-');
    }

    /** Formate zusammenführen (Kern bzw. Eltern-Kit + Kit), je Gruppe; false entfernt */
    public static function merge(array $base, array $over): array
    {
        $out = [];
        foreach (self::GROUPS as $g) {
            $items = array_replace((array) ($base[$g] ?? []), (array) ($over[$g] ?? []));
            $norm = [];
            foreach ($items as $cls => $v) {
                $cls = trim((string) $cls);
                if ($v === false || $v === null || !preg_match(self::CLS, $cls)) continue;
                if ($g !== 'links' && str_contains($cls, ' ')) continue;   // nur Links dürfen mehrere Klassen tragen
                $v = is_array($v) ? $v : ['label' => (string) $v];
                $label = trim((string) ($v['label'] ?? $cls)) ?: $cls;
                $list = in_array($v['list'] ?? '', ['ul', 'ol', 'both'], true) ? (string) $v['list'] : 'ul';
                $norm[$cls] = ['label' => $label, 'short' => trim((string) ($v['short'] ?? '')) ?: $label, 'hint' => trim((string) ($v['hint'] ?? '')), 'list' => $list];
                if ($g === 'inline') {
                    $sw = trim((string) ($v['swatch'] ?? ''));
                    $norm[$cls] += ['group' => mb_substr(trim((string) ($v['group'] ?? '')), 0, 40), 'swatch' => preg_match(self::SWATCH, $sw) ? $sw : '',
                        'token' => (string) ($v['token'] ?? ''), 'var' => preg_match('~^--[a-z0-9_-]{1,40}$~i', (string) ($v['var'] ?? '')) ? (string) $v['var'] : ''];
                }
            }
            $out[$g] = $norm;
        }
        return $out;
    }

    /**
     * Erlaubte Klassen je Element für den Sanitizer (Links: ganze Klassenkombination).
     * @return list<string>
     */
    public static function allowed(string $tag): array
    {
        $f = self::active();
        return match ($tag) {
            'p' => array_keys($f['paragraphs']),
            'h2', 'h3', 'h4' => array_keys($f['headings']),
            'span' => [...array_keys($f['colors']), ...array_keys($f['inline'])],
            'ul' => array_keys(array_filter($f['lists'], fn($l) => $l['list'] !== 'ol')),
            'ol' => array_keys(array_filter($f['lists'], fn($l) => $l['list'] !== 'ul')),
            'a' => array_keys($f['links']),
            default => [],
        };
    }

    /** Konfiguration für die Formatierungsleiste: je Gruppe [[klasse, Name, Kurzname, Erläuterung(, Liste)], …] – Texte übersetzt */
    public static function editorConfig(): array
    {
        $out = [];
        $base = self::base();
        foreach (self::active() as $g => $items) {
            $out[$g] = [];
            foreach ($items as $cls => $v) {
                $row = [$cls, __($v['label']), __($v['short']), $v['hint'] !== '' ? __($v['hint']) : ''];
                if ($g === 'lists') $row[] = $v['list'];
                // Textauszeichnung: Gruppe (Überschrift im Menü, ersetzen sich), Farbkreis, Schrift für die Vorschau (Variable bzw. Schriftstapel)
                if ($g === 'inline') array_push($row, ($v['group'] ?? '') !== '' ? __((string) $v['group']) : '', $v['swatch'] ?? '', $v['var'] ?? '', ($v['token'] ?? '') !== '' ? self::fontStack((string) $v['token']) : '');
                // Absatzstile: Herkunft für die Gliederung im Menü (Kern-Kästen, Kern-Text, Kit)
                if ($g === 'paragraphs') $row[] = !isset($base['paragraphs'][$cls]) ? 'kit' : (in_array($cls, ['t-note', 't-tip', 't-warn'], true) ? 'box' : 'text');
                $out[$g][] = $row;
            }
        }
        return $out;
    }

    /** Schriftstapel des Design-Tokens (gewählter Wert) – Vorschau in der Verwaltung, wo die Variablen des Kits fehlen */
    private static function fontStack(string $token): string
    {
        $v = Design::values()[$token] ?? (Design::tokens()[$token]['default'] ?? null);
        return is_string($v) ? (string) (Design::fonts()[$v]['stack'] ?? '') : '';
    }

    /** Kit-CSS der Formate ('text' => ['css' => …]) als Adresse – null ohne Angabe */
    public static function cssUrl(): ?string
    {
        $f = (string) ((app()->theme->def['text'] ?? [])['css'] ?? '');
        if ($f === '' || !preg_match('~^[a-z0-9/_.-]+\.css$~i', $f) || str_contains($f, '..')) return null;
        return app()->theme->asset($f);
    }

    /** Variablen des Designs (helle Werte, :root aus Core\Design::css) – damit das Kit-CSS der Formate auch in der Verwaltung greift */
    public static function designVars(): array
    {
        if (!preg_match('~^:root\{([^}]*)\}~', Design::css(), $m)) return [];
        $out = [];
        foreach (explode(';', $m[1]) as $decl) {
            [$k, $v] = array_pad(explode(':', $decl, 2), 2, '');
            if (preg_match('~^--[a-z0-9_-]{1,60}$~i', trim($k)) && trim($v) !== '') $out[trim($k)] = trim($v);
        }
        return $out;
    }

    /** Für Tests: Zwischenspeicher leeren */
    public static function flush(): void
    {
        self::$memo = null;
        self::$memoKey = '';
    }

    /** Für den Selbsttest: Angabe 'text' eines Kits vorgeben (null = wieder das aktive Kit) */
    public static function useDefinition(?array $text): void
    {
        self::$override = $text;
        self::flush();
    }
}
