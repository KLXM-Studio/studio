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

    /** HTML-Filter (vor dem Seiten-Cache): Konfiguration als JSON + ein Skript – nur wenn ein Dienst Einwilligung braucht */
    public static function filterHtml(string $html, array $ctx): string
    {
        if (!self::enabled() || !empty($ctx['editing']) || !str_contains($html, '</head>')) return $html;
        $b = Compiler::build();
        if (!self::needed($b)) return $html;
        $cfg = self::config($b, $ctx['page'] ?? null);
        // Nur für Angemeldete (deren Seiten nie im Cache landen): Platzhalter nennen Dienste, die fehlen oder inaktiv sind
        if (!empty($ctx['loggedIn']) && Ports::context()->canManage()) {
            $cfg['editorHint'] = Compiler::t('Nur für Redaktion sichtbar: Der Dienst „{0}“ ist nicht angelegt oder auf dieser Domain inaktiv. Anlegen bzw. aktivieren unter Verwaltung → Cookie-Einwilligung.', $b['lang']);
        }
        $tags = '<script type="application/json" id="cms-consent-config">'
            . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n"
            . '<script src="' . self::e(self::asset('js/consent.js')) . '" defer></script>' . "\n";
        // Vor dem ersten Skript bzw. Stylesheet im <head>: läuft damit vor den (ebenfalls verzögerten) Kit-Skripten
        $head = strpos($html, '</head>');
        $first = null;
        foreach (['<script', '<link rel="stylesheet"'] as $needle) {
            $p = strpos($html, $needle);
            if ($p !== false && $p < $head && ($first === null || $p < $first)) $first = $p;
        }
        $at = $first ?? $head;
        return substr($html, 0, $at) . $tags . substr($html, $at);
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
            'cookie' => self::COOKIE, 'dismissKey' => self::DISMISSED, 'days' => max(1, min(400, (int) $s['days'])), 'lang' => $lang,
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
            'gcm' => $b['gcm'] ? ['redaction' => (bool) $s['gcm_redaction'], 'passthrough' => (bool) $s['gcm_passthrough'], 'wait' => max(0, (int) $s['gcm_wait'])] : null,
            'def' => $b['default'] !== '',
            'withId' => (bool) $s['consent_id'], 'pendingKey' => 'cms_consent_pending',
            'summary' => !empty($s['summary']) ? self::summary($b) : '',
            'links' => $links, 'embeds' => (object) $b['embeds'],
            'texts' => self::texts($lang), 'groups' => $groups,
        ];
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
        $t = fn(string $x) => Compiler::t($x, $lang);
        $own = (array) (self::settings()['intro'] ?? []);
        $intro = trim((string) ($own[$lang] ?? $own[substr($lang, 0, 2)] ?? ''));
        return [
            'title' => $t('Datenschutz-Einstellungen'),
            'intro' => $intro !== '' ? $intro : $t('Wir verwenden Cookies und ähnliche Technologien. Einige sind für den Betrieb der Website notwendig, andere werden nur mit Ihrer Einwilligung eingesetzt. Sie können Ihre Auswahl jederzeit über „Datenschutz-Einstellungen“ ändern oder widerrufen.'),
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
        $raw = $_COOKIE[self::COOKIE] ?? null;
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
        return '<consent-embed service="' . self::e($service) . '"' . ($title !== '' ? ' label="' . self::e($title) . '"' : '') . ' ratio="' . self::e($ratio) . '">'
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
