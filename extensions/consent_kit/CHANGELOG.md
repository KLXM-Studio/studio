# Changelog – Erweiterung „consent_kit“

## 2.5.0 (2026-12-19)

- **Eigenes Recht für den Code der Dienste** (`consent.code`, Kern 2.0.0-beta.8, Commit 7ddee89): HTML, JavaScript, CSP,
  Ereignisse, Varianten, Einbettungs-Hosts und Platzhalter-Definitionen laufen auf jeder Seite – ändern darf sie nur, wer das
  Recht hat (Administration immer, Konsole immer). Ohne es sind die Felder sichtbar, aber gesperrt; beim Speichern behält der
  Kern (`CodeGuard::lock()`) den gespeicherten Code, ein neuer Dienst den der Vorlage – auch bei manipulierten Anfragen.
  Platzhalter-Werte (z. B. Mess-ID) bleiben bearbeitbar, dürfen ohne das Recht aber keine Anführungszeichen, `<`, `>` oder
  Leerzeichen enthalten. Eigene Vorlagen hochladen/löschen und Dienste mit Code übernehmen nur mit dem Recht.
  Neue Port-Methode `Host\Context::canEditCode()`.

## 2.4.0 (2026-12-03)

- **Kern 2.0.0-beta.7** (8494f37, mit beta.5 und beta.6): Platzhalter von YouTube und Vimeo zeigen ohne eigenes Vorschaubild das Standbild
  des Videos – Einstellung „Standbild hinter YouTube- und Vimeo-Platzhaltern“ (`video_poster`, Standard an). Studio meldet dafür
  den Port `Thumbnails` an (`Klxm\Consent\Host\Thumbnails`): Abruf über den zentralen Proxy (`Core\Proxy::http`, nur die
  registrierten Hosts von YouTube/Vimeo), Ablage im Medienordner der Website (`media/embeds/consent/`), bis dahin der signierte
  Endpunkt `GET /consent/thumb`. Besucher fragen bis zur Einwilligung nie beim Anbieter an. `['poster' => '']` schaltet es je
  Platzhalter ab.
- Platzhalter: Inhalt standardmäßig zentriert (`--ck-embed-align` jetzt `center`), Absätze auf derselben Achse wie Titel und
  Knöpfe; mit Standbild wächst der Platzhalter mit dem Inhalt (schnitt auf schmalen Schirmen Titel und Knöpfe ab).
- Aus beta.5: Fußlinks und Widerruf im Hinweis immer sichtbar, Bildlauf-Hinweis, Cookies mit angehängter Kennung werden beim
  Widerruf gelöscht, Gestaltungsvariablen für den Platzhalter.

## 2.3.0 (2026-11-29)

- **Kern 2.0.0-beta.4** (cde5668): Der Platzhalter nennt unter dem Text das Drittland (falls eingetragen) und verlinkt die
  Datenschutzerklärung des Anbieters. Übernommene Dienste ergänzen fehlende Angaben (Drittland, Einbettungs-Hosts,
  Speichereinträge, CSP, Quellen) aus der gleichnamigen Vorlage.
- Neue Einstellung „Gültigkeit einer Ablehnung“ (Tage, 0 = wie die Entscheidung): eigene Laufzeit des Cookies, wenn nur
  Notwendiges erlaubt wird – vorbereitet für die Sperrfrist des „Digital Omnibus“ (Entwurf, noch kein geltendes Recht).

## 2.2.0 (2026-11-29)

- **Werkzeuge** (Kern 8f28960): Seite „Texte“ (eigene Texte je Sprache inkl. Gruppen), Seite „Scanner“ mit Open Cookie Database
  (mitgeliefert, Apache-2.0; „laden“ holt den aktuellen Stand), „Dienste übernehmen“ aus Exporten von consent_kit und
  consent_manager, Block „Cookie-Übersicht (Datenschutzerklärung)“, Einstellungen „Einbettungen automatisch hinter Platzhalter“
  und „Google Consent Mode“ (auto/aus).
- Der eigene Text der ersten Ebene steht jetzt unter „Texte“ (vorher Einstellungen).

## 2.1.0 (2026-11-29)

- **Box barrierefrei (Kern 9b7d8a4, WCAG 2.4.11):** höchstens halb so hoch wie der Bildschirm, der Inhalt scrollt; landet der Fokus hinter der Box und lässt sich nicht freiscrollen, klappt der Hinweis zur Schaltfläche zusammen (ohne Entscheidung).
- Stand in der Verwaltung zeigt, was Besucher gesehen haben (Texte, Zusammenfassung, Darstellung).

- **Rechtliche Prüfliste umgesetzt** (Kern 8f7e038; DSK-Orientierungshilfe Digitale Dienste 1.2, DSGVO, TDDDG, WCAG 2.2):
  Zusammenfassung in der ersten Ebene (Zwecke, Anbieter, Drittländer), eigener Text je Sprache, Feld „Drittland“ je Dienst
  (Migration 3, aus der Vorlage übernommen), keine Kennung im Cookie als Standard, Stand mit Texten und Darstellung,
  „einmal laden“ im Protokoll, schwebende Schaltfläche ohne Fußlink, Fokus nicht verdeckt, Warnung bei Trackern in „Notwendig“.
- **Vorlagen aktualisiert:** Cookies und Speicher aller 41 Dienste gegen die Doku der Anbieter geprüft (Stand 2026-11-29), mit Quellen.
- **Im Code festlegen:** `'consent' => ['services' => …, 'settings' => …, 'design' => …]` in der Website-Konfiguration; die
  Verwaltung zeigt, was im Code festliegt.

## 2.0.0 (2026-11-29)

- **Gemeinsamer Kern:** Die Erweiterung baut auf [klxm/consent_kit_base](https://github.com/KLXM/consent_kit_base) auf, den auch
  REDAXO 6 nutzt. Vorlagen, Web Component, Compiler, Design, Protokoll, Selbsttest und die öffentlichen Endpunkte kommen von
  dort (`vendor/consent_kit_base/`, aktualisiert mit `tools/base-update.php`); Studio liefert Verwaltung, Block und die
  Anbindung über sieben Schnittstellen (`src/Host/`).
- **Keine Datenmigration:** Tabellen, Einstellungen, Epoche und Cookie bleiben gleich – Dienste, Einwilligungen und Protokolle
  gelten weiter.
- **Hinweis in den Farben des Bereichs:** Auf Seiten mit eigenem Stil (Core\DesignAreas) nutzt der Hinweis die Design-Werte
  des Bereichs.
- Behoben (aus dem Kern): Attribute ohne Wert (z. B. `async`) im Code eines Dienstes lösten Warnungen aus.
- Entfallen: `Klxm\Consent\{Consent, Compiler, Design, Log, Presets, Events, SelfTest}` – jetzt `Klxm\ConsentKitBase\…`;
  `Repository` bleibt als Fassade.

## 1.5.0 (2026-11-21)

- **Neu: „Hinweis nur, wenn nötig“** (Einstellungen → Darstellung, `only_needed`). Sind nur Dienste aktiv, die ausschließlich
  über Einbettungen mit Platzhalter laden (z. B. nur YouTube), erscheint beim Seitenaufruf kein Hinweis mehr; die Platzhalter
  holen die Einwilligung am Inhalt ein („einmal laden“, „… immer erlauben“), „Datenschutz-Einstellungen“ im Fußbereich bleibt.
  Mit Statistik, Marketing, Skripten oder einem Dienst ohne Platzhalter erscheint der Hinweis wie bisher.
- **Verhaltensänderung: Standard an – auch für bestehende Websites.** Websites, auf denen nur Einbettungen aktiv sind, zeigen
  nach dem Update keinen Hinweis beim ersten Besuch mehr. Wer ihn trotzdem will: Einstellung ausschalten (dann meldet
  `health` einen ruhigen Hinweis, dass er nicht nötig wäre).
- **Merkmal „Nur Einbettung mit Platzhalter“** je Dienst (Spalte `embed_only`, Migration 2, additiv): aus Vorlagen abgeleitet
  (Externe Medien: YouTube, Vimeo, Karten, Instagram, Facebook, X, TikTok, Spotify, SoundCloud, Podigee, Microsoft Forms),
  für eigene Dienste im Formular; Vorlagen-Feld `embed_only` (optional, `presets/FORMAT.md`). Bestehende Dienste aus solchen
  Vorlagen erhalten das Merkmal bei der Migration. Gründe, warum ein Dienst nicht zählt, stehen im Formular.
- Platzhalter ohne JavaScript: Link zum Anbieter in neuem Tab, auch ohne `link`-Option (aus der iframe-Adresse; YouTube/Vimeo:
  Seite des Videos).
- Dienste-Seite: Status nennt, ob und warum der Hinweis erscheint; Marke „Nur Platzhalter“. `consent:status` zeigt je Dienst
  „Platzhalter“/„Hinweis“. Neuer Selbsttest `consent:selftest`.

## 1.4.0 (2026-11-21)

- **Namensraum umbenannt:** `MyCms\Consent\…` heißt jetzt `Klxm\Consent\…` (wie `Klxm\Members`, `Klxm\Motion`) – der Altname „MyCms“
  verschwindet aus dem Code. Für Website und Verwaltung ändert sich nichts; eigener Code, der Klassen der Erweiterung direkt aufruft,
  muss den neuen Namensraum verwenden.

## 1.3.0 (2026-11-19)

Abgleich mit FriendsOfREDAXO/consent_kit 1.5.0:

- **Behoben: Hinweis auf iPhone und iPad unsichtbar, Seite gesperrt** (1.2.1). Ältere WebKit-Versionen ließen den mittigen
  Dialog (Layout „modal“ und die Einstellungen) auf 0 px zusammenfallen. Der Dialog erhält jetzt seine Inhaltshöhe, das
  Höchstmaß des Inhalts richtet sich nach dem Viewport (mit `vh`-Rückfall für Safari ohne `dvh`). Zusätzlich prüft er nach
  dem Öffnen seine Höhe und öffnet im Notfall nicht-modal – ein Darstellungsfehler sperrt die Seite nicht mehr.
- **Neue Vorlagen:** Microsoft Forms (Externe Medien), OpenAI Measurement Pixel nur für Besucher aus ChatGPT-Anzeigen,
  Leadfeeder (Dealfront) Website-Tracker (beide Marketing) – mit CSP-Hosts in `presets/_csp.json`. Jetzt 41 Vorlagen.
- **Französisch und Spanisch** für alle Texte auf der Website (`lang/site/fr.php`, `es.php`) und in den Vorlagen (gilt für
  neu angelegte Dienste). Texte der Studio-eigenen Gruppen und Hinweise sind ergänzt.
- Aktualisierte Texte und Prüfdaten der bestehenden Vorlagen.
- Nicht übernommen (in Studio anders gelöst oder nicht nötig): Nonce-CSP, eigene Hover-Farben und Gestaltung der
  Keks-Schaltfläche, Reparatur fehlender Gruppen, Übernahme aus consent_manager, Dunkelmodus des REDAXO-Backends.

## 1.2.0 (2026-10-04)

Abgleich mit FriendsOfREDAXO/consent_kit 1.1.0:

- **Neu: „Hinweis beim Seitenaufruf“** (Einstellungen → Darstellung, `open_mode`): *Immer* (Standard, wie bisher), *Nur bei
  Bedarf* (nur wenn auf der Seite ein `<consent-embed>` eines bekannten, noch nicht erlaubten Dienstes steht) oder *Nie*
  (nur über Platzhalter, schwebende Schaltfläche oder den Link „Datenschutz-Einstellungen“). Bringt ein optionaler Dienst
  eigenen Code mit (head/body, js_accept, Ereignisse), erscheint der Hinweis bei „Nur bei Bedarf“ trotzdem – sonst würde
  er nie starten; „Nie“ unterdrückt ausnahmslos. GPC und „für diese Sitzung geschlossen“ haben weiter Vorrang, die Vorschau
  zeigt immer. Unbekannte Werte fallen auf „Immer“ zurück. Die Einstellungsseite warnt und nennt solche Dienste beim Namen.
- **Neu: Niederländisch und Italienisch** für alle Texte auf der Website (`lang/site/nl.php`, `it.php`) und in den
  Dienst-Vorlagen (Beschreibungen, Hinweise, Parameter) – gilt für neu angelegte Dienste. Die Zwecke der Cookie- und
  Storage-Einträge speichert die Erweiterung weiterhin deutsch/englisch; fehlt eine Sprache, gilt jetzt Englisch vor Deutsch.
- **Wording:** „Datenschutz-Einstellungen“ statt „Cookie-Einstellungen“ (Link im Fußbereich, schwebende Schaltfläche,
  Hinweistext, Platzhalter; en: „Privacy settings“) – der Dialog verwaltet Dienste und jede Art von Speicher. Im Kit
  überschriebene Texte bleiben; der Anker `#cookie-einstellungen` funktioniert weiter.
- Keine Datenbankänderung nötig; ohne Einstellung bleibt das Verhalten unverändert.

## 1.1.0 (2026-10-02)

Angepasst an die Integrationspunkte von KLXM Studio 1.0 (Entwicklerhandbuch → Erweiterungen → „Integrationspunkte und Regeln“):

- Verwaltung als Einstellungsseite (`adminPage`, Art `settings`): **Administration → Einstellungen → Cookie-Einwilligung**
  statt eigenem Menüpunkt; nur sichtbar mit Recht `consent.manage` und eingeschalteter Funktion `consent`. Adresse unverändert.
- Jede Verwaltungsroute nennt ihr Recht (`consent.manage`) – Anmeldung, Recht und CSRF prüft der Router vor dem Controller
  (`extensions:list` meldet keine Altform mehr).
- Datum im Protokoll und bei Ständen über `Core\Format` (Sprache der Verwaltung, „24.09.2026, 14:05“).
- `composer.json` (Paket `klxm/studio-consent-kit`, Typ `klxm-studio-extension`).
- Begriffe: „Kit“ statt „Theme“ in Kommentaren.

## 1.0.1 (2026-09-27)

Abgleich mit FriendsOfREDAXO/consent_kit 1.0.0 (commit c5f31ce):

- Platzhalter `<consent-embed>` auf schmalen Schirmen nicht mehr abgeschnitten: Mindesthöhe am Host, Platzhalter wächst
  mit seinem Inhalt (vorher lief der Text oben heraus bzw. schob den Platzhalter unter ~400 px über den Rand).
- Fehlender oder inaktiver Dienst: „Dieser Inhalt ist derzeit nicht verfügbar“ statt „einmal laden“ (vorher ließ sich der
  Inhalt ohne Angaben im Hinweis laden); Name aus der Vorlage, Hinweis für angemeldete Redakteure, Warnung in der Konsole.
  `consent_embed()` gibt dafür den Platzhalter aus statt nichts.
- Platzhaltertext: `{privacy}`, `{imprint}`, `{service_privacy}` werden zu Links.
- JS-API `cmsConsent.accept(key|keys)` für eigene 2-Klick-Lösungen (Protokoll-Aktion `embed`).
- Nicht übernommen, weil im Port nicht vorhanden bzw. schon gelöst: Cache-Buster für eigenes Stylesheet, `--ck-rem`
  (kein Kit verkleinert die Grundschrift), Backend-Filter mit `hidden`.

## 1.0.0 (2026-09-25)

- Erste Fassung für KLXM Studio: Port des REDAXO-AddOns consent_kit (MIT, 1.0.0-beta3).
- Dienste in Gruppen (Notwendig, Funktional, Statistik, Marketing, Externe Medien), 38 Vorlagen DE/EN, eigene Vorlagen
  (Import/Export im Format des AddOns), Domain-Matrix (Hauptdomain + Landing-Domains), Varianten je Domain/Sprache.
- Web Component mit nativem `<dialog>`, Shadow DOM, Box/Leiste/Dialog/Off-Canvas, gleichwertige Schaltflächen,
  `prefers-reduced-motion`, `forced-colors`, Farben aus den Design-Tokens der Website (hell/dunkel).
- Strikte CSP: kein Inline-Code; Dienst-Code als Datei der eigenen Domain; fremde Hosts erst nach Einwilligung in der
  CSP (einmaliges Neuladen); iframe-Hosts aktiver Dienste für den 2-Klick-Platzhalter.
- Integration mit den Video-Blöcken der Kits (`window.cmsConsent`), Block „Externer Inhalt (mit Einwilligung)“,
  „Cookie-Einstellungen“ im Fußbereich (`footer_links()`), `consent_settings_link()`, `consent_embed()`, `consent_has()`.
- Google Consent Mode v2 (Basic Mode), Global Privacy Control, Anbieter-Aufrufe (UET, Clarity, Meta) aus den Vorlagen,
  Conversions ohne Code.
- Protokoll ohne IP/User-Agent mit Stand-Schnappschuss, Kennzahlen, CSV-Export, Aufbewahrung + `consent:purge`.
- Design-Editor mit Live-Vorschau und Kontrastprüfung.
