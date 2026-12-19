<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * php bin/console fonts:selftest – eigene Schriften (Core\FontFile, Core\CustomFonts): Web-Prüfung, Gewicht/Stil/Achse aus
 * Tabellen und Dateinamen, font.css aus Dateien bzw. hochgeladenem CSS, ZIP (Webfont-Kit), Schutz vor Abgleich und
 * Katalog-Installation, statische Vorschau. Die Schriftdateien baut der Test selbst (minimale sfnt/woff mit den Tabellen,
 * die die Prüfung liest). Ablage in einem Temp-Ordner (Fonts::useDir) – die echte Installation bleibt unberührt.
 */
final class FontsSelfTest
{
    public static function run(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails);
        $base = sys_get_temp_dir() . '/klxm-fonts-selftest-' . getmypid();
        $up = $base . '/upload';
        @mkdir($up, 0775, true);
        Fonts::useDir($base . '/installed');
        @mkdir($base . '/installed', 0775, true);
        $file = function (string $name, string $bin) use ($up): string {
            file_put_contents("$up/$name", $bin);
            return "$up/$name";
        };
        try {
            // ---------------------------------------------------------------- FontFile
            $i = FontFile::inspect(self::ttf(self::tables(['weight' => 700, 'italic' => true])), 'egal.ttf');
            $eq('ttf: Format, Familie, Copyright, Gewicht, Stil', [$i['format'] ?? '', $i['family'] ?? '', $i['copyright'] ?? '', $i['weight'] ?? 0, $i['style'] ?? '', $i['variable'] ?? null],
                ['ttf', 'Marke Sans', 'Copyright 2026 Beispiel Schriften', 700, 'italic', false]);
            $eq('ttf: keine Fehler, Hinweis unkomprimiert', [$i['errors'] ?? null, array_keys($i['warnings'] ?? [])], [[], ['uncompressed']]);
            $w = FontFile::inspect(self::woff(self::tables(['wght' => [200, 800]])), 'marke.woff');
            $eq('woff variabel (fvar, zlib)', [$w['format'] ?? '', $w['variable'] ?? null, $w['min'] ?? 0, $w['max'] ?? 0, $w['style'] ?? '', $w['errors'] ?? null, $w['warnings'] ?? null],
                ['woff', true, 200, 800, 'normal', [], []]);
            $err = fn(array $o) => array_keys(FontFile::inspect(self::ttf(self::tables($o)), 'x.ttf')['errors'] ?? []);
            $eq('Restricted License abgelehnt', $err(['fsType' => 0x0002]), ['restricted']);
            $eq('Editierbare Einbettung erlaubt', $err(['fsType' => 0x0008]), []);
            $eq('Nur Bitmaps abgelehnt', $err(['fsType' => 0x0200]), ['bitmap']);
            $eq('Symbolschrift (cmap 3/0) abgelehnt', $err(['cmap' => [3, 0]]), ['cmap']);
            $eq('Unicode-cmap 3/10 und 0/3 erlaubt', [$err(['cmap' => [3, 10]]), $err(['cmap' => [0, 3]])], [[], []]);
            $eq('Fehlende Konturen abgelehnt', $err(['skip' => ['glyf']]), ['tables']);
            $eq('head-Magic falsch', $err(['magic' => 0]), ['broken']);
            $eq('Keine Schrift (SVG, PHP)', [FontFile::inspect('<svg></svg>', 'x.svg'), FontFile::inspect('<?php echo 1;', 'x.ttf')], [null, null]);
            $woff = self::woff(self::tables());
            $eq('woff: Länge im Kopf ≠ Dateigröße', array_keys(FontFile::inspect(substr($woff, 0, -8), 'x.woff')['errors'] ?? []), ['broken']);
            $eq('woff2 kaputt', array_keys(FontFile::inspect('wOF2' . str_repeat("\0", 60), 'x.woff2')['errors'] ?? []), ['broken']);
            $eq('woff2 heil: Hinweis Einbettung', array_keys(FontFile::inspect(self::woff2(), 'x.woff2')['warnings'] ?? []), ['woff2']);

            $eq('Dateiname SemiBoldItalic', FontFile::fromName('Marke-SemiBoldItalic.woff2'), ['weight' => 600, 'style' => 'italic', 'variable' => false]);
            $eq('Dateiname extra-light', FontFile::fromName('marke_extra-light.woff2'), ['weight' => 200, 'style' => 'normal', 'variable' => false]);
            $eq('Dateiname 700i', FontFile::fromName('marke-700i.woff2'), ['weight' => 700, 'style' => 'italic', 'variable' => false]);
            $eq('Dateiname [wght]', FontFile::fromName('Marke[wght].woff2'), ['weight' => 400, 'style' => 'normal', 'variable' => true]);
            $eq('Dateiname Regular', FontFile::fromName('Marke-Regular.woff2')['weight'], 400);

            // ---------------------------------------------------------------- CustomFonts ohne CSS
            $r = CustomFonts::add([
                'MarkeSans-Regular.ttf' => $file('a.ttf', self::ttf(self::tables())),
                'MarkeSans-Regular.woff' => $file('b.woff', self::woff(self::tables())),
                'MarkeSans-BoldItalic.woff' => $file('c.woff', self::woff(self::tables(['weight' => 700, 'italic' => true]))),
            ], '', 'serif', '', 'selftest');
            $eq('Hinzufügen ohne CSS', [$r['ok'], $r['message']], [true, $r['message']]);
            $f = Fonts::get('marke-sans') ?? [];
            $eq('Metadaten', [$f['family'] ?? '', $f['source'] ?? '', $f['weights'] ?? [], $f['styles'] ?? [], $f['category'] ?? ''],
                ['Marke Sans', 'custom', [400, 700], ['normal', 'italic'], 'serif']);
            $css = (string) @file_get_contents(Fonts::dir('marke-sans/font.css'));
            $eq('font.css: eine Regel je Schnitt', substr_count($css, '@font-face'), 2);
            $eq('font.css: woff vor ttf in einer Regel', str_contains($css, 'font-style:normal;font-weight:400;font-display:swap;src:url(markesans-regular.woff) format("woff"),url(markesans-regular.ttf) format("truetype")'), true);
            $eq('font.css: kursiv 700', str_contains($css, 'font-style:italic;font-weight:700'), true);
            $eq('LICENSE.txt mit Bestätigung', str_contains((string) @file_get_contents(Fonts::dir('marke-sans/LICENSE.txt')), 'selftest'), true);
            $eq('Hauptdatei + Seitengewicht', [Fonts::primaryFile($f), Fonts::pageBytes($f) < (int) ($f['bytes'] ?? 0)], ['markesans-regular.woff', true]);
            $eq('Style-Editor: Option mit Stapel', str_starts_with((string) (Fonts::designOptions([])[Fonts::PREFIX . 'marke-sans']['stack'] ?? ''), '"Marke Sans", Georgia'), Features::on('fonts', false));
            $eq('Abgleich ersetzt nie', [Fonts::ensure(['marke-sans' => ['fontsource' => 'marke-sans', 'styles' => ['normal', 'italic']]], true)['marke-sans']['action'] ?? ''], ['present']);
            $eq('Katalog-Installation abgelehnt', Fonts::install('marke-sans')['ok'], false);
            $eq('Ersetzen durch eigene Schrift gleichen Namens', CustomFonts::add(['marke.woff' => $file('d.woff', self::woff(self::tables()))])['ok'], true);
            $eq('nach Ersetzen ein Schnitt', Fonts::get('marke-sans')['weights'] ?? [], [400]);

            // Katalog-Schrift mit gleicher ID: eigene Schrift abgelehnt
            $m = Fonts::manifest();
            $tmp = Fonts::dir('.tmp-katalog');
            @mkdir($tmp, 0775, true);
            file_put_contents("$tmp/font.css", '/* */');
            Fonts::store('katalog-sans', $tmp, ['id' => 'katalog-sans', 'family' => 'Katalog Sans', 'source' => 'fontsource', 'license' => 'OFL-1.1', 'files' => []]);
            $eq('Name einer Katalog-Schrift belegt', CustomFonts::add(['k.woff' => $file('k.woff', self::woff(self::tables(['family' => 'Katalog Sans'])))])['ok'], false);
            unset($m);

            // ---------------------------------------------------------------- ZIP + CSS (woff2-Kit)
            if (class_exists(\ZipArchive::class)) {
                $zipFile = "$up/kit.zip";
                $zip = new \ZipArchive();
                $zip->open($zipFile, \ZipArchive::CREATE);
                $zip->addFromString('kit/fonts/corp-a.woff2', self::woff2());
                $zip->addFromString('kit/fonts/corp-b.woff2', self::woff2());
                $zip->addFromString('kit/stylesheet.css', "/* kit */\n@font-face{font-family:'Corp Text';src:url('fonts/corp-a.woff2?v=1') format('woff2');font-weight:300;font-style:normal}\n"
                    . "@font-face{font-family:'Corp Text';src:url(fonts/corp-b.woff2) format('woff2');font-weight:bold;font-style:italic}");
                $zip->addFromString('kit/LICENSE.txt', 'Webfont-Lizenz für example.org');
                $zip->addFromString('kit/demo.html', '<p>demo</p>');
                $zip->addFromString('kit/evil.php', '<?php echo 1;');
                $zip->addFromString('__MACOSX/kit/._corp-a.woff2', 'x');
                $zip->close();
                $r = CustomFonts::add(['kit.zip' => $zipFile]);
                $eq('ZIP mit CSS', [$r['ok'], $r['message']], [true, $r['message']]);
                $f = Fonts::get('corp-text') ?? [];
                $eq('ZIP: Gewichte aus dem CSS', $f['weights'] ?? [], [300, 700]);
                $css = (string) @file_get_contents(Fonts::dir('corp-text/font.css'));
                $eq('ZIP: Regeln', [str_contains($css, 'font-style:normal;font-weight:300;font-display:swap;src:url(corp-a.woff2) format("woff2")'),
                    str_contains($css, 'font-style:italic;font-weight:700;font-display:swap;src:url(corp-b.woff2) format("woff2")')], [true, true]);
                $eq('ZIP: hochgeladenes CSS nie ausgeliefert', str_contains($css, 'kit'), false);
                $eq('ZIP: Lizenz übernommen', trim((string) @file_get_contents(Fonts::dir('corp-text/LICENSE.txt'))), 'Webfont-Lizenz für example.org');
                $eq('ZIP: Hinweis woff2', $r['warnings'] !== [], true);
                $eq('ZIP: nur Schriften, CSS, Lizenz', [is_file(Fonts::dir('corp-text/demo.html')), is_file(Fonts::dir('corp-text/evil.php')), count(glob(Fonts::dir('corp-text/*')) ?: [])], [false, false, 4]);

                // Größe aus dem Verzeichnis prüfen (ZIP-Bombe: stark komprimierbar)
                $bomb = "$up/bomb.zip";
                $zip = new \ZipArchive();
                $zip->open($bomb, \ZipArchive::CREATE);
                $zip->addFromString('big.woff2', str_repeat("\0", CustomFonts::MAX_FILE + 10));
                $zip->close();
                $eq('ZIP-Bombe abgelehnt', CustomFonts::add(['bomb.zip' => $bomb])['ok'], false);
            }

            // ---------------------------------------------------------------- variabel, Ablehnungen, Entfernen
            $r = CustomFonts::add(['Marke[wght].woff' => $file('v.woff', self::woff(self::tables(['wght' => [100, 900]])))], 'Marke Variabel');
            $eq('variabel', [$r['ok'], str_contains((string) @file_get_contents(Fonts::dir('marke-variabel/font.css')), 'font-weight:100 900'), Fonts::get('marke-variabel')['variable'] ?? null], [true, true, true]);
            $eq('Restricted: nichts gespeichert', [CustomFonts::add(['x.ttf' => $file('x.ttf', self::ttf(self::tables(['fsType' => 2, 'family' => 'Zu Sans'])))])['ok'], Fonts::get('zu-sans')], [false, null]);
            $eq('PHP als ttf abgelehnt', CustomFonts::add(['evil.ttf' => $file('evil.ttf', '<?php echo 1;')])['ok'], false);
            $eq('nur Text: keine Schrift', CustomFonts::add(['liesmich.txt' => $file('r.txt', 'hallo')])['ok'], false);
            $eq('Falsche Endung: Format aus der Signatur', [CustomFonts::add(['Echt.woff2' => $file('e.woff2', self::woff(self::tables(['family' => 'Echt Sans'])))])['ok'],
                is_file(Fonts::dir('echt-sans/echt.woff'))], [true, true]);
            $eq('keine Reste .tmp-*', glob(Fonts::dir('.tmp-*')) ?: [], []);
            $eq('Entfernen einzeln', [Fonts::remove('marke-sans')['ok'], Fonts::get('marke-sans')], [true, null]);

            // ---------------------------------------------------------------- statische Vorschau
            @mkdir(Fonts::dir('_preview'), 0775, true);
            file_put_contents(Fonts::dir('_preview/inter.woff2'), self::woff2());
            $eq('Vorschau statisch nach erstem Abruf', str_contains(Fonts::previewUrl('inter'), '/_preview/inter.woff2?v='), true);
            $eq('Vorschau ohne Kopie: Route', str_ends_with(Fonts::previewUrl('lora'), '/admin/system/fonts/preview/lora'), true);
            $eq('_preview ist keine Schrift', isset(Fonts::installed()['_preview']), false);
        } catch (\Throwable $e) {
            $fails[] = 'Ausnahme: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        } finally {
            Fonts::useDir(null);
            exec('rm -rf ' . escapeshellarg($base));
        }
        return ['ok' => $ok, 'fails' => $fails];
    }

    // ------------------------------------------------------------------ Schriften bauen

    /** @return array<string, string> Tabellen */
    private static function tables(array $o = []): array
    {
        $name = function (array $records): string {
            $data = '';
            $recs = '';
            foreach ($records as $id => $text) {
                $u = (string) mb_convert_encoding((string) $text, 'UTF-16BE', 'UTF-8');
                $recs .= pack('nnnnnn', 3, 1, 0x409, $id, strlen($u), strlen($data));
                $data .= $u;
            }
            return pack('nnn', 0, count($records), 6 + 12 * count($records)) . $recs . $data;
        };
        $os2 = str_repeat("\0", 96);
        $os2 = substr_replace($os2, pack('n', $o['weight'] ?? 400), 4, 2);
        $os2 = substr_replace($os2, pack('n', $o['fsType'] ?? 0), 8, 2);
        $os2 = substr_replace($os2, pack('n', !empty($o['italic']) ? 1 : 0x40), 62, 2);
        $head = substr_replace(str_repeat("\0", 54), pack('N', $o['magic'] ?? 0x5F0F3CF5), 12, 4);
        [$pl, $enc] = $o['cmap'] ?? [3, 1];
        $t = [
            'OS/2' => $os2,
            'cmap' => pack('nn', 0, 1) . pack('nnN', $pl, $enc, 12) . pack('nnn', 4, 14, 0) . str_repeat("\0", 8),
            'glyf' => str_repeat("\0", 64),
            'head' => $head,
            'hhea' => str_repeat("\0", 36),
            'hmtx' => str_repeat("\0", 8),
            'maxp' => str_repeat("\0", 6),
            'name' => $name([0 => 'Copyright 2026 Beispiel Schriften', 1 => $o['family'] ?? 'Marke Sans']),
        ];
        if (($o['wght'] ?? null) !== null) {
            [$min, $max] = $o['wght'];
            $t['fvar'] = pack('nnnnnnnn', 1, 0, 16, 2, 1, 20, 0, 0) . 'wght' . pack('NNNnn', $min << 16, 400 << 16, $max << 16, 0, 256);
        }
        foreach ($o['skip'] ?? [] as $skip) unset($t[$skip]);
        ksort($t);
        return $t;
    }

    private static function ttf(array $t): string
    {
        $n = count($t);
        $dir = pack('Nnnnn', 0x00010000, $n, 0, 0, 0);
        $offset = 12 + 16 * $n;
        $data = '';
        foreach ($t as $tag => $bin) {
            $dir .= $tag . pack('NNN', 0, $offset + strlen($data), strlen($bin));
            $data .= str_pad($bin, (int) (ceil(strlen($bin) / 4) * 4), "\0");
        }
        return $dir . $data;
    }

    private static function woff(array $t): string
    {
        $n = count($t);
        $offset = 44 + 20 * $n;
        $dir = '';
        $data = '';
        foreach ($t as $tag => $bin) {
            $z = (string) gzcompress($bin);
            $stored = strlen($z) < strlen($bin) ? $z : $bin;
            $dir .= $tag . pack('NNNN', $offset + strlen($data), strlen($stored), strlen($bin), 0);
            $data .= str_pad($stored, (int) (ceil(strlen($stored) / 4) * 4), "\0");
        }
        $len = 44 + strlen($dir) + strlen($data);
        return 'wOFF' . pack('NNnnNnnNNNNN', 0x00010000, $len, $n, 0, 0, 1, 0, 0, 0, 0, 0, 0) . $dir . $data;
    }

    /** woff2 mit stimmigem Kopf (Inhalt Brotli – wird nicht gelesen) */
    private static function woff2(): string
    {
        return 'wOF2' . pack('NNn', 0x00010000, 64, 1) . str_repeat("\0", 50);
    }
}
