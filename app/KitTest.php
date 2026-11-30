<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * php bin/console kit:test [--kit=name] [--types=hero,tabs] [--bg=accent,dark] [--site=key] – Kit im Browser prüfen.
 *
 * Testseite: je Blocktyp, der auf veröffentlichten Seiten der Website vorkommt, eine echte Instanz als Beispiel – gerendert in
 * jeder Variante des Kits und auf jedem Hintergrund des Kits (theme.php → backgrounds) als eigener Abschnitt
 * (id b-kt-{typ}-{variante}-{hintergrund}). tools/kit-test.mjs öffnet sie hell und dunkel, auf Desktop und Telefon, und meldet
 * zu schwache Kontraste (Text unter 4,5:1, große Schrift unter 3:1), Überläufe in die Breite und Fehler in der Konsole –
 * mit Bildern der betroffenen Abschnitte und einem Bericht (storage/kit-test/{kit}/report.html).
 * Prüft nur das gerenderte Ergebnis: funktioniert mit jedem CSS (eigenes, Tailwind, UIkit, Bootstrap).
 */
final class KitTest
{
    /** Typen, die als Abschnitt nichts Eigenes zeigen oder einen Eintrag brauchen */
    private const SKIP = ['entry_nav', 'entry_blocks', 'data_fields', 'event_actions', 'not_found'];

    /**
     * Beispiel-Blöcke für das Kit: ['blocks' => [...], 'untested' => [Typen des Kits ohne Beispiel auf der Website]]
     * $o: types (nur diese), bg (nur diese Hintergründe)
     */
    public static function blocks(Theme $kit, array $o = []): array
    {
        $samples = [];
        foreach (Pages::published() as $p) {
            foreach (Pages::blocks($p) as $b) {
                $t = (string) ($b['type'] ?? '');
                if ($t === '' || isset($samples[$t]) || in_array($t, self::SKIP, true) || !$kit->block($t)) continue;
                $samples[$t] = $b;
            }
        }
        $only = array_filter((array) ($o['types'] ?? []));
        if ($only) $samples = array_intersect_key($samples, array_flip($only));
        $bgs = array_keys($kit->backgrounds());
        if ($want = array_filter((array) ($o['bg'] ?? []))) $bgs = array_values(array_intersect($bgs, $want));
        $out = [];
        foreach ($samples as $t => $b) {
            $variants = array_keys((array) ($kit->block($t)['variants'] ?? [])) ?: [(string) ($b['data']['variant'] ?? '')];
            foreach ($variants as $v) {
                foreach ($bgs as $bg) {
                    $x = $b;
                    $x['id'] = 'kt-' . self::slug($t) . ($v !== '' ? '-' . self::slug($v) : '') . '-' . self::slug($bg);
                    if ($v !== '') $x['data']['variant'] = $v;
                    $x['tunes']['section'] = array_replace((array) ($x['tunes']['section'] ?? []), ['background' => $bg, 'anchor' => '', 'visible' => true, 'bgImage' => null, 'overlay' => 'none']);
                    $out[] = $x;
                }
            }
        }
        // Formatierter Text mit allem, was Editor-Profile erlauben können (Tabellen, Bild/Video, Ausrichtung, Listen) –
        // unabhängig davon, ob die Website es schon nutzt; Block „richtext“ bzw. „text“ des Kits
        if (!$only || in_array('richtext', $only, true)) {
            $rt = $kit->block('richtext') ? 'richtext' : ($kit->block('text') ? 'text' : null);
            if ($rt !== null) {
                foreach ($bgs as $bg) {
                    $out[] = ['id' => 'kt-rich-features-' . self::slug($bg), 'type' => $rt, 'data' => ['title' => 'Formatierter Text', 'text' => self::richSample()],
                        'tunes' => ['section' => ['background' => $bg, 'anchor' => '', 'visible' => true, 'bgImage' => null, 'overlay' => 'none']]];
                }
            }
        }
        $untested = array_values(array_diff(array_keys((array) ($kit->def['blocks'] ?? [])), array_keys($samples), self::SKIP));
        return ['blocks' => $out, 'untested' => $only ? [] : $untested];
    }

    /** Beispieltext: Ausrichtung, Zählweise, Tabelle (sortierbar, Karten), Bilder links/rechts mit Unterschrift */
    public static function richSample(): string
    {
        $img = 0;
        try {
            $img = (int) (app()->db->fetch("SELECT id FROM media WHERE mime LIKE 'image/%' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        } catch (\Throwable) {
        }
        $fig = fn(string $cls, string $cap) => $img ? '<figure class="rt-media ' . $cls . '" data-media="' . $img . '" data-kind="image"><img src="" alt=""><figcaption>' . $cap . '</figcaption></figure>' : '';
        return '<h2 class="ta-center">Zentrierte Überschrift</h2><p class="t-lead ta-center">Hervorgehoben und zentriert.</p>'
            . $fig('rt-right rt-size-m', 'Bild rechts, mittel, mit Unterschrift')
            . '<p>Absatz neben einem Bild rechts – der Text fließt links herum. <b>Fett</b>, <i>kursiv</i>, <mark>markiert</mark>, <a href="/">ein Link</a>.</p>'
            . '<ol type="a" start="3"><li>Zählweise a, Start bei c</li><li>zweiter Punkt</li></ol><p class="ta-right">Rechtsbündig.</p><p class="ta-justify">Blocksatz: ein etwas längerer Absatz, damit man sieht, wie die Zeilen auf volle Breite gezogen werden und die Silbentrennung greift.</p>'
            . '<table class="t-sortable t-cards"><tbody><tr><th>Art</th><th>Dauer</th><th>Hunde</th><th>Teilnehmende</th></tr><tr><td>Drückjagd</td><td>2 h</td><td>ja</td><td>24</td></tr><tr><td>Stöberjagd</td><td>3 h</td><td>ja</td><td>12</td></tr><tr><td>Ansitz</td><td>4 h</td><td>nein</td><td>1</td></tr></tbody></table>'
            . $fig('rt-left rt-size-s', 'Bild links, klein')
            . '<p>Absatz neben einem kleinen Bild links.</p><p>Noch ein Absatz.</p>';
    }

    /** HTML der Testseite (Layout des Kits, ohne Seiten-Cache, noindex) */
    public static function page(array $blocks): string
    {
        $page = Pages::home() ?? (Pages::published()[0] ?? null);
        if (!$page) throw new \RuntimeException('Die Website hat keine veröffentlichte Seite.');
        $page['content_published'] = json_encode(['blocks' => $blocks]);
        return (new Http\Controllers\SiteController())->previewHtml($page);
    }

    private static function slug(string $s): string
    {
        return trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower($s)), '-') ?: 'x';
    }
}
