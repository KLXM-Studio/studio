<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

use Core\Lang;
use Core\Pages;

/**
 * Rechtliche Seiten und Seite der Anfrage (Port Links). Leere Einstellung → Seite aus den Website-Angaben
 * (privacy_page/datenschutz_seite, imprint_page/impressum_seite); Seiten-Verweise in der Sprache der Anfrage.
 */
final class Links implements \Klxm\ConsentKitBase\Port\Links
{
    public function legal(string $which, string $setting, string $lang): array
    {
        $v = trim($setting);
        if ($v === '') {
            $keys = $which === 'privacy' ? ['privacy_page', 'datenschutz_seite'] : ['imprint_page', 'impressum_seite'];
            foreach ($keys as $k) if ((int) setting($k)) { $v = 'page:' . (int) setting($k); break; }
        }
        if ($v === '') return [null, null];
        if (preg_match('~^page:(\d+)$~', $v, $m) && ($p = Pages::find((int) $m[1]))) {
            if (Lang::multi()) $p = Pages::translations($p)[Lang::norm($lang) ?: Lang::current()] ?? $p;
            return [Pages::url($p), (int) $p['id']];
        }
        if (\Core\Links::isRef($v)) {
            $page = preg_match('~^page:(\d+)~', $v, $m) ? (int) $m[1] : null;
            return [\Core\Links::href($v), $page];
        }
        $safe = (string) \Core\Sanitizer::safeHref($v);
        return [$safe !== '' ? $safe : null, null];
    }

    public function currentPageId(): ?int
    {
        $p = app()->currentPage ?? null;
        return is_array($p) && !empty($p['id']) ? (int) $p['id'] : null;
    }
}
