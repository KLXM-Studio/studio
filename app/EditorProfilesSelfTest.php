<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * php bin/console editor-profiles:selftest – Core\EditorProfiles + Core\Sanitizer mit Profil: Standard wie bisher, eingeschränkte
 * Profile entfernen Formate (Text bleibt), Tabellen/Bilder/Videos nie ab Werk, Normalisieren, Klassen je Profil.
 */
final class EditorProfilesSelfTest
{
    public static function run(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails);
        $all = EditorProfiles::all();
        $eq('Kern-Profile vorhanden', [isset($all['standard']), isset($all['einfach']), isset($all['minimal'])], [true, true, true]);
        foreach (EditorProfiles::core() as $name => $p) {
            $n = EditorProfiles::normalize($p, $name);
            $eq("$name: keine Tabellen/Bilder/Videos ab Werk", array_values(array_intersect($n['tools'], ['table', 'image', 'video'])), []);
        }
        $eq('Standard wie bisher: Fähigkeiten', EditorProfiles::get('standard')['tools'],
            ['heading', 'styles', 'quote', 'align', 'bold', 'italic', 'mark', 'color', 'inline', 'superscript', 'subscript', 'clear', 'bullet', 'ordered', 'checklist', 'dl', 'listformats', 'link', 'linkformats', 'markdown', 'source', 'ai']);
        // Textauszeichnungen des Kits (TextFormats 'inline'): Gruppe, Farbkreis geprüft, nur mit Werkzeug „Textauszeichnung“ gespeichert
        \Core\TextFormats::useDefinition(['inline' => ['ff-head' => ['label' => 'Wie Überschriften', 'group' => 'Schrift'], 'tx-brand' => ['label' => 'Marke', 'group' => 'Auszeichnung', 'swatch' => 'url(x)'], 'tx-ok' => ['label' => 'Ok', 'swatch' => 'var(--b-a)']]]);
        try {
            $in = \Core\TextFormats::active()['inline'];
            $eq('Auszeichnung: Gruppe, Farbkreis nur geprüft', [$in['ff-head']['group'] ?? null, $in['tx-brand']['swatch'] ?? null, $in['tx-ok']['swatch'] ?? null], ['Schrift', '', 'var(--b-a)']);
            $src = '<p>a <span class="ff-head">Kopf</span> <span class="tx-brand c-accent">M</span> <span class="tx-boese">x</span></p>';
            $eq('Auszeichnung gespeichert (Standard)', Sanitizer::block($src, 'standard'), '<p>a <span class="ff-head">Kopf</span> <span class="tx-brand">M</span> x</p>');
            $eq('ohne Werkzeug „Textauszeichnung“ nur Text', Sanitizer::block($src, 'minimal'), '<p>a Kopf M x</p>');
            $eq('Design-Schrift: Klasse', \Core\TextFormats::designClass('font_head'), 'ff-head');
        } finally {
            \Core\TextFormats::useDefinition(null);
        }
        $n = EditorProfiles::normalize(['toolbar' => [['bold', 'quatsch', 'bold'], [], ['link', 'table']], 'more' => ['style', 'clear', 'link'], 'headings' => [1, 3, 9]], 'x');
        $eq('normalize: Leiste ohne Unbekanntes/Doppeltes, „⋯“ nur Knöpfe', [$n['toolbar'], $n['more'], $n['headings']], [[['bold'], ['link', 'table']], ['clear'], [3]]);
        $eq('normalize: Fähigkeiten aus der Leiste', $n['tools'], ['bold', 'clear', 'link', 'linkformats', 'table']);
        $eq('ältere Angabe tools → Leiste', EditorProfiles::normalize(['tools' => ['link', 'heading', 'bold', 'clear']], 'y')['toolbar'], [['style'], ['bold', 'clear'], ['link']]);
        $eq('Ausrichtung: Fähigkeit', in_array('align', EditorProfiles::normalize(['toolbar' => [['alignCenter']]])['tools'], true), true);
        $eq('key', [EditorProfiles::key(' Mein Profil! '), EditorProfiles::key('news.kurz')], ['mein-profil-', 'news.kurz']);
        $eq('unbekanntes Profil → standard', EditorProfiles::get('gibtsnicht')['name'], 'standard');

        $html = '<h2>Titel</h2><p class="t-lead"><b>Fett</b> <i>kursiv</i> <mark>m</mark> <span class="c-accent">farbig</span> <a href="https://example.org">Link</a> x<sup>2</sup></p>'
            . '<ul class="check"><li>eins</li><li>zwei</li></ul><ol><li>a</li></ol><blockquote><p>Zitat</p></blockquote>';
        $eq('standard = ohne Profil', Sanitizer::block($html, 'standard'), Sanitizer::block($html));
        $eq('minimal: nur fett, kursiv, Link; Überschrift/Listen → Absätze',
            Sanitizer::block($html, 'minimal'),
            '<p>Titel</p><p><b>Fett</b> <i>kursiv</i> m farbig <a href="https://example.org">Link</a> x2</p><p>eins</p><p>zwei</p><p>a</p><p>Zitat</p>');
        $eq('einfach: Listen ohne Häkchen-Klasse',
            Sanitizer::block('<ul class="check"><li>eins</li></ul><ol><li>a</li></ol><h3>T</h3>', 'einfach'),
            '<ul><li>eins</li></ul><ol><li>a</li></ol><p>T</p>');
        $eq('inline mit Profil', Sanitizer::inline('<b>a</b> <mark>b</mark> <a href="/x">c</a>', 'minimal'), '<b>a</b> b <a href="/x">c</a>');

        // Erweiterung: eigenes Profil, Überschriften nur H3
        EditorProfiles::register('selftest-h3', ['label' => 'Test', 'tools' => ['heading', 'bold'], 'headings' => [3]]);
        $eq('Erweiterungs-Profil', [EditorProfiles::get('selftest-h3')['origin'], EditorProfiles::get('selftest-h3')['headings']], ['extension', [3]]);
        $eq('Profil H3: H2 → Absatz, H3 bleibt, Link weg', Sanitizer::block('<h2>A</h2><h3>B</h3><p><a href="/x">c</a></p>', 'selftest-h3'), '<p>A</p><h3>B</h3><p>c</p>');
        $eq('client(): nur verfügbare Werkzeuge', in_array('table', EditorProfiles::client()['standard']['tools'], true), false);
        $eq('Fields::clean nutzt profile', \Core\Fields::clean(['name' => 't', 'type' => 'richtext', 'profile' => 'minimal'], '<h2>X</h2>')[0], '<p>X</p>');
        $eq('Fields::profileAttr', [\Core\Fields::profileAttr(['profile' => 'einfach']), \Core\Fields::profileAttr([])], [' data-profile="einfach"', '']);
        // Tabellen: nur mit Werkzeug „Tabelle“ speichern; Ausgabe mit Rahmen, thead, scope, Karten-Beschriftungen
        $tbl = '<table class="t-sortable t-cards quatsch" style="x"><colgroup><col></colgroup><tbody><tr><th colspan="1">Name</th><th>Preis</th></tr><tr><td><p>Apfel</p></td><td colspan="2">1,20 €</td></tr></tbody></table>';
        EditorProfiles::register('selftest-table', ['label' => 'T', 'tools' => ['bold', 'table']]);
        $eq('Tabelle mit Profil', Sanitizer::block($tbl, 'selftest-table'),
            '<table class="t-sortable t-cards"><tbody><tr><th>Name</th><th>Preis</th></tr><tr><td>Apfel</td><td colspan="2">1,20 €</td></tr></tbody></table>');
        $eq('Tabelle ohne Profil-Werkzeug → Absätze', Sanitizer::block($tbl, 'standard'), '<p>Name · Preis</p><p>Apfel · 1,20 €</p>');
        $out = RichText::tables(Sanitizer::block($tbl));
        $eq('Ausgabe: Rahmen, thead, scope, data-label, sortierbar', [
            str_contains($out, '<div class="rt-table rt-table--cards" role="region" tabindex="0"'),
            str_contains($out, '<thead><tr><th scope="col">Name</th>'),
            str_contains($out, '<td data-label="Name">Apfel</td>'),
            str_contains($out, 'data-ncss-sort'),
        ], [true, true, true, true]);
        $eq('Ausgabe zweimal = einmal', RichText::tables($out), $out);
        $eq('leere Zeilen fallen weg', Sanitizer::block('<table><tr><td>a</td></tr><tr><td></td><td>&nbsp;</td></tr></table><table><tr><td></td></tr></table>', 'selftest-table'), '<table><tr><td>a</td></tr></table>');
        $eq('ol type/start', Sanitizer::block('<ol type="a" start="3"><li>x</li></ol><ol type="disc" start="1"><li>y</li></ol>'), '<ol type="a" start="3"><li>x</li></ol><ol><li>y</li></ol>');
        // Bilder/Videos: nur <figure data-media>, nur mit Profil-Werkzeug, Vorschau nur lokal, fremdes <img> fällt weg
        $fig = '<p>a</p><figure class="rt-media rt-right x" data-media="12" data-kind="image" onclick="x"><img src="https://evil.example/x.png" alt="Reh"></figure><img src="/x.png"><figure data-media="0"><img src="/y.png"></figure>';
        EditorProfiles::register('selftest-img', ['label' => 'I', 'tools' => ['image']]);
        $eq('Bild mit Profil', Sanitizer::block($fig, 'selftest-img'), '<p>a</p><figure class="rt-media rt-right" data-media="12" data-kind="image"><img src="" alt="Reh"></figure>');
        $eq('Bild ohne Profil-Werkzeug', Sanitizer::block($fig, 'standard'), '<p>a</p>');
        $eq('Video nicht im Bild-Profil', Sanitizer::block('<figure class="rt-media" data-media="5" data-kind="video"><img src="/t.jpg" alt=""></figure>', 'selftest-img'), '');
        $eq('Vorschau lokal bleibt', Sanitizer::block('<figure class="rt-media" data-media="5" data-kind="image"><img src="/media/t.jpg" alt=""></figure>'), '<figure class="rt-media" data-media="5" data-kind="image"><img src="/media/t.jpg" alt=""></figure>');
        $eq('Ausgabe ohne Datei: Figur fällt weg', RichText::media('<figure class="rt-media" data-media="999999999" data-kind="image"><img src="" alt=""></figure>'), '');
        $eq('Ausrichtung + Stil', Sanitizer::block('<p class="t-lead ta-center">a</p><h2 class="ta-right x">b</h2><p class="ta-left">c</p>'), '<p class="t-lead ta-center">a</p><h2 class="ta-right">b</h2><p>c</p>');
        $eq('Ausrichtung ohne Profil-Werkzeug', Sanitizer::block('<p class="ta-center">a</p>', 'minimal'), '<p>a</p>');
        // Begriffsliste (Werkzeug „dl“): im Standard-Profil, ohne Werkzeug werden Begriff/Erklärung Absätze; dt/dd außerhalb → Absatz
        $dl = '<dl><dt>Miete</dt><dd>850 € <b>kalt</b></dd></dl><dt>lose</dt>';
        $eq('Begriffsliste gespeichert', Sanitizer::block($dl, 'standard'), '<dl><dt>Miete</dt><dd>850 € <b>kalt</b></dd></dl><p>lose</p>');
        $eq('Begriffsliste ohne Werkzeug → Absätze', Sanitizer::block($dl, 'minimal'), '<p>Miete</p><p>850 € <b>kalt</b></p><p>lose</p>');
        // Barrierefreie Links (RichText::a11y): neuer Tab, versteckter Zusatz fällt beim Speichern weg, beim Bearbeiten nichts
        $nt = Sanitizer::block('<p><a href="https://example.org" target="_blank">Beispiel</a></p>');
        $out = RichText::a11y($nt, false);
        $eq('neuer Tab: noopener + versteckter Hinweis', [str_contains($out, 'rel="noopener"'), str_contains($out, '<span class="sr-only ' . RichText::A11Y_CLASS . '"> (')], [true, true]);
        $eq('Ausgabe zweimal = einmal (Links)', RichText::a11y($out, false), $out);
        $eq('versteckter Hinweis wird nicht gespeichert', Sanitizer::block($out), $nt);
        $eq('beim Bearbeiten keine Zusätze', RichText::a11y($nt, true), $nt);
        // Beim Bearbeiten (conditionalCss(null)) melden nachträglich gerenderte Vorschauen keine Merkmale – die Stile müssen trotzdem da sein
        $editCss = implode(' ', app()->theme->conditionalCss(null));
        $eq('Bearbeiten lädt Filter-, Nähe-, Tabellen- und Medien-Stile', array_map(fn($f) => str_contains($editCss, '/' . $f), ['list-filter.css', 'nearby.css', 'rich-table.css', 'rich-media.css']), [true, true, true, true]);
        return ['ok' => $ok, 'fails' => $fails];
    }
}
