<?php
// SPDX-License-Identifier: MIT
// Ported from FriendsOfREDAXO/consent_kit lib/Thumbnail.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Stills for YouTube and Vimeo placeholders through the own server (proxy). The visitor's browser never asks YouTube
 * or Vimeo: the server fetches the still once, checks that it is an image and stores it in the host's folder; from then
 * on the file is served directly. Until then the placeholder points to the host's endpoint, which only accepts signed
 * requests – strangers cannot make the server load arbitrary images.
 */
final class Thumbnail
{
    private const MAX_BYTES = 2_000_000;
    /** After a failure (e.g. video deleted) try again after a day */
    private const RETRY_AFTER = 86400;

    /** Address of the still for the markup of an embed (src of the first iframe), null = no known video or no port */
    public static function forHtml(string $html): ?string
    {
        if (!Ports::hasThumbnails() || 1 !== preg_match('~<iframe\b[^>]*\ssrc\s*=\s*(["\'])(.*?)\1~is', $html, $m)) {
            return null;
        }
        $video = self::parse(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return null !== $video ? self::url($video[0], $video[1]) : null;
    }

    /** @return array{0: 'youtube'|'vimeo', 1: string}|null */
    public static function parse(string $url): ?array
    {
        if (1 === preg_match('~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^#]*&)*v=|embed/|shorts/|live/|v/)|youtu\.be/)([\w-]{11})(?![\w-])~i', $url, $m)) {
            return ['youtube', $m[1]];
        }
        if (1 === preg_match('~vimeo\.com/(?:video/)?(\d{5,12})(?!\d)~i', $url, $m)) {
            return ['vimeo', $m[1]];
        }

        return null;
    }

    /** Address of the still: the stored file, otherwise the signed endpoint; null after a recent failure */
    public static function url(string $service, string $id): ?string
    {
        if (!Ports::hasThumbnails() || !self::valid($service, $id)) {
            return null;
        }
        $file = self::file($service, $id);
        if (is_file($file)) {
            return Ports::thumbnails()->fileUrl(basename($file)) . '?v=' . filemtime($file);
        }
        if (self::failedRecently($file)) {
            return null;
        }
        $key = $service . ':' . $id;

        return Ports::thumbnails()->endpointUrl($key, self::sign($key));
    }

    public static function verify(string $key, string $signature): bool
    {
        return Ports::hasThumbnails() && hash_equals(self::sign($key), $signature);
    }

    /** Fetch the still (if not there yet); path of the file or null */
    public static function fetch(string $service, string $id): ?string
    {
        if (!Ports::hasThumbnails() || !self::valid($service, $id)) {
            return null;
        }
        $file = self::file($service, $id);
        if (is_file($file)) {
            return $file;
        }
        if (self::failedRecently($file)) {
            return null;
        }
        $port = Ports::thumbnails();
        $data = null;
        if ('youtube' === $service) {
            foreach (['maxresdefault', 'sddefault', 'hqdefault'] as $size) {
                $data = self::image($port->download('https://i.ytimg.com/vi/' . $id . '/' . $size . '.jpg'));
                // maxres is missing for older videos; YouTube then sends a grey 120×90 image
                if (null !== $data && (getimagesizefromstring($data)[0] ?? 0) > 200) {
                    break;
                }
                $data = null;
            }
        } else {
            $json = $port->download('https://vimeo.com/api/oembed.json?width=1280&url=' . rawurlencode('https://vimeo.com/' . $id));
            $thumb = null !== $json ? (string) (json_decode($json, true)['thumbnail_url'] ?? '') : '';
            if (1 === preg_match('~^https://i\.vimeocdn\.com/~', $thumb)) {
                $data = self::image($port->download($thumb));
            }
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0o775, true);
        }
        if (null === $data) {
            @touch($file . '.fail');

            return null;
        }
        file_put_contents($file, $data);
        @unlink($file . '.fail');

        return $file;
    }

    /** Delete all stored stills (e.g. from the host's maintenance) */
    public static function clear(): void
    {
        if (Ports::hasThumbnails()) {
            foreach (glob(Ports::thumbnails()->directory() . '{youtube,vimeo}-*', GLOB_BRACE) ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    private static function valid(string $service, string $id): bool
    {
        return ('youtube' === $service && 1 === preg_match('~^[\w-]{11}$~', $id))
            || ('vimeo' === $service && 1 === preg_match('~^\d{5,12}$~', $id));
    }

    private static function file(string $service, string $id): string
    {
        return Ports::thumbnails()->directory() . $service . '-' . $id . '.jpg';
    }

    private static function failedRecently(string $file): bool
    {
        return is_file($file . '.fail') && time() - (int) filemtime($file . '.fail') < self::RETRY_AFTER;
    }

    private static function sign(string $key): string
    {
        return substr(hash_hmac('sha256', $key, Ports::thumbnails()->secret()), 0, 16);
    }

    /** Only JPEG, WebP or PNG up to 2 MB */
    private static function image(?string $body): ?string
    {
        if (null === $body || '' === $body || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($body);

        return false !== $info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_PNG], true) ? $body : null;
    }
}
