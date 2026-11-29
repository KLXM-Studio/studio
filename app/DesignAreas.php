<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * Eigener Stil je Seite oder Bereich: Eine Seite – auf Wunsch mit allen Unterseiten – bekommt einen vollständigen eigenen
 * Satz Design-Werte des Kits (Farben, Schriften, Formen, Kopf- und Fußvariante …) und optional ein eigenes Logo. So tritt
 * z. B. ein Angebot, eine Abteilung oder ein Verein innerhalb der Website in eigenem Look auf – ohne eigene Domain
 * (dafür: Core\Landings).
 *
 * Gespeichert je Kit in der Einstellung „design_areas.{kit}“: [Schlüssel => ['page' => ID, 'branch' => bool, 'values' => …,
 * 'logo' => ?Medien-ID, 'logo_dark' => ?Medien-ID]]. Schlüssel = Übersetzungsgruppe der Seite („g12“, gilt für alle
 * Sprachfassungen) bzw. die Seite („p5“). Es gilt der nächste Eintrag: die Seite selbst, dann ihre Vorfahren, sofern sie für
 * Unterseiten gelten. Design::values() liefert auf der Seite die Werte ihres Bereichs – damit folgen CSS-Variablen, Klassen,
 * Varianten-Stylesheets, Schriften und die Design-Datei (eigener Name je Werte-Stand) ohne Sonderweg.
 *
 *     DesignAreas::current();                 // Bereich der aktuellen Seite (null = Design der Website)
 *     DesignAreas::save($page, true, $values, $logoId);   // Stil für die Seite und ihre Unterseiten
 */
final class DesignAreas
{
    /** @var array<int, ?array> Bereich je Seiten-ID (Anfrage-Cache) */
    private static array $cache = [];

    private static function key(): string
    {
        return 'design_areas.' . app()->theme->name;
    }

    /** @return array<string, array{page: int, branch: bool, values: array, logo: ?int, logo_dark: ?int}> */
    public static function all(): array
    {
        $out = [];
        foreach ((array) app()->settings->get(self::key(), []) as $k => $a) {
            if (!is_array($a) || empty($a['page'])) continue;
            $out[(string) $k] = ['page' => (int) $a['page'], 'branch' => !empty($a['branch']), 'values' => (array) ($a['values'] ?? []),
                'logo' => !empty($a['logo']) ? (int) $a['logo'] : null, 'logo_dark' => !empty($a['logo_dark']) ? (int) $a['logo_dark'] : null];
        }
        return $out;
    }

    /** Schlüssel einer Seite: Übersetzungsgruppe (alle Sprachfassungen) oder die Seite selbst */
    public static function keyOf(array $page): string
    {
        return !empty($page['translation_group']) ? 'g' . (int) $page['translation_group'] : 'p' . (int) ($page['id'] ?? 0);
    }

    /** Eigener Eintrag genau dieser Seite (ohne Vorfahren) – für den Style-Editor */
    public static function own(array $page): ?array
    {
        $a = self::all()[self::keyOf($page)] ?? null;
        return $a !== null ? $a + ['key' => self::keyOf($page)] : null;
    }

    /** Bereich, der für eine Seite gilt: die Seite selbst, sonst der nächste Vorfahre mit „gilt für Unterseiten“ */
    public static function forPage(array $page): ?array
    {
        $id = (int) ($page['id'] ?? 0);
        if ($id > 0 && array_key_exists($id, self::$cache)) return self::$cache[$id];
        $all = self::all();
        $found = null;
        if ($all) {
            if (isset($all[$k = self::keyOf($page)])) {
                $found = $all[$k] + ['key' => $k, 'from' => $id];
            } else {
                foreach (array_reverse(Pages::ancestors($page)) as $p) {
                    $a = $all[$k = self::keyOf($p)] ?? null;
                    if ($a !== null && $a['branch']) {
                        $found = $a + ['key' => $k, 'from' => (int) $p['id']];
                        break;
                    }
                }
            }
        }
        if ($id > 0) self::$cache[$id] = $found;
        return $found;
    }

    /** Bereich der aktuellen Seite der Website (nicht in der Verwaltung) */
    public static function current(): ?array
    {
        $page = app()->currentPage ?? null;
        return is_array($page) && !empty($page['id']) ? self::forPage($page) : null;
    }

    /** Stil speichern: $branch = gilt auch für alle Unterseiten */
    public static function save(array $page, bool $branch, array $values, ?int $logo = null, ?int $logoDark = null): void
    {
        $all = (array) app()->settings->get(self::key(), []);
        $all[self::keyOf($page)] = ['page' => (int) $page['id'], 'branch' => $branch, 'values' => Design::normalize($values),
            'logo' => $logo ?: null, 'logo_dark' => $logoDark ?: null];
        app()->settings->set(self::key(), $all);
        self::$cache = [];
        try {
            Fonts::ensure(Fonts::needed());   // Kit-Schriften des Bereichs installieren (wie Design::save)
        } catch (\Throwable $e) {
            error_log('[design] Schriften (Bereich): ' . $e->getMessage());
        }
        PageCache::clear();
    }

    /** Eigenen Stil einer Seite entfernen – sie folgt wieder dem Bereich darüber bzw. der Website */
    public static function remove(array $page): void
    {
        $all = (array) app()->settings->get(self::key(), []);
        unset($all[self::keyOf($page)]);
        app()->settings->set(self::key(), $all);
        self::$cache = [];
        PageCache::clear();
    }

    /** Bezeichnung eines Bereichs für Hinweise: Titel der Seite (in der Sprache der Seite, sonst der gespeicherten) */
    public static function label(array $area): string
    {
        $p = Pages::find((int) $area['page']);
        return (string) ($p['title'] ?? ('#' . $area['page']));
    }
}
