<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit lib/Catalog.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

use InvalidArgumentException;
use RuntimeException;

/**
 * Look-up catalogue of known cookies and storage keys: Open Cookie Database (Apache-2.0,
 * https://github.com/jkwakman/Open-Cookie-Database), shipped as data/open-cookie-database.csv with its state in
 * data/open-cookie-database.json. A newer copy is only fetched on request (bin/catalog-update or the host's
 * „load Open Cookie Database“ button via {@see Catalog::store()}); hosts keep that copy in their own data folder
 * and point the core to it with {@see Catalog::useFile()}.
 *
 * Wildcard rows of the OCD („_ga_“ with wildcard = 1) match every name starting with the given text; a „*“ inside a
 * name matches any text at that position.
 *
 * @phpstan-type Entry array{id: string, platform: string, category: string, name: string, host: string, description: string, retention: string, controller: string, privacy_url: string, wildcard: bool}
 */
final class Catalog
{
    public const SOURCE = 'https://raw.githubusercontent.com/jkwakman/Open-Cookie-Database/master/open-cookie-database.csv';
    public const REPOSITORY = 'https://github.com/jkwakman/Open-Cookie-Database';
    public const LICENSE = 'Apache-2.0';

    /** OCD category → group of the core (conservative: anything not clearly necessary needs consent) */
    public const GROUPS = [
        'necessary' => 'necessary',
        'functional' => 'functional',
        'personalization' => 'functional',
        'security' => 'functional',
        'analytics' => 'statistics',
        'marketing' => 'marketing',
    ];

    private const HEADER = ['ID', 'Platform', 'Category', 'Cookie / Data Key name', 'Domain', 'Description', 'Retention period', 'Data Controller', 'User Privacy & GDPR Rights Portals', 'Wildcard match'];

    private static ?string $file = null;
    /** @var list<array<string, mixed>>|null */
    private static ?array $entries = null;
    /** @var array<string, list<int>>|null exact names → indexes */
    private static ?array $exact = null;
    /** @var list<int>|null indexes of wildcard rows, longest name first */
    private static ?array $wild = null;
    /** @var array<string, list<string>>|null */
    private static ?array $presetItems = null;

    /** Use another copy of the CSV (e.g. a newer download in the host's data folder); null = the bundled file */
    public static function useFile(?string $file): void
    {
        self::$file = $file;
        self::flush();
    }

    /** Path of the CSV in use: the host's copy if set and present, otherwise the bundled one */
    public static function file(): string
    {
        return null !== self::$file && is_file(self::$file) ? self::$file : self::bundled();
    }

    public static function bundled(): string
    {
        return dirname(__DIR__) . '/data/open-cookie-database.csv';
    }

    public static function flush(): void
    {
        self::$entries = self::$exact = self::$wild = self::$presetItems = null;
    }

    /**
     * State of the file in use (source, date, rows, sha256 …) from the JSON file next to it
     *
     * @return array<string, mixed>
     */
    public static function meta(): array
    {
        $file = self::file();
        $meta = substr($file, 0, -4) . '.json';
        $d = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;

        return (is_array($d) ? $d : []) + ['source' => self::SOURCE, 'license' => self::LICENSE, 'rows' => count(self::entries())];
    }

    /**
     * Parse the CSV of the OCD
     *
     * @return list<array<string, mixed>> entries (see Entry)
     * @throws InvalidArgumentException when the text is not a CSV of the OCD
     */
    public static function parse(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        if (false === $stream) {
            throw new RuntimeException('consent_kit_base: no temp stream');
        }
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, null, ',', '"', '');
        if (!is_array($header) || count($header) < 10 || 'ID' !== trim((string) preg_replace('~^\xEF\xBB\xBF~', '', (string) $header[0])) || 'Wildcard match' !== trim((string) $header[9])) {
            fclose($stream);
            throw new InvalidArgumentException(I18n::admin('Die Datei ist keine CSV der Open Cookie Database (erwartet: {columns}).', ['columns' => implode(', ', self::HEADER)]));
        }
        $out = [];
        while (false !== ($row = fgetcsv($stream, null, ',', '"', ''))) {
            if (count($row) < 10 || '' === trim((string) $row[3])) {
                continue;
            }
            $privacy = trim((string) $row[8]);
            $out[] = [
                'id' => substr(trim((string) $row[0]), 0, 64),
                'platform' => trim((string) $row[1]),
                'category' => trim((string) $row[2]),
                'name' => trim((string) $row[3]),
                'host' => trim((string) $row[4]),
                'description' => trim((string) $row[5]),
                'retention' => trim((string) $row[6]),
                'controller' => trim((string) $row[7]),
                'privacy_url' => preg_match('~^https?://~i', $privacy) ? $privacy : '',
                'wildcard' => '1' === trim((string) $row[9]),
            ];
        }
        fclose($stream);

        return $out;
    }

    /**
     * Check a downloaded CSV and write it (atomically) with its state as JSON next to it
     *
     * @param array<string, mixed> $meta extra fields for the JSON (commit, date …)
     * @return int number of entries
     */
    public static function store(string $csv, string $file, array $meta = []): int
    {
        $rows = count(self::parse($csv));
        if ($rows < 100) {
            throw new InvalidArgumentException(I18n::admin('Die Open Cookie Database enthält nur {n} Einträge – nicht übernommen.', ['n' => $rows]));
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException(I18n::admin('Ordner {dir} lässt sich nicht anlegen.', ['dir' => $dir]));
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false === file_put_contents($tmp, $csv, LOCK_EX) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException(I18n::admin('Datei {file} lässt sich nicht schreiben.', ['file' => $file]));
        }
        $info = $meta + [
            'name' => 'Open Cookie Database', 'source' => self::SOURCE, 'repository' => self::REPOSITORY, 'license' => self::LICENSE,
            'fetched' => date('Y-m-d'), 'rows' => $rows, 'sha256' => hash('sha256', $csv),
        ];
        file_put_contents(substr($file, 0, -4) . '.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
        if (self::file() === $file) {
            self::flush();
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> all entries of the file in use */
    public static function entries(): array
    {
        if (null === self::$entries) {
            $file = self::file();
            try {
                self::$entries = is_file($file) ? self::parse((string) file_get_contents($file)) : [];
            } catch (InvalidArgumentException) {
                self::$entries = [];
            }
        }

        return self::$entries;
    }

    public static function count(): int
    {
        return count(self::entries());
    }

    /**
     * Entry for a cookie or storage name: exact name first, then the most specific wildcard (longest pattern).
     * Result: platform, category, group (of the core), description, retention, duration (value/unit or null),
     * controller, privacy_url, host, wildcard, pattern (name with „*“ as in items of services), preset (key of a
     * matching preset of the core or null).
     *
     * @return array<string, mixed>|null
     */
    public static function lookup(string $name): ?array
    {
        $name = trim($name);
        if ('' === $name) {
            return null;
        }
        self::index();
        $e = self::entries();
        $hit = null;
        foreach ([$name, strtolower($name)] as $k) {
            if (isset(self::$exact[$k])) {
                $hit = $e[self::$exact[$k][0]];
                break;
            }
        }
        if (null === $hit) {
            foreach ((array) self::$wild as $i) {
                if (self::matches(self::pattern($e[$i]), $name)) {
                    $hit = $e[$i];
                    break;
                }
            }
        }

        return null === $hit ? null : self::describe($hit, $name);
    }

    /**
     * Search by name or platform (case-insensitive part of the text; „*“ as wildcard matches the name only)
     *
     * @return list<array<string, mixed>> described entries (see lookup())
     */
    public static function search(string $query, int $limit = 25): array
    {
        $q = trim($query);
        if ('' === $q) {
            return [];
        }
        $out = [];
        $glob = str_contains($q, '*');
        foreach (self::entries() as $row) {
            $ok = $glob
                ? self::matches($q, $row['name']) || self::matches(self::pattern($row), str_replace('*', '', $q))
                : false !== stripos($row['name'], $q) || false !== stripos($row['platform'], $q);
            if ($ok) {
                $out[] = self::describe($row, $row['name']);
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    /** Pattern of an entry in the notation of items („_ga_“ wildcard → „_ga_*“) */
    public static function pattern(array $row): string
    {
        $n = (string) $row['name'];

        return !empty($row['wildcard']) && !str_ends_with($n, '*') ? $n . '*' : $n;
    }

    /** Name matches a pattern with „*“ as wildcard (case-sensitive like cookie names) */
    public static function matches(string $pattern, string $name): bool
    {
        if (!str_contains($pattern, '*')) {
            return $pattern === $name;
        }

        return 1 === preg_match('~^' . str_replace('\*', '.*', preg_quote($pattern, '~')) . '$~s', $name);
    }

    /**
     * Retention text of the OCD → duration of an item, null when it cannot be read safely („varies“, „1 week to 1 year“)
     *
     * @return array{value: int, unit: string}|null
     */
    public static function duration(string $text): ?array
    {
        $t = strtolower(trim($text));
        if (preg_match('~^(session|sessions|seesion|session cookie|end of session.*)$~', $t)) {
            return ['value' => 0, 'unit' => 'session'];
        }
        if (preg_match('~^(forever|unlimited|persistent|permanent|no expiration)$~', $t)) {
            return ['value' => 0, 'unit' => 'persistent'];
        }
        if (!preg_match('~^(\d+)\s*(seconds?|secs?|sec|minutes?|mins?|hours?|days?|weeks?|months?|years?)$~', $t, $m)) {
            return null;
        }
        $n = (int) $m[1];

        return match (true) {
            str_starts_with($m[2], 's') => ['value' => 1, 'unit' => 'minutes'],
            str_starts_with($m[2], 'mi') => ['value' => max(1, $n), 'unit' => 'minutes'],
            str_starts_with($m[2], 'h') => ['value' => $n, 'unit' => 'hours'],
            str_starts_with($m[2], 'd') => 0 === $n ? ['value' => 0, 'unit' => 'session'] : ['value' => $n, 'unit' => 'days'],
            str_starts_with($m[2], 'w') => ['value' => $n * 7, 'unit' => 'days'],
            str_starts_with($m[2], 'mo') => ['value' => $n, 'unit' => 'months'],
            default => ['value' => $n, 'unit' => 'years'],
        };
    }

    /** Key of a preset of the core that lists the name (and fits the platform best) or null */
    public static function presetFor(string $name, string $platform = ''): ?string
    {
        $keys = self::presetsFor($name);
        if ([] === $keys) {
            return null;
        }
        // best fit: preset named like the platform, then the shortest name starting with it („Google Analytics 4“
        // before „Google Analytics 4 (über Tag Manager)“), otherwise the first preset listing the name
        $p = self::norm($platform);
        $best = null;
        $score = PHP_INT_MAX;
        foreach ('' !== $p ? $keys : [] as $k) {
            $n = self::norm((string) (Presets::get($k)['name'] ?? ''));
            $s = $n === $p || self::norm($k) === $p ? 0 : (str_starts_with($n, $p) || str_starts_with($p, $n) ? strlen($n) : PHP_INT_MAX);
            if ($s < $score) {
                [$best, $score] = [$k, $s];
            }
        }

        return $best ?? $keys[0];
    }

    /** @return list<string> keys of presets listing the name in their items */
    public static function presetsFor(string $name): array
    {
        self::$presetItems ??= self::presetItems();
        $out = [];
        foreach (self::$presetItems as $key => $patterns) {
            foreach ($patterns as $pt) {
                if (self::matches($pt, $name)) {
                    $out[] = $key;
                    break;
                }
            }
        }

        return $out;
    }

    /** Item of a service (core format) from a catalogue hit */
    public static function item(array $hit, string $type = 'cookie'): array
    {
        $d = is_array($hit['duration'] ?? null) ? $hit['duration'] : ['value' => 0, 'unit' => 'session'];
        $purpose = trim((string) $hit['description']);
        if (null === ($hit['duration'] ?? null) && '' !== trim((string) $hit['retention'])) {
            $purpose = trim($purpose . ' (' . $hit['retention'] . ')');
        }

        return [
            'type' => isset(Schema::ITEM_TYPES[$type]) ? $type : 'cookie', 'name' => (string) $hit['pattern'],
            'host' => self::cookieHost((string) $hit['host']), 'value' => (int) $d['value'], 'unit' => (string) $d['unit'],
            'purpose' => '' !== $purpose ? ['en' => $purpose] : [], 'purpose_de' => '', 'purpose_en' => $purpose,
        ];
    }

    private static function cookieHost(string $host): string
    {
        $h = strtolower(trim($host));

        return preg_match('~^\.?[a-z0-9.-]+\.[a-z]{2,}$~', $h) ? $h : '';
    }

    private static function describe(array $row, string $name): array
    {
        $cat = strtolower($row['category']);

        return $row + [
            'group' => self::GROUPS[$cat] ?? 'functional',
            'duration' => self::duration($row['retention']),
            'pattern' => self::pattern($row),
            'preset' => self::presetFor($name, $row['platform']) ?? self::presetByPlatform($row['platform']),
        ];
    }

    /** Preset whose name is the platform of the OCD (e.g. „Hotjar“ → hotjar) */
    private static function presetByPlatform(string $platform): ?string
    {
        $p = self::norm($platform);
        if (strlen($p) < 3) {
            return null;
        }
        foreach (Presets::all() as $k => $preset) {
            if (self::norm((string) ($preset['name'] ?? '')) === $p || self::norm($k) === $p) {
                return $k;
            }
        }

        return null;
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('~[^a-z0-9]+~', '', strtolower($s));
    }

    private static function index(): void
    {
        if (null !== self::$exact) {
            return;
        }
        self::$exact = [];
        $wild = [];
        foreach (self::entries() as $i => $row) {
            if ($row['wildcard'] || str_contains($row['name'], '*')) {
                $wild[$i] = strlen($row['name']);
            } else {
                self::$exact[$row['name']][] = $i;
                self::$exact[strtolower($row['name'])][] = $i;
            }
        }
        arsort($wild);
        self::$wild = array_keys($wild);
    }

    /** @return array<string, list<string>> */
    private static function presetItems(): array
    {
        $out = [];
        foreach (Presets::all() as $k => $p) {
            foreach ((array) ($p['items'] ?? []) as $i) {
                if (is_array($i) && '' !== trim((string) ($i['name'] ?? ''))) {
                    $out[(string) $k][] = trim((string) $i['name']);
                }
            }
        }

        return $out;
    }
}
