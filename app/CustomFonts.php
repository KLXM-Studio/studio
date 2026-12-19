<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core;

/**
 * Eigene Schriften hochladen (z. B. eine lizenzierte Hausschrift): woff2, woff, ttf, otf – einzeln, mehrere oder als ZIP
 * (Webfont-Kit). Eine CSS-Datei ist freiwillig: ohne sie kommen Gewicht, Stil und Achse aus den Dateien (Core\FontFile),
 * mit ihr entscheiden ihre @font-face-Regeln. Jede Datei muss die Web-Prüfung bestehen (FontFile::inspect). font.css
 * schreibt immer diese Klasse (mehrere Formate je Schnitt in einer Regel, woff2 zuerst) – hochgeladenes CSS wird nur
 * gelesen, nie ausgeliefert.
 *
 * Ablage wie Katalog-Schriften unter public/assets/fonts/installed/{id}/ mit 'source' => 'custom': Fonts::ensure()/fonts:sync
 * ersetzen sie nie, eine Katalog-Installation mit derselben ID wird abgelehnt, entfernt wird sie nur einzeln (Fonts::remove).
 */
final class CustomFonts
{
    public const SOURCE = 'custom';
    public const MAX_FILE = 10 * 1024 * 1024;
    public const MAX_TOTAL = 40 * 1024 * 1024;
    private const MAX_FILES = 80;
    private const MAX_ZIP_ENTRIES = 500;
    private const LICENSE_NAME = '~^(licen[cs]e|ofl|lizenz|eula)~i';

    /**
     * Eigene Schrift hinzufügen (oder eine eigene Schrift gleichen Namens ersetzen).
     * @param array<string, string> $files [ursprünglicher Dateiname => Pfad] (Uploads, Kommandozeile)
     * @return array{ok: bool, message: string, warnings: list<string>, font?: array}
     */
    public static function add(array $files, string $family = '', string $category = 'sans-serif', string $license = '', string $by = ''): array
    {
        $fail = fn(string $msg, array $warnings = []): array => ['ok' => false, 'message' => $msg, 'warnings' => array_values($warnings)];

        // 1. Sammeln: Schriften, CSS, Lizenztexte (auch aus ZIP-Archiven)
        $items = [];
        foreach ($files as $name => $path) {
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($size < 1) continue;
            if ($size > self::MAX_TOTAL) return $fail(__('Die Auswahl ist zu groß (über {mb} MB).', ['mb' => self::MAX_TOTAL / 1048576]));
            if (strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)) === 'zip') {
                $zip = self::unzip($path);
                if ($zip === null) return $fail(__('Das ZIP-Archiv lässt sich nicht lesen oder ist zu groß (je Datei höchstens {file} MB, zusammen {total} MB).', ['file' => self::MAX_FILE / 1048576, 'total' => self::MAX_TOTAL / 1048576]));
                array_push($items, ...$zip);
                continue;
            }
            $items[] = [basename((string) $name), (string) file_get_contents($path)];
        }
        $fonts = [];
        $css = '';
        $licTexts = [];
        $ignored = [];
        $warnings = [];
        $total = 0;
        foreach ($items as [$name, $bin]) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $total += strlen($bin);
            if ($total > self::MAX_TOTAL) return $fail(__('Die Auswahl ist zu groß (über {mb} MB).', ['mb' => self::MAX_TOTAL / 1048576]));
            if ($ext === 'css') {
                $css .= $bin . "\n";
            } elseif (in_array($ext, ['txt', 'md'], true) || preg_match(self::LICENSE_NAME, $name)) {
                $licTexts[] = trim((string) mb_convert_encoding($bin, 'UTF-8', 'UTF-8, Windows-1252'));
            } elseif (isset(FontFile::PRIORITY[$ext])) {
                if (strlen($bin) > self::MAX_FILE) return $fail(__('{file} ist größer als {mb} MB.', ['file' => $name, 'mb' => self::MAX_FILE / 1048576]));
                $info = FontFile::inspect($bin, $name);
                if ($info === null) return $fail(__('{file} ist keine Schriftdatei (woff2, woff, ttf oder otf).', ['file' => $name]));
                if ($info['errors']) return $fail(__('{file} ist für das Web nicht geeignet: {reason}', ['file' => $name, 'reason' => implode(' ', $info['errors'])]));
                foreach ($info['warnings'] as $k => $msg) $warnings[$k] = $msg;
                $fonts[] = ['name' => $name, 'bin' => $bin, 'info' => $info];
            } elseif ($name !== '' && !in_array($ext, ['html', 'htm', 'json', 'scss', 'less', 'js', 'eot', 'svg'], true)) {
                $ignored[] = $name;
            }
        }
        if (!$fonts) return $fail(__('Keine Schriftdatei gefunden (woff2, woff, ttf oder otf – einzeln oder als ZIP).'));
        if (count($fonts) > self::MAX_FILES) return $fail(__('Zu viele Dateien – höchstens {n} Schriftdateien je Schrift.', ['n' => self::MAX_FILES]));
        if ($ignored) $warnings['ignored'] = __('Nicht übernommen: {files}', ['files' => implode(', ', array_slice($ignored, 0, 10))]);
        $warnings = array_values($warnings);

        // 2. Schnitte: CSS zuerst, sonst aus den Dateien
        $rules = self::parseCss($css);
        $family = Fonts::cleanFamily(trim($family) !== '' ? $family : (string) ($rules['family'] ?? $fonts[0]['info']['family']));
        if ($family === '') return $fail(__('Der Name der Schrift ist nicht lesbar – bitte einen Namen eingeben.'), $warnings);
        $id = self::idFor($family);
        if ($id === null) return $fail(__('Ungültige Schrift.'), $warnings);
        $existing = Fonts::manifest()['fonts'][$id] ?? null;
        if ($existing !== null && ($existing['source'] ?? '') !== self::SOURCE) {
            return $fail(__('„{id}“ ist bereits als Schrift aus dem Katalog installiert – bitte einen anderen Namen wählen.', ['id' => $id]), $warnings);
        }
        if (!isset(Fonts::CATEGORIES[$category])) $category = 'sans-serif';

        $faces = [];
        $used = [];
        foreach ($fonts as $f) {
            $info = $f['info'];
            $rule = $rules['files'][strtolower($f['name'])] ?? null;
            $style = $rule['style'] ?? $info['style'];
            $weight = $rule['weight'] ?? ($info['variable'] ? $info['min'] . ' ' . $info['max'] : (string) $info['weight']);
            $faces[$style . '|' . $weight][] = ['file' => self::fileName($f['name'], $info['format'], $used), 'format' => $info['format'], 'bytes' => strlen($f['bin']), 'bin' => $f['bin']];
        }
        ksort($faces);

        // 3. Schreiben: Dateien, LICENSE.txt, font.css – dann atomar austauschen (Fonts::store)
        $tmp = Fonts::dir('.tmp-' . $id . '-' . bin2hex(random_bytes(4)));
        @mkdir($tmp, 0775, true);
        $metaFiles = [];
        $pageBytes = 0;
        $weights = [];
        $styles = [];
        $range = null;
        $cssOut = '';
        foreach ($faces as $key => $list) {
            [$style, $weight] = explode('|', (string) $key, 2);
            usort($list, fn($a, $b) => FontFile::PRIORITY[$a['format']] <=> FontFile::PRIORITY[$b['format']]);
            $src = [];
            foreach ($list as $x) {
                file_put_contents("$tmp/{$x['file']}", $x['bin']);
                $metaFiles[] = ['file' => $x['file'], 'bytes' => $x['bytes'], 'format' => $x['format'], 'style' => $style, 'weight' => $weight];
                $src[] = 'url(' . $x['file'] . ') format("' . FontFile::FORMATS[$x['format']] . '")';
            }
            $pageBytes += $list[0]['bytes'];
            $styles[$style] = true;
            if (str_contains($weight, ' ')) {
                [$a, $b] = array_map('intval', explode(' ', $weight, 2));
                $range = $range === null ? [$a, $b] : [min($range[0], $a), max($range[1], $b)];
            } else {
                $weights[(int) $weight] = true;
            }
            $cssOut .= '@font-face{font-family:"' . $family . '";font-style:' . $style . ';font-weight:' . $weight . ';font-display:swap;src:' . implode(',', $src) . "}\n";
        }
        $copyright = '';
        foreach ($fonts as $f) if (($copyright = $f['info']['copyright']) !== '') break;
        $license = trim(str_replace("\r\n", "\n", $license));
        $licText = implode("\n\n", array_filter([$license, ...$licTexts]));
        $licName = $license !== '' ? mb_substr(strtok($license, "\n") ?: '', 0, 120) : __('Eigene Lizenz');
        file_put_contents("$tmp/LICENSE.txt", ($licText !== '' ? $licText : __('Eigene Schrift – Web-Lizenz bestätigt von {by} am {date}.', ['by' => $by !== '' ? $by : '–', 'date' => date('Y-m-d')]))
            . "\n" . ($licText === '' && $copyright !== '' ? "\n" . $copyright . "\n" : ''));
        file_put_contents("$tmp/font.css", "/* {$family} – eigene Schrift, siehe LICENSE.txt. Selbst gehostet (KLXM Studio, Core\\CustomFonts). */\n" . $cssOut);

        ksort($weights);
        $meta = ['id' => $id, 'family' => $family, 'category' => $category, 'license' => self::SOURCE, 'license_name' => $licName,
            'copyright' => $copyright, 'source' => self::SOURCE, 'version' => '',
            'variable' => $range !== null, 'axes' => $range !== null ? ['wght' => ['min' => (float) $range[0], 'max' => (float) $range[1], 'default' => 400.0]] : [],
            'weights' => array_keys($weights), 'styles' => array_values(array_intersect(['normal', 'italic'], array_keys($styles))),
            'subsets' => [], 'files' => $metaFiles, 'bytes' => array_sum(array_column($metaFiles, 'bytes')), 'page_bytes' => $pageBytes,
            'installed_at' => date('c'), 'by' => $by, 'preload' => !empty($existing['preload']), 'axis' => [], 'requested' => null];
        if (!Fonts::store($id, $tmp, $meta)) return $fail(__('Schrift konnte nicht gespeichert werden (Schreibrechte für public/assets/fonts/installed prüfen).'), $warnings);
        return ['ok' => true, 'message' => __('„{family}“ hinzugefügt ({faces}, {size}).', ['family' => $family,
            'faces' => count($faces) === 1 ? __('1 Schnitt') : __('{n} Schnitte', ['n' => count($faces)]), 'size' => Media::humanSize((int) $meta['bytes'])]),
            'warnings' => $warnings, 'font' => $meta];
    }

    /** Ist die installierte Schrift eine eigene? */
    public static function is(string $id): bool
    {
        return (Fonts::manifest()['fonts'][$id]['source'] ?? '') === self::SOURCE;
    }

    /** „Marke Sans“ → „marke-sans“ (null: nicht gültig) */
    public static function idFor(string $family): ?string
    {
        $id = substr(trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower(Fonts::cleanFamily($family))), '-'), 0, 64);
        $id = rtrim($id, '-');
        return Fonts::validId($id) ? $id : null;
    }

    /**
     * Hochgeladene Dateien aus $_FILES (einzeln oder name[]) → [Dateiname => temporärer Pfad]
     * @return array<string, string>
     */
    public static function fromUpload(mixed $f): array
    {
        if (!is_array($f) || !isset($f['name'])) return [];
        $names = (array) $f['name'];
        $tmps = (array) ($f['tmp_name'] ?? []);
        $errs = (array) ($f['error'] ?? []);
        $out = [];
        foreach ($names as $i => $n) {
            $tmp = (string) ($tmps[$i] ?? '');
            if ((int) ($errs[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) continue;
            $name = basename(str_replace('\\', '/', (string) $n));
            if ($name === '' || isset($out[$name])) $name = $i . '-' . $name;
            $out[$name] = $tmp;
        }
        return $out;
    }

    /**
     * Einträge eines ZIP-Archivs, die zählen (Schriften, CSS, Lizenztexte) – null: nicht lesbar oder zu groß.
     * Größen aus dem Verzeichnis werden vor dem Entpacken geprüft (keine ZIP-Bomben); __MACOSX und ._* fallen weg; nur Basisnamen.
     * @return list<array{string, string}>|null
     */
    private static function unzip(string $path): ?array
    {
        if (!class_exists(\ZipArchive::class)) return null;
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) return null;
        $out = [];
        $total = 0;
        for ($i = 0; $i < min($zip->numFiles, self::MAX_ZIP_ENTRIES); $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) continue;
            $full = (string) $st['name'];
            $name = basename(str_replace('\\', '/', $full));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (str_ends_with($full, '/') || str_starts_with($name, '.') || str_contains($full, '__MACOSX')
                || !(isset(FontFile::PRIORITY[$ext]) || in_array($ext, ['css', 'txt', 'md'], true) || preg_match(self::LICENSE_NAME, $name))) continue;
            $total += (int) $st['size'];
            if ((int) $st['size'] > self::MAX_FILE || $total > self::MAX_TOTAL) { $zip->close(); return null; }
            $bin = $zip->getFromIndex($i, self::MAX_FILE + 1);
            if ($bin === false || strlen($bin) > self::MAX_FILE) continue;
            $out[] = [$name, $bin];
        }
        $zip->close();
        return $out;
    }

    /**
     * @font-face-Regeln eines hochgeladenen CSS: Familie und [Dateiname => [weight, style]]
     * @return array{family?: string, files: array<string, array{weight: string, style: string}>}
     */
    public static function parseCss(string $css): array
    {
        $out = ['files' => []];
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('~@font-face\s*\{([^}]*)\}~i', $css, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $body]) {
            if (!isset($out['family']) && preg_match('~font-family\s*:\s*["\']?([^;"\']+)~i', $body, $m)) $out['family'] = trim($m[1]);
            $weight = '400';
            if (preg_match('~font-weight\s*:\s*([^;]+)~i', $body, $m)) {
                $w = strtolower(trim($m[1]));
                $weight = match (true) {
                    $w === 'normal' => '400',
                    $w === 'bold' => '700',
                    (bool) preg_match('~^([1-9]\d{0,2}|1000)\s+([1-9]\d{0,2}|1000)$~', $w, $r) => $r[1] . ' ' . $r[2],
                    (bool) preg_match('~^([1-9]\d{0,2}|1000)$~', $w) => $w,
                    default => '400',
                };
            }
            $style = preg_match('~font-style\s*:\s*(italic|oblique)~i', $body) ? 'italic' : 'normal';
            preg_match_all('~url\(\s*["\']?([^"\')]+)["\']?\s*\)~i', $body, $urls);
            foreach ($urls[1] as $u) $out['files'][strtolower(basename((string) preg_replace('~[?#].*$~', '', $u)))] = ['weight' => $weight, 'style' => $style];
        }
        return $out;
    }

    /** Sicherer, eindeutiger Dateiname: klein, Buchstaben, Ziffern, Bindestrich + Endung nach dem erkannten Format */
    private static function fileName(string $name, string $ext, array &$used): string
    {
        $base = substr(trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower(pathinfo($name, PATHINFO_FILENAME))), '-') ?: 'font', 0, 80);
        $file = "$base.$ext";
        for ($i = 2; isset($used[$file]); $i++) $file = "$base-$i.$ext";
        $used[$file] = true;
        return $file;
    }
}
