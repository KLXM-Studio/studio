<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Import;

use InvalidArgumentException;
use Klxm\ConsentKitBase\I18n;
use Klxm\ConsentKitBase\Presets;
use Klxm\ConsentKitBase\Schema;

/**
 * Import of service exports as services (not as presets – that is {@see Presets::import()}):
 *  - consent_kit for REDAXO 5 („Als Vorlage exportieren“, lib/PresetIo.php) and the core ({@see Presets::fromService()}):
 *    {"services": [{key, name, group, provider, privacy_url, description, params, html_head … items, sources}]}
 *  - a JSON export of consent_manager ({"cookiegroups": […], "cookies": […]}) → {@see ConsentManager::fromArray()}
 *
 * Exports carry no entered values (IDs, keys) – the placeholders stay and must be filled in; services start inactive.
 * Groups of REDAXO 5 that the core does not know go to the group of the matching preset, a similar group or functional.
 */
final class Json
{
    /** fields taken from the matching preset when the export lacks them */
    private const array FROM_PRESET = ['csp', 'third_country', 'embed_hosts', 'items', 'sources', 'verified'];

    /**
     * @param array<int, string> $clangCodes only for consent_manager exports (clang_id => code)
     * @param list<string>|null $existing keys of services already on the website (null: ask the Store port)
     * @return array{services: list<array<string, mixed>>, texts: array, domains: list<string>, imported: list<string>, skipped: list<string>, notes: list<string>}
     */
    public static function fromString(string $json, array $clangCodes = [], ?array $existing = null): array
    {
        $data = json_decode($json, true);
        if (is_array($data) && ConsentManager::looksLike($data)) {
            return ConsentManager::fromArray($data, $clangCodes, $existing);
        }
        // a bare list of services (without the wrapper {"services": …}) is accepted as well
        if (is_array($data) && array_is_list($data) && $data !== [] && is_array($data[0]) && isset($data[0]['key'])) {
            $data = ['services' => $data];
        }
        if (!is_array($data) || !is_array($data['services'] ?? null)) {
            throw new InvalidArgumentException(I18n::admin('Die Datei ist kein Export von consent_kit oder consent_manager (erwartet: JSON mit „services“ bzw. „cookies“).'));
        }
        $existing ??= Services::existing();
        $out = $imported = $skipped = $notes = [];
        foreach (array_values($data['services']) as $i => $p) {
            $label = rtrim('#' . ($i + 1) . ' ' . (is_array($p) ? (string) ($p['key'] ?? '') : ''));
            if (!is_array($p)) {
                $skipped[] = $label . ': ' . I18n::admin('kein Objekt');
                continue;
            }
            $p['key'] = Services::key((string) ($p['key'] ?? ''));
            $known = '' !== $p['key'] ? Presets::get($p['key']) : null;
            $group = (string) ($p['group'] ?? '');
            if ('' !== $group && !isset(Schema::GROUPS[$group])) {
                $target = isset(ConsentManager::GROUPS[$group]) ? ConsentManager::GROUPS[$group] : (string) ($known['group'] ?? 'functional');
                $notes[] = I18n::admin('{key}: eigene Gruppe „{old}“ → „{group}“, bitte prüfen.', ['key' => $p['key'], 'old' => $group, 'group' => I18n::admin(Schema::GROUPS[$target][0])]);
                $p['group'] = $target;
            }
            $err = Presets::validate($p);
            if (null !== $err) {
                $skipped[] = $label . ': ' . $err;
                continue;
            }
            if (in_array($p['key'], $existing, true) || in_array($p['key'], $imported, true)) {
                $skipped[] = I18n::admin('{key}: Schlüssel existiert bereits, übersprungen.', ['key' => $p['key']]);
                continue;
            }
            // fields the export does not carry come from the bundled preset: CSP (R5 has no field), third country
            // (new in R5 1.7), embed hosts, browser storage and sources – values in the export always win
            if (null !== $known) {
                foreach (self::FROM_PRESET as $f) {
                    if ((!array_key_exists($f, $p) || [] === $p[$f] || ('csp' === $f && empty($p[$f]))) && isset($known[$f])) {
                        $p[$f] = $known[$f];
                    }
                }
            }
            $svc = Presets::serviceFrom($p);
            $svc['preset'] = null !== $known ? $p['key'] : '';
            $out[] = $svc;
            $imported[] = $p['key'];
            if ([] !== $svc['param_defs']) {
                $notes[] = I18n::admin('{key}: Angaben ({fields}) bitte eintragen – Exporte enthalten keine Werte.', ['key' => $p['key'], 'fields' => implode(', ', array_map(static fn ($d): string => (string) ($d['key'] ?? ''), $svc['param_defs']))]);
            }
        }

        return ['services' => $out, 'texts' => [], 'domains' => [], 'imported' => $imported, 'skipped' => $skipped, 'notes' => $notes];
    }
}
