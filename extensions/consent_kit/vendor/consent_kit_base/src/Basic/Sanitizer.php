<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Basic;

use Klxm\ConsentKitBase\Port\HtmlSanitizer;

/** Default link check for hosts without an own sanitizer: http(s), mailto, tel, relative and anchors */
final class Sanitizer implements HtmlSanitizer
{
    public function safeHref(string $href): string
    {
        $h = trim($href);
        if ('' === $h || preg_match('~[\x00-\x1F\x7F]~', $h)) {
            return '';
        }
        if (preg_match('~^([a-z][a-z0-9+.-]*):~i', $h, $m)) {
            return in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true) ? $h : '';
        }

        return str_starts_with($h, '//') ? 'https:' . $h : $h;
    }
}
