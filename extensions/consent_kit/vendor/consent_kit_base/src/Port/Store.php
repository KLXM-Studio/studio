<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/**
 * Persistence of the host (Studio: Core\Database, REDAXO 6: rex_sql). Rows use the column names of the core schema
 * ({@see \Klxm\ConsentKitBase\Schema}); JSON columns are passed as decoded arrays.
 */
interface Store
{
    /** Tables exist (installed / migrated) */
    public function ready(): bool;

    /** @return list<array<string, mixed>> services ordered by group and name */
    public function services(bool $onlyActive = false): array;

    /** @return array<string, mixed>|null */
    public function service(int $id): ?array;

    /** @return array<string, mixed>|null */
    public function serviceByKey(string $key): ?array;

    /** Insert ($id = 0) or update; returns the id */
    public function saveService(int $id, array $data): int;

    public function deleteService(int $id): void;

    /** Stored settings (raw – the core merges {@see \Klxm\ConsentKitBase\Schema::SETTING_DEFAULTS}) */
    public function settings(): array;

    public function saveSettings(array $settings): void;

    /** Small key-value store for internal state (epoch, design overrides, last purge …) */
    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    /** Revision (snapshot of what was offered) for domain + hash – existing id or a new one */
    public function revision(string $domain, string $hash, array $snapshot): int;

    /** @return array<string, mixed>|null */
    public function findRevision(int $id): ?array;

    /**
     * Proof log: one decision (no IP, no user agent, no page). Row: consent_id, created_at (Y-m-d H:i:s), host (domain id),
     * revision_id, action, accepted (list), rejected (list), gpc (bool), lang. Rows read back carry an 'id' as well.
     */
    public function logAdd(array $row): void;

    /**
     * @param array{id?: string, action?: string, from?: string, to?: string, domain?: string} $filter
     * @return list<array<string, mixed>>
     */
    public function logFind(array $filter, int $limit, int $offset = 0): array;

    public function logCount(array $filter = []): int;

    /**
     * Latest decision per consent id since the timestamp (statistics)
     *
     * @return list<array{action: string, accepted: list<string>}>
     */
    public function logLatest(int $since): array;

    /** Delete entries created before the timestamp; returns the number deleted */
    public function logPurge(int $before): int;
}
