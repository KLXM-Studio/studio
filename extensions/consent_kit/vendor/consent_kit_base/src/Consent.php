<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit (MIT, © KLXM Crossmedia GmbH): Consent, Frontend
declare(strict_types=1);

namespace Klxm\ConsentKitBase;


/**
 * Einstieg der Erweiterung für Website, CSP und Kits.
 *
 * Grundsätze (wie der Kern): Besucher erhalten keine Cookies und keine Tracker, solange sie nicht zugestimmt haben;
 * ohne aktiven einwilligungspflichtigen Dienst gibt es weder Hinweis noch Skript. Der Cookie „cms_consent“ entsteht
 * erst durch eine Entscheidung (JavaScript + Bestätigung per Set-Cookie vom Server). Kein Inline-Script: Konfiguration
 * als JSON-Datenblock, Code der Dienste als Dateien von der eigenen Domain, fremde Hosts erst nach Einwilligung in der CSP.
 */
final class Consent
{
    public const COOKIE = 'cms_consent';
    public const DISMISSED = 'cms_consent_dismissed';

    private static ?array $state = null;
    private static bool $stateRead = false;

    public static function enabled(): bool
    {
        return Ports::registered() && Ports::context()->enabled() && Ports::store()->ready();
    }

    /** Name of the consent cookie (hosts may keep an older name, e.g. REDAXO 5: consent_kit) */
    public static function cookieName(): string
    {
        return Config::cookie() ?? self::COOKIE;
    }

    /**
     * Own texts of the website in $lang (setting 'texts', 'intro' as shortcut) – keys as in texts(), plus group_{key} and
     * group_{key}_text for the groups
     *
     * @return array<string, string>
     */
    public static function ownTexts(string $lang): array
    {
        $s = self::settings();
        $all = (array) ($s['texts'] ?? []);
        $own = (array) ($all[$lang] ?? $all[substr($lang, 0, 2)] ?? []);
        $intro = (array) ($s['intro'] ?? []);
        if (!isset($own['intro']) && trim((string) ($intro[$lang] ?? $intro[substr($lang, 0, 2)] ?? '')) !== '') {
            $own['intro'] = (string) ($intro[$lang] ?? $intro[substr($lang, 0, 2)]);
        }
        return array_filter(array_map('strval', $own), static fn (string $t): bool => '' !== trim($t));
    }

    /** Settings merged with the defaults */
    public static function settings(): array
    {
        return array_replace(Schema::settings(Ports::store()->settings()), Config::fixedSettings());
    }

    /** Epoch: raised by „ask everybody again“ – older decisions are void (starts at 0 like the Studio extension) */
    public static function epoch(): int
    {
        return (int) Ports::store()->get('epoch', 0);
    }

    public static function bumpEpoch(): void
    {
        Ports::store()->set('epoch', self::epoch() + 1);
        self::flush();
    }

    /** Append a query string to an address that may already have one */
    public static function withQuery(string $url, string $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    /** HTML escaping (attributes and text) */
    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public static function flush(): void
    {
        Compiler::flush();
        self::$stateRead = false;
    }

    /** Gibt es auf der Domain dieser Anfrage mindestens einen aktiven, vollständigen, einwilligungspflichtigen Dienst? */
    public static function needed(?array $build = null): bool
    {
        if (!self::enabled()) return false;
        $build ??= Compiler::build();
        foreach ($build['services'] as $c) if ($c['grp'] !== 'necessary') return true;
        return false;
    }

    /**
     * Optionale Dienste der Auslieferung, die den Hinweis beim Seitenaufruf brauchen (nicht „nur Einbettung mit Platzhalter“):
     * [Schlüssel => Name]. Leer = alle aktiven optionalen Dienste holen ihre Einwilligung am Platzhalter ein.
     * Dienste ohne Prüfergebnis zählen als „braucht den Hinweis“ (sichere Seite).
     * @return array<string, string>
     */
    public static function bannerRequired(array $b): array
    {
        $out = [];
        foreach ($b['services'] as $k => $c) {
            if ($c['grp'] !== 'necessary' && ($c['_eo'] ?? ['?' => '']) !== []) $out[(string) $k] = (string) $c['name'];
        }
        return $out;
    }

    /** „Hinweis nur, wenn nötig“ greift für diese Auslieferung: Einstellung an, Dienste aktiv, alle nur über Platzhalter */
    public static function bannerless(array $b, ?array $settings = null): bool
    {
        return self::needed($b) && self::bannerOff($b, $settings ?? self::settings());
    }

    /** Entscheidung ohne Datenbank (Selbsttest): Einstellung an, mindestens ein optionaler Dienst, keiner braucht den Hinweis */
    public static function bannerOff(array $b, array $settings): bool
    {
        if (empty($settings['only_needed'])) return false;
        $optional = array_filter($b['services'], fn($c) => $c['grp'] !== 'necessary');
        return $optional !== [] && !self::bannerRequired($b);
    }

    /** Wäre auf allen Domains der Website kein Hinweis beim Seitenaufruf nötig (unabhängig von der Einstellung)? */
    public static function bannerAvoidable(): bool
    {
        if (!self::enabled()) return false;
        $any = false;
        foreach (array_keys(Compiler::domains()) as $d) {
            $b = Compiler::build((string) $d);
            if (!self::needed($b)) continue;
            if (self::bannerRequired($b)) return false;
            $any = true;
        }
        return $any;
    }

    /**
     * Services in „Necessary“ that look like they need consent (they load without asking!): foreign hosts in their code,
     * Google Consent Mode signals, or a preset of the groups statistics/marketing. [key => reason]
     *
     * @return array<string, string>
     */
    public static function necessaryIssues(array $b): array
    {
        $out = [];
        foreach ($b['services'] as $k => $c) {
            if ($c['grp'] !== 'necessary') continue;
            $preset = Presets::get((string) $k);
            $hosts = array_values(array_unique(array_merge(...array_values($c['hosts'] ?: [[]]))));
            $why = match (true) {
                $preset !== null && in_array($preset['group'] ?? '', ['statistics', 'marketing'], true) => I18n::admin('Vorlage der Gruppe „{group}“', ['group' => I18n::admin(Schema::GROUPS[$preset['group']][0])]),
                $c['gcm'] !== [] => I18n::admin('Google Consent Mode'),
                $hosts !== [] => I18n::admin('lädt von {hosts}', ['hosts' => implode(', ', $hosts)]),
                default => null,
            };
            if ($why !== null) $out[(string) $k] = $why;
        }
        return $out;
    }

    /** Health (Einrichtung): ruhiger Hinweis, wenn der Hinweis nicht nötig wäre, die Einstellung aber aus ist */
    public static function health(): array
    {
        try {
            if (!self::enabled() || !empty(self::settings()['only_needed']) || !self::bannerAvoidable()) return [];
        } catch (\Throwable) {
            return [];
        }
        return [I18n::admin('Cookie-Einwilligung: Der Hinweis beim Seitenaufruf wäre nicht nötig (nur Einbettungen mit Platzhalter aktiv) – Einstellung „Hinweis nur, wenn nötig“') => null];
    }

    // ------------------------------------------------------------------ Website

    /** Placeholder in a template for the exact position of the tags in <head> (otherwise before the first script/stylesheet) */
    public const MARKER = '<!--consent_kit-->';

    /**
     * Output filter (before the page cache): configuration as JSON + one script – only if a service needs consent.
     * $ctx: editing (bool, no banner), page (['id' => …]), loggedIn (bool), nonce (CSP nonce of the host, optional).
     */
    public static function filterHtml(string $html, array $ctx): string
    {
        if (!self::enabled() || !empty($ctx['editing']) || !str_contains($html, '</head>')) return str_replace(self::MARKER, '', $html);
        $tags = self::headTags($ctx);
        if ($tags === '') return str_replace(self::MARKER, '', $html);
        if (str_contains($html, self::MARKER)) return str_replace(self::MARKER, $tags, $html);
        // before the first script or stylesheet in <head>: runs before the (also deferred) scripts of the kit
        $head = strpos($html, '</head>');
        $first = null;
        foreach (['<script', '<link rel="stylesheet"'] as $needle) {
            $p = strpos($html, $needle);
            if ($p !== false && $p < $head && ($first === null || $p < $first)) $first = $p;
        }
        $at = $first ?? $head;
        return substr($html, 0, $at) . $tags . substr($html, $at);
    }

    /** The tags for <head> ('' when nothing needs consent) – for hosts that place them themselves */
    public static function headTags(array $ctx = []): string
    {
        if (!self::enabled()) return '';
        $b = Compiler::build();
        if (!self::needed($b)) return '';
        $cfg = self::config($b, $ctx['page'] ?? null);
        // only for logged-in editors (their pages never go into the cache): placeholders name missing/inactive services
        if (!empty($ctx['loggedIn']) && Ports::context()->canManage()) {
            $cfg['editorHint'] = Compiler::t('Nur für Redaktion sichtbar: Der Dienst „{0}“ ist nicht angelegt oder auf dieser Domain inaktiv. Anlegen bzw. aktivieren unter Verwaltung → Cookie-Einwilligung.', $b['lang']);
        }
        $cfg = Config::applyFilters($cfg, $b);
        $nonce = isset($ctx['nonce']) && '' !== (string) $ctx['nonce'] ? ' nonce="' . self::e((string) $ctx['nonce']) . '"' : '';
        return '<script type="application/json" id="cms-consent-config">'
            . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n"
            . '<script src="' . self::e(self::asset('js/consent.js')) . '" defer' . $nonce . "></script>\n";
    }

    /** Frontend-Konfiguration (steht im gecachten HTML – nichts Besucherspezifisches) */
    public static function config(array $b, ?array $page = null): array
    {
        $s = self::settings();
        $lang = $b['lang'];
        $t = fn(string $x, array $p = []) => Compiler::t($x, $lang, $p);
        $links = [];
        $quiet = false;
        foreach (['privacy' => 'Datenschutzerklärung', 'imprint' => 'Impressum'] as $k => $label) {
            [$href, $pageId] = self::legal($k, $lang);
            if ($href) $links[] = ['key' => $k, 'label' => $t($label), 'url' => $href];
            if ($pageId && $page && (int) ($page['id'] ?? 0) === $pageId) $quiet = true;
        }
        $groups = array_map(function ($g) {
            $g['services'] = array_map(fn($c) => array_diff_key($c, array_flip(['_chunks', '_accept', '_revoke', '_eo', 'default', 'grp'])), $g['services']);
            return $g;
        }, $b['groups']);
        return [
            'v' => substr($b['hash'], 0, 10), 'rev' => Compiler::revision($b), 'epoch' => self::epoch(),
            'cookie' => self::cookieName(), 'dismissKey' => self::DISMISSED, 'days' => max(1, min(400, (int) $s['days'])), 'rejectDays' => self::rejectDays($s), 'lang' => $lang,
            'endpoint' => Ports::context()->url('/consent/save'), 'code' => Ports::context()->url('/consent/js/'),
            'ui' => self::asset('js/consent-ui.mjs'), 'css' => self::withQuery(Ports::context()->url('/consent/style.css'), 'v=' . Design::version()),
            'layout' => (string) $s['layout'], 'position' => (string) $s['position'],
            'theme' => (string) $s['theme'], 'darkScope' => $s['theme'] === 'site' ? Ports::theme()->darkScope() : '',
            'dismiss' => (bool) $s['dismiss'], 'trigger' => (bool) $s['trigger'], 'reload' => (bool) $s['reload'],
            // Wann der Hinweis von selbst erscheint – unbekannte Werte fallen auf die sichere Seite (always)
            'openMode' => in_array($s['open_mode'] ?? 'always', ['always', 'on_demand', 'never'], true) ? (string) $s['open_mode'] : 'always',
            'bannerGroups' => (bool) $s['banner_groups'] && in_array($s['layout'], ['modal', 'offcanvas'], true),
            'gpc' => (string) $s['gpc'], 'quiet' => $quiet,
            // „Hinweis nur, wenn nötig“: nur Einbettungen mit Platzhalter aktiv → kein Hinweis von selbst, Einwilligung am Inhalt
            'embedOnly' => self::bannerless($b, $s),
            'gcm' => $b['gcm'] && ($s['gcm'] ?? 'auto') !== 'off' ? ['redaction' => (bool) $s['gcm_redaction'], 'passthrough' => (bool) $s['gcm_passthrough'], 'wait' => max(0, (int) $s['gcm_wait'])] : null,
            'def' => $b['default'] !== '',
            'withId' => (bool) $s['consent_id'], 'pendingKey' => 'cms_consent_pending',
            'summary' => !empty($s['summary']) ? self::summary($b) : '',
            'links' => $links, 'embeds' => (object) $b['embeds'],
            'texts' => self::texts($lang), 'groups' => $groups,
        ];
    }

    /**
     * Configuration for a preview of the banner in the admin (<consent-kit preview>): real services, texts and settings,
     * but no cookie, no log, no Consent Mode, no default code, no floating button. Without an optional service an example
     * group is added, so that switches and buttons can be judged. $lang: language of the admin (falls back to the start language).
     */
    public static function previewConfig(?string $lang = null, ?string $domain = null): array
    {
        $b = Compiler::build($domain, $lang ?? Ports::texts()->adminLanguage());
        $cfg = Config::applyFilters(self::config($b), $b);
        $cfg = array_replace($cfg, ['preview' => true, 'trigger' => false, 'gcm' => null, 'def' => false, 'quiet' => false,
            'openMode' => 'always', 'embedOnly' => false, 'reload' => false, 'withId' => false]);
        if (!array_filter($cfg['groups'], static fn(array $g): bool => !$g['required'])) {
            [$name, $desc] = Schema::GROUPS['statistics'];
            $t = fn(string $x) => Compiler::t($x, $b['lang']);
            $cfg['groups'][] = ['key' => 'statistics', 'name' => $t($name), 'description' => $t($desc), 'required' => false, 'services' => [[
                'key' => '_example', 'h' => 'x', 'name' => $t('Beispieldienst'), 'provider' => '', 'privacyUrl' => '', 'description' => '', 'items' => [],
                'gcm' => [], 'embed' => [], 'x' => false, 'head' => [], 'body' => [], 'acc' => false, 'rev' => false, 'events' => false, 'v' => '', 'hosts' => [],
            ]]];
        }
        return $cfg;
    }

    /** Privacy policy / imprint link in $lang: setting (link picker of the host) or the host's own legal pages. @return array{0: ?string, 1: ?int} */
    public static function legal(string $which, ?string $lang = null): array
    {
        $v = trim((string) (self::settings()[$which] ?? ''));
        return Ports::links()->legal($which, $v, $lang ?? Ports::texts()->currentLanguage());
    }

    /**
     * First layer in one sentence (DSK OH Digitale Dienste Rn. 53, 119): purposes, number of providers, third countries.
     * Empty when no optional service is active.
     */
    public static function summary(array $b): string
    {
        $lang = $b['lang'];
        $purposes = $providers = $third = [];
        foreach ($b['groups'] as $g) {
            if ($g['required']) continue;
            $purposes[] = $g['name'];
            foreach ($g['services'] as $c) {
                $providers[trim((string) ($c['provider'] ?: $c['name']))] = true;
                if (($c['thirdCountry'] ?? '') !== '') $third[] = (string) $c['thirdCountry'];
            }
        }
        if (!$purposes) return '';
        $n = count($providers);
        $out = Compiler::t('Zwecke: {purposes}. {providers}.', $lang, ['purposes' => implode(', ', $purposes),
            'providers' => $n === 1 ? Compiler::t('1 Anbieter', $lang) : Compiler::t('{n} Anbieter', $lang, ['n' => $n])]);
        if ($third) $out .= ' ' . Compiler::t('Einige Anbieter verarbeiten Daten außerhalb der EU bzw. des EWR ({countries}); dort kann ein geringeres Datenschutzniveau bestehen.', $lang, ['countries' => implode(', ', array_unique($third))]);
        return $out;
    }

    public static function texts(string $lang): array
    {
        return array_replace(self::defaultTexts($lang), array_intersect_key(self::ownTexts($lang), self::defaultTexts($lang)));
    }

    /** Texts of the core in $lang (without the website's own texts) */
    public static function defaultTexts(string $lang): array
    {
        $t = fn(string $x) => Compiler::t($x, $lang);
        return [
            'title' => $t('Datenschutz-Einstellungen'),
            'intro' => $t('Wir verwenden Cookies und ähnliche Technologien. Einige sind für den Betrieb der Website notwendig, andere werden nur mit Ihrer Einwilligung eingesetzt. Sie können Ihre Auswahl jederzeit über „Datenschutz-Einstellungen“ ändern oder widerrufen.'),
            'accept_all' => $t('Alle akzeptieren'), 'reject_all' => $t('Alle ablehnen'), 'settings' => $t('Einstellungen'), 'save' => $t('Auswahl speichern'),
            'close' => $t('Schließen, ohne zu entscheiden'), 'settings_title' => $t('Dienste auswählen'),
            'settings_intro' => $t('Hier können Sie jeden Dienst einzeln zulassen oder ablehnen. Notwendige Dienste sind immer aktiv.'),
            'always_active' => $t('Immer aktiv'), 'group_toggle' => $t('Alle Dienste der Gruppe „{name}“'),
            'services_count' => $t('{n} Dienste'), 'services_count_one' => $t('1 Dienst'),
            'show_details' => $t('Details anzeigen'), 'hide_details' => $t('Details ausblenden'),
            'provider' => $t('Anbieter'), 'privacy_policy' => $t('Datenschutzerklärung'), 'privacy_policy_of' => $t('Datenschutzerklärung von {name}'),
            'storage' => $t('Cookies und Speichereinträge'), 'no_items' => $t('Für diesen Dienst sind keine Einträge hinterlegt.'),
            'col_name' => $t('Name'), 'col_type' => $t('Art'), 'col_host' => $t('Domain'), 'col_duration' => $t('Laufzeit'), 'col_purpose' => $t('Zweck'),
            'trigger' => $t('Datenschutz-Einstellungen'), 'consent_info' => $t('Einwilligungs-ID: {id} · gespeichert am {date}'),
            'withdraw' => $t('Einwilligung widerrufen'),
            'withdraw_note' => $t('Ein Widerruf wirkt für die Zukunft; die bis dahin erfolgte Verarbeitung bleibt davon unberührt.'),
            'consent_info_noid' => $t('Auswahl gespeichert am {date}'),
            'third_country' => $t('Verarbeitung außerhalb der EU/des EWR'),
            'gpc_notice' => $t('Ihr Browser sendet das Signal „Global Privacy Control“. Optionale Dienste wurden deshalb nicht aktiviert.'),
            'embed_title' => $t('Externer Inhalt von {name}'),
            'embed_text' => $t('Zum Anzeigen dieses Inhalts werden Daten an {name} übertragen. Details finden Sie in den Datenschutz-Einstellungen.'),
            'embed_once' => $t('Inhalt einmal laden'), 'embed_always' => $t('{name} immer erlauben'), 'embed_settings' => $t('Datenschutz-Einstellungen öffnen'),
            'embed_unavailable' => $t('Dieser Inhalt ist derzeit nicht verfügbar.'), 'imprint' => $t('Impressum'),
            'new_tab' => $t('(öffnet in neuem Tab)'),
        ];
    }

    /** Days a decision without any optional service stays valid (setting reject_days, 0 = like days) */
    public static function rejectDays(?array $s = null): int
    {
        $s ??= self::settings();
        $r = (int) ($s['reject_days'] ?? 0);
        return max(1, min(400, $r > 0 ? $r : (int) $s['days']));
    }

    /** Public address of a file of the core (assets/…) */
    public static function asset(string $path): string
    {
        return Ports::context()->asset($path);
    }

    // ------------------------------------------------------------------ Einwilligung (Cookie dieser Anfrage)

    /** Inhalt des Cookies (nur gültige Epoche): id, e, rev, ts, a (akzeptiert: key => Fingerabdruck), r (abgelehnt) */
    public static function state(): ?array
    {
        if (self::$stateRead) return self::$state;
        self::$stateRead = true;
        self::$state = null;
        $raw = $_COOKIE[self::cookieName()] ?? null;
        if (!is_string($raw) || strlen($raw) > 4000) return null;
        $d = json_decode($raw, true);
        if (!is_array($d) || !is_string($d['id'] ?? null) || (int) ($d['e'] ?? -1) !== self::epoch()) return null;
        return self::$state = ['id' => $d['id'], 'e' => (int) $d['e'], 'rev' => (int) ($d['rev'] ?? 0), 'ts' => (int) ($d['ts'] ?? 0),
            'a' => array_map('strval', (array) ($d['a'] ?? [])), 'r' => array_map('strval', (array) ($d['r'] ?? []))];
    }

    /** Einwilligung in den Dienst (in seiner aktuellen Fassung) – notwendige Dienste: immer */
    public static function has(string $key): bool
    {
        if (!self::enabled()) return false;
        $c = Compiler::build()['services'][$key] ?? null;
        if (!$c) return false;
        if ($c['grp'] === 'necessary') return true;
        $st = self::state();
        return $st !== null && ($st['a'][$key] ?? null) === $c['h'];
    }

    /**
     * CSP-Quellen dieser Anfrage: iframe-Hosts aktiver Dienste (für den 2-Klick-Platzhalter „einmal laden“),
     * alle übrigen Hosts eines Dienstes erst, wenn der Cookie die Einwilligung in seine aktuelle Fassung enthält.
     */
    public static function cspSources(): array
    {
        if (!self::enabled() || Ports::context()->isAdmin()) return [];
        $out = [];
        $st = self::state();
        foreach (Compiler::languages() as $lang) {
            $b = Compiler::build(null, $lang);
            foreach ($b['services'] as $key => $c) {
                foreach ($c['embed'] as $h) {
                    $h = strtolower(trim((string) $h));
                    if ($h === '') continue;
                    $out['frame-src'][] = 'https://' . $h;
                    if (substr_count($h, '.') === 1) $out['frame-src'][] = 'https://*.' . $h;
                }
                $consented = $c['grp'] === 'necessary' || ($st !== null && ($st['a'][$key] ?? null) === $c['h']);
                if (!$consented) continue;
                foreach (['script' => 'script-src', 'connect' => 'connect-src', 'img' => 'img-src', 'frame' => 'frame-src'] as $k => $dir) {
                    foreach ($c['hosts'][$k] ?? [] as $h) $out[$dir][] = $h;
                }
            }
        }
        return array_map(fn($l) => array_values(array_unique($l)), $out);
    }

    /**
     * Adds the sources of {@see cspSources()} to a Content-Security-Policy of the website (for projects that send their
     * own header): directives that exist get the sources, missing fetch directives start with the sources of
     * `default-src`. Without consent the policy stays as it is.
     */
    public static function cspMerge(string $policy, ?array $sources = null): string
    {
        $sources ??= self::cspSources();
        $dirs = [];
        foreach (array_filter(array_map('trim', explode(';', $policy))) as $part) {
            $tokens = preg_split('/\s+/', $part) ?: [];
            $dirs[strtolower((string) array_shift($tokens))] = $tokens;
        }
        foreach ($sources as $dir => $list) {
            if (!isset($dirs[$dir])) {
                $dirs[$dir] = $dirs['default-src'] ?? ["'self'"];
            }
            if ($dirs[$dir] === ["'none'"]) $dirs[$dir] = [];
            $dirs[$dir] = array_values(array_unique([...$dirs[$dir], ...$list]));
        }
        return implode('; ', array_map(fn($d, $l) => trim($d . ' ' . implode(' ', $l)), array_keys($dirs), $dirs));
    }

    // ------------------------------------------------------------------ Kits

    public static function footerLinks(): array
    {
        if (!self::enabled() || !self::settings()['footer_link'] || !self::needed()) return [];
        return [['label' => I18n::site('Datenschutz-Einstellungen'), 'href' => '#cookie-einstellungen']];
    }

    public static function settingsLink(string $label = '', string $class = ''): string
    {
        if (!self::needed()) return '';
        return '<a href="#cookie-einstellungen" data-consent-open' . ($class !== '' ? ' class="' . self::e($class) . '"' : '') . '>' . self::e($label !== '' ? $label : I18n::site('Datenschutz-Einstellungen')) . '</a>';
    }

    /** Markup in <consent-embed> verpacken: erst nach Einwilligung (oder „einmal laden“) gelangt es in die Seite */
    public static function embed(string $service, string $html, array $o = []): string
    {
        if (!self::enabled()) return '';
        $b = Compiler::build();
        $c = $b['services'][$service] ?? null;
        // Nicht angelegt oder inaktiv: Platzhalter „nicht verfügbar“ ohne Inhalt – Name aus der gleichnamigen Vorlage
        if (!$c) return '<consent-embed service="' . self::e($service) . '"' . (($p = Presets::get($service)) ? ' name="' . self::e((string) $p['name']) . '"' : '') . '></consent-embed>';
        return self::embedMarkup($service, (string) $c['name'], $html, $o);
    }

    /**
     * Markup des Platzhalters (ohne Datenbank – auch für den Selbsttest). Der fremde Inhalt steht nur im inerten <template>;
     * ohne JavaScript bleibt ein Link zum Anbieter (neuer Tab) in <noscript> – aus 'link' oder der Adresse des ersten iframes
     * (YouTube/Vimeo: Seite des Videos statt des Players).
     */
    public static function embedMarkup(string $service, string $name, string $html, array $o = []): string
    {
        $title = trim((string) ($o['title'] ?? ''));
        $ratio = preg_match('~^\d{1,2}\s*/\s*\d{1,2}$~', (string) ($o['ratio'] ?? '')) ? (string) $o['ratio'] : '16/9';
        $link = trim((string) ($o['link'] ?? ''));
        if ($link === '' && preg_match('~<iframe\b[^>]*\ssrc\s*=\s*(["\'])(https://[^"\']+)\1~i', $html, $m)) $link = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
        if ($link !== '' && ($w = Ports::embeds()->watchUrl($link))) $link = $w;
        $safe = $link !== '' ? Ports::sanitizer()->safeHref($link) : '';
        $noscript = '';
        if ($safe !== '' && str_starts_with(strtolower($safe), 'https://')) {
            $noscript = '<noscript><p class="consent-embed-noscript">' . self::e(I18n::site('Externer Inhalt von {name}', null, ['name' => $name])) . ': '
                . '<a href="' . self::e($safe) . '" rel="noopener" target="_blank">' . self::e(I18n::site('{title} bei {name} öffnen', null, ['title' => $title !== '' ? $title : I18n::site('Inhalt'), 'name' => $name]))
                . ' ' . self::e(I18n::site('(öffnet in neuem Tab)')) . '</a></p></noscript>';
        }
        // Preview image behind the placeholder (e.g. a still of the video) – own path or https only, never the provider's
        // thumbnail URL before consent (that would transfer data); the host may serve it through its own proxy
        // without an own image: still of YouTube/Vimeo through the own server (setting video_poster, Thumbnails port)
        if (!array_key_exists('poster', $o) && Ports::hasThumbnails() && !empty(self::settings()['video_poster'])) $o['poster'] = Thumbnail::forHtml($html) ?? '';
        $poster = trim((string) ($o['poster'] ?? ''));
        $poster = preg_match('~^(/(?!/)|https://)[^\s"<>]+$~', $poster) ? $poster : '';
        return '<consent-embed service="' . self::e($service) . '"' . ($title !== '' ? ' label="' . self::e($title) . '"' : '') . ' ratio="' . self::e($ratio) . '"'
            . ($poster !== '' ? ' poster="' . self::e($poster) . '"' : '') . '>'
            . '<template>' . $html . '</template>' . $noscript . '</consent-embed>';
    }

    /** Services that can be embedded with a placeholder (for blocks/elements of the host): key => name */
    public static function embeddableServices(): array
    {
        $out = [];
        try {
            foreach (Config::services(true) as $s) {
                if ($s['embed_hosts'] && $s['grp'] !== 'necessary') $out[$s['skey']] = $s['name'];
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /**
     * Embeds in finished HTML (rich text, modules of other addons): <oembed> → iframe (EmbedRewriter port), then every
     * <iframe> whose host belongs to an active optional service → 2-click placeholder. Iframes inside <template>,
     * <consent-embed>, <noscript> or <textarea> and of services without consent requirement stay as they are.
     */
    public static function filterEmbeds(string $html): string
    {
        if (!self::enabled() || (!str_contains($html, '<iframe') && !str_contains($html, '<oembed'))) return $html;
        $html = Ports::embeds()->rewrite($html);
        $b = Compiler::build();
        $map = [];
        foreach ($b['services'] as $k => $c) {
            if ($c['grp'] !== 'necessary') foreach ($c['embed'] as $h) $map[strtolower((string) $h)] = (string) $k;
        }
        if (!$map) return $html;
        $parts = preg_split('~(<(template|consent-embed|noscript|textarea)\b.*?</\2\s*>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $out = '';
        for ($i = 0, $n = count($parts); $i < $n; $i++) {
            if ($i % 3 === 1) { $out .= $parts[$i]; continue; }
            if ($i % 3 === 2) continue;
            $out .= (string) preg_replace_callback('~<iframe\b[^>]*\ssrc\s*=\s*(["\'])(https://[^"\']+)\1[^>]*>\s*</iframe>~i', static function (array $m) use ($map): string {
                $host = strtolower((string) parse_url(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5), PHP_URL_HOST));
                foreach ($map as $h => $key) {
                    if ($host === $h || str_ends_with($host, '.' . $h)) {
                        $title = preg_match('~\stitle\s*=\s*(["\'])(.*?)\1~i', $m[0], $t) ? html_entity_decode($t[2], ENT_QUOTES | ENT_HTML5) : '';
                        return self::embed($key, $m[0], ['title' => $title]);
                    }
                }
                return $m[0];
            }, $parts[$i]);
        }
        return $out;
    }

    /**
     * Overview of the services for the privacy policy (all active services of the domain, grouped, with provider,
     * purpose, third country, privacy policy and storage entries) – plain HTML with classes consent-overview__*.
     */
    public static function overview(?string $lang = null): string
    {
        if (!self::enabled()) return '';
        $b = Compiler::build(null, $lang);
        $t = self::texts($b['lang']);
        $h = '<div class="consent-overview">';
        foreach ($b['groups'] as $g) {
            $h .= '<section class="consent-overview__group"><h3>' . self::e($g['name']) . '</h3><p>' . self::e($g['description']) . '</p>';
            foreach ($g['services'] as $s) {
                $h .= '<div class="consent-overview__service"><h4>' . self::e($s['name']) . '</h4>' . ($s['description'] !== '' ? '<p>' . self::e($s['description']) . '</p>' : '') . '<dl>';
                if ($s['provider'] !== '') $h .= '<dt>' . self::e($t['provider']) . '</dt><dd>' . self::e($s['provider']) . '</dd>';
                if (($s['thirdCountry'] ?? '') !== '') $h .= '<dt>' . self::e($t['third_country']) . '</dt><dd>' . self::e($s['thirdCountry']) . '</dd>';
                if ($s['privacyUrl'] !== '' && ($u = Ports::sanitizer()->safeHref($s['privacyUrl'])) !== '') {
                    $h .= '<dt>' . self::e($t['privacy_policy']) . '</dt><dd><a href="' . self::e($u) . '" rel="noopener" target="_blank">' . self::e(I18n::site('Datenschutzerklärung von {name}', $b['lang'], ['name' => $s['name']])) . ' <span class="consent-overview__sr">' . self::e($t['new_tab']) . '</span></a></dd>';
                }
                $h .= '</dl>';
                if ($s['items']) {
                    $h .= '<table class="consent-overview__items"><caption>' . self::e($t['storage']) . '</caption><thead><tr><th scope="col">' . self::e($t['col_name']) . '</th><th scope="col">' . self::e($t['col_type']) . '</th><th scope="col">' . self::e($t['col_host']) . '</th><th scope="col">' . self::e($t['col_duration']) . '</th><th scope="col">' . self::e($t['col_purpose']) . '</th></tr></thead><tbody>';
                    foreach ($s['items'] as $it) {
                        $h .= '<tr><td>' . self::e($it['name']) . '</td><td>' . self::e($it['typeLabel']) . '</td><td>' . self::e($it['host']) . '</td><td>' . self::e($it['duration']) . '</td><td>' . self::e($it['purpose']) . '</td></tr>';
                    }
                    $h .= '</tbody></table>';
                }
                $h .= '</div>';
            }
            $h .= '</section>';
        }
        return $h . '</div>';
    }

    /** Passt der Host der URL zu den Einbettungs-Domains des Dienstes? (Subdomains zählen mit) */
    public static function urlFits(string $url, array $hosts): bool
    {
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($h === '' || !str_starts_with(strtolower($url), 'https://')) return false;
        foreach ($hosts as $x) {
            $x = strtolower(trim((string) $x));
            if ($x !== '' && ($h === $x || str_ends_with($h, '.' . $x))) return true;
        }
        return false;
    }

    // ------------------------------------------------------------------ Status (CLI, Verwaltung)

    public static function statusLines(): array
    {
        $out = ['Website: ' . Ports::context()->siteKey() . ' · consent ' . (Ports::context()->enabled() ? 'on' : 'off')];
        if (!self::enabled()) return $out;
        foreach (Compiler::domains() as $d => $label) {
            $b = Compiler::build($d);
            $out[] = "Domain $label: " . count($b['services']) . ' aktive Dienste' . (!self::needed($b) ? ' – kein Hinweis (nichts einwilligungspflichtig)'
                : (self::bannerless($b) ? ' – kein Hinweis beim Seitenaufruf (nur Einbettungen mit Platzhalter, „Hinweis nur, wenn nötig“)'
                : ' – Hinweis wird angezeigt' . (($req = self::bannerRequired($b)) ? ' (wegen: ' . implode(', ', $req) . ')' : '')));
            foreach (self::necessaryIssues($b) as $k => $why) {
                $out[] = '  WARNUNG: „Notwendig“ lädt ohne Einwilligung – ' . $k . ': ' . $why;
            }
            foreach ($b['services'] as $k => $c) {
                $hosts = array_values(array_unique(array_merge(...array_values($c['hosts']))));
                $out[] = sprintf('  %-22s %-12s fp=%s  %s  CSP nach Einwilligung: %s', $k, $c['grp'], $c['h'], ($c['_eo'] ?? ['?']) === [] ? 'Platzhalter' : 'Hinweis   ', $hosts ? implode(' ', $hosts) : "nur 'self'");
            }
        }
        $out[] = 'Protokoll: ' . Log::count() . ' Einträge, Aufbewahrung ' . ((int) self::settings()['retention'] ?: '∞') . ' Tage';
        return $out;
    }
}
