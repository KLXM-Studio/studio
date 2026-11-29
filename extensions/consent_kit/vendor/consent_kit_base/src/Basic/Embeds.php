<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Basic;

use Klxm\ConsentKitBase\Port\EmbedRewriter;

/**
 * Default knowledge about video embeds: YouTube and Vimeo addresses (player → watch page) and <oembed url="…"> of rich
 * text editors (CKEditor, TipTap) → privacy-friendly iframe (youtube-nocookie.com, player.vimeo.com with dnt=1).
 */
final class Embeds implements EmbedRewriter
{
    /** @return array{0: 'youtube'|'vimeo', 1: string}|null provider and video id */
    public static function parse(string $url): ?array
    {
        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
            return ['youtube', $m[1]];
        }
        if (preg_match('~^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{6,12})~', $url, $m)) {
            return ['vimeo', $m[1]];
        }

        return null;
    }

    public function watchUrl(string $url): ?string
    {
        $v = self::parse($url);
        if (null === $v) {
            return null;
        }

        return 'youtube' === $v[0] ? 'https://www.youtube.com/watch?v=' . $v[1] : 'https://vimeo.com/' . $v[1];
    }

    public function rewrite(string $html): string
    {
        if (!str_contains($html, '<oembed')) {
            return $html;
        }

        return (string) preg_replace_callback('~<oembed\b[^>]*\burl\s*=\s*(["\'])(.*?)\1[^>]*>(?:\s*</oembed>)?~is', static function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
            $v = self::parse($url);
            if (null === $v) {
                return $m[0];
            }
            $src = 'youtube' === $v[0] ? 'https://www.youtube-nocookie.com/embed/' . $v[1] : 'https://player.vimeo.com/video/' . $v[1] . '?dnt=1';

            return '<iframe src="' . htmlspecialchars($src, ENT_QUOTES) . '" title="' . ('youtube' === $v[0] ? 'YouTube' : 'Vimeo')
                . '" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen loading="lazy"></iframe>';
        }, $html);
    }
}
