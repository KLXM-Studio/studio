<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent;

use Klxm\ConsentKitBase\Consent;
use Klxm\ConsentKitBase\Ports;
use Klxm\ConsentKitBase\Schema;

/**
 * Dünne Fassade für die Verwaltung dieser Erweiterung: die bisherigen statischen Aufrufe (Repository::services() …) auf den
 * Speicher des Kerns (Ports::store(), Studio-Umsetzung Host\Store) und Schema/Consent von klxm/consent_kit_base.
 */
final class Repository
{
    public const GROUPS = Schema::GROUPS;
    public const CODE_FIELDS = Schema::CODE_FIELDS;
    public const ITEM_TYPES = Schema::ITEM_TYPES;
    public const UNITS = Schema::UNITS;
    public const GCM_SIGNALS = Schema::GCM_SIGNALS;
    public const SETTING_DEFAULTS = Schema::SETTING_DEFAULTS;

    public static function ready(): bool
    {
        return Ports::store()->ready();
    }

    /** @return list<array> */
    public static function services(bool $onlyActive = false): array
    {
        return Ports::store()->services($onlyActive);
    }

    public static function find(int $id): ?array
    {
        return Ports::store()->service($id);
    }

    public static function byKey(string $key): ?array
    {
        return Ports::store()->serviceByKey($key);
    }

    public static function keyExists(string $key, int $exceptId = 0): bool
    {
        $s = self::byKey($key);
        return $s !== null && $s['id'] !== $exceptId;
    }

    public static function save(int $id, array $data): int
    {
        return Ports::store()->saveService($id, $data);
    }

    public static function delete(int $id): void
    {
        Ports::store()->deleteService($id);
    }

    /** Nach Änderungen außerhalb des Speichers (z. B. Design): Zwischenspeicher und Seiten-Cache leeren */
    public static function changed(): void
    {
        Consent::flush();
        \Core\PageCache::clear();
    }

    public static function settings(): array
    {
        return Consent::settings();
    }

    public static function saveSettings(array $s): void
    {
        Ports::store()->saveSettings($s);
    }

    public static function epoch(): int
    {
        return Consent::epoch();
    }

    public static function bumpEpoch(): void
    {
        Consent::bumpEpoch();
    }

    public static function revision(string $host, string $hash, array $snapshot): int
    {
        return Ports::store()->revision($host, $hash, $snapshot);
    }

    public static function findRevision(int $id): ?array
    {
        return Ports::store()->findRevision($id);
    }
}
