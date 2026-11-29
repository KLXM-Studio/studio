# Third-party notices – extension „consent_kit“

## KLXM/consent_kit_base (MIT) – bundled unchanged

- Source: https://github.com/KLXM/consent_kit_base (version in `vendor/consent_kit_base/VERSION.txt`), shared consent core of
  KLXM Studio and REDAXO 6 (consent_kit).
- License: MIT – © KLXM Crossmedia GmbH and contributors. Full text in `vendor/consent_kit_base/LICENSE`; its own notices in
  `vendor/consent_kit_base/THIRD-PARTY-NOTICES.md` (templates, web component and texts ported from FriendsOfREDAXO/consent_kit, below).
- Bundled under `vendor/consent_kit_base/` (src, lang, presets, assets) and `assets/` (published website files), updated with
  `tools/base-update.php`.

## Open Cookie Database (Apache-2.0) – bundled unchanged

- Source: https://github.com/jkwakman/Open-Cookie-Database, bundled by consent_kit_base as
  `vendor/consent_kit_base/data/open-cookie-database.csv` (state in `open-cookie-database.json`).
- License: Apache-2.0 – full text in `vendor/consent_kit_base/data/LICENSE-open-cookie-database.txt`. Used for the cookie scanner
  and suggestions; „Open Cookie Database laden“ stores a fresh copy per website.

## FriendsOfREDAXO/consent_kit (MIT) – ported

- Source: https://github.com/FriendsOfREDAXO/consent_kit (1.0.0-beta3, commit f4777e7; fixes and templates up to 1.5.0), developed by KLXM Crossmedia
  GmbH for Friends Of REDAXO.
- License: MIT – © 2026 Friends Of REDAXO, KLXM Crossmedia GmbH. Full text in `LICENSE` of this extension.
- Ported and adapted: 41 service templates (`presets/*.json`, now in the shared core
  `vendor/consent_kit_base/presets`), `presets/FORMAT.md`, the web component `<consent-kit>`/`<consent-embed>` (rewritten for a strict
  CSP without inline scripts/styles and split into core + lazily loaded UI), the frontend texts, config building,
  variants/placeholders, fingerprints and revisions, conversion events and the log.
- Added by KLXM Studio (MIT): `presets/_csp.json` (CSP hosts per template), CSP integration, theme
  integration (2-click videos, footer link), design derivation from the site's design tokens, admin UI, block.

