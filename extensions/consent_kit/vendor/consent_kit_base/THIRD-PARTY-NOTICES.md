# Third-party notices – extension „consent_kit“

## FriendsOfREDAXO/consent_kit (MIT) – ported

- Source: https://github.com/FriendsOfREDAXO/consent_kit (1.0.0-beta3, commit f4777e7; fixes and templates up to 1.5.0), developed by KLXM Crossmedia
  GmbH for Friends Of REDAXO.
- License: MIT – © 2026 Friends Of REDAXO, KLXM Crossmedia GmbH. Full text in `LICENSE` of this extension.
- Ported and adapted: 41 service templates (`presets/*.json`, unchanged except that they are loaded by
  `src/Presets.php`), `presets/FORMAT.md`, the web component `<consent-kit>`/`<consent-embed>` (rewritten for a strict
  CSP without inline scripts/styles and split into core + lazily loaded UI), the frontend texts, config building,
  variants/placeholders, fingerprints and revisions, conversion events and the log; the catalogue look-up
  (`lib/Catalog.php` → `src/Catalog.php`), the cookie scanner (`lib/Api/Lookup.php`, scanner of `assets/backend.js` →
  `src/Scanner.php`, `assets/js/consent-scan.mjs`) and the consent_manager import (`lib/LegacyImporter.php` →
  `src/Import/ConsentManager.php`).
- Added by KLXM Studio (MIT): `presets/_csp.json` (CSP hosts per template), CSP integration, theme
  integration (2-click videos, footer link), design derivation from the site's design tokens, admin UI, block.

## Open Cookie Database (Apache-2.0) – bundled as data

- Source: https://github.com/jkwakman/Open-Cookie-Database (file `open-cookie-database.csv`), maintained by
  jkwakman and contributors.
- License: Apache License 2.0 – full text in `data/LICENSE-open-cookie-database.txt`. The upstream repository has no
  NOTICE file.
- Bundled unchanged as `data/open-cookie-database.csv`; state (commit, date, rows, SHA-256) in
  `data/open-cookie-database.json` (commit 0d24676 of 2026-11-06, 2288 entries, fetched 2026-11-29).
- Used by `src/Catalog.php` (look-up for the cookie scanner) only. `bin/catalog-update` replaces the file with the
  current upstream version on request; hosts may keep a newer copy in their own data folder (`Catalog::useFile()`).
- Modifications: none to the data. Descriptions are shown as published (English).
