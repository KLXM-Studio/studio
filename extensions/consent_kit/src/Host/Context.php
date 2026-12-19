<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

use Core\Extensions;
use Core\Features;
use Core\Landings;

/**
 * Anfrage und Installation (Port Context): Domains = Hauptdomain der Website ('main') und Landingpages mit eigener Domain
 * ('landing:{id}', Core\Landings) – je Domain eigener Hinweis und eigene Stände.
 */
final class Context implements \Klxm\ConsentKitBase\Port\Context
{
    public function enabled(): bool
    {
        return Extensions::isActive('consent_kit') && Features::on('consent', false);
    }

    public function siteKey(): string
    {
        return site()->key;
    }

    public function domainId(): string
    {
        $l = Landings::current();
        return $l ? 'landing:' . $l->id : 'main';
    }

    public function domains(): array
    {
        $out = ['main' => __('Hauptdomain') . ' (' . (parse_url(Landings::mainOrigin(), PHP_URL_HOST) ?: site()->key) . ')'];
        if (Landings::enabled()) {
            foreach (Landings::all() as $l) {
                if ($l->active && $l->hosts) $out['landing:' . $l->id] = $l->label . ' (' . $l->hosts[0] . ')';
            }
        }
        return $out;
    }

    public function hostOf(string $domainId): string
    {
        if (str_starts_with($domainId, 'landing:') && ($l = Landings::find((int) substr($domainId, 8))) && $l->hosts) {
            return (string) preg_replace('~:\d+$~', '', $l->hosts[0]);
        }
        $h = parse_url(Landings::mainOrigin(), PHP_URL_HOST) ?: (app()->request?->host() ?? '');
        return (string) preg_replace(['~:\d+$~', '~^www\.~'], '', (string) $h);
    }

    public function ownHosts(): array
    {
        return array_values(array_unique(array_map(fn($h) => strtolower((string) preg_replace('~:\d+$~', '', $h)), array_merge(site()->hosts(), site()->landingHosts()))));
    }

    public function url(string $path): string
    {
        return url($path);
    }

    public function asset(string $path): string
    {
        $x = Extensions::active()['consent_kit'] ?? null;
        return $x ? $x->asset($path) : \Core\PublicPaths::url('ext', 'consent_kit', $path);
    }

    /** Gebaute (minifizierte) Datei der Erweiterung: public/assets/ext/consent_kit/{path}, sonst die Quelle unter assets/ */
    public function assetPath(string $path): string
    {
        $built = \Core\PublicPaths::dir('ext', 'consent_kit') . '/' . ltrim($path, '/');
        return is_file($built) ? $built : dirname(__DIR__, 2) . '/assets/' . ltrim($path, '/');
    }

    public function presetsDir(): string
    {
        return site()->storage('consent/presets');
    }

    public function isAdmin(): bool
    {
        return (bool) app()->request?->isAdminPath();
    }

    public function canManage(): bool
    {
        return can('consent.manage');
    }

    /** Code der Dienste ändern (HTML, JavaScript, CSP, Ereignisse, Varianten, eigene Vorlagen): Recht consent.code, Konsole immer */
    public function canEditCode(): bool
    {
        return PHP_SAPI === 'cli' || can('consent.code');
    }
}
