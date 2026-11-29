<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

/** Wissen über Einbettungen (Port EmbedRewriter) über Core\Embeds – Rich-Text von Studio kennt kein <oembed> */
final class Embeds implements \Klxm\ConsentKitBase\Port\EmbedRewriter
{
    public function watchUrl(string $url): ?string
    {
        $v = \Core\Embeds::parse($url);
        return $v ? (string) \Core\Embeds::watchUrl($v) : null;
    }

    public function rewrite(string $html): string
    {
        return $html;
    }
}
