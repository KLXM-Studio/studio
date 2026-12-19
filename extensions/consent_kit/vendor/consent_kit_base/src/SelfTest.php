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
            $t->preview();
            $t->legal(Ports::store());
            $t->hosts(Ports::store());
            $t->embeds();
            $t->thumbnails();
            $t->bareList();
            $t->tools(Ports::store());
            $t->codeGuard(Ports::store());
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
        $this->check(str_contains($h['Set-Cookie'], 'Max-Age=' . (365 * 86400)), 'Zustimmung: Laufzeit „days“');
        Config::settings(['reject_days' => 183]);
        Consent::flush();
        [, $h] = Http::save(['action' => 'reject_all', 'lang' => 'de'], $same, 'example.org', true);
        $this->check(str_contains($h['Set-Cookie'] ?? '', 'Max-Age=' . (183 * 86400)), 'reine Ablehnung: eigene Laufzeit „reject_days“ (Digital Omnibus)');
        Config::settings(['reject_days' => 0]);
        Consent::flush();
        $p->log = [];
        [, $h] = Http::save(['action' => 'reject_all', 'lang' => 'de'], $same, 'example.org', true);
        $this->check(str_contains($h['Set-Cookie'] ?? '', 'Max-Age=' . (365 * 86400)), 'reject_days 0 = wie „days“');
        $p->log = [];
        [$st, $h] = Http::save(['action' => 'custom', 'accepted' => ['matomo'], 'lang' => 'de'], $same, 'example.org', true);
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

    /** Preview of the banner in the admin (Consent::previewConfig): never writes, real texts, example without optional services */
    private function preview(): void
    {
        echo "Vorschau im Backend (Consent::previewConfig)\n";
        $c = Consent::previewConfig('de', 'main');
        $this->check($c['preview'] === true && $c['trigger'] === false && $c['gcm'] === null && $c['def'] === false && $c['withId'] === false, 'Vorschau: kein Cookie/Protokoll, kein Consent Mode, kein Standard-Code');
        $this->check(($c['texts']['accept_all'] ?? '') === Consent::texts('de')['accept_all'] && str_contains((string) $c['css'], 'style.css'), 'Vorschau: Texte und Stylesheet der Website');
        $this->check(Consent::previewConfig('en', 'main')['texts']['accept_all'] === 'Accept all', 'Vorschau in der Sprache des Backends');
        Config::filter(static function (array $cfg): array {
            $cfg['groups'] = array_values(array_filter($cfg['groups'], static fn(array $g): bool => $g['required']));
            return $cfg;
        });
        $c = Consent::previewConfig('de', 'main');
        Config::reset();
        $opt = array_values(array_filter($c['groups'], static fn(array $g): bool => !$g['required']));
        $this->check(count($opt) === 1 && $opt[0]['services'][0]['key'] === '_example', 'ohne optionalen Dienst: Beispielgruppe zur Ansicht');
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

    /** What hosts need (REDAXO 5/6, Studio): cookie name, own texts, languages of purposes, hooks, marker, nonce */
    private function hosts(Testing\MemoryPorts $p): void
    {
        echo "Für die Hüllen (Cookie-Name, Texte, Haken, Ausgabe)\n";
        Config::cookie('consent_kit');
        [, $h] = Http::save(['action' => 'accept_all', 'accepted' => ['matomo']], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'example.org', true);
        $this->check(str_starts_with($h['Set-Cookie'] ?? '', 'consent_kit='), 'Cookie-Name einstellbar (REDAXO 5 behält „consent_kit“)');
        Config::reset();
        $p->settings['texts'] = ['de' => ['accept_all' => 'Einverstanden', 'group_statistics' => 'Reichweitenmessung', 'unknown_key' => 'x']];
        Consent::flush();
        $b = Compiler::build('main', 'de');
        $names = array_column($b['groups'], 'name', 'key');
        $this->check(Consent::texts('de')['accept_all'] === 'Einverstanden' && !isset(Consent::texts('de')['unknown_key']), 'eigene Texte je Sprache, unbekannte Schlüssel entfallen');
        $this->check(($names['statistics'] ?? '') === 'Reichweitenmessung', 'eigener Name einer Gruppe');
        unset($p->settings['texts']);
        Consent::flush();
        $nl = Compiler::build('main', 'nl');
        $p->languages = ['de', 'en', 'nl'];
        Consent::flush();
        $nl = Compiler::build('main', 'nl');
        $purposes = array_column($nl['services']['matomo']['items'] ?? [], 'purpose');
        $this->check($purposes !== [] && $purposes[0] !== '' && $purposes[0] !== ($b['services']['matomo']['items'][0]['purpose'] ?? null), 'Zweck der Speichereinträge auch auf Niederländisch');
        $p->languages = ['de', 'en'];
        $seen = [];
        Config::listen(function (array $row) use (&$seen): void { $seen[] = $row['action']; });
        Config::filter(fn (array $cfg): array => ['layout' => 'bar'] + $cfg);
        Http::save(['action' => 'reject_all'], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'example.org', true);
        $this->check($seen === ['reject_all'], 'Haken nach dem Speichern (z. B. CONSENT_KIT_SAVED)');
        [$st, $h] = Http::save(['action' => 'accept_all', 'accepted' => ['matomo'], 'replay' => true], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'example.org', true);
        $this->check($st === 200 && !isset($h['Set-Cookie']), 'nachgereichte Entscheidung: nur Protokoll, kein Cookie');
        $tags = Consent::headTags(['nonce' => 'abc']);
        $this->check(str_contains($tags, 'nonce="abc"') && str_contains($tags, '"layout":"bar"'), 'Nonce am Skript, Filter der Konfiguration (z. B. CONSENT_KIT_CONFIG)');
        $html = Consent::filterHtml('<html><head><title>x</title>' . Consent::MARKER . '<script src="a.js"></script></head><body></body></html>', []);
        $this->check(strpos($html, 'cms-consent-config') < strpos($html, 'a.js') && !str_contains($html, Consent::MARKER), 'Platzmarke im Template bestimmt die Stelle');
        Config::reset();
        $p->settings['gcm'] = 'off';
        Consent::flush();
        $this->check(Consent::config(Compiler::build('main', 'de'))['gcm'] === null, 'Consent Mode abschaltbar');
        unset($p->settings['gcm']);
        Consent::flush();
    }

    /** Embeds in finished HTML and the overview for the privacy policy */
    private function embeds(): void
    {
        echo "Einbettungen und Übersicht\n";
        $html = '<p>Video:</p><oembed url="https://www.youtube.com/watch?v=abcdefghijk"></oembed><iframe src="https://www.example.net/x"></iframe><template><iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk"></iframe></template>';
        $out = Consent::filterEmbeds($html);
        $this->check(str_contains($out, '<consent-embed service="youtube"') && substr_count($out, '<consent-embed') === 1, '<oembed> von YouTube → Platzhalter');
        $this->check(str_contains($out, '<iframe src="https://www.example.net/x"></iframe>'), 'unbekannter Anbieter bleibt unverändert');
        $this->check(substr_count($out, '<template>') === 2, 'Inhalt in <template> wird nicht doppelt verpackt');
        $p = Consent::embedMarkup('youtube', 'YouTube', '<iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk"></iframe>', ['poster' => '/media/still.jpg']);
        $this->check(str_contains($p, ' poster="/media/still.jpg"'), 'Vorschaubild (poster) aus eigener Adresse');
        $q = Consent::embedMarkup('youtube', 'YouTube', '<iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk"></iframe>', ['poster' => 'javascript:alert(1)']);
        $r = Consent::embedMarkup('youtube', 'YouTube', '<iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk"></iframe>', ['poster' => '//evil.example/x.jpg']);
        $this->check(!str_contains($q, 'poster=') && !str_contains($r, 'poster='), 'unsicheres Vorschaubild wird verworfen');
        $ov = Consent::overview('de');
        $this->check(str_contains($ov, 'consent-overview') && str_contains($ov, 'Matomo') && str_contains($ov, '<table'), 'Übersicht der Dienste mit Speichereinträgen');
    }

    /** Stills of YouTube/Vimeo through the own server (optional Thumbnails port) – with a fake port, without network */
    private function thumbnails(): void
    {
        echo "Vorschaubilder von Videos (Proxy)\n";
        $iframe = '<iframe src="https://www.youtube-nocookie.com/embed/abcdefghijk"></iframe>';
        Ports::registerThumbnails(null);
        $this->check(!str_contains(Consent::embedMarkup('youtube', 'YouTube', $iframe), 'poster='), 'ohne Port kein automatisches Vorschaubild');
        $jpeg = hex2bin('ffd8ffc000110802d0050003012200021101031101ffd9');
        $port = new class($jpeg) implements Port\Thumbnails {
            public string $dir;
            /** @var list<string> */
            public array $calls = [];
            public function __construct(private string $jpeg) { $this->dir = sys_get_temp_dir() . '/consent_kit_base-thumbs-' . getmypid() . '/'; }
            public function directory(): string { return $this->dir; }
            public function fileUrl(string $name): string { return '/thumbs/' . $name; }
            public function endpointUrl(string $video, string $signature): string { return '/consent/thumb?v=' . rawurlencode($video) . '&s=' . $signature; }
            public function secret(): string { return 'selftest'; }
            public function download(string $url): ?string { $this->calls[] = $url; return str_contains($url, 'i.ytimg.com') ? $this->jpeg : null; }
        };
        Ports::registerThumbnails($port);
        $this->check(Thumbnail::parse('https://youtu.be/abcdefghijk?t=3') === ['youtube', 'abcdefghijk'] && Thumbnail::parse('https://player.vimeo.com/video/123456789') === ['vimeo', '123456789'], 'Video-Adressen erkannt (YouTube, Vimeo)');
        $m = Consent::embedMarkup('youtube', 'YouTube', $iframe);
        $this->check(1 === preg_match('~ poster="/consent/thumb\?v=youtube%3Aabcdefghijk&amp;s=[0-9a-f]{16}"~', $m), 'Platzhalter zeigt auf den signierten Endpunkt');
        $this->check(!str_contains(Consent::embedMarkup('youtube', 'YouTube', $iframe, ['poster' => '']), 'poster='), 'poster => \'\' schaltet das Vorschaubild ab');
        [$st] = Http::thumbnail(['v' => 'youtube:abcdefghijk', 's' => 'falsch']);
        $this->check(404 === $st && [] === $port->calls, 'falsche Signatur → 404, nichts geladen');
        preg_match('~s=([0-9a-f]{16})~', $m, $sig);
        [$st, $h, $body] = Http::thumbnail(['v' => 'youtube:abcdefghijk', 's' => $sig[1] ?? '']);
        $this->check(200 === $st && 'image/jpeg' === ($h['Content-Type'] ?? '') && $body === $jpeg && str_starts_with($port->calls[0] ?? '', 'https://i.ytimg.com/vi/abcdefghijk/'), 'Standbild einmal vom Server geladen und ausgeliefert');
        $this->check(str_contains(Consent::embedMarkup('youtube', 'YouTube', $iframe), ' poster="/thumbs/youtube-abcdefghijk.jpg?v='), 'danach direkt die gespeicherte Datei');
        [$st] = Http::thumbnail(['v' => 'vimeo:123456789', 's' => substr(hash_hmac('sha256', 'vimeo:123456789', 'selftest'), 0, 16)]);
        $this->check(404 === $st && is_file($port->dir . 'vimeo-123456789.jpg.fail'), 'Fehlschlag wird einen Tag gemerkt');
        Config::settings(['video_poster' => false]);
        Consent::flush();
        $this->check(!str_contains(Consent::embedMarkup('youtube', 'YouTube', $iframe), 'poster='), 'Einstellung video_poster aus → kein Vorschaubild');
        Config::settings(['video_poster' => true]);
        Thumbnail::clear();
        @unlink($port->dir . 'vimeo-123456789.jpg.fail');
        @rmdir($port->dir);
        Ports::registerThumbnails(null);
    }

    /** Tools: Open Cookie Database, scanner, imports (consent_manager, JSON exports) – runs last, adds services */
    private function tools(Testing\MemoryPorts $p): void
    {
        echo "Werkzeuge (Catalog, Scanner, Import)\n";
        $this->check(Catalog::count() > 1000 && '' !== (string) (Catalog::meta()['sha256'] ?? ''), 'Open Cookie Database liegt bei (' . Catalog::count() . ' Einträge, Stand ' . (Catalog::meta()['date'] ?? '?') . ')');
        $ga = Catalog::lookup('_ga');
        $this->check($ga !== null && $ga['platform'] === 'Google Analytics' && !$ga['wildcard'] && $ga['group'] === 'statistics' && $ga['preset'] === 'google_analytics', '_ga: Google Analytics, Statistik, Vorlage google_analytics');
        $w = Catalog::lookup('_ga_ABC123XYZ');
        $this->check($w !== null && $w['wildcard'] && $w['pattern'] === '_ga_*' && $w['duration'] === ['value' => 2, 'unit' => 'years'], '_ga_ABC123XYZ: Platzhalter-Eintrag „_ga_*“, Laufzeit 2 Jahre');
        $gat = Catalog::lookup('_gat_UA-12345-1');
        $this->check($gat !== null && $gat['wildcard'] && str_starts_with('_gat_UA-12345-1', rtrim($gat['pattern'], '*')), 'Platzhalter: längster passender Anfang (_gat_UA-12345-1)');
        $this->check(Catalog::lookup('ck_selftest_unknown_9') === null && Catalog::lookup('') === null, 'unbekannter Name → kein Treffer');
        $this->check(Catalog::duration('13 months') === ['value' => 13, 'unit' => 'months'] && Catalog::duration('Session')['unit'] === 'session' && Catalog::duration('varies') === null, 'Laufzeit der Datenbank wird gelesen, Unklares bleibt offen');
        $mini = "ID,Platform,Category,Cookie / Data Key name,Domain,Description,Retention period,Data Controller,User Privacy & GDPR Rights Portals,Wildcard match\n"
            . "1,Example,Marketing,ex_,example.net,\"Test, with comma\",30 days,Example Inc.,https://example.net/privacy,1\n2,Example,Functional,ex_fixed,,Fixed,session,Example Inc.,,0\n";
        $rows = Catalog::parse($mini);
        $this->check(count($rows) === 2 && $rows[0]['wildcard'] && $rows[0]['description'] === 'Test, with comma' && Catalog::pattern($rows[0]) === 'ex_*', 'CSV-Parser: Anführungszeichen, Platzhalter-Spalte');
        $bad = false;
        try { Catalog::parse("a,b\n1,2\n"); } catch (\InvalidArgumentException) { $bad = true; }
        $this->check($bad, 'fremde CSV wird abgelehnt');
        $this->check(Catalog::matches('_pk_id*', '_pk_id.1.abcd') && !Catalog::matches('_pk_id*', 'x_pk_id') && Catalog::search('_hjSession') !== [], 'Muster mit * und Suche');

        // scanner: matomo + youtube are active (http()), Google Analytics exists but is inactive
        $p->saveService(0, Presets::toService('google_analytics'));
        Consent::flush();
        $r = Scanner::lookup([['name' => '_pk_id.1.abcd', 'type' => 'cookie', 'days' => 395], ['name' => '_gid', 'type' => 'cookie'], '_fbp', Consent::cookieName(), ['name' => 'ck_selftest_unknown_9', 'type' => 'local_storage'], ['name' => '_pk_ses.1.abcd', 'type' => 'cookie', 'days' => 30]]);
        $by = array_column($r, null, 'name');
        $this->check(($by['_pk_id.1.abcd']['status'] ?? '') === 'known' && ($by['_pk_id.1.abcd']['service']['key'] ?? '') === 'matomo' && !$by['_pk_id.1.abcd']['deviates'], 'Scanner: _pk_id.* gehört zum vorhandenen Dienst Matomo (bekannt)');
        $this->check($by['_pk_ses.1.abcd']['deviates'] ?? false, 'Scanner: abweichende Laufzeit wird gemeldet');
        $this->check(($by['_gid']['status'] ?? '') === 'assignable' && ($by['_gid']['service']['key'] ?? '') === 'google_analytics' && ($by['_gid']['item']['name'] ?? '') === '_gid', 'Scanner: _gid fehlt beim vorhandenen Dienst (zuordenbar, Eintrag vorgeschlagen)');
        $this->check(($by['_fbp']['status'] ?? '') === 'assignable' && $by['_fbp']['service'] === null && $by['_fbp']['preset'] === 'meta_pixel', 'Scanner: _fbp → neuer Dienst aus der Vorlage Meta Pixel');
        $this->check(($by[Consent::cookieName()]['service']['key'] ?? '') === '_consent', 'Scanner: eigener Cookie des Hinweises ist bekannt');
        $this->check(($by['ck_selftest_unknown_9']['status'] ?? '') === 'unknown', 'Scanner: unbekannter Eintrag');
        $rep = Scanner::report([['name' => '_ga'], ['name' => '_gid'], ['name' => '_fbp']], [['host' => 'www.youtube-nocookie.com', 'kind' => 'frame'], ['host' => 'cdn.example.net'], ['host' => 'example.org'], ['host' => 'javascript:alert(1)']]);
        $hosts = array_column($rep['hosts'], null, 'host');
        $this->check(($hosts['www.youtube-nocookie.com']['service']['key'] ?? '') === 'youtube' && ($hosts['cdn.example.net']['status'] ?? '') === 'unknown' && !isset($hosts['example.org']) && count($hosts) === 2, 'Scanner: fremde Hosts zugeordnet, eigene und ungültige entfallen');
        $sug = $rep['suggestions'];
        $this->check(in_array('meta_pixel', array_column($sug['new_services'], 'preset'), true) && ($sug['missing_items'][0]['service'] ?? '') === 'google_analytics' && ($sug['inactive'][0]['service'] ?? '') === 'google_analytics', 'Vorschläge: neuer Dienst, fehlender Eintrag, inaktiver Dienst');
        $post = ['page' => '/', 'entries' => [['name' => '_ga', 'type' => 'cookie']], 'hosts' => []];
        [$st] = Http::scan($post, ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'example.org');
        $this->check($st === 403, 'Scan-Endpunkt ohne Recht → 403');
        $p->manage = true;
        [$st] = Http::scan($post, ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'example.org');
        $this->check($st === 403, 'Scan-Endpunkt von fremder Seite → 403');
        [$st, $h, $body] = Http::scan($post, ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'example.org');
        $d = json_decode($body, true);
        $this->check($st === 200 && ($d['ok'] ?? false) && ($d['entries'][0]['status'] ?? '') === 'known' && str_contains($h['Content-Type'], 'json'), 'Scan-Endpunkt mit Recht → JSON mit Ergebnis');
        $p->manage = false;
        $labels = Scanner::labels();
        $this->check(isset($labels['known'], $labels['assignable'], $labels['unknown'], $labels['type_cookie']), 'Beschriftungen für das Scanner-Skript');

        // consent_manager (invented sample data)
        $cm = [
            'cookiegroups' => [
                ['uid' => 'required', 'clang_id' => 1, 'required' => '|1|', 'name' => 'Notwendig', 'description' => '', 'cookie' => '|consentmanager|phpsessid|', 'script' => ''],
                ['uid' => 'statistics', 'clang_id' => 1, 'required' => '', 'name' => 'Reichweite', 'description' => '', 'cookie' => '|google-analytics-4|matomo|', 'script' => ''],
                ['uid' => 'statistics', 'clang_id' => 2, 'required' => '', 'name' => 'Statistics', 'description' => '', 'cookie' => '|google-analytics-4|matomo|', 'script' => ''],
                ['uid' => 'werkzeuge', 'clang_id' => 1, 'required' => '', 'name' => 'Werkzeuge', 'description' => '', 'cookie' => '|chat-widget|', 'script' => '<script>x()</script>'],
            ],
            'cookies' => [
                ['uid' => 'consentmanager', 'clang_id' => 1, 'service_name' => 'Consent Manager', 'definition' => "-\n name: consentmanager\n time: \"1 Jahr\"\n desc: \"Einwilligung\""],
                ['uid' => 'phpsessid', 'clang_id' => 1, 'service_name' => 'Sitzung', 'provider' => 'Diese Website', 'definition' => "-\n name: PHPSESSID\n time: \"Session\"\n desc: \"Sitzung\""],
                ['uid' => 'google-analytics-4', 'clang_id' => 1, 'service_name' => 'Google Analytics', 'provider' => 'Google', 'provider_link_privacy' => 'https://policies.google.com/privacy',
                    'definition' => "-\n name: _ga\n time: \"2 Jahre\"\n desc: \"Unterscheidet Besucher\"\n-\n name: _ga_*\n time: \"14 Tage / 1 Jahr\"\n desc: 'Sitzung'", 'script' => '<script async src="https://www.googletagmanager.com/gtag/js?id=G-TEST"></script>'],
                ['uid' => 'google-analytics-4', 'clang_id' => 2, 'service_name' => 'Google Analytics', 'definition' => "- name: _ga\n  time: \"2 years\"\n  desc: \"Distinguishes visitors\""],
                ['uid' => 'matomo', 'clang_id' => 1, 'service_name' => 'Matomo', 'definition' => ''],
                ['rex_consent_manager_cookie.uid' => 'chat-widget', 'rex_consent_manager_cookie.clang_id' => 1, 'rex_consent_manager_cookie.service_name' => 'Chat', 'rex_consent_manager_cookie.script' => '<script src="https://chat.example.net/w.js"></script>', 'rex_consent_manager_cookie.script_unselect' => '<script>chat.off();</script>', 'rex_consent_manager_cookie.definition' => ''],
                ['uid' => 'ohne-gruppe', 'clang_id' => 1, 'service_name' => 'Ohne Gruppe', 'definition' => ''],
            ],
            'domains' => [['uid' => 'www.example.org'], ['uid' => 'example.org']],
        ];
        $imp = Import\ConsentManager::fromArray($cm, [1 => 'de', 2 => 'en']);
        $svc = array_column($imp['services'], null, 'skey');
        $this->check(array_keys($svc) === ['phpsessid', 'google_analytics_4', 'chat_widget', 'ohne_gruppe'] && in_array('matomo', array_map(static fn ($s) => explode(':', $s)[0], $imp['skipped']), true), 'consent_manager: Dienste übernommen, eigener Cookie entfällt, vorhandener Schlüssel übersprungen');
        $g = $svc['google_analytics_4'] ?? [];
        $this->check(($svc['phpsessid']['grp'] ?? '') === 'necessary' && ($g['grp'] ?? '') === 'statistics' && ($svc['chat_widget']['grp'] ?? '') === 'functional', 'consent_manager: Gruppen → feste Gruppen (required, statistics, eigene → functional)');
        $this->check(($g['preset'] ?? '') === 'google_analytics' && count($g['items'] ?? []) === 2 && ($g['items'][0]['unit'] ?? '') === 'years' && ($g['items'][0]['purpose']['en'] ?? '') === 'Distinguishes visitors' && str_contains($g['html_head'] ?? '', 'gtag/js') && ($g['third_country'] ?? '') !== '', 'consent_manager: Cookies → Einträge je Sprache, Skript → html_head, Vorlage ergänzt Angaben');
        $this->check(($svc['chat_widget']['js_revoke'] ?? '') === 'chat.off();' && in_array('https://chat.example.net', $svc['chat_widget']['csp']['script'] ?? [], true), 'consent_manager: script_unselect → js_revoke, Hosts des Codes für die CSP');
        $this->check(array_filter($imp['services'], static fn ($s) => $s['active']) === [] && ($imp['texts']['de']['group_statistics'] ?? '') === 'Reichweite' && !isset($imp['texts']['en']) && $imp['domains'] === ['example.org'], 'consent_manager: alles inaktiv, geänderter Gruppenname als eigener Text, Domains');
        $joined = implode("\n", $imp['notes']);
        $this->check(str_contains($joined, '_ga_*') && str_contains($joined, 'werkzeuge') && str_contains($joined, 'ohne_gruppe'), 'consent_manager: Bericht nennt unklare Laufzeit, Gruppen-Skript, Dienst ohne Gruppe');
        $saved = Import\Services::save($imp['services']);
        $again = Import\Services::save($imp['services']);
        $this->check(count($saved['saved']) === 4 && $again['saved'] === [] && count($again['skipped']) === 4 && $p->serviceByKey('chat_widget')['active'] === false, 'Import speichert über den Store, nie doppelt, inaktiv');

        // JSON exports: consent_kit for REDAXO 5 (preset format) and consent_manager
        $export = json_encode(['services' => [
            Presets::fromService(Schema::decodeService(Presets::toService('hotjar') + ['id' => 0])),
            ['key' => 'own_widget', 'name' => 'Widget', 'group' => 'tracking', 'items' => [['type' => 'local_storage', 'name' => 'w_*', 'host' => '', 'duration' => ['value' => 0, 'unit' => 'persistent'], 'purpose' => ['de' => 'Zustand']]]],
            ['key' => 'Bad Key!', 'name' => '', 'group' => 'statistics'],
        ]]);
        $j = Import\Json::fromString((string) $export);
        $js = array_column($j['services'], null, 'skey');
        $this->check(isset($js['hotjar'], $js['own_widget']) && $js['hotjar']['preset'] === 'hotjar' && $js['own_widget']['preset'] === '' && $js['own_widget']['grp'] === 'functional' && ($js['own_widget']['items'][0]['type'] ?? '') === 'local_storage' && count($j['skipped']) === 1, 'JSON-Export (REDAXO 5): Dienste übernommen, unbekannte Gruppe → functional, Ungültiges übersprungen');
        $viaJson = Import\Json::fromString((string) json_encode($cm), [1 => 'de'], []);
        $this->check(count($viaJson['services']) === 5, 'JSON-Export von consent_manager wird erkannt');
    }

    /** Import of a bare list of services (without {"services": …}) */
    private function bareList(): void
    {
        echo "Import ohne Hülle {\"services\": …}\n";
        $r = Import\Json::fromString('[{"key":"bare_test","name":"Test","group":"functional"}]', [], []);
        $this->check(array_column($r['services'], 'skey') === ['bare_test'], 'nackte Liste von Diensten wird angenommen');

        echo "CSP der Website ergänzen (cspMerge)\n";
        $m = Consent::cspMerge("default-src 'self'; script-src 'self' 'nonce-x'; frame-src 'none'", ['script-src' => ['https://a.example'], 'frame-src' => ['https://www.youtube-nocookie.com'], 'img-src' => ['https://i.example']]);
        $this->check(str_contains($m, "script-src 'self' 'nonce-x' https://a.example"), 'vorhandene Direktive bekommt die Quellen');
        $this->check(str_contains($m, 'frame-src https://www.youtube-nocookie.com') && !str_contains($m, "'none' https"), "'none' wird ersetzt");
        $this->check(str_contains($m, "img-src 'self' https://i.example"), 'fehlende Direktive startet mit default-src');
        $this->check(Consent::cspMerge("default-src 'self'", []) === "default-src 'self'", 'ohne Einwilligung bleibt die Richtlinie');

        echo "Import ergänzt fehlende Felder aus der Vorlage\n";
        $r = Import\Json::fromString('{"services":[{"key":"vimeo","name":"Vimeo","group":"media"},{"key":"youtube","name":"YouTube","group":"media","third_country":""},{"name":"x"}]}', [], []);
        $byKey = array_column($r['services'], null, 'skey');
        $this->check('' !== ($byKey['vimeo']['third_country'] ?? ''), 'Drittland kommt aus der Vorlage, wenn der Export keins hat');
        $this->check([] !== ($byKey['vimeo']['items'] ?? []) && [] !== ($byKey['vimeo']['embed_hosts'] ?? []), 'Speicher-Einträge und Einbettungs-Hosts aus der Vorlage');
        $this->check('' === ($byKey['youtube']['third_country'] ?? null), 'ein im Export leeres Drittland bleibt leer');
        $this->check(str_starts_with($r['skipped'][0] ?? '', '#3:'), 'Meldung ohne Leerzeichen vor dem Doppelpunkt');
    }

    /** Code permission: guarded fields keep their values, safe placeholder values, imports and own presets */
    private function codeGuard(Testing\MemoryPorts $p): void
    {
        echo "Recht für Code (CodeGuard)\n";
        $old = Schema::decodeService(['skey' => 'x', 'html_head' => '<script src="https://a.example.net/a.js"></script>', 'js_accept' => 'a()',
            'events' => [['trigger' => 'click', 'target' => 'a', 'event' => 'lead']], 'csp' => ['script' => ['https://a.example.net']], 'embed_hosts' => ['a.example.net'],
            'param_defs' => [['key' => 'id']], 'variants' => [['lang' => 'en', 'js_accept' => 'b()']]]);
        $sent = ['name' => 'X', 'html_head' => '<script>evil()</script>', 'js_accept' => 'evil()', 'events' => [], 'csp' => ['script' => ['https://evil.example.com']],
            'embed_hosts' => ['evil.example.com'], 'param_defs' => [], 'variants' => [], 'params' => ['id' => '7']];
        $p->code = false;
        $l = CodeGuard::lock($sent, $old);
        $this->check($l['html_head'] === $old['html_head'] && $l['js_accept'] === 'a()' && $l['csp']['script'] === ['https://a.example.net'] && $l['embed_hosts'] === ['a.example.net']
            && count($l['events']) === 1 && count($l['variants']) === 1 && count($l['param_defs']) === 1 && $l['name'] === 'X' && $l['params'] === ['id' => '7'],
            'ohne Recht: Code, CSP, Ereignisse, Varianten, Einbettungs-Hosts, Platzhalter-Definitionen bleiben; Name und Werte werden gespeichert');
        $n = CodeGuard::lock($sent, null);
        $this->check($n['html_head'] === '' && $n['js_accept'] === '' && $n['csp']['script'] === [] && $n['events'] === [], 'ohne Recht: neuer Dienst bekommt keinen Code');
        $this->check(CodeGuard::unsafeParams(['id' => 'G-ABC123', 'url' => 'https://matomo.example.org/', 'x' => "a'b", 'y' => 'a"b', 'z' => '</script>', 'w' => 'a b']) === ['x', 'y', 'z', 'w'],
            'ohne Recht: Platzhalter-Werte ohne Anführungszeichen, spitze Klammern, Leerzeichen');
        $this->check(CodeGuard::hasCode(['js_accept' => 'a()']) && CodeGuard::hasCode(['variants' => [['html_body' => '<p>']]]) && CodeGuard::hasCode(['events' => [['event' => 'x']]])
            && !CodeGuard::hasCode(['name' => 'X', 'items' => [['name' => 'a']]]), 'Code wird in Dienst, Variante und Ereignissen erkannt');
        $r = Import\Services::save([['skey' => 'ck_guard_code', 'grp' => 'functional', 'name' => 'C', 'js_accept' => 'x()'], ['skey' => 'ck_guard_plain', 'grp' => 'functional', 'name' => 'P']]);
        $this->check($r['saved'] === ['ck_guard_plain'] && count($r['skipped']) === 1 && $p->serviceByKey('ck_guard_code') === null, 'Import ohne Recht: Dienste mit Code werden übersprungen');
        $denied = false;
        try { Presets::import('{"services":[]}', 'x', false); } catch (\RuntimeException) { $denied = true; }
        $this->check($denied && !Presets::deleteOwn('x.json'), 'eigene Vorlagen ohne Recht: weder Import noch Löschen');
        $p->code = true;
        $this->check(CodeGuard::lock($sent, $old) === $sent && CodeGuard::unsafeParams(['x' => "a'b"]) === [], 'mit Recht: alles wie gesendet');
    }
}
