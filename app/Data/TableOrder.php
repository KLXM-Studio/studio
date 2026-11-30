<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core\Data;

/**
 * Reihenfolge der Datentabellen und „Selten genutzt“ – je Website (Einstellung sys.data_order: {order: [kurzname…], more: [kurzname…]}),
 * gilt auch für geteilte Tabellen. Tables::all() liefert diese Reihenfolge überall (Menü, Übersicht, Auswahl, API); ohne Eintrag wie
 * bisher (data_tables.sort, Name), neue Tabellen stehen hinten. „Selten genutzt“ räumt nur Menü und Übersicht der Verwaltung auf
 * (eingeklappter Abschnitt „Weitere Tabellen“) – Adressen, Rechte, Suche und Blöcke bleiben unberührt.
 */
final class TableOrder
{
    public const SETTING = 'sys.data_order';

    /** @return array{order: list<string>, more: list<string>} */
    public static function get(): array
    {
        $v = app()->settings->get(self::SETTING, []);
        $v = is_array($v) ? $v : [];
        $list = fn(mixed $x): array => array_values(array_unique(array_filter((array) $x, fn($h) => is_string($h) && $h !== '')));
        return ['order' => $list($v['order'] ?? []), 'more' => $list($v['more'] ?? [])];
    }

    public static function isMore(string $handle): bool
    {
        return in_array($handle, self::get()['more'], true);
    }

    /** Tabellen in der eingestellten Reihenfolge; nicht genannte behalten ihre Folge und stehen dahinter. @param list<array> $tables */
    public static function sort(array $tables): array
    {
        $pos = array_flip(self::get()['order']);
        if (!$pos) return $tables;
        $n = count($pos);
        usort($tables, fn($a, $b) => ($pos[$a['handle']] ?? $n) <=> ($pos[$b['handle']] ?? $n));   // usort ist stabil
        return $tables;
    }

    /**
     * Speichern. Nur bekannte Inhaltstabellen; Tabellen, die $order nicht nennt (Auswahllisten, neue), behalten ihren Platz dahinter.
     * @param list<string> $order @param list<string> $more
     */
    public static function save(array $order, array $more): void
    {
        $known = array_column(Tables::content(), 'handle');
        $clean = fn(array $l): array => array_values(array_unique(array_filter(array_map(fn($h) => is_scalar($h) ? (string) $h : '', $l), fn($h) => in_array($h, $known, true))));
        $order = $clean($order);
        app()->settings->set(self::SETTING, ['order' => [...$order, ...array_values(array_diff($known, $order))], 'more' => $clean($more)]);
    }

    public static function setMore(string $handle, bool $on): void
    {
        $c = self::get();
        if ($on === in_array($handle, $c['more'], true)) return;
        $c['more'] = $on ? [...$c['more'], $handle] : array_values(array_diff($c['more'], [$handle]));
        app()->settings->set(self::SETTING, $c);
    }

    /** Selbsttest (Teil von data:selftest) – Einstellung wird danach wiederhergestellt. @return array{ok: int, fails: list<string>} */
    public static function selftest(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails, 'Reihenfolge der Tabellen – ');
        $before = app()->settings->get(self::SETTING);
        try {
            $t = [['handle' => 'a'], ['handle' => 'b'], ['handle' => 'c'], ['handle' => 'd']];
            $h = fn(array $l) => implode('', array_column($l, 'handle'));
            app()->settings->set(self::SETTING, []);
            $eq('ohne Einstellung unverändert', $h(self::sort($t)), 'abcd');
            app()->settings->set(self::SETTING, ['order' => ['c', 'a', 'weg'], 'more' => ['b', 3, '']]);
            $eq('genannte vorn, übrige dahinter', $h(self::sort($t)), 'cabd');
            $eq('selten genutzt', self::isMore('b') && !self::isMore('a'), true);
            self::setMore('b', false);
            self::setMore('d', true);
            $eq('selten genutzt umschalten', self::get()['more'], ['d']);
            app()->settings->set(self::SETTING, 'kaputt');
            $eq('ungültiger Wert', self::get(), ['order' => [], 'more' => []]);
            self::save(['gibt_es_nicht'], ['gibt_es_nicht']);
            $eq('unbekannte Tabellen fallen weg', [self::get()['more'], in_array('gibt_es_nicht', self::get()['order'], true)], [[], false]);
        } finally {
            app()->settings->set(self::SETTING, $before ?? []);
        }
        return ['ok' => $ok, 'fails' => $fails];
    }
}
