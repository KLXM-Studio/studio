<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit 1.17 (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Code of the services runs on every page: HTML, JavaScript, CSP hosts, events, variants, embed hosts and the
 * definitions of the placeholders. Only users with {@see Port\Context::canEditCode()} change it; everybody who may
 * manage consent still edits names, texts, storage items, groups and the values of the placeholders.
 *
 * Hosts call {@see lock()} before saving a service form and {@see unsafeParams()} on the placeholder values;
 * {@see Import\Services::save()} and {@see Presets::import()} check the permission themselves.
 */
final class CodeGuard
{
    /** Fields of a service (decoded) that only users with the code permission change */
    public const FIELDS = [...Schema::CODE_FIELDS, 'events', 'variants', 'csp', 'embed_hosts', 'param_defs'];

    /** Values for {{param}} without the code permission: nothing that breaks out of a string or an attribute */
    public const SAFE_PARAM = '~^[\p{L}\p{N}_.:/?&=%+,@#-]*$~u';

    /** Current user may change the code of services */
    public static function allowed(): bool
    {
        return Ports::context()->canEditCode();
    }

    /**
     * Without the code permission: the guarded fields keep their stored values (a new service gets them empty),
     * whatever was sent. With the permission the data stays as it is.
     *
     * @param array<string, mixed> $data data of the form (keys as in Store::saveService())
     * @param array<string, mixed>|null $old stored service (decoded) or null for a new one
     * @return array<string, mixed>
     */
    public static function lock(array $data, ?array $old, ?bool $allowed = null): array
    {
        if ($allowed ?? self::allowed()) {
            return $data;
        }
        $base = Schema::decodeService($old ?? []);
        foreach (self::FIELDS as $f) {
            $data[$f] = $base[$f];
        }

        return $data;
    }

    /**
     * Keys of placeholder values with characters only users with the code permission may enter
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    public static function unsafeParams(array $params, ?bool $allowed = null): array
    {
        if ($allowed ?? self::allowed()) {
            return [];
        }
        $bad = [];
        foreach ($params as $k => $v) {
            if (!is_scalar($v) || 1 !== preg_match(self::SAFE_PARAM, trim((string) $v))) {
                $bad[] = (string) $k;
            }
        }

        return $bad;
    }

    /**
     * Service or preset carries code (HTML, JavaScript, events, variants with code); for imports.
     * Accepts both the service format (Schema) and the preset format (html_head …, events).
     */
    public static function hasCode(array $s): bool
    {
        foreach (Schema::CODE_FIELDS as $f) {
            if ('' !== trim((string) ($s[$f] ?? ''))) {
                return true;
            }
        }
        foreach ((array) ($s['variants'] ?? []) as $v) {
            foreach (Schema::CODE_FIELDS as $f) {
                if (is_array($v) && '' !== trim((string) ($v[$f] ?? ''))) {
                    return true;
                }
            }
        }

        return [] !== (array) ($s['events'] ?? []);
    }
}
