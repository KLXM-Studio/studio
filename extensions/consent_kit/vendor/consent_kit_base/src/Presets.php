<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit (MIT, © KLXM Crossmedia GmbH): PresetRepository, PresetIo
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Vorlagen (Format: presets/FORMAT.md – kompatibel mit dem REDAXO-AddOn consent_kit, Export/Import in beide Richtungen).
 *
 *  - Mitgeliefert: extensions/consent_kit/presets/*.json (38 Dienste, DE/EN, geprüft gegen die Anbieter-Dokumentation).
 *  - CSP-Hosts je Vorlage: presets/_csp.json (Ergänzung von KLXM Studio; Feld „csp“ in eigenen Vorlagen überschreibt).
 *  - Eigene Vorlagen je Website: storage/…/consent/presets/*.json – überschreiben mitgelieferte mit gleichem Schlüssel.
 */
final class Presets
{
    private const REQUIRED = ['key', 'name', 'group'];
    private static ?array $all = null;

    public static function ownDir(): string
    {
        return Ports::context()->presetsDir();
    }

    /** @return array<string, array> key => Vorlage (mit 'origin' = bundled|own) */
    public static function all(): array
    {
        if (self::$all !== null) return self::$all;
        $out = [];
        $csp = self::read(dirname(__DIR__) . '/presets/_csp.json');
        foreach (glob(dirname(__DIR__) . '/presets/*.json') ?: [] as $f) {
            if (str_starts_with(basename($f), '_')) continue;
            foreach ((array) (self::read($f)['services'] ?? []) as $p) {
                if (is_array($p) && isset($p['key'])) $out[(string) $p['key']] = $p + ['origin' => 'bundled', 'csp' => $csp[(string) $p['key']] ?? []];
            }
        }
        foreach (glob(self::ownDir() . '/*.json') ?: [] as $f) {
            foreach ((array) (self::read($f)['services'] ?? []) as $p) {
                if (is_array($p) && isset($p['key'])) $out[(string) $p['key']] = $p + ['origin' => 'own', 'file' => basename($f), 'csp' => $csp[(string) $p['key']] ?? []];
            }
        }
        return self::$all = $out;
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    private static function read(string $file): array
    {
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($d) ? $d : [];
    }

    /**
     * Läuft die Vorlage nur über Einbettungen mit Platzhalter (Einwilligung am Inhalt)? Ausdrücklich per „embed_only“ in der
     * Vorlage, sonst abgeleitet: Gruppe „Externe Medien“ mit Domains eingebetteter Inhalte, ohne Consent Mode, ohne
     * Conversion-Ereignisse und ohne Code vor der Einwilligung (js_default). Ob ein Dienst wirklich so ausgeliefert wird,
     * prüft Consent::embedOnlyIssues() am fertigen Dienst (u. a. Code nur vom Anbieter der Einbettung).
     */
    public static function embedOnly(array $p): bool
    {
        if (array_key_exists('embed_only', $p)) return (bool) $p['embed_only'];
        return ($p['group'] ?? '') === 'media' && !empty($p['embed_hosts']) && empty($p['gcm_signals']) && empty($p['events'])
            && trim((string) ($p['js_default'] ?? '')) === '';
    }

    /** Preset → data for Store::saveService() (inactive, no ids) */
    public static function toService(string $key): ?array
    {
        $p = self::get($key);
        return $p ? self::serviceFrom($p) : null;
    }

    /** Preset data (format of presets/FORMAT.md, e.g. from an import) → data for Store::saveService() (inactive, no ids) */
    public static function serviceFrom(array $p): array
    {
        return [
            'skey' => (string) ($p['key'] ?? ''), 'grp' => isset(Schema::GROUPS[$p['group'] ?? '']) ? $p['group'] : 'statistics',
            'name' => (string) ($p['name'] ?? ''), 'provider' => (string) ($p['provider'] ?? ''), 'privacy_url' => (string) ($p['privacy_url'] ?? ''),
            'third_country' => (string) ($p['third_country'] ?? ''),
            'description' => (array) ($p['description'] ?? []), 'params' => [], 'param_defs' => array_values((array) ($p['params'] ?? [])),
            'html_head' => (string) ($p['html_head'] ?? ''), 'html_body' => (string) ($p['html_body'] ?? ''),
            'js_default' => (string) ($p['js_default'] ?? ''), 'js_accept' => (string) ($p['js_accept'] ?? ''), 'js_revoke' => (string) ($p['js_revoke'] ?? ''),
            'gcm' => array_values(array_intersect((array) ($p['gcm_signals'] ?? []), Schema::GCM_SIGNALS)),
            'embed_hosts' => array_values((array) ($p['embed_hosts'] ?? [])), 'embed_only' => self::embedOnly($p),
            'csp' => self::cspOf($p),
            'items' => self::items((array) ($p['items'] ?? [])),
            'events' => [], 'variants' => [], 'hosts' => [], 'preset' => (string) ($p['key'] ?? ''),
            'sources' => array_values((array) ($p['sources'] ?? [])), 'verified' => (string) ($p['verified'] ?? ''),
            'note' => (array) ($p['note'] ?? []), 'active' => false,
        ];
    }

    private static function cspOf(array $p): array
    {
        $c = (array) ($p['csp'] ?? []);
        $out = [];
        foreach (['script', 'connect', 'img', 'frame'] as $k) $out[$k] = array_values(array_filter(array_map('strval', (array) ($c[$k] ?? []))));
        return $out;
    }

    /** Einträge „Cookies & Speicher“ vereinheitlichen: duration {value, unit} → value/unit */
    public static function items(array $raw): array
    {
        $out = [];
        foreach ($raw as $i) {
            if (!is_array($i) || trim((string) ($i['name'] ?? '')) === '') continue;
            $d = (array) ($i['duration'] ?? []);
            $out[] = [
                'type' => isset(Schema::ITEM_TYPES[$i['type'] ?? '']) ? $i['type'] : 'cookie',
                'name' => trim((string) $i['name']),
                'host' => trim((string) ($i['host'] ?? '')),
                'value' => (int) ($d['value'] ?? $i['value'] ?? 0),
                'unit' => isset(Schema::UNITS[$d['unit'] ?? $i['unit'] ?? '']) ? ($d['unit'] ?? $i['unit']) : 'session',
                // purpose in all languages; purpose_de/purpose_en stay for older data
                'purpose' => self::langMap($i['purpose'] ?? ['de' => $i['purpose_de'] ?? '', 'en' => $i['purpose_en'] ?? '']),
                'purpose_de' => (string) ($i['purpose']['de'] ?? $i['purpose_de'] ?? ''),
                'purpose_en' => (string) ($i['purpose']['en'] ?? $i['purpose_en'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<string, string> language code => text (non-empty values only) */
    public static function langMap(mixed $v): array
    {
        if (is_string($v)) return '' !== trim($v) ? ['de' => $v] : [];
        $out = [];
        foreach ((array) $v as $k => $t) if (is_string($k) && is_string($t) && '' !== trim($t)) $out[strtolower($k)] = $t;
        return $out;
    }

    /** Aufruf-Vorlagen je Conversion-Ereignis (lead, registration, appointment, page_view) */
    public static function events(?string $key): array
    {
        return $key ? array_map('strval', (array) (self::get($key)['events'] ?? [])) : [];
    }

    // ------------------------------------------------------------------ Export / Import (Format des AddOns)

    /** Dienst → Vorlage: ohne eingetragene Werte, Domains, Varianten, Status und Ereignis-Auslöser */
    public static function fromService(array $s): array
    {
        $defs = $s['param_defs'];
        if (!$defs) {
            // Ohne Ursprungsvorlage: Platzhalter aus dem Code lesen
            preg_match_all('~\{\{([a-z0-9_]+)\}\}~', implode("\n", array_map(fn($k) => $s[$k], Schema::CODE_FIELDS)), $m);
            foreach (array_unique(array_diff($m[1], ['lang', 'domain', 'label'])) as $k) $defs[] = ['key' => $k, 'label' => ['de' => $k, 'en' => $k], 'placeholder' => '', 'pattern' => ''];
        }
        $origin = $s['preset'] ? self::get($s['preset']) : null;
        return array_filter([
            'key' => $s['skey'], 'name' => $s['name'], 'group' => $s['grp'], 'provider' => $s['provider'], 'privacy_url' => $s['privacy_url'],
            'description' => $s['description'], 'params' => array_values($defs),
            'html_head' => $s['html_head'], 'html_body' => $s['html_body'], 'js_default' => $s['js_default'], 'js_accept' => $s['js_accept'], 'js_revoke' => $s['js_revoke'],
            'gcm_signals' => $s['gcm'], 'embed_hosts' => $s['embed_hosts'], 'embed_only' => !empty($s['embed_only']),
            'csp' => array_filter($s['csp']),
            'items' => array_map(fn($i) => ['type' => $i['type'], 'name' => $i['name'], 'host' => $i['host'],
                'duration' => ['value' => (int) $i['value'], 'unit' => $i['unit']], 'purpose' => self::langMap($i['purpose'] ?? ['de' => $i['purpose_de'] ?? '', 'en' => $i['purpose_en'] ?? ''])], $s['items']),
            'events' => $origin['events'] ?? null,
            'sources' => $s['sources'] ?: ($origin['sources'] ?? []),
            'verified' => date('Y-m-d'),
            'note' => $s['note'] ?: null,
        ], fn($v) => $v !== null);
    }

    /**
     * Import einer Vorlagen-Datei: prüft jeden Eintrag, übernimmt gültige, benennt übersprungene.
     * @return array{file: string, imported: list<string>, skipped: list<string>}
     */
    public static function import(string $json, string $name, bool $overwrite): array
    {
        if (!CodeGuard::allowed()) {
            throw new \RuntimeException(I18n::admin('Eigene Vorlagen enthalten Code – dafür fehlt das Recht.'));
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['services'] ?? null)) {
            throw new \InvalidArgumentException(I18n::admin('Die Datei ist keine Vorlagen-Datei (erwartet: JSON mit „services“).'));
        }
        $ok = [];
        $skipped = [];
        foreach ($data['services'] as $i => $p) {
            $err = self::validate($p);
            if ($err) { $skipped[] = '#' . ($i + 1) . ' ' . (is_array($p) ? (string) ($p['key'] ?? '') : '') . ': ' . $err; continue; }
            $ok[] = $p;
        }
        if (!$ok) return ['file' => '', 'imported' => [], 'skipped' => $skipped];
        $dir = self::ownDir();
        if (!is_dir($dir)) @mkdir($dir, 0770, true);
        $file = self::safeName($name);
        if (!$overwrite && is_file("$dir/$file")) {
            $base = substr($file, 0, -5);
            for ($n = 2; is_file("$dir/$base-$n.json"); $n++);
            $file = "$base-$n.json";
        }
        file_put_contents("$dir/$file", json_encode(['services' => $ok], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        self::$all = null;
        return ['file' => $file, 'imported' => array_column($ok, 'key'), 'skipped' => $skipped];
    }

    public static function validate(mixed $p): ?string
    {
        if (!is_array($p)) return I18n::admin('kein Objekt');
        foreach (self::REQUIRED as $k) if (trim((string) ($p[$k] ?? '')) === '') return I18n::admin('„{field}“ fehlt', ['field' => $k]);
        if (!preg_match('~^[a-z0-9_]{1,64}$~', (string) $p['key'])) return I18n::admin('Schlüssel nur a–z, 0–9, _');
        if (!isset(Schema::GROUPS[(string) $p['group']])) return I18n::admin('unbekannte Gruppe „{group}“', ['group' => (string) $p['group']]);
        foreach ((array) ($p['items'] ?? []) as $item) {
            if (!is_array($item) || trim((string) ($item['name'] ?? '')) === '') return I18n::admin('Eintrag unter „items“ ohne Namen');
            if (!isset(Schema::ITEM_TYPES[$item['type'] ?? ''])) return I18n::admin('unbekannte Art „{type}“', ['type' => (string) ($item['type'] ?? '')]);
            if (!isset(Schema::UNITS[$item['duration']['unit'] ?? ''])) return I18n::admin('unbekannte Laufzeit-Einheit');
        }
        if (array_diff((array) ($p['gcm_signals'] ?? []), Schema::GCM_SIGNALS)) return I18n::admin('ungültiges Consent-Mode-Signal');
        foreach ((array) ($p['params'] ?? []) as $d) if (!preg_match('~^[a-z0-9_]+$~', (string) ($d['key'] ?? ''))) return I18n::admin('ungültiger Platzhalter-Schlüssel');
        return null;
    }

    public static function safeName(string $name): string
    {
        $name = trim((string) preg_replace('~[^a-zA-Z0-9_-]+~', '-', pathinfo($name, PATHINFO_FILENAME) ?: ''), '-');
        return ($name === '' ? 'vorlagen' : substr($name, 0, 64)) . '.json';
    }

    /** @return list<array{file: string, size: int, keys: list<string>}> */
    public static function ownFiles(): array
    {
        $out = [];
        foreach (glob(self::ownDir() . '/*.json') ?: [] as $f) {
            $out[] = ['file' => basename($f), 'size' => (int) filesize($f), 'keys' => array_values(array_filter(array_map(fn($p) => is_array($p) ? (string) ($p['key'] ?? '') : '', (array) (self::read($f)['services'] ?? []))))];
        }
        return $out;
    }

    public static function ownPath(string $file): ?string
    {
        $path = self::ownDir() . '/' . self::safeName($file);
        return is_file($path) ? $path : null;
    }

    public static function deleteOwn(string $file): bool
    {
        if (!CodeGuard::allowed()) {
            return false;
        }
        $p = self::ownPath($file);
        $ok = $p !== null && @unlink($p);
        self::$all = null;
        return $ok;
    }
}
