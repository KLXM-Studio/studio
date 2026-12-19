<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Import;

use Klxm\ConsentKitBase\CodeGuard;
use Klxm\ConsentKitBase\Consent;
use Klxm\ConsentKitBase\I18n;
use Klxm\ConsentKitBase\Ports;
use Klxm\ConsentKitBase\Presets;

/**
 * Shared helpers of the importers: service data in the core format and saving through the Store port.
 * Imported services always start inactive – check first, then switch on.
 */
final class Services
{
    /** Empty service in the core format (all columns of Schema, inactive) */
    public static function blank(string $key, string $group, string $name): array
    {
        return ['skey' => $key, 'grp' => $group, 'name' => $name] + Presets::serviceFrom(['key' => $key, 'group' => $group, 'name' => $name]);
    }

    /** Key of the core: a–z, 0–9, _ (max. 64) */
    public static function key(string $uid): string
    {
        return substr(trim((string) preg_replace('~[^a-z0-9_]+~', '_', strtolower(trim($uid))), '_'), 0, 64);
    }

    /**
     * Save imported services (inactive); existing keys are never overwritten, services with code only with
     * Context::canEditCode()
     *
     * @param list<array<string, mixed>> $services
     * @return array{saved: list<string>, skipped: list<string>}
     */
    public static function save(array $services): array
    {
        $store = Ports::store();
        $saved = $skipped = [];
        $code = CodeGuard::allowed();
        foreach ($services as $s) {
            $key = (string) ($s['skey'] ?? '');
            if ('' === $key || null !== $store->serviceByKey($key)) {
                $skipped[] = I18n::admin('{key}: Schlüssel existiert bereits, übersprungen.', ['key' => $key]);
                continue;
            }
            if (!$code && CodeGuard::hasCode($s)) {
                $skipped[] = I18n::admin('{key}: enthält Code, dafür fehlt das Recht – übersprungen.', ['key' => $key]);
                continue;
            }
            $store->saveService(0, ['active' => false] + $s);
            $saved[] = $key;
        }
        if ([] !== $saved) {
            Consent::flush();
        }

        return ['saved' => $saved, 'skipped' => $skipped];
    }

    /** Keys of the services already on this website (when ports are registered) */
    public static function existing(): array
    {
        if (!Ports::registered() || !Ports::store()->ready()) {
            return [];
        }

        return array_map(static fn (array $s): string => (string) $s['skey'], Ports::store()->services());
    }
}
