<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
// Portions ported from FriendsOfREDAXO/consent_kit (MIT, © KLXM Crossmedia GmbH) – see extensions/consent_kit/THIRD-PARTY-NOTICES.md
/**
 * Erweiterung „consent_kit“: Einwilligungsverwaltung (Cookie-Hinweis) – Dienste mit Vorlagen, barrierefreie Web Component,
 * 2-Klick-Platzhalter, Google Consent Mode v2, Global Privacy Control, Conversions ohne Code, Protokoll ohne IP/User-Agent.
 * Aktivieren je Website: 'extensions' => ['consent_kit'] in config/sites/{key}.php bzw. config/config.local.php.
 * Abschalten ohne Entfernen: 'features' => ['consent' => false].
 * Doku: extensions/consent_kit/README.md und Verwaltung → Hilfe (Handbuch „Cookie-Einwilligung“, Technik „Consent-Kit“).
 */
declare(strict_types=1);

// Eigene Klassen (Hülle: Verwaltung, Endpunkte, Ports für Studio) und der gemeinsame Kern klxm/consent_kit_base
// (unverändert unter vendor/consent_kit_base, aktualisiert mit tools/base-update.php)
spl_autoload_register(function (string $class): void {
    foreach (['Klxm\\ConsentKitBase\\' => '/vendor/consent_kit_base/src/', 'Klxm\\Consent\\' => '/src/'] as $ns => $dir) {
        if (str_starts_with($class, $ns)) {
            $file = __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($ns))) . '.php';
            if (is_file($file)) require $file;
            return;
        }
    }
});

if (!function_exists('consent_settings_link')) {
    /**
     * Link „Datenschutz-Einstellungen“ zum erneuten Öffnen der Auswahl – z. B. im Fußbereich eines eigenen Kits.
     * Liefert '' solange auf dieser Website kein einwilligungspflichtiger Dienst aktiv ist (dann gibt es nichts einzustellen).
     */
    function consent_settings_link(string $label = '', string $class = ''): string
    {
        return class_exists(\Klxm\ConsentKitBase\Consent::class) ? \Klxm\ConsentKitBase\Consent::settingsLink($label, $class) : '';
    }
}

if (!function_exists('consent_embed')) {
    /**
     * Fremden Inhalt (iframe, Social-Media-Einbettung) erst nach Einwilligung in den Dienst $service laden (2-Klick-Platzhalter).
     * consent_embed('google_maps', '<iframe src="https://www.google.com/maps/embed?…" title="Anfahrt"></iframe>', ['title' => 'Anfahrt', 'ratio' => '4/3'])
     */
    function consent_embed(string $service, string $html, array $options = []): string
    {
        return class_exists(\Klxm\ConsentKitBase\Consent::class) ? \Klxm\ConsentKitBase\Consent::embed($service, $html, $options) : '';
    }
}

if (!function_exists('consent_has')) {
    /** Serverseitig: Einwilligung in den Dienst liegt im Cookie dieser Anfrage vor (nicht hinter dem Seiten-Cache verwenden). */
    function consent_has(string $service): bool
    {
        return class_exists(\Klxm\ConsentKitBase\Consent::class) && \Klxm\ConsentKitBase\Consent::has($service);
    }
}

return [
    'name' => 'consent_kit',
    'label' => 'Consent-Kit (Cookie-Einwilligung)',
    'version' => '2.5.0',
    'requires' => '>=1.0.0',
    'description' => 'Einwilligungsverwaltung: Dienste aus geprüften Vorlagen, barrierefreier Hinweis im Design der Website, 2-Klick-Platzhalter, Google Consent Mode v2, GPC, Protokoll ohne IP-Adresse. Port des REDAXO-AddOns consent_kit (MIT).',
    'author' => 'KLXM Crossmedia GmbH and contributors',
    'license' => 'MIT',
    'provides' => ['Seite „Cookie-Einwilligung“ unter Administration → Einstellungen → Einstellungen der Funktionen', 'Hinweis und Skript auf der Website, sobald ein einwilligungspflichtiger Dienst aktiv ist', 'Block „Externer Inhalt (mit Einwilligung)“', 'Link „Datenschutz-Einstellungen“ im Fußbereich'],
    'docs' => ['Technik: Consent-Kit' => '/admin/hilfe/technik#consent'],
    // Geplante Aufgaben (Core\Cron, System → Geplante Aufgaben): laufen über den einen Cronjob der Installation
    'schedule' => [
        'purge' => ['label' => 'Protokoll nach Aufbewahrungsfrist bereinigen', 'command' => 'consent:purge', 'cron' => '50 3 * * *', 'timeout' => 600],
    ],
    'boot' => function (Core\Extension $x): void {
        $x->feature('consent', 'Cookie-Einwilligung (Consent-Kit): Dienste, Hinweis, Protokoll', ['consent.manage', 'consent.code']);
        // consent.code: Code der Dienste (HTML, JavaScript, CSP, Ereignisse, Varianten) und eigene Vorlagen – läuft auf jeder Seite,
        // daher eigenes Recht (Kern CodeGuard); ohne es bleiben Namen, Texte, Speicher, Gruppen und Platzhalter-Werte bearbeitbar
        $x->permissions('Cookie-Einwilligung', ['consent.manage' => 'Dienste, Design, Einstellungen und Protokoll der Cookie-Einwilligung verwalten',
            'consent.code' => 'Code der Dienste ändern (HTML, JavaScript, CSP, Ereignisse, Varianten) und eigene Vorlagen hochladen']);
        // Kern klxm/consent_kit_base an Studio anbinden (Speicher, Sprachen, Links, Anfrage, Design, Sanitizer, Einbettungen)
        Klxm\ConsentKitBase\Ports::register(new Klxm\Consent\Host\Store(), new Klxm\Consent\Host\Texts(), new Klxm\Consent\Host\Links(),
            new Klxm\Consent\Host\Context(), new Klxm\Consent\Host\Theme(), new Klxm\Consent\Host\Sanitizer(), new Klxm\Consent\Host\Embeds());
        // Standbilder von YouTube/Vimeo hinter Platzhaltern über den zentralen Proxy (Einstellung video_poster)
        Klxm\ConsentKitBase\Ports::registerThumbnails(new Klxm\Consent\Host\Thumbnails());
        // Im Code festgelegt (gewinnt über die Verwaltung): config/sites/{key}.php bzw. config/config.local.php →
        // 'consent' => ['services' => ['matomo' => ['params' => [...]], …], 'settings' => [...], 'design' => [...]].
        // Erweiterungen melden eigene Dienste direkt mit Klxm\ConsentKitBase\Config::service() in ihrem boot().
        $cc = (array) app()->config->get('consent', []);
        foreach ((array) ($cc['services'] ?? []) as $key => $data) Klxm\ConsentKitBase\Config::service((string) $key, (array) $data);
        if (!empty($cc['settings'])) Klxm\ConsentKitBase\Config::settings((array) $cc['settings']);
        if (!empty($cc['design'])) Klxm\ConsentKitBase\Config::design((array) $cc['design']);
        // Open Cookie Database dieser Website (Verwaltung → Scanner → „laden“), sonst die mitgelieferte
        if (is_file($ocd = Klxm\Consent\AdminController::catalogFile())) Klxm\ConsentKitBase\Catalog::useFile($ocd);
        $x->migration(1, fn(Core\Database $db) => Klxm\Consent\Host\Store::migrate($db));
        $x->migration(2, fn(Core\Database $db) => Klxm\Consent\Host\Store::migrateEmbedOnly($db));
        // Schritt 3 (Kern 8264425, rechtliche Prüfliste): Drittland je Dienst – additiv, aus der Vorlage übernommen
        $x->migration(3, fn(Core\Database $db) => Klxm\Consent\Host\Store::migrateThirdCountry($db));
        // Ruhiger Hinweis (Einrichtung): Banner wäre nicht nötig, „Hinweis nur, wenn nötig“ ist aber aus
        $x->health(fn() => Klxm\ConsentKitBase\Consent::health(), 'setup');
        // Reine Konfiguration → Sammelseite Administration → Einstellungen → Einstellungen der Funktionen (Core\AdminPages)
        $x->adminPage(['href' => '/admin/consent', 'label' => 'Cookie-Einwilligung', 'kind' => 'settings', 'icon' => 'cookie',
            'perm' => 'consent.manage', 'feature' => 'consent', 'description' => 'Dienste, Texte und Darstellung des Cookie-Hinweises, Protokoll']);

        // Website: Konfiguration + Skript nur auf Websites mit aktivem, einwilligungspflichtigem Dienst
        // Einbettungen bekannter Dienste im fertigen HTML automatisch hinter Platzhalter (Einstellung auto_embeds)
        $x->htmlFilter(fn(string $html, array $ctx) => Klxm\ConsentKitBase\Consent::filterHtml(
            Klxm\ConsentKitBase\Consent::enabled() && !empty(Klxm\ConsentKitBase\Consent::settings()['auto_embeds']) ? Klxm\ConsentKitBase\Consent::filterEmbeds($html) : $html, $ctx));
        // CSP: Hosts eines Dienstes erst nach Einwilligung (Cookie dieser Anfrage); iframe-Hosts aktiver Dienste für den Platzhalter
        $x->csp(fn() => Klxm\ConsentKitBase\Consent::cspSources());
        // „Datenschutz-Einstellungen“ in der Rechtliches-Zeile der Fußbereiche der Kits (footer_links())
        $x->footerLinks(fn() => Klxm\ConsentKitBase\Consent::footerLinks());

        // Block „Externer Inhalt (mit Einwilligung)“: Karten-, Social-Media- und Audio-Einbettungen als 2-Klick-Platzhalter
        $x->blocks(['consent_embed' => Klxm\Consent\Block::definition(), 'consent_overview' => Klxm\Consent\Block::overviewDefinition()]);

        $x->routes(function (Core\Http\Router $r): void {
            // Website (ohne Sitzung, ohne Cookies bis zur Entscheidung)
            $r->post('/consent/save', [Klxm\Consent\PublicController::class, 'save']);
            $r->get('/consent/js/{file}', [Klxm\Consent\PublicController::class, 'code']);
            $r->get('/consent/style.css', [Klxm\Consent\PublicController::class, 'style']);
            $r->get('/consent/thumb', [Klxm\Consent\PublicController::class, 'thumbnail']);
            // Verwaltung
            $c = Klxm\Consent\AdminController::class;
            $p = 'consent.manage';   // Recht an jeder Route (Core\Http\Router prüft Anmeldung, Recht, CSRF)
            $r->get('/admin/consent', [$c, 'index'], $p);
            $r->post('/admin/consent/services/toggle', [$c, 'toggle'], $p);
            $r->post('/admin/consent/services/domains', [$c, 'domains'], $p);
            $r->post('/admin/consent/services/move', [$c, 'move'], $p);
            $r->get('/admin/consent/templates', [$c, 'templates'], $p);
            $r->get('/admin/consent/service/new', [$c, 'create'], $p);
            $r->get('/admin/consent/service/{id}', [$c, 'edit'], $p);
            $r->post('/admin/consent/service/{id}', [$c, 'save'], $p);
            $r->post('/admin/consent/service/{id}/delete', [$c, 'delete'], $p);
            $r->post('/admin/consent/service/{id}/reset', [$c, 'reset'], $p);
            $r->get('/admin/consent/service/{id}/export', [$c, 'exportOne'], $p);
            $r->get('/admin/consent/settings', [$c, 'settings'], $p);
            $r->post('/admin/consent/settings', [$c, 'saveSettings'], $p);
            $r->post('/admin/consent/reask', [$c, 'reask'], $p);
            $r->get('/admin/consent/texts', [$c, 'texts'], $p);
            $r->post('/admin/consent/texts', [$c, 'saveTexts'], $p);
            $r->get('/admin/consent/scanner', [$c, 'scanner'], $p);
            $r->post('/admin/consent/scan', [$c, 'scan'], $p);
            $r->post('/admin/consent/catalog', [$c, 'catalog'], $p);
            $r->post('/admin/consent/io/services', [$c, 'importServices'], $p);
            $r->get('/admin/consent/design', [$c, 'design'], $p);
            $r->post('/admin/consent/design', [$c, 'saveDesign'], $p);
            $r->get('/admin/consent/log', [$c, 'log'], $p);
            $r->get('/admin/consent/log.csv', [$c, 'logCsv'], $p);
            $r->post('/admin/consent/log/purge', [$c, 'purge'], $p);
            $r->get('/admin/consent/revision/{id}', [$c, 'revision'], $p);
            $r->get('/admin/consent/io', [$c, 'io'], $p);
            $r->post('/admin/consent/io/import', [$c, 'import'], $p);
            $r->post('/admin/consent/io/export', [$c, 'export'], $p);
            $r->get('/admin/consent/io/file/{name}', [$c, 'downloadTemplate'], $p);
            $r->post('/admin/consent/io/file/{name}/delete', [$c, 'deleteTemplate'], $p);
        });

        $x->command('consent:purge', 'Consent-Kit: Protokoll nach Aufbewahrungsfrist bereinigen [--days=N] (Standard: Einstellung, 1095 Tage; 0 = nie)', function (array $args): int {
            $days = null;
            foreach ($args as $a) if (preg_match('~^--days=(\d+)$~', (string) $a, $m)) $days = (int) $m[1];
            $n = Klxm\ConsentKitBase\Log::purge($days);
            echo 'Consent-Kit (' . site()->key . '): ' . $n . " Protokolleinträge gelöscht.\n";
            return 0;
        });
        $x->command('consent:selftest', 'Consent-Kit: Selbsttest „Hinweis nur, wenn nötig“ (Einordnung der Vorlagen, Hinweis ja/nein je Konstellation, Platzhalter ohne fremde Adressen)', fn(array $args): int => Klxm\ConsentKitBase\SelfTest::run());
        $x->command('consent:status', 'Consent-Kit: aktive Dienste, Hosts in der CSP und Protokoll-Umfang dieser Website', function (array $args): int {
            foreach (Klxm\ConsentKitBase\Consent::statusLines() as $line) echo $line, "\n";
            return 0;
        });
    },
];
