<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core\Blocks;

use Core\Block;
use Core\Data\Tables;
use Core\Layout;

/**
 * Blöcke, deren Inhalt nicht auf der Seite, sondern in der Verwaltung gepflegt wird (Datentabelle, Sammlung, Karte, Newsletter …):
 * Links dorthin für den Seiten-Editor – Knopf in der Block-Leiste, Menü „⋯“ und Seitenleiste (resources/js/editor.js). Nur Ziele, die
 * die angemeldete Person öffnen darf.
 *  - automatisch: Felder „datatable“ und „collection“ (auch in Wiederholungen, nur wenn sie bei Variante und show_if gelten), 'central'
 *  - Blockdefinition (Kit, Erweiterung): 'admin_links' => fn(array $data): array – Liste aus ['label' => …, 'short' => …, 'href' => '/admin/…']
 *    (short = Wort für die Leiste; null-Einträge fallen weg; Rechte prüft die Definition selbst)
 */
final class AdminLinks
{
    /** Links eines Blocks. @return list<array{label: string, short: string, href: string}> */
    public static function of(string $type, array $data, array $def): array
    {
        $out = [];
        $add = function (?array $l) use (&$out): void {
            $href = is_string($l['href'] ?? null) ? $l['href'] : '';
            if ($href === '' || !str_starts_with($href, '/') || str_starts_with($href, '//')) return;
            $label = trim((string) ($l['label'] ?? ''));
            if ($label !== '') $out[$href] ??= ['label' => $label, 'short' => trim((string) ($l['short'] ?? '')) ?: $label, 'href' => $href];
        };
        if (is_callable($def['admin_links'] ?? null)) {
            try {
                foreach ((array) ($def['admin_links'])($data) as $l) $add(is_array($l) ? $l : null);
            } catch (\Throwable $ex) {
                error_log('[AdminLinks] ' . $type . ': ' . $ex->getMessage());
            }
        }
        self::fields((array) ($def['fields'] ?? []), $data, (string) ($data['variant'] ?? ''), $add);
        if ($type === 'glossary' && ($g = \Core\Glossary\Glossary::table())) $add(self::table($g));
        if ($type === 'push_subscribe' && can('push.view')) $add(['label' => __('Mitteilungen'), 'short' => __('Mitteilungen'), 'href' => url('/admin/mitteilungen')]);
        if ($type === 'subpages' && can('pages.edit')) $add(['label' => __('Seiten'), 'short' => __('Seiten'), 'href' => url('/admin/pages')]);
        if (!empty($def['central']) && (can('settings.edit') || can('settings.info'))) {
            $t = app()->theme->settingsTitle();
            $add(['label' => $t, 'short' => $t, 'href' => url('/admin/settings')]);
        }
        return array_values($out);
    }

    /** Daten für den Editor: Links des Blocks und der Blöcke in den Spalten eines Layouts. @return array{links: list<array>, children: array<string, list<array>>} */
    public static function payload(Block $b): array
    {
        $children = [];
        if ($b->type === Layout::TYPE) {
            foreach ((array) ($b->data['columns'] ?? []) as $col) {
                foreach ((array) ($col['blocks'] ?? []) as $c) {
                    $def = is_array($c) ? app()->theme->block((string) ($c['type'] ?? '')) : null;
                    if ($def && ($l = self::of((string) $c['type'], (array) ($c['data'] ?? []), $def))) $children[(string) ($c['id'] ?? '')] = $l;
                }
            }
        }
        return ['links' => self::of($b->type, $b->data, $b->def), 'children' => $children];
    }

    /** Unsichtbares <template> vor der Vorschau im Editor (editor.js liest und entfernt es); '' ohne Links */
    public static function template(Block $b): string
    {
        $p = self::payload($b);
        if (!$p['links'] && !$p['children']) return '';
        return '<template data-cms-admin-links="' . e((string) json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"></template>';
    }

    private static function fields(array $fields, array $data, string $variant, callable $add): void
    {
        foreach ($fields as $f) {
            $n = (string) ($f['name'] ?? '');
            $v = $n !== '' ? ($data[$n] ?? null) : null;
            if ($v === null || $v === '' || $v === [] || !self::applies($f, $data, $variant)) continue;
            switch ($f['type'] ?? '') {
                case 'datatable':
                    if (is_string($v) && ($t = Tables::find($v))) $add(self::table($t));
                    break;
                case 'collection':
                    if (is_numeric($v) && (int) $v > 0 && can('media.upload')) {
                        $c = array_column(\Core\Media::collections(), null, 'id')[(int) $v] ?? null;
                        if ($c) $add(['label' => __('Sammlung „{name}“', ['name' => $c['name']]), 'short' => __('Sammlung'), 'href' => url('/admin/media') . '#sammlung=' . (int) $v]);
                    }
                    break;
                case 'repeater':
                case 'group':
                    foreach ((array) $v as $row) if (is_array($row)) self::fields((array) ($f['fields'] ?? []), $row, $variant, $add);
                    break;
            }
        }
    }

    /** Feld bei dieser Variante und diesen Werten in Gebrauch? (einfache show_if; alles andere gilt als sichtbar) */
    private static function applies(array $f, array $data, string $variant): bool
    {
        if (!empty($f['variants']) && $variant !== '' && !in_array($variant, array_map('strval', (array) $f['variants']), true)) return false;
        foreach ((array) ($f['show_if'] ?? []) as $k => $vals) {
            if (!is_string($k) || $k === '') return true;
            $cur = $k === '/variant' ? $variant : (str_starts_with($k, '/') ? null : ($data[$k] ?? ''));
            if ($cur === null || !is_array($vals) && !is_scalar($vals)) continue;
            $vals = array_map('strval', (array) $vals);
            if (in_array('*', $vals, true) ? $cur !== '' && $cur !== [] : in_array(is_scalar($cur) ? (string) (is_bool($cur) ? (int) $cur : $cur) : '', $vals, true)) continue;
            return false;
        }
        return true;
    }

    private static function table(array $t): ?array
    {
        if (Tables::isInbox($t)) {
            return can('requests.read', $t['handle']) ? ['label' => __('Eingang „{name}“', ['name' => $t['name']]), 'short' => __('Eingang'), 'href' => url('/admin/requests?table=' . $t['handle'])]
                : (can('data.schema') ? ['label' => __('Formular „{name}“', ['name' => $t['name']]), 'short' => __('Formular'), 'href' => url('/admin/data/' . $t['handle'] . '/schema')] : null);
        }
        return can('data.edit', $t['handle']) ? ['label' => __('Daten „{name}“', ['name' => $t['name']]), 'short' => __('Daten'), 'href' => url('/admin/data/' . $t['handle'])] : null;
    }

    /** Selbsttest (Teil von blocks:selftest). @return array{ok: int, fails: list<string>} */
    public static function selftest(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails, 'Verwaltungs-Links – ');
        $def = ['admin_links' => fn(array $d) => [['label' => 'Karte „' . $d['map'] . '“', 'short' => 'Karte', 'href' => '/admin/karten/7'], null,
            ['label' => 'Fremd', 'href' => 'https://example.org/'], ['label' => 'Fremd', 'href' => '//example.org'], ['label' => '', 'href' => '/admin/x']], 'fields' => []];
        $l = self::of('qa', ['map' => 'Nord'], $def);
        $eq('nur gültige Ziele der eigenen Website', $l, [['label' => 'Karte „Nord“', 'short' => 'Karte', 'href' => '/admin/karten/7']]);
        $eq('Fehler in der Definition stören nicht', self::of('qa', [], ['admin_links' => fn() => throw new \RuntimeException('Selbsttest'), 'fields' => []]), []);
        $f = ['name' => 'table', 'show_if' => ['source' => ['table']]];
        $eq('show_if: Feld nicht in Gebrauch', self::applies($f, ['source' => 'manual'], ''), false);
        $eq('show_if: Feld in Gebrauch', self::applies($f, ['source' => 'table'], ''), true);
        $eq('Variante', [self::applies(['variants' => ['a']], [], 'b'), self::applies(['variants' => ['a']], [], 'a')], [false, true]);
        return ['ok' => $ok, 'fails' => $fails];
    }
}
