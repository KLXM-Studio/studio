<?php
// SPDX-License-Identifier: MIT
/*
 * Holt den gemeinsamen Kern klxm/consent_kit_base (https://github.com/KLXM/consent_kit_base, MIT) unverändert in diese
 * Erweiterung – wie kits/native/tools/ncss-update.php für NativeCSS. Der Kern liegt danach unter vendor/consent_kit_base/
 * (src, lang, presets, Lizenz) und seine Website-Dateien unter assets/ (js/consent.js, js/consent-ui.mjs, css/consent.css),
 * damit sie mit der Erweiterung veröffentlicht werden (extensions:publish, Core\Extension::asset).
 *
 *   php extensions/consent_kit/tools/base-update.php --from=/pfad/zu/consent_kit_base [--ref=main] [--dry-run]
 *
 * Danach: cd tools && pnpm run build, Selbsttest (php bin/console consent:selftest), committen.
 */
declare(strict_types=1);

$opt = getopt('', ['from:', 'ref::', 'dry-run']);
$from = rtrim((string) ($opt['from'] ?? ''), '/');
$ref = (string) ($opt['ref'] ?? 'HEAD');
$dry = isset($opt['dry-run']);
if ($from === '' || !is_dir($from . '/.git')) {
    fwrite(STDERR, "Aufruf: php extensions/consent_kit/tools/base-update.php --from=/pfad/zu/consent_kit_base [--ref=main] [--dry-run]\n");
    exit(1);
}
$ext = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/consent-kit-base-' . getmypid();
@mkdir($tmp, 0775, true);
$cmd = 'git -C ' . escapeshellarg($from) . ' archive --format=tar ' . escapeshellarg($ref) . ' | tar -x -C ' . escapeshellarg($tmp);
exec($cmd, $o, $rc);
if ($rc !== 0) {
    fwrite(STDERR, "git archive fehlgeschlagen ($ref)\n");
    exit(1);
}
$commit = trim((string) shell_exec('git -C ' . escapeshellarg($from) . ' rev-parse --short ' . escapeshellarg($ref)));
$date = trim((string) shell_exec('git -C ' . escapeshellarg($from) . ' log -1 --format=%cs ' . escapeshellarg($ref)));

// Ziel => Quelle (Ordner werden vollständig ersetzt)
// assets auch im Paketordner: der Kern liest sein Basis-CSS selbst (Design::css – assets/css/consent.css neben src/)
$dirs = ['vendor/consent_kit_base/src' => 'src', 'vendor/consent_kit_base/lang' => 'lang', 'vendor/consent_kit_base/presets' => 'presets', 'vendor/consent_kit_base/assets' => 'assets',
    // Open Cookie Database (Apache-2.0) für Scanner und Katalog – mitgeliefert, „laden“ aktualisiert sie je Website
    'vendor/consent_kit_base/data' => 'data'];
$files = [
    'vendor/consent_kit_base/LICENSE' => 'LICENSE',
    'vendor/consent_kit_base/THIRD-PARTY-NOTICES.md' => 'THIRD-PARTY-NOTICES.md',
    'assets/js/consent.js' => 'assets/js/consent.js',
    'assets/js/consent-ui.mjs' => 'assets/js/consent-ui.mjs',
    'assets/css/consent.css' => 'assets/css/consent.css',
    'assets/js/consent-scan.mjs' => 'assets/js/consent-scan.mjs',
];
$changed = 0;
$copy = static function (string $src, string $dst) use ($dry, &$changed): void {
    $new = (string) file_get_contents($src);
    if (is_file($dst) && file_get_contents($dst) === $new) return;
    echo ($dry ? '  würde ändern: ' : '  geändert: ') . $dst . "\n";
    $changed++;
    if (!$dry) {
        @mkdir(dirname($dst), 0775, true);
        file_put_contents($dst, $new);
    }
};
foreach ($dirs as $to => $src) {
    $target = $ext . '/' . $to;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp . '/' . $src, FilesystemIterator::SKIP_DOTS));
    $seen = [];
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($tmp . '/' . $src) + 1);
        $seen[$rel] = true;
        $copy($f->getPathname(), $target . '/' . $rel);
    }
    // im Kern entfernte Dateien auch hier entfernen
    if (is_dir($target)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS)) as $f) {
            $rel = substr($f->getPathname(), strlen($target) + 1);
            if (!isset($seen[$rel])) {
                echo ($dry ? '  würde entfernen: ' : '  entfernt: ') . $to . '/' . $rel . "\n";
                $changed++;
                if (!$dry) unlink($f->getPathname());
            }
        }
    }
}
foreach ($files as $to => $src) {
    if (is_file($tmp . '/' . $src)) $copy($tmp . '/' . $src, $ext . '/' . $to);
}
$version = "consent_kit_base $commit ($date) – https://github.com/KLXM/consent_kit_base\nÜbernommen mit extensions/consent_kit/tools/base-update.php am " . date('Y-m-d') . " @ $ref – unverändert.\n";
if (!$dry) file_put_contents($ext . '/vendor/consent_kit_base/VERSION.txt', $version);
exec('rm -rf ' . escapeshellarg($tmp));
echo ($dry ? 'Probelauf: ' : '') . "$changed Datei(en) " . ($dry ? 'würden geändert.' : 'geändert.') . " Stand: $commit ($date)\n";
echo $dry ? '' : "Jetzt: cd tools && pnpm run build, php bin/console consent:selftest\n";
