<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Testing;

use Klxm\ConsentKitBase\Basic\Embeds;
use Klxm\ConsentKitBase\Basic\Sanitizer;
use Klxm\ConsentKitBase\Port\Context;
use Klxm\ConsentKitBase\Port\Links;
use Klxm\ConsentKitBase\Port\Store;
use Klxm\ConsentKitBase\Port\Texts;
use Klxm\ConsentKitBase\Port\Theme;
use Klxm\ConsentKitBase\Ports;
use Klxm\ConsentKitBase\Schema;

/**
 * All ports in memory – for tests and the self-test of the core without a host. Public properties can be changed
 * by tests (services, settings, languages, theme values …).
 */
final class MemoryPorts implements Store, Texts, Links, Context, Theme
{
    /** @var list<array<string, mixed>> */
    public array $services = [];
    public array $settings = [];
    public array $kv = [];
    /** @var list<array<string, mixed>> */
    public array $log = [];
    /** @var array<string, array{id: int, domain: string, hash: string, snapshot: array}> */
    public array $revisions = [];
    public array $languages = ['de', 'en'];
    public string $language = 'de';
    public array $themeValues = [];
    public string $presets;
    /** Context::canManage() (tests of admin endpoints) */
    public bool $manage = false;
    /** Context::canEditCode() (tests of the code permission) */
    public bool $code = true;

    public function __construct()
    {
        $this->presets = sys_get_temp_dir() . '/consent_kit_base-presets-' . getmypid();
    }

    public static function register(): self
    {
        $p = new self();
        Ports::register($p, $p, $p, $p, $p, new Sanitizer(), new Embeds());

        return $p;
    }

    // Store
    public function ready(): bool { return true; }
    public function services(bool $onlyActive = false): array { return array_values(array_filter(array_map(Schema::decodeService(...), $this->services), static fn (array $s): bool => !$onlyActive || $s['active'])); }
    public function service(int $id): ?array { foreach ($this->services as $s) { if ((int) $s['id'] === $id) { return $s; } } return null; }
    public function serviceByKey(string $key): ?array { foreach ($this->services as $s) { if ($s['skey'] === $key) { return $s; } } return null; }
    public function saveService(int $id, array $data): int
    {
        foreach ($this->services as $i => $s) {
            if ($id > 0 && (int) $s['id'] === $id) { $this->services[$i] = ['id' => $id] + $data; return $id; }
        }
        $id = 1 + max([0, ...array_map(static fn (array $s): int => (int) $s['id'], $this->services)]);
        $this->services[] = ['id' => $id] + $data;

        return $id;
    }
    public function deleteService(int $id): void { $this->services = array_values(array_filter($this->services, static fn (array $s): bool => (int) $s['id'] !== $id)); }
    public function settings(): array { return $this->settings; }
    public function saveSettings(array $settings): void { $this->settings = $settings; }
    public function get(string $key, mixed $default = null): mixed { return $this->kv[$key] ?? $default; }
    public function set(string $key, mixed $value): void { $this->kv[$key] = $value; }
    public function revision(string $domain, string $hash, array $snapshot): int
    {
        return ($this->revisions["$domain|$hash"] ??= ['id' => count($this->revisions) + 1, 'domain' => $domain, 'hash' => $hash, 'snapshot' => $snapshot])['id'];
    }
    public function findRevision(int $id): ?array { foreach ($this->revisions as $r) { if ($r['id'] === $id) { return $r; } } return null; }
    public function logAdd(array $row): void { $this->log[] = ['id' => count($this->log) + 1] + $row; }
    public function logFind(array $filter, int $limit, int $offset = 0): array { return array_slice(array_reverse($this->filtered($filter)), $offset, $limit); }
    public function logCount(array $filter = []): int { return count($this->filtered($filter)); }
    public function logLatest(int $since): array
    {
        $out = [];
        foreach ($this->log as $r) { if (strtotime((string) $r['created_at']) >= $since) { $out[$r['consent_id']] = $r; } }

        return array_values(array_map(static fn (array $r): array => ['action' => $r['action'], 'accepted' => $r['accepted']], $out));
    }
    public function logPurge(int $before): int
    {
        $n = count($this->log);
        $this->log = array_values(array_filter($this->log, static fn (array $r): bool => strtotime((string) $r['created_at']) >= $before));

        return $n - count($this->log);
    }
    private function filtered(array $f): array
    {
        return array_values(array_filter($this->log, static fn (array $r): bool => (!isset($f['id']) || $r['consent_id'] === $f['id'])
            && (!isset($f['action']) || $r['action'] === $f['action']) && (!isset($f['domain']) || $r['host'] === $f['domain'])
            && (!isset($f['from']) || $r['created_at'] >= $f['from'] . ' 00:00:00') && (!isset($f['to']) || $r['created_at'] <= $f['to'] . ' 23:59:59')));
    }

    // Texts
    public function languages(): array { return $this->languages; }
    public function defaultLanguage(): string { return $this->languages[0] ?? 'de'; }
    public function currentLanguage(): string { return $this->language; }
    public function adminLanguage(): string { return 'de'; }
    public function normalize(string $code): ?string { $c = strtolower($code); return in_array($c, $this->languages, true) ? $c : (in_array(substr($c, 0, 2), $this->languages, true) ? substr($c, 0, 2) : null); }

    // Links
    public function legal(string $which, string $setting, string $lang): array { return '' !== $setting ? [$setting, null] : [null, null]; }
    public function currentPageId(): ?int { return null; }

    // Context
    public function enabled(): bool { return true; }
    public function siteKey(): string { return 'test'; }
    public function domainId(): string { return 'main'; }
    public function domains(): array { return ['main' => 'example.org']; }
    public function hostOf(string $domainId): string { return 'example.org'; }
    public function ownHosts(): array { return ['example.org', 'www.example.org']; }
    public function url(string $path): string { return $path; }
    public function asset(string $path): string { return '/assets/consent/' . $path; }
    public function assetPath(string $path): string { return dirname(__DIR__, 2) . '/assets/' . $path; }
    public function presetsDir(): string { return $this->presets; }
    public function isAdmin(): bool { return false; }
    public function canManage(): bool { return $this->manage; }
    public function canEditCode(): bool { return $this->code; }

    // Theme
    public function available(): bool { return [] !== $this->themeValues; }
    public function values(): array { return $this->themeValues; }
    public function darkScope(): string { return ''; }
    public function version(): string { return 'test'; }
}
