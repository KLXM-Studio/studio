<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit lib/Api/Lookup.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Cookie scanner without a framework: assets/js/consent-scan.mjs collects names (never values) of cookies,
 * localStorage and sessionStorage plus external script/iframe hosts on a page of the own website and posts them to
 * the host's endpoint ({@see Http::scan()}). Here they are matched against the services of the website, the presets
 * of the core and the Open Cookie Database ({@see Catalog}).
 *
 * Status per entry:
 *  - known       documented as an item of a service of the website (service, documented duration)
 *  - assignable  not documented, but a preset or the catalogue knows it (suggestion: new service from a preset,
 *                missing item at an existing service, or an own service with the data of the catalogue)
 *  - unknown     neither documented nor known – check by hand
 */
final class Scanner
{
    public const MAX_ENTRIES = 500;
    public const MAX_HOSTS = 200;
    public const HOST_KINDS = ['script', 'frame', 'connect', 'img'];

    /** Entries of the consent kit itself (cookie, dismissed/pending keys) */
    private const OWN = ['cookie' => 'cookieName', 'session_storage' => Consent::DISMISSED, 'local_storage' => 'cms_consent_pending'];

    /**
     * Match names found by the browser script
     *
     * @param list<string|array{name?: string, type?: string, host?: string, days?: float|int|null}> $names plain names count as cookies
     * @return list<array<string, mixed>> per entry: name, type, status, service (key, name, group, active)|null, documented
     *                                    (value, unit, days)|null, measured days|null, deviates (bool), preset|null, catalog|null, item (suggestion)|null
     */
    public static function lookup(array $names): array
    {
        $services = self::services();
        $out = [];
        $seen = [];
        foreach ($names as $e) {
            $e = is_array($e) ? $e : ['name' => (string) $e];
            $name = substr(trim((string) ($e['name'] ?? '')), 0, 191);
            $type = (string) ($e['type'] ?? 'cookie');
            $type = isset(Schema::ITEM_TYPES[$type]) ? $type : 'cookie';
            if ('' === $name || isset($seen["$type:$name"]) || count($out) >= self::MAX_ENTRIES) {
                continue;
            }
            $seen["$type:$name"] = true;
            $days = isset($e['days']) && is_numeric($e['days']) ? (float) $e['days'] : null;
            $out[] = self::one($name, $type, $days, $services);
        }

        return $out;
    }

    /**
     * Match external hosts (scripts, iframes, requests, images) against services and presets
     *
     * @param list<string|array{host?: string, kind?: string}> $hosts
     * @return list<array{host: string, kind: string, status: string, service: ?array, preset: ?string}>
     */
    public static function hosts(array $hosts): array
    {
        $own = array_map(static fn (string $h): string => self::bare($h), Ports::context()->ownHosts());
        $services = self::services();
        $presets = [];
        foreach (Presets::all() as $k => $p) {
            $presets[(string) $k] = self::hostsOf(Presets::serviceFrom($p));
        }
        $out = [];
        foreach ($hosts as $h) {
            $h = is_array($h) ? $h : ['host' => (string) $h];
            $host = self::bare((string) ($h['host'] ?? ''));
            $kind = in_array($h['kind'] ?? '', self::HOST_KINDS, true) ? (string) $h['kind'] : 'script';
            if (!preg_match('~^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$~', $host) || in_array($host, $own, true)
                || isset($out["$kind:$host"]) || count($out) >= self::MAX_HOSTS) {
                continue;
            }
            $service = null;
            foreach ($services as $s) {
                if (self::hostIn($host, self::hostsOf($s))) {
                    $service = self::ref($s);
                    break;
                }
            }
            $preset = null;
            foreach ($presets as $k => $list) {
                if (self::hostIn($host, $list)) {
                    $preset = $k;
                    break;
                }
            }
            $out["$kind:$host"] = ['host' => $host, 'kind' => $kind, 'status' => null !== $service ? 'known' : (null !== $preset ? 'assignable' : 'unknown'), 'service' => $service, 'preset' => $preset];
        }

        return array_values($out);
    }

    /**
     * Complete result for the endpoint: entries, hosts and suggestions
     *  - new_services:  presets (or catalogue platforms) without a service on this website, with the names/hosts found
     *  - missing_items: items to add to existing services (core item format, ready for Store::saveService)
     *  - inactive:      entries/hosts of inactive services (set outside the consent kit?)
     *
     * @return array{entries: list<array>, hosts: list<array>, suggestions: array{new_services: list<array>, missing_items: list<array>, inactive: list<array>}, catalog: array}
     */
    public static function report(array $entries, array $hosts = []): array
    {
        $rows = self::lookup($entries);
        $hostRows = self::hosts($hosts);
        $new = $missing = $inactive = [];
        foreach ($rows as $r) {
            $svc = $r['service'];
            if ('known' === $r['status'] && $svc && !$svc['active'] && '_consent' !== $svc['key']) {
                $inactive[] = ['service' => $svc['key'], 'name' => $svc['name'], 'entry' => $r['name'], 'type' => $r['type']];
            }
            if ('assignable' !== $r['status']) {
                continue;
            }
            if ($svc) {
                $m = &$missing[$svc['key']];
                $m ??= ['service' => $svc['key'], 'name' => $svc['name'], 'items' => []];
                if (null !== $r['item'] && !in_array($r['item']['name'], array_column($m['items'], 'name'), true)) {
                    $m['items'][] = $r['item'];
                }
                unset($m);
                continue;
            }
            $key = $r['preset'] ?? 'catalog:' . strtolower((string) ($r['catalog']['platform'] ?? $r['name']));
            $n = &$new[$key];
            $n ??= null !== $r['preset']
                ? ['preset' => $r['preset'], 'name' => (string) (Presets::get($r['preset'])['name'] ?? $r['preset']), 'group' => (string) (Presets::get($r['preset'])['group'] ?? 'functional'), 'entries' => [], 'hosts' => [], 'items' => []]
                : ['preset' => null, 'name' => (string) ($r['catalog']['platform'] ?? $r['name']), 'group' => (string) ($r['catalog']['group'] ?? 'functional'), 'entries' => [], 'hosts' => [], 'items' => []];
            $n['entries'][] = $r['name'];
            if (null === $r['preset'] && null !== $r['item']) {
                $n['items'][] = $r['item'];
            }
            unset($n);
        }
        foreach ($hostRows as $h) {
            if ('known' === $h['status'] && !$h['service']['active']) {
                $inactive[] = ['service' => $h['service']['key'], 'name' => $h['service']['name'], 'host' => $h['host'], 'kind' => $h['kind']];
            }
            if ('assignable' === $h['status']) {
                $k = (string) $h['preset'];
                $p = Presets::get($k);
                $new[$k] ??= ['preset' => $k, 'name' => (string) ($p['name'] ?? $k), 'group' => (string) ($p['group'] ?? 'functional'), 'entries' => [], 'hosts' => [], 'items' => []];
                $new[$k]['hosts'][] = $h['host'];
            }
        }

        return [
            'entries' => $rows,
            'hosts' => $hostRows,
            'suggestions' => ['new_services' => array_values($new), 'missing_items' => array_values(array_filter($missing, static fn (array $m): bool => [] !== $m['items'])), 'inactive' => $inactive],
            'catalog' => ['rows' => Catalog::count(), 'date' => (string) (Catalog::meta()['date'] ?? Catalog::meta()['fetched'] ?? '')],
        ];
    }

    /** Labels for the browser script (data-labels), in the language of the admin */
    public static function labels(): array
    {
        $l = [
            'start' => I18n::admin('Seite prüfen'),
            'running' => I18n::admin('Seite wird geprüft …'),
            'failed' => I18n::admin('Die Prüfung ist fehlgeschlagen.'),
            'cross_origin' => I18n::admin('Nur Seiten dieser Website lassen sich prüfen.'),
            'none' => I18n::admin('Keine Cookies, keine Speichereinträge und keine fremden Hosts gefunden.'),
            'col_name' => I18n::admin('Name'),
            'col_type' => I18n::admin('Art'),
            'col_duration' => I18n::admin('Laufzeit'),
            'col_result' => I18n::admin('Ergebnis'),
            'col_host' => I18n::admin('Host'),
            'known' => I18n::admin('bekannt'),
            'assignable' => I18n::admin('zuordenbar'),
            'unknown' => I18n::admin('unbekannt'),
            'inactive' => I18n::admin('Dienst ist inaktiv'),
            'deviates' => I18n::admin('Laufzeit weicht von der Angabe ab'),
            'new_service' => I18n::admin('Neuer Dienst aus Vorlage'),
            'own_service' => I18n::admin('Eigener Dienst (Angaben aus der Open Cookie Database)'),
            'missing_item' => I18n::admin('Eintrag fehlt bei'),
            'hosts' => I18n::admin('Fremde Hosts'),
            'session' => I18n::admin('Sitzung'),
            'd_minutes' => I18n::admin('{n} Minuten'),
            'd_hours' => I18n::admin('{n} Stunden'),
            'd_days' => I18n::admin('{n} Tage'),
            'd_months' => I18n::admin('{n} Monate'),
            'd_years' => I18n::admin('{n} Jahre'),
        ];
        foreach (Schema::ITEM_TYPES as $k => $v) {
            $l['type_' . $k] = I18n::admin($v);
        }
        $l['type_script'] = I18n::admin('Skript');
        $l['type_frame'] = I18n::admin('Einbettung (iframe)');
        $l['type_connect'] = I18n::admin('Verbindung');
        $l['type_img'] = I18n::admin('Bild');

        return $l;
    }

    /** Length of an item in days (null = session / unlimited) */
    public static function days(int $value, string $unit): ?float
    {
        return match ($unit) {
            'minutes' => $value / 1440, 'hours' => $value / 24, 'days' => (float) $value, 'months' => $value * 30.44, 'years' => $value * 365.25,
            default => null,
        };
    }

    private static function one(string $name, string $type, ?float $days, array $services): array
    {
        $row = ['name' => $name, 'type' => $type, 'status' => 'unknown', 'service' => null, 'documented' => null, 'measured' => $days, 'deviates' => false, 'preset' => null, 'catalog' => null, 'item' => null];
        // the consent kit itself
        $own = self::OWN[$type] ?? null;
        if (null !== $own && $name === ('cookieName' === $own ? Consent::cookieName() : $own)) {
            return ['status' => 'known', 'service' => ['key' => '_consent', 'name' => I18n::admin('Cookie-Einwilligung'), 'group' => 'necessary', 'active' => true]] + $row;
        }
        foreach ($services as $s) {
            foreach ((array) ($s['items'] ?? []) as $i) {
                if (is_array($i) && ($i['type'] ?? 'cookie') === $type && Catalog::matches(trim((string) ($i['name'] ?? '')), $name)) {
                    $value = (int) ($i['value'] ?? $i['duration']['value'] ?? 0);
                    $unit = (string) ($i['unit'] ?? $i['duration']['unit'] ?? 'session');
                    $doc = self::days($value, $unit);
                    // session vs. expiry date, or more than a quarter off: check the documentation
                    $off = null !== $days && (((null === $doc) !== ($days <= 0) && 'persistent' !== $unit) || (null !== $doc && $days > 0 && abs($days - $doc) / max($doc, 1 / 1440) > 0.25));

                    return ['status' => 'known', 'service' => self::ref($s), 'documented' => ['value' => $value, 'unit' => $unit, 'days' => $doc], 'deviates' => $off, 'preset' => (string) ($s['preset'] ?? '') ?: null] + $row;
                }
            }
        }
        $hit = Catalog::lookup($name);
        $presetKey = Catalog::presetFor($name, (string) ($hit['platform'] ?? '')) ?? ($hit['preset'] ?? null);
        // several presets list the name (_ga: GA4, GA4 via Tag Manager): the one a service of the website uses wins
        $used = array_filter(array_map(static fn (array $s): string => (string) ($s['preset'] ?? ''), $services));
        foreach (Catalog::presetsFor($name) as $k) {
            if (in_array($k, $used, true)) {
                $presetKey = $k;
                break;
            }
        }
        $item = null;
        if (null !== $presetKey) {
            foreach (Presets::items((array) (Presets::get($presetKey)['items'] ?? [])) as $i) {
                if (Catalog::matches($i['name'], $name)) {
                    $item = $i;
                    break;
                }
            }
        }
        $item ??= null !== $hit ? Catalog::item($hit, $type) : null;
        if (null === $hit && null === $presetKey) {
            return $row;
        }
        // existing service of that preset or (catalogue only) of the same platform
        $service = null;
        foreach ($services as $s) {
            if ((null !== $presetKey && ((string) ($s['preset'] ?? '') === $presetKey || (string) ($s['skey'] ?? '') === $presetKey))
                || (null === $presetKey && null !== $hit && self::same((string) $hit['platform'], (string) ($s['name'] ?? '')))) {
                $service = self::ref($s);
                break;
            }
        }
        $catalog = null === $hit ? null : array_intersect_key($hit, array_flip(['platform', 'category', 'group', 'description', 'retention', 'duration', 'controller', 'privacy_url', 'host', 'pattern', 'wildcard']));

        return ['status' => 'assignable', 'service' => $service, 'preset' => $presetKey, 'catalog' => $catalog, 'item' => $item] + $row;
    }

    /** @return list<array<string, mixed>> services of the website (database + code) */
    private static function services(): array
    {
        return Ports::store()->ready() ? Config::services() : array_values(Config::codeServices());
    }

    private static function ref(array $s): array
    {
        return ['key' => (string) ($s['skey'] ?? ''), 'name' => (string) ($s['name'] ?? ''), 'group' => (string) ($s['grp'] ?? ''), 'active' => (bool) ($s['active'] ?? false)];
    }

    /** @return list<string> bare host names a service loads from (CSP, embeds, code) */
    private static function hostsOf(array $s): array
    {
        $out = [];
        foreach ((array) ($s['csp'] ?? []) as $list) {
            foreach ((array) $list as $h) {
                $out[] = self::bare((string) $h);
            }
        }
        foreach ((array) ($s['embed_hosts'] ?? []) as $h) {
            $out[] = self::bare((string) $h);
        }
        $code = implode("\n", array_map(static fn (string $k): string => (string) ($s[$k] ?? ''), Schema::CODE_FIELDS));
        preg_match_all('~(?:https?:)?//([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)~i', $code, $m);
        foreach ($m[1] as $h) {
            $out[] = strtolower($h);
        }

        return array_values(array_unique(array_filter($out, static fn (string $h): bool => str_contains($h, '.'))));
    }

    /** Host equals or is a subdomain of one of the list („*.example.com“ and „.example.com“ as well) */
    private static function hostIn(string $host, array $list): bool
    {
        foreach ($list as $h) {
            $h = ltrim($h, '*.');
            if ('' !== $h && ($host === $h || str_ends_with($host, '.' . $h) || 'www.' . $host === $h)) {
                return true;
            }
        }

        return false;
    }

    private static function bare(string $h): string
    {
        $h = strtolower(trim($h));
        $h = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $h);
        $h = (string) preg_replace('~[/?#].*$~', '', $h);

        return (string) preg_replace('~:\d+$~', '', $h);
    }

    private static function same(string $a, string $b): bool
    {
        $n = static fn (string $s): string => (string) preg_replace('~[^a-z0-9]+~', '', strtolower($s));
        $a = $n($a);
        $b = $n($b);

        return strlen($a) >= 3 && strlen($b) >= 3 && (str_starts_with($a, $b) || str_starts_with($b, $a));
    }
}
