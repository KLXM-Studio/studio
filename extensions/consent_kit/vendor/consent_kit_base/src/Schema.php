<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Data model shared by all hosts: groups, code fields, storage item types, units, Google Consent Mode signals and
 * the default settings. Labels are German source texts, translated with {@see I18n}.
 */
final class Schema
{
    public const GROUPS = [
        'necessary' => ['Notwendig', 'Diese Dienste sind für den Betrieb der Website erforderlich und können nicht deaktiviert werden.', true],
        'functional' => ['Funktional', 'Diese Dienste stellen Zusatzfunktionen bereit, etwa Spamschutz, Terminbuchung oder Chat.', false],
        'statistics' => ['Statistik', 'Diese Dienste erfassen, wie die Website genutzt wird, um sie verbessern zu können.', false],
        'marketing' => ['Marketing', 'Diese Dienste werden eingesetzt, um Werbung auszuspielen und deren Erfolg zu messen.', false],
        'media' => ['Externe Medien', 'Inhalte von Video-, Karten- und Social-Media-Plattformen werden erst nach Einwilligung geladen.', false],
    ];
    public const CODE_FIELDS = ['html_head', 'html_body', 'js_default', 'js_accept', 'js_revoke'];
    public const ITEM_TYPES = ['cookie' => 'Cookie', 'local_storage' => 'Local Storage', 'session_storage' => 'Session Storage', 'indexed_db' => 'IndexedDB'];
    public const UNITS = ['session' => 'Sitzung', 'minutes' => 'Minuten', 'hours' => 'Stunden', 'days' => 'Tage', 'months' => 'Monate', 'years' => 'Jahre', 'persistent' => 'Unbegrenzt'];
    public const GCM_SIGNALS = ['ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage', 'functionality_storage', 'personalization_storage', 'security_storage'];
    public const SETTING_DEFAULTS = [
        'layout' => 'box',            // box | bar | modal | offcanvas
        'position' => 'bottom-left',  // bottom-left | bottom-right | top-left | top-right
        'theme' => 'site',            // site (folgt dem Dunkelmodus der Website) | light | dark | auto
        'dismiss' => true,            // Schließen-Schaltfläche (×) ohne Entscheidung
        'open_mode' => 'always',      // Hinweis beim Seitenaufruf: always | on_demand (nur bei gesperrtem Inhalt) | never (nur auf Zuruf)
        'only_needed' => true,        // „Hinweis nur, wenn nötig“: kein Hinweis, solange nur Einbettungen mit Platzhalter aktiv sind (Consent::bannerRequired)
        'trigger' => false,           // schwebende Schaltfläche (Standard aus: „Datenschutz-Einstellungen“ steht im Fußbereich)
        'footer_link' => true,        // „Datenschutz-Einstellungen“ automatisch in der Rechtliches-Zeile der Kits
        'banner_groups' => false,     // Gruppen im Hinweis (nur Dialog/Off-Canvas)
        'days' => 365,                // Gültigkeit der Entscheidung
        'reject_days' => 0,           // Gültigkeit einer reinen Ablehnung (nichts Optionales erlaubt), 0 = wie 'days'; Digital Omnibus (Entwurf): Sperrfrist nach Ablehnung, Kommission 6, Rat 4 Monate
        'reload' => true,             // nach Widerruf neu laden
        'gpc' => 'reject',            // reject | ask | ignore
        'gcm_redaction' => true,
        'gcm_passthrough' => false,
        'gcm_wait' => 500,
        'retention' => 1095,          // Tage, 0 = nie löschen
        'privacy' => '',              // Link (page:ID, /pfad, https://…); leer = Einstellung des Kits
        'imprint' => '',
        'consent_id' => false,        // ID in the cookie (links log entries of one visitor); default off – DSK OH Digitale Dienste Rn. 84
        'intro' => [],                // own first-layer text per language code ['de' => '…']; empty = text of the core
        'texts' => [],                // own texts per language: ['de' => ['title' => '…', 'accept_all' => '…', 'group_statistics' => '…', 'group_statistics_text' => '…']]
        'gcm' => 'auto',
        'auto_embeds' => false,       // wrap iframes/<oembed> of known services in the page into the 2-click placeholder              // Google Consent Mode: auto (when a service sends signals) | off
        'video_poster' => true,       // stills of YouTube/Vimeo behind placeholders through the own server (needs the Thumbnails port)
        'summary' => true,            // first layer: purposes, number of providers, third countries (DSK Rn. 53, 119)
    ];

    /** Columns holding JSON in a service row */
    /** Text columns besides the code fields */
    public const TEXT_COLUMNS = ['skey', 'grp', 'name', 'provider', 'privacy_url', 'preset', 'verified', 'third_country'];

    public const JSON_COLUMNS = ['description', 'params', 'param_defs', 'gcm', 'embed_hosts', 'csp', 'items', 'events', 'variants', 'hosts', 'sources', 'note'];

    /** Database row of a service → array for the core (JSON decoded, types, CSP keys) */
    public static function decodeService(array $r): array
    {
        foreach (self::JSON_COLUMNS as $k) {
            $v = is_array($r[$k] ?? null) ? $r[$k] : json_decode((string) ($r[$k] ?? ''), true);
            $r[$k] = is_array($v) ? $v : [];
        }
        $r['id'] = (int) ($r['id'] ?? 0);
        $r['active'] = (bool) ($r['active'] ?? false);
        $r['prio'] = (int) ($r['prio'] ?? 0);
        $r['embed_only'] = (bool) ($r['embed_only'] ?? false);
        foreach (self::CODE_FIELDS as $k) {
            $r[$k] = (string) ($r[$k] ?? '');
        }
        foreach (self::TEXT_COLUMNS as $k) {
            $r[$k] = (string) ($r[$k] ?? '');
        }
        $r['csp'] += ['script' => [], 'connect' => [], 'img' => [], 'frame' => []];

        return $r;
    }

    /**
     * Data of a service → database columns (only the given keys; JSON encoded, line breaks normalized)
     *
     * @return array<string, string|int>
     */
    public static function encodeService(array $data): array
    {
        $row = [];
        foreach (self::TEXT_COLUMNS as $k) {
            if (array_key_exists($k, $data)) {
                $row[$k] = (string) $data[$k];
            }
        }
        foreach (self::CODE_FIELDS as $k) {
            if (array_key_exists($k, $data)) {
                $row[$k] = str_replace("\r\n", "\n", (string) $data[$k]);
            }
        }
        foreach (self::JSON_COLUMNS as $k) {
            if (array_key_exists($k, $data)) {
                $row[$k] = (string) json_encode($data[$k] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        foreach (['active', 'embed_only'] as $k) {
            if (array_key_exists($k, $data)) {
                $row[$k] = $data[$k] ? 1 : 0;
            }
        }
        if (array_key_exists('prio', $data)) {
            $row['prio'] = (int) $data['prio'];
        }

        return $row;
    }

    /**
     * Display order: group (as in GROUPS), prio, id
     *
     * @param list<array<string, mixed>> $services decoded
     * @return list<array<string, mixed>>
     */
    public static function sortServices(array $services): array
    {
        $order = array_flip(array_keys(self::GROUPS));
        usort($services, static fn (array $a, array $b): int => [$order[$a['grp']] ?? 9, $a['prio'], $a['id']] <=> [$order[$b['grp']] ?? 9, $b['prio'], $b['id']]);

        return $services;
    }

    /** Stored settings merged with the defaults */
    public static function settings(array $stored): array
    {
        return array_replace(self::SETTING_DEFAULTS, array_intersect_key($stored, self::SETTING_DEFAULTS));
    }
}
