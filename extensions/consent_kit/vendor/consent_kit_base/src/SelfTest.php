<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * php bin/console consent:selftest – ohne Datenbankänderung: Merkmal „nur Einbettung mit Platzhalter“ der Vorlagen, Gründe
 * am fertigen Dienst, Entscheidung „Hinweis ja/nein“ je Dienst-Konstellation, Platzhalter-HTML ohne fremde Adressen vor der
 * Einwilligung (nur im inerten <template> bzw. als Link in <noscript>).
 */
final class SelfTest
{
    private int $fail = 0;
    private int $ok = 0;

    private const EMBED_ONLY = ['youtube', 'vimeo', 'google_maps', 'openstreetmap', 'spotify', 'soundcloud', 'instagram', 'facebook', 'x_twitter', 'tiktok', 'podigee', 'microsoft_forms'];
    private const NEEDS_BANNER = ['google_analytics', 'matomo', 'google_tag_manager', 'meta_pixel', 'google_ads', 'hotjar', 'google_recaptcha', 'google_fonts', 'calendly', 'paypal', 'google_analytics_gtm'];

    public static function run(): int
    {
        $t = new self();
        $t->presets();
        $t->compiled();
        $t->banner();
        $t->markup();
        if (Ports::registered() && Ports::store() instanceof Testing\MemoryPorts) {
            $t->http(Ports::store());
            $t->config();
            $t->legal(Ports::store());
        }
        echo "\nconsent:selftest: {$t->ok} ok, {$t->fail} Fehler\n";
        return $t->fail ? 1 : 0;
    }

    private function check(bool $cond, string $label): void
    {
        if ($cond) {
            $this->ok++;
            echo "  ok     $label\n";
        } else {
            $this->fail++;
            echo "  FEHLER $label\n";
        }
    }

    private function presets(): void
    {
        echo "Vorlagen (Presets::embedOnly)\n";
        foreach (self::EMBED_ONLY as $k) {
            $p = Presets::get($k);
            $this->check($p !== null && Presets::embedOnly($p), "$k gilt als „nur Einbettung mit Platzhalter“");
        }
        foreach (self::NEEDS_BANNER as $k) {
            $p = Presets::get($k);
            $this->check($p !== null && !Presets::embedOnly($p), "$k braucht den Hinweis");
        }
        $this->check(Presets::embedOnly(['group' => 'functional', 'embed_hosts' => ['example.org'], 'embed_only' => true]), 'ausdrückliches embed_only in der Vorlage gilt');
        $this->check(!Presets::embedOnly(['group' => 'media', 'embed_hosts' => ['example.org'], 'embed_only' => false]), 'embed_only: false überschreibt die Ableitung');
    }

    /** Dienst aus der Vorlage mit ausgefüllten Angaben fertig auflösen */
    private static function compile(string $key, array $over = []): ?array
    {
        $s = Presets::toService($key);
        if (!$s) return null;
        foreach ($s['param_defs'] as $d) $s['params'][(string) $d['key']] = (string) (($d['placeholder'] ?? '') ?: 'test123');
        $s = $over + $s + ['id' => 0];
        return Compiler::compile($s, 'main', 'de');
    }

    private function compiled(): void
    {
        echo "Fertige Dienste (Compiler::embedOnlyIssues)\n";
        foreach (self::EMBED_ONLY as $k) {
            $c = self::compile($k);
            $this->check($c !== null && $c['_eo'] === [], "$k: kein Grund für den Hinweis" . ($c && $c['_eo'] ? ' (' . implode('; ', $c['_eo']) . ')' : ''));
        }
        // Auch mit gesetztem Merkmal: Statistik/Marketing erzwingt den Hinweis
        foreach (['google_analytics', 'matomo', 'meta_pixel'] as $k) {
            $c = self::compile($k, ['embed_only' => true, 'embed_hosts' => ['example.org']]);
            $this->check($c !== null && isset($c['_eo']['group']), "$k mit Merkmal: trotzdem Hinweis (Gruppe)");
        }
        $c = self::compile('youtube', ['html_body' => '<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>']);
        $this->check($c !== null && isset($c['_eo']['code']), 'YouTube mit fremdem Code (googletagmanager.com): Hinweis');
        $c = self::compile('instagram');
        $this->check($c !== null && $c['_eo'] === [] && $c['x'], 'Instagram: embed.js vom Anbieter der Einbettung zählt nicht als fremder Code');
        $c = self::compile('youtube', ['gcm' => ['ad_storage']]);
        $this->check($c !== null && isset($c['_eo']['gcm']), 'YouTube mit Consent Mode: Hinweis');
        $c = self::compile('youtube', ['js_default' => 'window.x = 1;']);
        $this->check($c !== null && isset($c['_eo']['default']), 'YouTube mit Code vor der Einwilligung: Hinweis');
        $c = self::compile('youtube', ['embed_only' => false]);
        $this->check($c !== null && isset($c['_eo']['flag']), 'eigener Dienst ohne Merkmal: Hinweis');
        $c = self::compile('youtube', ['embed_hosts' => []]);
        $this->check($c !== null && isset($c['_eo']['embed']), 'ohne Domains eingebetteter Inhalte: Hinweis');
    }

    private function banner(): void
    {
        echo "Hinweis beim Seitenaufruf je Konstellation (Consent::bannerOff)\n";
        $svc = fn(string $grp, array $eo = []) => ['grp' => $grp, 'name' => $grp, '_eo' => $eo];
        $on = ['only_needed' => true];
        $off = ['only_needed' => false];
        $only = ['services' => ['youtube' => $svc('media')]];
        $mixed = ['services' => ['youtube' => $svc('media'), 'matomo' => $svc('statistics', ['group' => 'x'])]];
        $many = ['services' => ['youtube' => $svc('media'), 'google_maps' => $svc('media'), 'instagram' => $svc('media')]];
        $nothing = ['services' => ['own' => $svc('necessary', ['flag' => 'x'])]];
        $this->check(Consent::bannerOff($only, $on), 'nur YouTube, Einstellung an → kein Hinweis');
        $this->check(Consent::bannerOff($many, $on), 'YouTube + Karte + Instagram (alle Platzhalter) → kein Hinweis');
        $this->check(!Consent::bannerOff($mixed, $on), 'YouTube + Matomo → Hinweis');
        $this->check(Consent::bannerRequired($mixed) === ['matomo' => 'statistics'], 'der auslösende Dienst wird genannt');
        $this->check(!Consent::bannerOff($only, $off), 'nur YouTube, Einstellung aus → Hinweis wie bisher');
        $this->check(!Consent::bannerOff($nothing, $on), 'nur notwendige Dienste → nichts zu entscheiden');
        $this->check(!Consent::bannerOff(['services' => ['x' => ['grp' => 'media', 'name' => 'x']]], $on), 'Dienst ohne Prüfergebnis → Hinweis (sichere Seite)');
        $this->check(Consent::bannerOff($only, Schema::SETTING_DEFAULTS), 'Standard der Einstellung: an (nur YouTube → kein Hinweis)');
    }

    private function markup(): void
    {
        echo "Platzhalter-HTML vor der Einwilligung (Consent::embedMarkup)\n";
        $html = Consent::embedMarkup('youtube', 'YouTube', '<iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk?rel=0" title="Film"></iframe>', ['title' => 'Film']);
        $outside = (string) preg_replace(['~<template>.*?</template>~s', '~<noscript>.*?</noscript>~s'], '', $html);
        $this->check(!preg_match('~https?://|//[a-z0-9.-]+\.[a-z]{2,}~i', $outside), 'außerhalb von <template>/<noscript> keine fremde Adresse');
        $this->check(!str_contains($html, 'ytimg') && !preg_match('~<img\b~i', $html), 'kein Vorschaubild (ytimg) im Platzhalter');
        $this->check((bool) preg_match('~<noscript><p[^>]*>.*<a href="https://www\.youtube\.com/watch\?v=abcdefghijk" rel="noopener" target="_blank">~s', $html), 'ohne JavaScript: Link zur Video-Seite bei YouTube (neuer Tab)');
        $tpl = (string) preg_replace('~^.*?<template>(.*)</template>.*$~s', '$1', $html);
        $this->check(str_contains($tpl, 'youtube-nocookie.com/embed/'), 'Inhalt steht unverändert im <template> (lädt erst nach Klick)');
        $map = Consent::embedMarkup('google_maps', 'Google Maps', '<iframe src="https://www.google.com/maps/embed?pb=1&amp;x=2"></iframe>');
        $this->check(str_contains($map, 'href="https://www.google.com/maps/embed?pb=1&amp;x=2"'), 'Karte: Link aus der iframe-Adresse (korrekt maskiert)');
        $bad = Consent::embedMarkup('x', 'X', '<iframe src="javascript:alert(1)"></iframe>', ['link' => 'javascript:alert(1)']);
        $this->check(!str_contains($bad, '<noscript>'), 'unsichere Adresse: kein Link');
    }

    /** Endpoints with the ports in memory: save (origin, log, cookie), code of a service, stylesheet */
    private function http(Testing\MemoryPorts $p): void
    {
        echo "Endpunkte (Http) mit MemoryPorts\n";
        foreach (['matomo', 'youtube'] as $k) {
            $s = Presets::toService($k);
            foreach ($s['param_defs'] as $d) $s['params'][(string) $d['key']] = (string) (($d['placeholder'] ?? '') ?: 'test123');
            $s['active'] = true;
            $p->saveService(0, $s);
        }
        Consent::flush();
        $same = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
        [$st, $h, $body] = Http::save(['action' => 'custom', 'accepted' => ['matomo', 'unknown'], 'lang' => 'de'], $same, 'example.org', true);
        $d = json_decode($body, true);
        $this->check($st === 200 && ($d['ok'] ?? false) === true, 'Speichern von der eigenen Seite → 200');
        $this->check(array_keys((array) ($d['state']['a'] ?? [])) === ['matomo'], 'nur aktive optionale Dienste werden übernommen');
        $this->check(str_contains($h['Set-Cookie'] ?? '', Consent::COOKIE . '=') && str_contains($h['Set-Cookie'], 'Secure'), 'Cookie per Set-Cookie (Secure)');
        $this->check($p->logCount() === 1 && $p->log[0]['accepted'] === ['matomo'] && !isset($p->log[0]['ip']), 'Protokoll ohne IP-Adresse');
        [$st] = Http::save(['action' => 'custom'], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'example.org', true);
        $this->check($st === 403, 'fremde Seite → 403');
        [$st] = Http::save(['action' => 'custom'], ['HTTP_ORIGIN' => 'https://evil.example'], 'example.org', true);
        $this->check($st === 403, 'fremder Origin (ältere Browser) → 403');
        [$st, , $body] = Http::save(['action' => 'withdraw'], $same, 'example.org', false);
        $this->check($st === 200 && json_decode($body, true)['state'] === null, 'Widerruf → kein Zustand');
        $b = Compiler::build('main', 'de');
        [$st, $h, $js] = Http::code('matomo.0.js', ['v' => 'x']);
        $this->check($st === 200 && $js === $b['services']['matomo']['_chunks'][0] . "\n" && str_contains($h['Cache-Control'], 'immutable') && isset($h['ETag']), 'Inline-Code eines Dienstes als eigene Datei');
        [$st] = Http::code('matomo.9.js', []);
        $this->check($st === 404, 'nicht vorhandener Teil → 404');
        [$st] = Http::code('../etc.a.js', []);
        $this->check($st === 404, 'ungültiger Dateiname → 404');
        [$st, $h, $css] = Http::style([]);
        $this->check($st === 200 && str_contains($css, '--_bg') && str_starts_with($h['Content-Type'], 'text/css'), 'Stylesheet mit Variablen');
    }

    /** Configuration in code: wins over the database, own services, fixed settings */
    private function config(): void
    {
        echo "Konfiguration im Code (Config)\n";
        Config::service('matomo', ['params' => ['matomo_url' => 'https://code.example.net/', 'site_id' => '9']]);
        Config::service('own_chat', ['name' => 'Chat', 'group' => 'functional', 'html_head' => '<script src="https://chat.example.net/w.js"></script>']);
        Config::settings(['layout' => 'bar', 'unknown' => 'x']);
        $b = Compiler::build('main', 'de');
        $this->check(in_array('https://code.example.net', $b['services']['matomo']['hosts']['script'] ?? [], true), 'Dienst aus dem Code schlägt die Datenbank (gleicher Schlüssel)');
        $this->check(isset($b['services']['own_chat']) && $b['services']['own_chat']['grp'] === 'functional', 'eigener Dienst aus dem Code ist aktiv');
        $this->check(Consent::settings()['layout'] === 'bar' && !isset(Consent::settings()['unknown']), 'Einstellung aus dem Code gilt, unbekannte Schlüssel entfallen');
        Config::service('own_chat', ['name' => 'Chat', 'group' => 'functional', 'active' => false]);
        $this->check(!isset(Compiler::build('main', 'de')['services']['own_chat']), 'Dienst aus dem Code mit active: false wird nicht ausgeliefert');
        Config::reset();
        $this->check(Consent::settings()['layout'] === Schema::SETTING_DEFAULTS['layout'], 'ohne Code wieder die gespeicherten Werte');
    }

    /** Rules from the legal checklist (docs/rechtliches.md of consent_kit) */
    private function legal(Testing\MemoryPorts $p): void
    {
        echo "Rechtliche Vorgaben (DSK OH Digitale Dienste)\n";
        $same = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
        [, , $body] = Http::save(['action' => 'accept_all', 'accepted' => ['matomo'], 'id' => '11111111-1111-4111-8111-111111111111'], $same, 'example.org', true);
        $this->check(json_decode($body, true)['state']['id'] === '', 'Standard: keine ID im Cookie (Rn. 84)');
        $this->check(end($p->log)['consent_id'] !== '11111111-1111-4111-8111-111111111111', 'Protokoll: eigene, nicht verknüpfbare ID je Eintrag');
        $p->settings['consent_id'] = true;
        Consent::flush();
        [, , $body] = Http::save(['action' => 'accept_all', 'accepted' => ['matomo'], 'id' => '11111111-1111-4111-8111-111111111111'], $same, 'example.org', true);
        $this->check(json_decode($body, true)['state']['id'] === '11111111-1111-4111-8111-111111111111', 'Einstellung „ID im Cookie“ an: ID bleibt erhalten');
        unset($p->settings['consent_id']);
        Consent::flush();
        $n = $p->logCount();
        [$st, $h, $body] = Http::save(['action' => 'embed_once', 'accepted' => ['youtube']], $same, 'example.org', true);
        $this->check($st === 200 && !isset($h['Set-Cookie']) && $p->logCount() === $n + 1 && end($p->log)['action'] === 'embed_once', '„Einmal laden“ wird protokolliert, ohne Cookie');
        $b = Compiler::build('main', 'de');
        $this->check(str_contains(Consent::summary($b), 'Statistik') && str_contains(Consent::summary($b), 'Anbieter'), 'erste Ebene nennt Zwecke und Zahl der Anbieter (Rn. 53)');
        $rev = $p->findRevision(Compiler::revision($b));
        $this->check(isset($rev['snapshot']['shown']['texts']['intro'], $rev['snapshot']['shown']['layout']['layout']), 'Nachweis: Texte und Darstellung im Stand gespeichert (Rn. 85)');
        $this->check(str_contains(Consent::texts('de')['withdraw_note'], 'Zukunft'), 'Hinweis: Widerruf wirkt für die Zukunft (Art. 7 Abs. 3 DSGVO)');
        $p->settings['intro'] = ['de' => 'Eigener Text.'];
        Consent::flush();
        $this->check(Consent::texts('de')['intro'] === 'Eigener Text.' && Consent::texts('en')['intro'] !== 'Eigener Text.', 'eigener Einleitungstext je Sprache');
        unset($p->settings['intro']);
        $issues = Consent::necessaryIssues(['services' => ['matomo' => ['grp' => 'necessary', 'gcm' => [], 'hosts' => ['script' => ['https://stats.example.org']]]]]);
        $this->check(isset($issues['matomo']), 'Warnung: Statistik-Dienst in „Notwendig“');
        $this->check(Consent::necessaryIssues(['services' => ['own' => ['grp' => 'necessary', 'gcm' => [], 'hosts' => []]]]) === [], 'eigener notwendiger Dienst ohne fremde Hosts: keine Warnung');
    }
}
