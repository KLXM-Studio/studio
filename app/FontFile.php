<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * Was eine Schriftdatei ist: Format (Signatur), Familie, Gewicht, Stil, variable Gewichtsachse und Copyright aus den Tabellen
 * OS/2, name und fvar (ttf, otf, woff – woff-Tabellen zlib-entpackt). woff2 ist mit Brotli gepackt – dort entscheidet der
 * Dateiname („Marke-SemiBoldItalic.woff2“, „marke-700i.woff2“, „Marke[wght].woff2“).
 *
 * Web-Prüfung (Fehler = abgelehnt, Hinweise = nutzbar): intakter Container (woff/woff2: Länge im Kopf = Dateigröße),
 * Pflichttabellen (cmap, head, hhea, hmtx, maxp, name + glyf/CFF/CFF2), head-Magic 0x5F0F3CF5, Unicode-cmap (3/1, 3/10
 * oder 0/x – Symbolschriften 3/0 nicht), Einbettung erlaubt (OS/2 fsType & 0xF ≠ 2), nicht nur Bitmaps. Hinweise:
 * unkomprimiertes TTF/OTF, Datei über 1 MB, woff2 (Einbettungsrechte nicht lesbar).
 * Genutzt von Core\CustomFonts (eigene Schriften hochladen).
 */
final class FontFile
{
    public const FORMATS = ['woff2' => 'woff2', 'woff' => 'woff', 'ttf' => 'truetype', 'otf' => 'opentype'];
    /** woff2 zuerst: der Browser nimmt das erste Format, das er kennt */
    public const PRIORITY = ['woff2' => 0, 'woff' => 1, 'ttf' => 2, 'otf' => 3];
    private const MAX_TABLE = 4 * 1024 * 1024;

    /** Format nach Signatur – null: keine Schrift */
    public static function format(string $bin): ?string
    {
        return match (substr($bin, 0, 4)) {
            'wOF2' => 'woff2',
            'wOFF' => 'woff',
            "\x00\x01\x00\x00", 'true' => 'ttf',
            'OTTO' => 'otf',
            default => null,
        };
    }

    /**
     * errors/warnings: [Kennung => Meldung] (Kennungen: broken, tables, cmap, restricted, bitmap | woff2, uncompressed, large, no_os2)
     * @return array{format: string, family: string, copyright: string, weight: int, style: string, variable: bool, min: int, max: int, errors: array<string, string>, warnings: array<string, string>}|null
     */
    public static function inspect(string $bin, string $name): ?array
    {
        $format = self::format($bin);
        if ($format === null) return null;
        $tables = $format === 'woff2' ? [] : self::tables($bin, $format === 'woff');
        $out = ['format' => $format, 'family' => '', 'copyright' => '', 'weight' => 0, 'style' => '', 'variable' => false, 'min' => 0, 'max' => 0,
            'errors' => [], 'warnings' => []];
        self::check($bin, $format, $tables, $out['errors'], $out['warnings']);

        $os2 = self::table($bin, $tables, 'OS/2');
        if ($os2 !== null && strlen($os2) >= 64) {
            $w = self::u16($os2, 4);
            $out['weight'] = $w >= 1 && $w <= 1000 ? $w : 0;
            $sel = self::u16($os2, 62);
            $out['style'] = ($sel & 0x1) || ($sel & 0x200) ? 'italic' : 'normal';
            // fsType: Bits 0–3 Einbettungslizenz (2 = Restricted License: keine Einbettung), Bit 9 nur Bitmaps
            $fsType = self::u16($os2, 8);
            if (($fsType & 0xF) === 0x2) $out['errors']['restricted'] = __('Die Schrift verbietet das Einbetten (Restricted License) – sie darf nicht als Webfont genutzt werden.');
            if ($fsType & 0x200) $out['errors']['bitmap'] = __('Die Schrift enthält nur Bitmaps und ist für das Web nicht geeignet.');
        } elseif ($format !== 'woff2' && !$out['errors']) {
            $out['warnings']['no_os2'] = __('Ohne OS/2-Tabelle: Gewicht und Stil kommen aus dem Dateinamen.');
        }
        if (($nameTable = self::table($bin, $tables, 'name')) !== null) {
            $names = self::names($nameTable);
            $out['family'] = $names[16] ?? $names[1] ?? '';
            $out['copyright'] = $names[0] ?? '';
        }
        if (($fvar = self::table($bin, $tables, 'fvar')) !== null && ($wght = self::wghtAxis($fvar)) !== null) {
            $out['variable'] = true;
            [$out['min'], $out['max']] = $wght;
        }

        // Dateiname: für woff2 und wenn die Tabellen schweigen
        $hint = self::fromName($name);
        if ($out['weight'] === 0 || $out['variable']) $out['weight'] = $out['variable'] ? 400 : $hint['weight'];
        if ($out['style'] === '' || ($out['style'] === 'normal' && $hint['style'] === 'italic')) $out['style'] = $hint['style'];
        if (!$out['variable'] && $hint['variable']) {
            $out['variable'] = true;
            [$out['min'], $out['max']] = [100, 900];
        }
        return $out;
    }

    /** Container, Tabellen, Größe */
    private static function check(string $bin, string $format, array $tables, array &$errors, array &$warnings): void
    {
        $len = strlen($bin);
        $broken = __('Die Datei ist beschädigt oder unvollständig.');
        if ($format === 'woff2' || $format === 'woff') {
            // Kopf: Gesamtlänge bei Offset 8, Zahl der Tabellen bei 12
            if ($len < 48 || self::u32($bin, 8) !== $len || self::u16($bin, 12) === 0) { $errors['broken'] = $broken; return; }
        }
        if ($format === 'woff2') {
            // Tabellen mit Brotli gepackt: Einbettungsrechte hier nicht lesbar
            $warnings['woff2'] = __('Bei woff2-Dateien lassen sich die Einbettungsrechte nicht auslesen – bitte die Lizenz selbst prüfen.');
        } else {
            $missing = array_values(array_diff(['cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name'], array_keys($tables)));
            if (!isset($tables['glyf']) && !isset($tables['CFF ']) && !isset($tables['CFF2'])) $missing[] = 'glyf/CFF';
            if ($missing) { $errors['tables'] = __('Es fehlen Tabellen, die jede Schrift braucht: {tables}.', ['tables' => implode(', ', $missing)]); return; }
            $head = self::table($bin, $tables, 'head');
            if ($head === null || self::u32($head, 12) !== 0x5F0F3CF5) { $errors['broken'] = $broken; return; }
            $cmap = self::table($bin, $tables, 'cmap');
            if ($cmap === null || !self::unicodeCmap($cmap)) $errors['cmap'] = __('Die Schrift hat keine Unicode-Zeichentabelle (z. B. eine Symbolschrift) – Text würde falsch angezeigt.');
            if ($format !== 'woff') $warnings['uncompressed'] = __('{format} ist nicht komprimiert – woff2 lädt deutlich schneller. Wenn möglich zusätzlich die woff2-Fassung hochladen.', ['format' => strtoupper($format)]);
        }
        if ($len > 1024 * 1024) $warnings['large'] = __('Eine Datei ist {mb} MB groß – das verlangsamt die Seite. Eine Teilmenge (Subset) oder woff2 wäre besser.', ['mb' => (string) round($len / 1048576, 1)]);
    }

    /** cmap mit Unicode-Untertabelle (Plattform 0 oder Windows 3/1 bzw. 3/10) – Symbolschriften (3/0) haben keine */
    private static function unicodeCmap(string $t): bool
    {
        $n = self::u16($t, 2);
        for ($i = 0, $p = 4; $i < min($n, 64) && $p + 8 <= strlen($t); $i++, $p += 8) {
            $platform = self::u16($t, $p);
            if ($platform === 0 || ($platform === 3 && in_array(self::u16($t, $p + 2), [1, 10], true))) return true;
        }
        return false;
    }

    /**
     * Gewicht, Stil und „variabel“ aus dem Dateinamen: „Marke-SemiBoldItalic“, „marke_700i“, „Marke[wght]“, „Marke-VF“.
     * @return array{weight: int, style: string, variable: bool}
     */
    public static function fromName(string $name): array
    {
        $base = strtolower((string) preg_replace('~\.[a-z0-9]+$~i', '', basename($name)));
        $flat = (string) preg_replace('~[^a-z0-9\[\]]+~', '', $base);
        $weight = match (true) {
            (bool) preg_match('~(extra|ultra)light~', $flat) => 200,
            (bool) preg_match('~(semi|demi)bold~', $flat) => 600,
            (bool) preg_match('~(extra|ultra)bold~', $flat) => 800,
            (bool) preg_match('~(thin|hairline)~', $flat) => 100,
            (bool) preg_match('~light~', $flat) => 300,
            (bool) preg_match('~medium~', $flat) => 500,
            (bool) preg_match('~(black|heavy)~', $flat) => 900,
            (bool) preg_match('~bold~', $flat) => 700,
            (bool) preg_match('~(?:^|[^0-9])([1-9]00)(?:i|italic)?(?:[^0-9]|$)~', $base, $m) => (int) $m[1],
            default => 400,
        };
        return [
            'weight' => $weight,
            'style' => preg_match('~(italic|oblique|kursiv)~', $flat) || preg_match('~[1-9]00i(?:[^a-z]|$)~', $base) ? 'italic' : 'normal',
            'variable' => (bool) preg_match('~(\[wght|variable|(?:^|[^a-z])vf(?:[^a-z]|$))~', $base),
        ];
    }

    /** @return array<string, array{int, int, int}> Tabellenverzeichnis [Tag => [Offset, Länge, gepackte Länge]] */
    private static function tables(string $bin, bool $woff): array
    {
        $len = strlen($bin);
        $n = $woff ? ($len >= 44 ? self::u16($bin, 12) : 0) : ($len >= 12 ? self::u16($bin, 4) : 0);
        $pos = $woff ? 44 : 12;
        $size = $woff ? 20 : 16;
        $out = [];
        for ($i = 0; $i < min($n, 100) && $pos + $size <= $len; $i++, $pos += $size) {
            $tag = substr($bin, $pos, 4);
            if ($woff) {
                $out[$tag] = [self::u32($bin, $pos + 4), self::u32($bin, $pos + 12), self::u32($bin, $pos + 8)];
            } else {
                $l = self::u32($bin, $pos + 12);
                $out[$tag] = [self::u32($bin, $pos + 8), $l, $l];
            }
        }
        return $out;
    }

    private static function table(string $bin, array $tables, string $tag): ?string
    {
        if (!isset($tables[$tag])) return null;
        [$off, $len, $comp] = $tables[$tag];
        if ($len > self::MAX_TABLE || $comp > self::MAX_TABLE || $off + $comp > strlen($bin)) return null;
        $data = substr($bin, $off, $comp);
        if ($comp < $len) {
            // woff: zlib-Strom
            $data = @gzuncompress($data, $len);
            if ($data === false) return null;
        }
        return $data;
    }

    /** @return array<int, string> [nameID => Text] (Windows/Unicode zuerst, dann Mac Roman) */
    private static function names(string $t): array
    {
        if (strlen($t) < 6) return [];
        $count = self::u16($t, 2);
        $base = self::u16($t, 4);
        $win = [];
        $mac = [];
        for ($i = 0, $pos = 6; $i < min($count, 500) && $pos + 12 <= strlen($t); $i++, $pos += 12) {
            $platform = self::u16($t, $pos);
            $id = self::u16($t, $pos + 6);
            if (!in_array($id, [0, 1, 16], true)) continue;
            $raw = substr($t, $base + self::u16($t, $pos + 10), self::u16($t, $pos + 8));
            if ($platform === 3 || $platform === 0) $win[$id] ??= (string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');
            elseif ($platform === 1) $mac[$id] ??= (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $out = [];
        foreach ($win + $mac as $id => $text) {
            $text = trim((string) preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $text));
            if ($text !== '' && mb_check_encoding($text, 'UTF-8')) $out[$id] = mb_substr($text, 0, 300);
        }
        return $out;
    }

    /** @return array{int, int}|null [min, max] der Achse wght */
    private static function wghtAxis(string $t): ?array
    {
        if (strlen($t) < 16) return null;
        $off = self::u16($t, 4);
        $count = self::u16($t, 8);
        $size = self::u16($t, 10);
        for ($i = 0; $i < min($count, 64); $i++) {
            $p = $off + $i * $size;
            if ($p + 16 > strlen($t)) break;
            if (substr($t, $p, 4) === 'wght') {
                $min = (int) round(self::fixed($t, $p + 4));
                $max = (int) round(self::fixed($t, $p + 12));
                return $min >= 1 && $max <= 1000 && $min < $max ? [$min, $max] : null;
            }
        }
        return null;
    }

    private static function u16(string $s, int $o): int
    {
        return $o + 2 <= strlen($s) ? (int) (unpack('n', $s, $o) ?: [1 => 0])[1] : 0;
    }

    private static function u32(string $s, int $o): int
    {
        return $o + 4 <= strlen($s) ? (int) (unpack('N', $s, $o) ?: [1 => 0])[1] : 0;
    }

    /** 16.16 Festkomma (mit Vorzeichen) */
    private static function fixed(string $s, int $o): float
    {
        $v = self::u32($s, $o);
        return ($v >= 0x80000000 ? $v - 0x100000000 : $v) / 65536;
    }
}
