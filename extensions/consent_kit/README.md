# Erweiterung „consent_kit“ – Cookie-Einwilligung

Einwilligungsverwaltung für KLXM Studio: Dienste aus geprüften Vorlagen, ein barrierefreier Hinweis im Design der
Website, 2-Klick-Platzhalter, Google Consent Mode v2, Global Privacy Control, Conversions ohne Code und ein
datensparsames Protokoll. Port des REDAXO-AddOns [consent_kit](https://github.com/FriendsOfREDAXO/consent_kit)
(MIT, KLXM Crossmedia) – angepasst an die Grundsätze des Kerns: keine Cookies/Tracker ohne Entscheidung, CSP ohne
Inline-Code, WCAG 2.2 AA.

## Aktivieren

```php
// config/sites/{key}.php bzw. config/config.local.php
'extensions' => ['consent_kit'],
// abschalten, ohne die Erweiterung zu entfernen:
'features' => ['consent' => false],
```

Die Migration legt `consent_services`, `consent_revisions` und `consent_log` in der Datenbank der Website an.
Rechte: `consent.manage` (Verwaltung) und `consent.code` (Code der Dienste ändern: HTML, JavaScript, CSP, Ereignisse, Varianten,
Einbettungs-Hosts, Platzhalter-Definitionen, eigene Vorlagen) – die Rolle „Administration“ hat beide, die Konsole darf immer
(`Host\Context::canEditCode()`, Kern `CodeGuard`). Assets: `cd tools && pnpm run build`
(→ `public/assets/ext/consent_kit`). Als Composer-Paket: `klxm/studio-consent-kit` (Typ `klxm-studio-extension`).

Die Verwaltung ist eine reine Einstellungsseite: **Administration → Einstellungen → Cookie-Einwilligung**
(`/admin/consent`, Art `settings`). Jede Route unter `/admin/consent` verlangt `consent.manage`; Anmeldung, Recht und
CSRF prüft der Core, bevor der Controller läuft.

**Solange kein einwilligungspflichtiger Dienst aktiv ist, ändert sich für Besucher nichts**: kein Hinweis, kein Skript,
kein Cookie, CSP unverändert.

## In fünf Minuten

1. Administration → Einstellungen → **Cookie-Einwilligung → Dienst hinzufügen**: Vorlage wählen (z. B. Matomo), Kennungen eintragen,
   „Aktiv“ anhaken, speichern.
2. **Einstellungen**: Form (Box, Leiste, Dialog, Off-Canvas), Rechtstexte (Linkauswahl; leer = Seiten aus den
   Kit-Einstellungen), GPC, Consent Mode, Aufbewahrung.
3. **Design**: Farben kommen aus Verwaltung → Design; Abweichungen hell/dunkel mit Live-Vorschau und Kontrastprüfung.

## Wie es ausgeliefert wird (CSP)

| Teil | Auslieferung |
|---|---|
| Konfiguration | `<script type="application/json" id="cms-consent-config">` (Datenblock, wird nicht ausgeführt) |
| Kern | `/assets/ext/consent_kit/js/consent.js` (≈ 4,7 KB, `defer`, vor den Kit-Skripten) |
| Oberfläche | `consent-ui.mjs` (≈ 14 KB) + `/consent/style.css` – nur bei Bedarf (Hinweis, Einstellungen, Platzhalter, schwebende Schaltfläche) |
| Code der Dienste | Inline-`<script>` aus „HTML im head/body“ und die JS-Felder → `/consent/js/{dienst}.{teil}.js` (eigene Domain); externe `<script src>` bleiben extern |
| CSP | `script-src`/`connect-src`/`img-src`/`frame-src` eines Dienstes erst, wenn der Cookie der Anfrage die Einwilligung in seine aktuelle Fassung enthält; `frame-src` der „Domains eingebetteter Inhalte“ aktiver Dienste (für „einmal laden“). Nie `unsafe-inline`. |

Wird ein Dienst mit fremden Hosts neu erlaubt, lädt die Seite einmal neu (die CSP der laufenden Antwort kennt die Hosts
noch nicht). Dienste nur mit eigener Domain oder iframes starten sofort.

Hosts je Vorlage: `presets/_csp.json`; dazu automatisch Hosts aus dem Code und aus URL-Angaben; eigene unter
Dienst → Erweitert. Anbieter-Skripte, die selbst Inline-Code oder Inline-Styles einfügen, funktionieren unter der
strengen CSP nur eingeschränkt (bewusst kein `unsafe-inline`).

## Cookie und Speicher

- `cms_consent` (Cookie, erst nach einer Entscheidung): URL-kodiertes JSON `{id, e, rev, ts, a: {dienst: fp}, r: {…}}`,
  `SameSite=Lax`, `Secure` unter HTTPS, Laufzeit = Einstellung (≤ 400 Tage). Vom Browser gesetzt und vom Server per
  `Set-Cookie` bestätigt; der Server liest ihn für die CSP.
- `cms_consent_dismissed` (sessionStorage): Hinweis ohne Entscheidung geschlossen (× / Escape).
- Beide erscheinen automatisch in der Gruppe „Notwendig“ der Datenschutz-Einstellungen.
- Global Privacy Control („Als Ablehnung werten“): kein Hinweis, nichts wird geladen, **nichts gespeichert und nichts
  protokolliert** (Abweichung vom AddOn, das „Abgelehnt per GPC“ als Cookie + Protokoll ablegt); eine ausdrückliche
  Einwilligung über die Datenschutz-Einstellungen geht vor.

## Kits

- **Fußbereich**: Die mitgelieferten Kits hängen `footer_links()` an ihre Rechtliches-Links („Datenschutz-Einstellungen“,
  `href="#cookie-einstellungen"`). Eigene Kits: `<?= consent_settings_link() ?>` oder ein Link auf `#cookie-einstellungen`
  bzw. `[data-consent-open]`.
- **2-Klick-Videos** (Video-Block, YouTube/Vimeo): Ist ein Dienst für den Anbieter angelegt (Schlüssel `youtube`/`vimeo`
  oder passende Embed-Domains), entscheidet `window.cmsConsent.embed('youtube')`; „künftig direkt laden“ erteilt die
  Einwilligung in den Dienst und umgekehrt (Ereignis `cms:consent`). Ohne Dienst bleibt das bisherige Verhalten.
- **Andere Einbettungen**: Block „Externer Inhalt (mit Einwilligung)“ oder
  `<?= consent_embed('google_maps', '<iframe src="https://www.google.com/maps/embed?…" title="Anfahrt"></iframe>', ['title' => 'Anfahrt', 'ratio' => '4/3']) ?>`.
  Ist der Dienst nicht angelegt oder inaktiv, zeigt der Platzhalter „Dieser Inhalt ist derzeit nicht verfügbar“ ohne
  Schaltflächen (Name aus der gleichnamigen Vorlage; angemeldete Redakteure sehen, welcher Dienst fehlt). Im Platzhaltertext
  werden `{privacy}`, `{imprint}` und `{service_privacy}` zu Links.
- **Eigene Skripte**: `<script type="text/plain" data-consent="matomo" data-src="/pfad/datei.js"></script>` –
  Inline-Inhalt wird wegen der CSP nicht ausgeführt.
- **Karten** des Kerns (MapLibre über den eigenen Proxy) brauchen keine Einwilligung.
- **PHP**: `consent_has('matomo')` (liest den Cookie der Anfrage; nicht hinter dem Seiten-Cache für Inhalte verwenden).

## JavaScript

`window.cmsConsent` (Alias `window.ConsentKit` wie im AddOn): `has(key)`, `accepted()`, `accept(key|keys)` (Einwilligung für
einzelne Dienste wie „… immer erlauben“, für eigene 2-Klick-Lösungen), `open()`, `withdraw()`,
`reset()`, `onChange(fn)`, `embed(provider)`, `allowEmbed(provider, on)`. Ereignisse auf `document`:
`consentkit:ready`, `consentkit:change` (`detail: {accepted, rejected, action}`), `cms:consent`. Mit Consent Mode
zusätzlich `consentkit_ready`/`consentkit_change` im `dataLayer`.

## Protokoll

Einwilligungs-ID, Zeitpunkt, Domain (`main` bzw. `landing:{id}`), Stand (Schnappschuss der angebotenen Dienste mit
Cookies), Entscheidung, akzeptierte/abgelehnte Dienste, GPC-Signal, Sprache – **keine IP-Adresse, kein User-Agent,
keine aufgerufene Seite**. Kennzahlen (30 Tage, je ID die letzte Entscheidung), Filter, CSV (Semikolon, UTF-8 mit BOM).
Aufbewahrung: Einstellung (Standard 1095 Tage), bereinigt täglich nebenbei in der Verwaltung und als geplante Aufgabe `consent_kit.purge` (Manifest `schedule`, System → Geplante Aufgaben):

```bash
php bin/console consent:purge --site=<key> [--days=90]
php bin/console consent:status --site=<key>     # aktive Dienste, Fingerabdrücke, CSP-Hosts
```

Endpunkt `POST /consent/save` (JSON, nur `Sec-Fetch-Site: same-origin` bzw. passender `Origin`, Rate-Limit mit
gehashter IP, IP wird nicht gespeichert).

## Hinweis beim Seitenaufruf

Einstellungen → Darstellung → **Hinweis beim Seitenaufruf** (`open_mode`):

| Wert | Verhalten |
|---|---|
| Immer (Standard) | Hinweis beim ersten Aufruf, solange keine Entscheidung vorliegt |
| Nur bei Bedarf | nur, wenn auf der Seite ein `<consent-embed>` eines angelegten, noch nicht erlaubten Dienstes steht |
| Nie | nur auf Zuruf: Platzhalter, schwebende Schaltfläche oder Link „Datenschutz-Einstellungen“ (`#cookie-einstellungen`) |

Bringt ein optionaler Dienst eigenen Code mit (HTML im head/body, JS nach Einwilligung, Ereignisse), erscheint der
Hinweis bei „Nur bei Bedarf“ trotzdem – sonst würde der Dienst nie starten. Die Einstellungsseite nennt solche Dienste.
GPC und „für diese Sitzung geschlossen“ haben Vorrang; die Vorschau im Design zeigt den Hinweis immer.

## Hinweis nur, wenn nötig

Einstellungen → Darstellung → **Hinweis nur, wenn nötig** (`only_needed`, Standard **an**): Sind auf einer Domain nur
optionale Dienste aktiv, die ausschließlich über Einbettungen mit Platzhalter laden, erscheint beim Seitenaufruf **kein**
Hinweis – unabhängig von „Hinweis beim Seitenaufruf“. Die Einwilligung holt der Platzhalter am Inhalt ein
(`<consent-embed>`: „Inhalt einmal laden“, „{Dienst} immer erlauben“; Video-Block: „{Anbieter}-Video laden“, „künftig
direkt laden“). „Datenschutz-Einstellungen“ im Fußbereich bleibt zum Ansehen und Widerrufen. Sobald ein Dienst aktiv ist,
der nicht so eingeordnet ist, erscheint der Hinweis wie bisher; Dienste-Seite und `consent:status` nennen den Auslöser.

**Merkmal je Dienst** „Nur Einbettung mit Platzhalter“ (Spalte `embed_only`, Formular → Allgemein). Vorlagen leiten es ab
(Gruppe „Externe Medien“, Domains eingebetteter Inhalte, kein Consent Mode, keine Ereignisse, kein `js_default`) oder setzen
`"embed_only": true|false` ausdrücklich – mitgeliefert: YouTube, Vimeo, Google Maps, OpenStreetMap, Spotify, SoundCloud,
Instagram, Facebook, X, TikTok, Podigee, Microsoft Forms. Ob ein Dienst wirklich zählt, prüft `Compiler::embedOnlyIssues()`
am fertigen Dienst: Merkmal gesetzt, nicht Statistik/Marketing, Domains eingebetteter Inhalte vorhanden, kein Consent Mode,
keine Ereignisse, kein Code vor der Einwilligung, Code (head/body/js_accept) höchstens von Hosts des Einbettungs-Anbieters
(z. B. `embed.js` von instagram.com – läuft ohnehin erst nach Einwilligung am Platzhalter). Unklar → Hinweis (sichere Seite).

**Was technisch passiert** (Selbsttest `consent:selftest`, Browser-Mitschnitt beim ersten Besuch):

- Ohne Einwilligung lädt die Seite nichts von YouTube, Google, ytimg oder anderen Anbietern. Der fremde Inhalt steht nur im
  inerten `<template>` des Platzhalters; das Vorschaubild des Video-Blocks kommt vom eigenen Server (einmal serverseitig
  geholt, `Core\Embeds`). Der Platzhalter von `<consent-embed>` zeigt bei YouTube/Vimeo ohne eigenes `poster` das Standbild
  des Videos (Einstellung `video_poster`, Standard an): Port `Thumbnails` → `Klxm\Consent\Host\Thumbnails`, Abruf einmal
  serverseitig über `Core\Proxy::http`, Ablage `media/embeds/consent/`, bis dahin signierter Endpunkt `GET /consent/thumb`.
- Es entsteht kein Cookie und kein Speichereintrag, bis Besucher am Platzhalter handeln; „… immer erlauben“ speichert
  `cms_consent` und protokolliert die Entscheidung (Aktion `embed`), „einmal laden“ speichert nichts.
- Ohne JavaScript bleibt ein Link zum Anbieter (neuer Tab): `<noscript>` im Platzhalter (aus `link` bzw. der iframe-Adresse,
  YouTube/Vimeo: Seite des Videos), im Video-Block „Auf … ansehen“.
- Bestehende Websites: Die Einstellung ist nach dem Update an. Wer den Hinweis trotzdem immer zeigen will, schaltet sie ab;
  ist sie aus, obwohl nichts den Hinweis braucht, meldet `health` (Einrichtung) einen ruhigen Hinweis.

Keine Rechtsberatung: Die Erweiterung beschreibt, was technisch geschieht (kein Zugriff auf Endgeräte und keine
Übertragung an Anbieter vor der Handlung am Platzhalter). Ob das für eine Website genügt – § 25 TDDDG, Art. 6/7 DSGVO,
Datenschutzerklärung – klären im Zweifel Datenschutzbeauftragte oder Rechtsberatung.

## Sprachen

Texte auf der Website: Deutsch, Englisch, Niederländisch, Italienisch, Französisch, Spanisch (`lang/site/*.php`, im Kit
überschreibbar). Dienst-Vorlagen enthalten Beschreibungen und Hinweise in allen sechs Sprachen; fehlt eine Sprache, gilt Englisch vor Deutsch.

## Vorlagen

Die Vorlagen kommen aus dem gemeinsamen Kern (`vendor/consent_kit_base/presets/*.json`, Format `presets/FORMAT.md`) und
gelten gleich für Studio, REDAXO 6 und REDAXO 5; eigene je Website in `storage/…/consent/presets/*.json` (Verwaltung →
Import & Vorlagen). Zusätzliches Feld `csp` (`{script, connect, img, frame}`) für CSP-Hosts.

**Neue oder geänderte Dienste** bitte nur bei [KLXM/consent_kit_base](https://github.com/KLXM/consent_kit_base) einreichen
(siehe dort `CONTRIBUTING.md`) – Studio übernimmt sie mit `tools/base-update.php`.

## Gemeinsamer Kern (klxm/consent_kit_base)

Seit 2.0.0 ist diese Erweiterung eine Hülle um den gemeinsamen Kern [klxm/consent_kit_base](https://github.com/KLXM/consent_kit_base)
(MIT), den auch das REDAXO-6-AddOn consent_kit nutzt: Vorlagen, Web Component, Compiler, Design, Protokoll, Selbsttest und die
öffentlichen Endpunkte (`Klxm\ConsentKitBase\Http`) stehen dort einmal für beide Systeme.

- **Ablage:** unverändert unter `vendor/consent_kit_base/` (src, lang, presets, assets); die Website-Dateien zusätzlich unter
  `assets/` (werden mit der Erweiterung veröffentlicht). Aktualisieren:
  `php extensions/consent_kit/tools/base-update.php --from=/pfad/zu/consent_kit_base [--ref=main]`, dann bauen und
  `php bin/console consent:selftest`.
- **Hülle (Studio):** Verwaltung (`AdminController`, `views/`), Endpunkte mit Ratenbegrenzung und CSP (`PublicController`),
  Block „Externer Inhalt“ (`Block`), Fassade `Repository` und die Anbindung über sieben Schnittstellen (`src/Host/`):
  Store (Tabellen `consent_services`, `consent_revisions`, `consent_log`, Einstellungen `consent.*`), Texts (`Core\Lang`),
  Links (Rechtliches, Seiten-Verweise), Context (Hauptdomain und Landingpages, Rechte, Adressen), Theme (`Core\Design`, auf
  Seiten mit eigenem Stil die Werte des Bereichs), Sanitizer und Embeds (`Core\Sanitizer`, `Core\Embeds`).
- **Daten:** Tabellen, Spalten, Epoche (ab 0) und Cookie `cms_consent` sind gleich geblieben – vorhandene Einwilligungen,
  Dienste und Protokolle gelten nach dem Update weiter, eine Datenmigration ist nicht nötig. Neue Felder des Kerns kommen
  additiv (`Host\Store::addColumn`).

## Im Code festlegen

Dienste, Einstellungen und Design lassen sich in der Konfiguration der Website festlegen – sie gewinnen über die Verwaltung
(Reihenfolge je Dienst: Code > Verwaltung > Vorlage) und erscheinen dort als „Im Code festgelegt“:

```php
// config/sites/{key}.php bzw. config/config.local.php
'consent' => [
    'services' => [
        'matomo' => ['params' => ['matomo_url' => 'https://stats.example.org/', 'site_id' => '3']],   // aus der Vorlage
        'mein_chat' => ['name' => 'Chat', 'grp' => 'functional', 'provider' => 'Beispiel GmbH', /* … */],   // eigener Dienst
    ],
    'settings' => ['layout' => 'bar', 'open_mode' => 'on_demand'],
    'design' => ['accent' => '#0B5FFF'],
],
```

Erweiterungen melden eigene Dienste in ihrem `boot()` mit `Klxm\ConsentKitBase\Config::service('schluessel', [...])`
(nur wenn consent_kit aktiv ist: `class_exists(Klxm\ConsentKitBase\Config::class)`).

## Werkzeuge (seit 2.2.0)

- **Texte** (Verwaltung → Cookie-Einwilligung → Texte): eigene Texte je Sprache für Hinweis, Einstellungen, Platzhalter und
  Gruppen (Einstellung `texts`); leer = mitgelieferter Text.
- **Scanner:** prüft eine Seite der eigenen Website im unsichtbaren Fenster und vergleicht die Namen (nie Werte) von Cookies
  und Speichereinträgen sowie fremde Hosts mit den Diensten, Vorlagen und der Open Cookie Database – mit Vorschlägen.
  Endpunkt `POST /admin/consent/scan` (Recht `consent.manage`, CSRF).
- **Open Cookie Database** (Apache-2.0): mitgeliefert unter `vendor/consent_kit_base/data`; „Open Cookie Database laden“ holt den
  aktuellen Stand für die Website (`storage/…/consent/open-cookie-database.csv`) – nie automatisch.
- **Dienste übernehmen** (Import & Vorlagen): Exporte von consent_kit (REDAXO 5/6, Studio) und consent_manager; übernommene
  Dienste sind inaktiv, vorhandene Schlüssel bleiben unberührt.
- **Block „Cookie-Übersicht (Datenschutzerklärung)“:** alle aktiven Dienste mit Anbieter, Zweck, Drittland, Datenschutzerklärung
  und Einträgen – immer aktuell.
- **Einbettungen automatisch hinter Platzhalter** (Einstellung `auto_embeds`): iframes bekannter Dienste im fertigen HTML.
- **Google Consent Mode** abschaltbar (Einstellung `gcm`: auto/off).

## Rechtliche Prüfliste (seit 2.1.0)

Maßstab: DSK-Orientierungshilfe Digitale Dienste 1.2 (11/2024), DSGVO, TDDDG, WCAG 2.2 – umgesetzt im Kern:

- **Erste Ebene mit Zusammenfassung:** Zwecke, Zahl der Anbieter und Drittländer (Einstellung „Zusammenfassung im Hinweis“,
  Standard an); eigener Text je Sprache möglich.
- **Drittland je Dienst** (Feld im Dienst, aus den Vorlagen übernommen).
- **Keine Kennung im Cookie** (Standard): Der Cookie enthält nur die Entscheidung, jeder Protokolleintrag bekommt eine eigene
  Kennung; „Kennung im Cookie speichern“ schaltet die Verknüpfung wieder ein.
- **Vollständiger Nachweis:** Der Stand speichert auch Texte, Zusammenfassung und Darstellung; „Inhalt einmal laden“ wird
  protokolliert (ohne Cookie).
- **Widerruf ohne Fußlink:** Liegt eine Entscheidung vor und hat die Seite keinen Link „Datenschutz-Einstellungen“, erscheint
  die schwebende Schaltfläche von selbst. Der Hinweis verdeckt den Fokus nicht (WCAG 2.4.11).
- **Warnung**, wenn unter „Notwendig“ Tracker oder Drittanbieter stehen (Verwaltung → Status).

## Übernommen / nicht übernommen

Übernommen (Stand FriendsOfREDAXO/consent_kit 1.5.0): Dienste/Gruppen, 41 Vorlagen (DE/EN/NL/IT/FR/ES), iOS-Fix für den mittigen Dialog, „Hinweis beim Seitenaufruf“, Varianten, Domain-Matrix, Fingerabdrücke + Stände, Consent Mode v2, GPC,
Anbieter-Aufrufe (UET, Clarity, Meta …), Conversions ohne Code, 2-Klick-Platzhalter, Protokoll/CSV/Aufbewahrung,
Design-Editor mit Kontrastprüfung, Import/Export.

Seit 2.2.0 dazugekommen: Cookie-Scanner, Open-Cookie-Database-Katalog, Übernahme aus consent_manager und consent_kit-Exporten,
Texte je Sprache (Verwaltung → Texte), automatische Platzhalter für Einbettungen (`<oembed>` kennt der Rich-Text von Studio
nicht, iframes aus Erweiterungen und eigenem HTML schon).

Nicht übernommen: WriteAssist-Übersetzung, Inline-`text/plain`-Skripte (CSP), Nonce-Unterstützung (Studio lädt Stile und
Skripte als Dateien), eigene Hover-Farben und Gestaltung der Keks-Schaltfläche (Studio übernimmt Farben und Form aus dem Kit),
Gruppen-Reparatur aus 1.4.0 (Gruppen sind in Studio fest).

## Lizenz

MIT wie KLXM Studio; portierte Teile ebenfalls MIT (© Friends Of REDAXO, KLXM Crossmedia GmbH), der gemeinsame Kern
klxm/consent_kit_base MIT (`vendor/consent_kit_base/LICENSE`) – siehe `LICENSE` und `THIRD-PARTY-NOTICES.md`.
