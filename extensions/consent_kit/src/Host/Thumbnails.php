<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

/**
 * Standbilder von YouTube/Vimeo hinter Platzhaltern (Port Thumbnails, Einstellung video_poster). Abruf über den zentralen
 * Proxy von Studio (Core\Proxy::http – nur registrierte Anbieter-Hosts, https, Größengrenze), abgelegt im Medienordner der
 * Website; der Endpunkt /consent/thumb nimmt nur signierte Adressen an.
 */
final class Thumbnails implements \Klxm\ConsentKitBase\Port\Thumbnails
{
    public function directory(): string
    {
        return site()->mediaDir('embeds/consent') . '/';
    }

    public function fileUrl(string $name): string
    {
        return site()->mediaUrl('embeds/consent/' . rawurlencode($name));
    }

    public function endpointUrl(string $video, string $signature): string
    {
        return base_path() . '/consent/thumb?v=' . rawurlencode($video) . '&s=' . rawurlencode($signature);
    }

    public function secret(): string
    {
        return hash_hmac('sha256', 'consent-thumbnails', app()->key());
    }

    public function download(string $url): ?string
    {
        $res = \Core\Proxy::http($url);
        return $res && $res['status'] === 200 ? $res['body'] : null;
    }
}
