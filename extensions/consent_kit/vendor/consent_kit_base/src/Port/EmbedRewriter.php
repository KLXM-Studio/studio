<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/** Knowledge of the host about embeds (video providers, oEmbed) */
interface EmbedRewriter
{
    /** Address of the content for people (YouTube/Vimeo: page of the video instead of the player) or null */
    public function watchUrl(string $url): ?string;

    /**
     * Turn embeds in HTML (e.g. <oembed url="…"> of rich text, bare iframes) into the markup of the host – the core
     * then wraps known providers in <consent-embed>. Return the HTML unchanged if there is nothing to do.
     */
    public function rewrite(string $html): string;
}
