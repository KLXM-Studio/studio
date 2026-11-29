<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

/** Sichere Linkziele (Port HtmlSanitizer) über Core\Sanitizer */
final class Sanitizer implements \Klxm\ConsentKitBase\Port\HtmlSanitizer
{
    public function safeHref(string $href): string
    {
        return (string) \Core\Sanitizer::safeHref($href);
    }
}
