<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

use Core\Database;
use Klxm\ConsentKitBase\Consent;
use Klxm\ConsentKitBase\Presets;
use Klxm\ConsentKitBase\Schema;

/**
 * Speicher des Kerns (klxm/consent_kit_base, Port Store) auf den Tabellen der Website – dieselben wie vor dem Umstieg auf den
 * Kern, Daten bleiben unverändert:
 *   consent_services   Dienste (JSON-Spalten laut Schema::JSON_COLUMNS)
 *   consent_revisions  Stände je Domain
 *   consent_log        Protokoll – ohne IP/User-Agent
 * Einstellungen, Design, Epoche und „zuletzt bereinigt“ in app()->settings unter consent.{settings|design|epoch|purged_at}.
 */
final class Store implements \Klxm\ConsentKitBase\Port\Store
{
    private ?array $cache = null;

    public static function migrate(Database $db): void
    {
        $mysql = $db->driver === 'mysql';
        $pk = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $big = $mysql ? 'MEDIUMTEXT' : 'TEXT';
        $ine = $mysql ? '' : 'IF NOT EXISTS ';
        $db->query("CREATE TABLE IF NOT EXISTS consent_services (id $pk, skey VARCHAR(60) NOT NULL, grp VARCHAR(20) NOT NULL DEFAULT 'statistics',
            active INT NOT NULL DEFAULT 0, prio INT NOT NULL DEFAULT 0, name VARCHAR(190) NOT NULL, description $big, provider TEXT, privacy_url TEXT,
            params $big, param_defs $big, html_head $big, html_body $big, js_default $big, js_accept $big, js_revoke $big,
            gcm TEXT, embed_hosts TEXT, csp TEXT, items $big, events $big, variants $big, hosts TEXT, preset VARCHAR(60),
            sources TEXT, verified VARCHAR(20), note TEXT, created_at VARCHAR(25), updated_at VARCHAR(25))");
        $db->query("CREATE UNIQUE INDEX {$ine}consent_services_key ON consent_services (skey)");
        $db->query("CREATE TABLE IF NOT EXISTS consent_revisions (id $pk, host VARCHAR(190) NOT NULL, hash VARCHAR(64) NOT NULL, snapshot $big, created_at VARCHAR(25))");
        $db->query("CREATE INDEX {$ine}consent_revisions_host ON consent_revisions (host" . ($mysql ? '(100)' : '') . ', id)');
        $db->query("CREATE TABLE IF NOT EXISTS consent_log (id $pk, consent_id VARCHAR(40), created_at VARCHAR(25) NOT NULL, host VARCHAR(190),
            revision_id INT, action VARCHAR(20) NOT NULL, accepted TEXT, rejected TEXT, gpc INT NOT NULL DEFAULT 0, lang VARCHAR(10))");
        $db->query("CREATE INDEX {$ine}consent_log_created ON consent_log (created_at)");
        $db->query("CREATE INDEX {$ine}consent_log_cid ON consent_log (consent_id)");
    }

    /** Schritt 2: Merkmal „nur Einbettung mit Platzhalter“ (embed_only) – Dienste aus einer Vorlage übernehmen deren Wert */
    public static function migrateEmbedOnly(Database $db): void
    {
        self::addColumn($db, 'embed_only', 'INT NOT NULL DEFAULT 0');
        foreach ($db->fetchAll("SELECT id, preset FROM consent_services WHERE preset IS NOT NULL AND preset <> ''") as $r) {
            $p = Presets::get((string) $r['preset']);
            if ($p && Presets::embedOnly($p)) $db->update('consent_services', ['embed_only' => 1], 'id = ?', [(int) $r['id']]);
        }
    }

    /** Schritt 3: Drittland je Dienst (third_country) – Dienste aus einer Vorlage übernehmen deren Angabe */
    public static function migrateThirdCountry(Database $db): void
    {
        self::addColumn($db, 'third_country', 'VARCHAR(190)');
        foreach ($db->fetchAll("SELECT id, preset FROM consent_services WHERE preset IS NOT NULL AND preset <> '' AND (third_country IS NULL OR third_country = '')") as $r) {
            $p = Presets::get((string) $r['preset']);
            $tc = is_array($p) ? trim((string) ($p['third_country'] ?? '')) : '';
            if ($tc !== '') $db->update('consent_services', ['third_country' => mb_substr($tc, 0, 190)], 'id = ?', [(int) $r['id']]);
        }
    }

    /** Spalte ergänzen, falls sie fehlt (additiv – spätere Felder des Kerns, z. B. Drittland) */
    public static function addColumn(Database $db, string $name, string $type): void
    {
        $cols = $db->driver === 'mysql'
            ? array_column($db->fetchAll('SHOW COLUMNS FROM consent_services'), 'Field')
            : array_column($db->fetchAll('PRAGMA table_info(consent_services)'), 'name');
        if (!in_array($name, $cols, true)) $db->query("ALTER TABLE consent_services ADD COLUMN $name $type");
    }

    public function ready(): bool
    {
        return (int) app()->settings->get('ext.consent_kit.schema', 0) >= 1;
    }

    /** Nach jeder Änderung: Zwischenspeicher leeren, Seiten-Cache leeren (die Konfiguration steht im HTML) */
    private function changed(): void
    {
        $this->cache = null;
        Consent::flush();
        \Core\PageCache::clear();
    }

    public function services(bool $onlyActive = false): array
    {
        if ($this->cache === null) {
            $rows = [];
            if ($this->ready()) {
                try {
                    $rows = app()->db->fetchAll('SELECT * FROM consent_services ORDER BY prio, id');
                } catch (\Throwable) {
                    $rows = [];
                }
            }
            $this->cache = Schema::sortServices(array_map([Schema::class, 'decodeService'], $rows));
        }
        return $onlyActive ? array_values(array_filter($this->cache, fn($s) => $s['active'])) : $this->cache;
    }

    public function service(int $id): ?array
    {
        foreach ($this->services() as $s) if ($s['id'] === $id) return $s;
        return null;
    }

    public function serviceByKey(string $key): ?array
    {
        foreach ($this->services() as $s) if ($s['skey'] === $key) return $s;
        return null;
    }

    public function saveService(int $id, array $data): int
    {
        $row = Schema::encodeService($data);
        $schema = (int) app()->settings->get('ext.consent_kit.schema', 0);
        if (isset($row['embed_only']) && $schema < 2) unset($row['embed_only']);
        if (isset($row['third_country']) && $schema < 3) unset($row['third_country']);
        $row['updated_at'] = now();
        if ($id > 0) {
            app()->db->update('consent_services', $row, 'id = ?', [$id]);
        } else {
            $row['created_at'] = now();
            $row['prio'] ??= (int) app()->db->fetchValue('SELECT COALESCE(MAX(prio), 0) + 1 FROM consent_services');
            foreach (Schema::JSON_COLUMNS as $k) $row[$k] ??= '[]';
            $id = app()->db->insert('consent_services', $row);
        }
        $this->changed();
        return $id;
    }

    public function deleteService(int $id): void
    {
        app()->db->query('DELETE FROM consent_services WHERE id = ?', [$id]);
        $this->changed();
    }

    public function settings(): array
    {
        return (array) app()->settings->get('consent.settings', []);
    }

    public function saveSettings(array $settings): void
    {
        app()->settings->set('consent.settings', array_intersect_key($settings, Schema::SETTING_DEFAULTS) + Schema::settings($this->settings()));
        $this->changed();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return app()->settings->get('consent.' . $key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        app()->settings->set('consent.' . $key, $value);
        if ($key !== 'purged_at') $this->changed();
    }

    public function revision(string $domain, string $hash, array $snapshot): int
    {
        if (!$this->ready()) return 0;
        $latest = app()->db->fetch('SELECT id, hash FROM consent_revisions WHERE host = ? ORDER BY id DESC LIMIT 1', [$domain]);
        if ($latest && $latest['hash'] === $hash) return (int) $latest['id'];
        return app()->db->insert('consent_revisions', ['host' => $domain, 'hash' => $hash, 'created_at' => now(),
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    public function findRevision(int $id): ?array
    {
        $r = app()->db->fetch('SELECT * FROM consent_revisions WHERE id = ?', [$id]);
        if (!$r) return null;
        $r['snapshot'] = json_decode((string) $r['snapshot'], true) ?: [];
        return $r;
    }

    public function logAdd(array $row): void
    {
        app()->db->insert('consent_log', [
            'consent_id' => (string) ($row['consent_id'] ?? ''), 'created_at' => (string) ($row['created_at'] ?? now()), 'host' => (string) ($row['host'] ?? 'main'),
            'revision_id' => (int) ($row['revision_id'] ?? 0), 'action' => (string) ($row['action'] ?? ''),
            'accepted' => json_encode(array_values((array) ($row['accepted'] ?? []))), 'rejected' => json_encode(array_values((array) ($row['rejected'] ?? []))),
            'gpc' => !empty($row['gpc']) ? 1 : 0, 'lang' => (string) ($row['lang'] ?? ''),
        ]);
    }

    /** @return array{0: string, 1: list<string>} */
    private function where(array $f): array
    {
        $w = ['1=1'];
        $p = [];
        if (($f['id'] ?? '') !== '') { $w[] = 'consent_id = ?'; $p[] = (string) $f['id']; }
        if (($f['action'] ?? '') !== '') { $w[] = 'action = ?'; $p[] = (string) $f['action']; }
        if (($f['from'] ?? '') !== '') { $w[] = 'created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (($f['to'] ?? '') !== '') { $w[] = 'created_at <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
        if (($f['domain'] ?? '') !== '') { $w[] = 'host = ?'; $p[] = (string) $f['domain']; }
        return [implode(' AND ', $w), $p];
    }

    public function logFind(array $filter, int $limit, int $offset = 0): array
    {
        [$w, $p] = $this->where($filter);
        $rows = app()->db->fetchAll("SELECT * FROM consent_log WHERE $w ORDER BY id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
        return array_map(fn($r) => ['accepted' => json_decode((string) $r['accepted'], true) ?: [], 'rejected' => json_decode((string) $r['rejected'], true) ?: [],
            'gpc' => (bool) $r['gpc'], 'id' => (int) $r['id'], 'revision_id' => (int) $r['revision_id']] + $r, $rows);
    }

    public function logCount(array $filter = []): int
    {
        if (!$this->ready()) return 0;
        [$w, $p] = $this->where($filter);
        return (int) app()->db->fetchValue("SELECT COUNT(*) FROM consent_log WHERE $w", $p);
    }

    public function logLatest(int $since): array
    {
        $rows = app()->db->fetchAll('SELECT l.action, l.accepted FROM consent_log l
            JOIN (SELECT consent_id, MAX(id) AS mid FROM consent_log WHERE created_at >= ? GROUP BY consent_id) x ON x.mid = l.id', [date('Y-m-d H:i:s', $since)]);
        return array_map(fn($r) => ['action' => (string) $r['action'], 'accepted' => array_values((array) json_decode((string) $r['accepted'], true))], $rows);
    }

    public function logPurge(int $before): int
    {
        $cut = date('Y-m-d H:i:s', $before);
        $n = (int) app()->db->fetchValue('SELECT COUNT(*) FROM consent_log WHERE created_at < ?', [$cut]);
        if ($n) app()->db->query('DELETE FROM consent_log WHERE created_at < ?', [$cut]);
        return $n;
    }
}
