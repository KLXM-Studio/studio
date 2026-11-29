<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Configuration in code (project, addons, extensions) – wins over the admin:
 *
 *   Config::service('matomo', ['params' => ['matomo_url' => 'https://stats.example.org/', 'site_id' => '3']]);  // from the preset
 *   Config::service('my_chat', [...full service...]);                                                          // own service
 *   Config::settings(['layout' => 'bar', 'open_mode' => 'on_demand']);
 *   Config::design(['accent' => '#0B5FFF']);
 *
 * Order for a service key: code > database (admin) > preset. Services from code are active unless 'active' => false,
 * and cannot be changed in the admin. Fixed settings/design keys are shown read-only there.
 */
final class Config
{
    /** @var array<string, array<string, mixed>> */
    private static array $services = [];
    private static array $settings = [];
    private static array $design = [];

    /** Service from code: preset key with own values, or a complete service definition (needs 'name' and 'grp'/'group') */
    public static function service(string $key, array $data = []): void
    {
        $base = Presets::toService($key) ?? [];
        if (isset($data['group']) && !isset($data['grp'])) {
            $data['grp'] = $data['group'];
        }
        if (isset($data['params'])) {
            $data['params'] = array_map('strval', (array) $data['params']) + (array) ($base['params'] ?? []);
        }
        $s = Schema::decodeService(array_replace($base, $data, ['skey' => $key]));
        $s['active'] = !array_key_exists('active', $data) || (bool) $data['active'];
        $s['id'] = 0;
        $s['code'] = true;
        self::$services[$key] = $s;
        Consent::flush();
    }

    public static function settings(array $settings): void
    {
        self::$settings = array_replace(self::$settings, array_intersect_key($settings, Schema::SETTING_DEFAULTS));
        Consent::flush();
    }

    public static function design(array $values): void
    {
        self::$design = array_replace(self::$design, $values);
        Consent::flush();
    }

    /** @return array<string, array<string, mixed>> services from code by key */
    public static function codeServices(): array
    {
        return self::$services;
    }

    public static function fixedSettings(): array
    {
        return self::$settings;
    }

    public static function fixedDesign(): array
    {
        return self::$design;
    }

    /**
     * Services of the website: database, replaced by code services with the same key, plus further code services
     *
     * @return list<array<string, mixed>>
     */
    public static function services(bool $onlyActive = false): array
    {
        $byKey = [];
        foreach (Ports::store()->services() as $s) {
            $byKey[(string) $s['skey']] = $s;
        }
        foreach (self::$services as $k => $s) {
            $byKey[$k] = $s + ['prio' => (int) ($byKey[$k]['prio'] ?? 999)];
        }
        $all = Schema::sortServices(array_values($byKey));

        return $onlyActive ? array_values(array_filter($all, static fn (array $s): bool => (bool) $s['active'])) : $all;
    }

    /** @internal tests */
    public static function reset(): void
    {
        self::$services = self::$settings = self::$design = [];
        Consent::flush();
    }
}
