<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit lib/LegacyImporter.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Import;

use Klxm\ConsentKitBase\Compiler;
use Klxm\ConsentKitBase\I18n;
use Klxm\ConsentKitBase\Presets;
use Klxm\ConsentKitBase\Schema;

/**
 * Import from the REDAXO add-on consent_manager (FriendsOfREDAXO) without a database: the host reads the tables
 * rex_consent_manager_cookiegroup, rex_consent_manager_cookie and rex_consent_manager_domain (or decodes a JSON export
 * of consent_manager, „Setup exportieren“) and passes the rows:
 *
 *     $r = ConsentManager::fromArray(['cookiegroups' => $groups, 'cookies' => $cookies, 'domains' => $domains], [1 => 'de', 2 => 'en']);
 *     Services::save($r['services']);              // inactive, existing keys stay untouched
 *     // optional: $r['texts'] into the setting „texts“ (names of changed standard groups)
 *
 * Groups → fixed groups of the core (first rule that fits): standard uid (required → necessary, statistics, marketing,
 * external → media, services → functional), group with „required“ → necessary, group of the matching preset, similar
 * uid (analytics/stats → statistics, ads/advertising → marketing, media/video → media), otherwise functional.
 * Cookies (YAML „definition“) → items, „script“ → html_head, „script_unselect“ → js_revoke.
 */
final class ConsentManager
{
    /** Standard groups of consent_manager → groups of the core */
    public const GROUPS = ['required' => 'necessary', 'necessary' => 'necessary', 'statistics' => 'statistics', 'marketing' => 'marketing', 'external' => 'media', 'media' => 'media', 'services' => 'functional', 'functional' => 'functional'];

    /** uid of consent_manager setups → preset key of the core */
    public const PRESETS = [
        'google_analytics_4' => 'google_analytics', 'google_analytics' => 'google_analytics', 'ga4' => 'google_analytics',
        'matomo_self_hosted' => 'matomo', 'matomo' => 'matomo', 'facebook_pixel' => 'meta_pixel', 'meta_pixel' => 'meta_pixel',
        'google_maps' => 'google_maps', 'googlemaps' => 'google_maps', 'linkedin_insight' => 'linkedin_insight', 'linkedin' => 'linkedin_insight',
        'microsoft_clarity' => 'microsoft_clarity', 'tiktok_pixel' => 'tiktok_pixel', 'pinterest_tag' => 'pinterest_tag',
        'google_tag_manager' => 'google_tag_manager', 'gtm' => 'google_tag_manager', 'google_ads' => 'google_ads', 'hotjar' => 'hotjar',
        'youtube' => 'youtube', 'vimeo' => 'vimeo', 'google_recaptcha' => 'google_recaptcha', 'recaptcha' => 'google_recaptcha',
        'google_fonts' => 'google_fonts', 'openstreetmap' => 'openstreetmap', 'osm' => 'openstreetmap', 'instagram' => 'instagram',
        'facebook' => 'facebook', 'twitter' => 'x_twitter', 'x' => 'x_twitter', 'spotify' => 'spotify', 'soundcloud' => 'soundcloud',
        'calendly' => 'calendly', 'etracker' => 'etracker', 'hubspot' => 'hubspot', 'userlike' => 'userlike', 'tawk_to' => 'tawk_to',
        'microsoft_uet' => 'microsoft_uet', 'bing_ads' => 'microsoft_uet', 'paypal' => 'paypal', 'plausible' => 'plausible',
    ];

    /** The own cookie of consent_manager – the core brings its own entry */
    private const SELF = ['consentmanager', 'consent_manager'];

    /**
     * @param array{cookiegroups?: list<array>, cookies?: list<array>, domains?: list<array>} $data rows of the tables or of a JSON export
     * @param array<int, string> $clangCodes clang_id => language code (first = fallback); empty: [1 => 'de']
     * @param list<string>|null $existing keys of services already on the website (null: ask the Store port)
     * @return array{services: list<array<string, mixed>>, texts: array<string, array<string, string>>, domains: list<string>, imported: list<string>, skipped: list<string>, notes: list<string>}
     */
    public static function fromArray(array $data, array $clangCodes = [], ?array $existing = null): array
    {
        $data = self::unprefix($data);
        $clangCodes = [] !== $clangCodes ? array_map(static fn ($c): string => strtolower((string) $c), $clangCodes) : [1 => 'de'];
        $fallback = (string) reset($clangCodes);
        $lang = static fn (mixed $id): string => $clangCodes[(int) $id] ?? $fallback;
        $existing ??= Services::existing();
        $notes = $skipped = [];

        // services across languages by uid
        $services = [];
        foreach ((array) ($data['cookies'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = Services::key((string) ($row['uid'] ?? ''));
            if ('' === $uid) {
                continue;
            }
            $l = $lang($row['clang_id'] ?? 0);
            $s = &$services[$uid];
            $s ??= ['name' => '', 'provider' => '', 'privacy_url' => '', 'html_head' => '', 'js_revoke' => '', 'items' => [], 'variant' => ''];
            $s['name'] = $s['name'] ?: trim((string) ($row['service_name'] ?? '')) ?: $uid;
            $s['provider'] = $s['provider'] ?: trim((string) ($row['provider'] ?? ''));
            $url = trim((string) ($row['provider_link_privacy'] ?? ''));
            if ('' === $s['privacy_url'] && preg_match('~^https?://~i', $url)) {
                $s['privacy_url'] = $url;
            }
            $s['html_head'] = $s['html_head'] ?: trim((string) ($row['script'] ?? ''));
            $s['variant'] = $s['variant'] ?: trim((string) ($row['variant'] ?? ''));
            $unselect = trim((string) ($row['script_unselect'] ?? ''));
            if ('' === $s['js_revoke'] && '' !== $unselect) {
                $js = self::inlineScript($unselect);
                if (null === $js) {
                    $notes[] = I18n::admin('{key}: „script_unselect“ enthält mehr als ein Inline-Skript und wurde nicht übernommen.', ['key' => $uid]);
                } else {
                    $s['js_revoke'] = $js;
                }
            }
            $def = $row['definition'] ?? '';
            $entries = is_array($def) ? $def : self::yaml((string) $def);
            if (null === $entries) {
                $entries = [];
                $notes[] = I18n::admin('{key}: Cookie-Angaben (YAML) nicht lesbar.', ['key' => $uid]);
            }
            foreach ($entries as $e) {
                $name = is_array($e) ? trim((string) ($e['name'] ?? '')) : '';
                if ('' === $name) {
                    continue;
                }
                $it = &$s['items'][$name];
                $it ??= ['type' => 'cookie', 'name' => $name, 'host' => '', 'value' => 0, 'unit' => 'session', 'purpose' => [], 'parsed' => false];
                $time = trim((string) ($e['time'] ?? ''));
                $purpose = trim(strip_tags((string) ($e['desc'] ?? '')));
                if (!$it['parsed'] && null !== ($d = self::duration($time))) {
                    [$it['value'], $it['unit']] = $d;
                    $it['parsed'] = true;
                }
                if ('' !== $purpose || '' !== $time) {
                    // free-text durations cannot be converted safely; the original stays visible in the purpose
                    $it['purpose'][$l] = trim($purpose . (null !== self::duration($time) || '' === $time ? '' : ' (' . $time . ')'));
                }
                unset($it);
            }
            unset($s);
        }

        // groups across languages, service → group
        $groups = [];
        $serviceGroup = [];
        foreach ((array) ($data['cookiegroups'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = Services::key((string) ($row['uid'] ?? ''));
            if ('' === $uid) {
                continue;
            }
            $l = $lang($row['clang_id'] ?? 0);
            $groups[$uid] ??= ['required' => false, 'name' => [], 'description' => []];
            $groups[$uid]['required'] = $groups[$uid]['required'] || str_contains((string) ($row['required'] ?? ''), '1');
            $groups[$uid]['name'][$l] = trim((string) ($row['name'] ?? ''));
            $groups[$uid]['description'][$l] = trim(strip_tags((string) ($row['description'] ?? '')));
            foreach (array_filter(explode('|', (string) ($row['cookie'] ?? ''))) as $svc) {
                $serviceGroup[Services::key($svc)] ??= $uid;
            }
            if ('' !== trim((string) ($row['script'] ?? '')) && !isset($groups[$uid]['scriptNoted'])) {
                $groups[$uid]['scriptNoted'] = true;
                $notes[] = I18n::admin('Gruppe {group}: Skripte an Gruppen gibt es nicht mehr – bitte als eigenen Dienst anlegen.', ['group' => $uid]);
            }
        }

        // names/descriptions of changed standard groups → own texts of the website
        $texts = [];
        foreach ($groups as $uid => $g) {
            $target = self::GROUPS[$uid] ?? null;
            if (null === $target) {
                continue;
            }
            foreach ($g['name'] as $l => $name) {
                if ('' !== $name && $name !== I18n::site(Schema::GROUPS[$target][0], $l)) {
                    $texts[$l]['group_' . $target] = $name;
                }
                $desc = (string) ($g['description'][$l] ?? '');
                if ('' !== $desc && $desc !== I18n::site(Schema::GROUPS[$target][1], $l)) {
                    $texts[$l]['group_' . $target . '_text'] = $desc;
                }
            }
        }

        $out = $imported = [];
        foreach ($services as $uid => $s) {
            if (in_array($uid, self::SELF, true)) {
                continue;
            }
            if (in_array($uid, $existing, true)) {
                $skipped[] = I18n::admin('{key}: Schlüssel existiert bereits, übersprungen.', ['key' => $uid]);
                continue;
            }
            $presetKey = self::presetFor($uid);
            $preset = null !== $presetKey ? Presets::get($presetKey) : null;
            $groupUid = $serviceGroup[$uid] ?? null;
            $grp = self::group($groupUid, null !== $groupUid ? $groups[$groupUid] ?? null : null, $preset);
            if (null === $groupUid) {
                $notes[] = I18n::admin('{key}: war keiner Gruppe zugeordnet – als „{group}“ übernommen, bitte prüfen.', ['key' => $uid, 'group' => I18n::admin(Schema::GROUPS[$grp][0])]);
            } elseif (!isset(self::GROUPS[$groupUid])) {
                $notes[] = I18n::admin('{key}: eigene Gruppe „{old}“ → „{group}“, bitte prüfen.', ['key' => $uid, 'old' => $groupUid, 'group' => I18n::admin(Schema::GROUPS[$grp][0])]);
            }
            $svc = Services::blank($uid, $grp, $s['name']);
            $svc['provider'] = $s['provider'];
            $svc['privacy_url'] = $s['privacy_url'];
            $svc['html_head'] = $s['html_head'];
            $svc['js_revoke'] = $s['js_revoke'];
            $items = [];
            foreach ($s['items'] as $it) {
                if (!$it['parsed']) {
                    $notes[] = I18n::admin('{key} / {name}: Laufzeit bitte prüfen (als „Sitzung“ übernommen, die Angabe steht im Zweck).', ['key' => $uid, 'name' => $it['name']]);
                }
                unset($it['parsed']);
                $items[] = $it;
            }
            $svc['items'] = Presets::items($items);
            if (null !== $preset) {
                // facts of the preset the old add-on did not have; code and cookies stay as they were
                $from = Presets::serviceFrom($preset);
                foreach (['third_country', 'csp', 'embed_hosts', 'sources', 'verified', 'note', 'description'] as $k) {
                    if (empty($svc[$k])) {
                        $svc[$k] = $from[$k];
                    }
                }
                if ('' === $svc['provider']) {
                    $svc['provider'] = $from['provider'];
                }
                if ('' === $svc['privacy_url']) {
                    $svc['privacy_url'] = $from['privacy_url'];
                }
                $svc['preset'] = (string) $presetKey;
                $svc['embed_only'] = '' === trim($svc['html_head']) && Presets::embedOnly($preset);
                $notes[] = I18n::admin('{key}: Vorlage „{preset}“ erkannt – Angaben ergänzt, Code bitte mit der Vorlage vergleichen.', ['key' => $uid, 'preset' => (string) ($preset['name'] ?? $presetKey)]);
            } else {
                $svc['preset'] = '';
                // hosts the code loads from (CSP after consent)
                $svc['csp'] = ['script' => Compiler::hostsIn($svc['html_head']), 'connect' => [], 'img' => [], 'frame' => []];
            }
            if ('' !== $s['variant']) {
                $notes[] = I18n::admin('{key}: Variante „{variant}“ nicht übernommen – bei Bedarf unter „Varianten“ anlegen.', ['key' => $uid, 'variant' => $s['variant']]);
            }
            if ('' !== trim($svc['html_head'])) {
                $notes[] = I18n::admin('{key}: Code aus consent_manager übernommen – bitte prüfen; der Dienst startet inaktiv.', ['key' => $uid]);
            }
            $svc['active'] = false;
            $out[] = $svc;
            $imported[] = $uid;
        }
        $domains = [];
        foreach ((array) ($data['domains'] ?? []) as $row) {
            $h = is_array($row) ? strtolower(trim((string) ($row['uid'] ?? $row['domain'] ?? ''))) : '';
            $h = (string) preg_replace(['~^[a-z]+://~', '~[/:].*$~', '~^www\.~'], '', $h);
            if ('' !== $h && !in_array($h, $domains, true)) {
                $domains[] = $h;
            }
        }
        if ([] === $out && [] !== (array) ($data['cookies'] ?? []) && [] === $skipped) {
            $notes[] = I18n::admin('In den Daten wurden keine Dienste erkannt ({n} Einträge unter „cookies“). Bitte Datei bzw. Version von consent_manager prüfen.', ['n' => count((array) $data['cookies'])]);
        }

        return ['services' => $out, 'texts' => $texts, 'domains' => $domains, 'imported' => $imported, 'skipped' => $skipped, 'notes' => array_values(array_unique($notes))];
    }

    /** JSON export of consent_manager („Setup exportieren“) → fromArray() */
    public static function fromJson(string $json, array $clangCodes = [], ?array $existing = null): array
    {
        $d = json_decode($json, true);
        if (!is_array($d) || !self::looksLike($d)) {
            throw new \InvalidArgumentException(I18n::admin('Die Datei ist kein Export von consent_manager (erwartet: JSON mit „cookies“ und „cookiegroups“).'));
        }

        return self::fromArray($d, $clangCodes, $existing);
    }

    /** Data has the shape of consent_manager (tables or export) */
    public static function looksLike(array $data): bool
    {
        return is_array($data['cookies'] ?? null) && is_array($data['cookiegroups'] ?? null);
    }

    public static function presetFor(string $uid): ?string
    {
        $k = Services::key($uid);
        foreach ([$k, self::PRESETS[$k] ?? null] as $c) {
            if (null !== $c && null !== Presets::get($c)) {
                return $c;
            }
        }

        return null;
    }

    private static function group(?string $uid, ?array $g, ?array $preset): string
    {
        if (null !== $uid && isset(self::GROUPS[$uid])) {
            return self::GROUPS[$uid];
        }
        if (null !== $g && $g['required']) {
            return 'necessary';
        }
        if (null !== $preset && isset(Schema::GROUPS[(string) ($preset['group'] ?? '')])) {
            return (string) $preset['group'];
        }
        $u = (string) $uid;

        return match (true) {
            (bool) preg_match('~(stat|analy|track)~', $u) => 'statistics',
            (bool) preg_match('~(market|^ads|_ads|advert|werb)~', $u) => 'marketing',
            (bool) preg_match('~(extern|media|video|embed)~', $u) => 'media',
            (bool) preg_match('~(requir|necess|notwend|essen)~', $u) => 'necessary',
            default => 'functional',
        };
    }

    /**
     * JSON export of consent_manager 5.x writes columns with table names („rex_consent_manager_cookie.uid“)
     */
    private static function unprefix(array $data): array
    {
        foreach (['cookiegroups', 'cookies', 'domains'] as $list) {
            foreach ((array) ($data[$list] ?? []) as $i => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $clean = [];
                foreach ($row as $col => $v) {
                    $col = (string) $col;
                    $dot = strrpos($col, '.');
                    $clean[false === $dot ? $col : substr($col, $dot + 1)] = $v;
                }
                $data[$list][$i] = $clean;
            }
        }

        return $data;
    }

    /** Exactly one inline <script> → its content; plain JS stays; otherwise null */
    private static function inlineScript(string $html): ?string
    {
        $html = trim($html);
        if (!str_contains($html, '<')) {
            return $html;
        }
        if (preg_match('~^<script\b(?![^>]*\bsrc=)[^>]*>(.*)</script>$~is', $html, $m) && false === stripos($m[1], '<script')) {
            return trim($m[1]);
        }

        return null;
    }

    /** @return array{0: int, 1: string}|null */
    private static function duration(string $time): ?array
    {
        $t = trim($time);
        if ('' === $t) {
            return null;
        }
        if (preg_match('~^(session|sitzung|sitzungsende|end of session)$~i', $t)) {
            return [0, 'session'];
        }
        if (!preg_match('~^(\d+)\s*(\p{L}+)\.?$~u', $t, $m)) {
            return null;
        }
        $units = [
            'minutes' => '~^(min|minute|minuten|minutes)$~i', 'hours' => '~^(std|stunde|stunden|hour|hours)$~i',
            'days' => '~^(tag|tage|tagen|day|days)$~i', 'months' => '~^(monat|monate|monaten|month|months)$~i', 'years' => '~^(jahr|jahre|jahren|year|years)$~i',
        ];
        foreach ($units as $unit => $re) {
            if (preg_match($re, $m[2])) {
                return [(int) $m[1], $unit];
            }
        }

        return null;
    }

    /**
     * The YAML of consent_manager's cookie definitions: a list of maps with scalar values
     * („-\n name: _ga\n time: "2 Jahre"\n desc: "…"“). Anything else → null.
     *
     * @return list<array<string, string>>|null
     */
    public static function yaml(string $yaml): ?array
    {
        $out = [];
        $cur = null;
        foreach (preg_split('~\R~', $yaml) ?: [] as $line) {
            if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (preg_match('~^\s*-\s*(.*)$~', $line, $m)) {
                if (null !== $cur) {
                    $out[] = $cur;
                }
                $cur = [];
                $line = $m[1];
                if ('' === trim($line)) {
                    continue;
                }
            }
            if (null === $cur || !preg_match('~^\s*([A-Za-z_][A-Za-z0-9_-]*)\s*:\s*(.*)$~', $line, $m)) {
                return null;
            }
            $cur[$m[1]] = self::scalar($m[2]);
        }
        if (null !== $cur) {
            $out[] = $cur;
        }

        return $out;
    }

    private static function scalar(string $v): string
    {
        $v = trim($v);
        if (strlen($v) >= 2 && '"' === $v[0] && str_ends_with($v, '"')) {
            return stripcslashes(substr($v, 1, -1));
        }
        if (strlen($v) >= 2 && "'" === $v[0] && str_ends_with($v, "'")) {
            return str_replace("''", "'", substr($v, 1, -1));
        }

        return (string) preg_replace('~\s+#.*$~', '', $v);
    }
}
