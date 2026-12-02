<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/**
 * Optional port (Ports::registerThumbnails): stills of YouTube/Vimeo videos through the own server, shown behind the
 * placeholder. Without it placeholders have no automatic preview image. The host provides storage, the public
 * address of the files, its endpoint (→ Http::thumbnail()) and HTTPS downloads.
 */
interface Thumbnails
{
    /** Writable, publicly served folder for the stills (absolute path, with trailing slash) */
    public function directory(): string;

    /** Public address of a file in that folder, e.g. /assets/addons/consent_kit/thumbs/youtube-abc.jpg */
    public function fileUrl(string $name): string;

    /** Address of the host's endpoint that calls Http::thumbnail() with the query parameters v and s */
    public function endpointUrl(string $video, string $signature): string;

    /** Secret of the installation for signing endpoint addresses (stays the same across requests) */
    public function secret(): string;

    /** HTTPS GET with a short time limit (5 s); body or null on any error */
    public function download(string $url): ?string;
}
