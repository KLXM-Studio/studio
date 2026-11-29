<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit lib/Log.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Proof log (Art. 7(1) GDPR) – data-minimal: consent id, time, domain, revision, decision, accepted/rejected services,
 * GPC signal, language. NOT stored: IP address, user agent, requested page.
 */
final class Log
{
    public const ACTIONS = ['accept_all' => 'Alle akzeptiert', 'reject_all' => 'Alle abgelehnt', 'custom' => 'Auswahl', 'embed' => 'Über Platzhalter erlaubt', 'embed_once' => 'Einmal geladen (Platzhalter)', 'withdraw' => 'Widerrufen', 'gpc' => 'Abgelehnt (GPC-Signal)'];

    public static function add(string $id, string $action, array $accepted, array $rejected, int $revision, string $domain, bool $gpc, string $lang): void
    {
        $row = [
            'consent_id' => $id, 'created_at' => date('Y-m-d H:i:s'), 'host' => $domain, 'revision_id' => $revision, 'action' => $action,
            'accepted' => array_values($accepted), 'rejected' => array_values($rejected), 'gpc' => $gpc, 'lang' => $lang,
        ];
        Ports::store()->logAdd($row);
        Config::notify($row);
    }

    public static function count(): int
    {
        return Ports::store()->ready() ? Ports::store()->logCount() : 0;
    }

    /** Delete entries older than $days days (null = setting, 0 = never). @return int number deleted */
    public static function purge(?int $days = null): int
    {
        if (!Ports::store()->ready()) return 0;
        $days ??= (int) Consent::settings()['retention'];
        if ($days <= 0) return 0;
        $n = Ports::store()->logPurge(time() - $days * 86400);
        Ports::store()->set('purged_at', date('Y-m-d H:i:s'));
        return $n;
    }

    /** On the side in the admin (at most once a day) – in addition to cron/CLI consent:purge */
    public static function maybePurge(): void
    {
        $last = (string) Ports::store()->get('purged_at', '');
        if ($last === '' || strtotime($last) < time() - 86400) self::purge();
    }

    /** Valid filter: id, action, from (YYYY-MM-DD), to, domain */
    public static function filter(array $f): array
    {
        $out = [];
        if (($f['id'] ?? '') !== '') $out['id'] = (string) $f['id'];
        if (isset(self::ACTIONS[$f['action'] ?? ''])) $out['action'] = (string) $f['action'];
        foreach (['from', 'to'] as $k) if (preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) ($f[$k] ?? ''))) $out[$k] = (string) $f[$k];
        if (($f['domain'] ?? '') !== '') $out['domain'] = (string) $f['domain'];
        return $out;
    }

    public static function list(array $f, int $limit = 50, int $offset = 0): array
    {
        return Ports::store()->logFind(self::filter($f), max(1, $limit), max(0, $offset));
    }

    public static function total(array $f): int
    {
        return Ports::store()->logCount(self::filter($f));
    }

    /** Figures of the last $days days – per consent id only the latest decision counts */
    public static function stats(int $days = 30): array
    {
        $rows = Ports::store()->logLatest(time() - $days * 86400);
        $actions = array_fill_keys(array_keys(self::ACTIONS), 0);
        $services = [];
        foreach ($rows as $r) {
            $actions[$r['action']] = ($actions[$r['action']] ?? 0) + 1;
            foreach ((array) $r['accepted'] as $k) $services[$k] = ($services[$k] ?? 0) + 1;
        }
        arsort($services);
        return ['total' => count($rows), 'actions' => $actions, 'services' => $services];
    }

    /** CSV (Semikolon, UTF-8 mit BOM – öffnet direkt in Excel) mit den Filtern der Ansicht */
    public static function csv(array $f): string
    {
        $out = "\xEF\xBB\xBF" . implode(';', ['ID', 'Einwilligungs-ID', 'Zeitpunkt', 'Domain', 'Stand', 'Entscheidung', 'Akzeptiert', 'Abgelehnt', 'GPC', 'Sprache']) . "\r\n";
        $cell = function ($v): string {
            $v = (string) $v;
            if ($v !== '' && str_contains('=+-@', $v[0])) $v = "'" . $v;   // keine Formeln in Tabellenprogrammen
            return '"' . str_replace('"', '""', $v) . '"';
        };
        for ($off = 0; ; $off += 1000) {
            $rows = self::list($f, 1000, $off);
            foreach ($rows as $r) {
                $out .= implode(';', array_map($cell, [$r['id'], $r['consent_id'], $r['created_at'], $r['host'], $r['revision_id'], I18n::admin(self::ACTIONS[$r['action']] ?? $r['action']),
                    implode(', ', $r['accepted']), implode(', ', $r['rejected']), $r['gpc'] ? '1' : '0', $r['lang']])) . "\r\n";
            }
            if (count($rows) < 1000) break;
        }
        return $out;
    }
}
