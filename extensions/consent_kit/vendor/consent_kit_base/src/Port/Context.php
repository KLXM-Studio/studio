<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/**
 * Request and installation: domains (main domain plus landing/extra domains with their own banner), addresses,
 * permissions, switches.
 */
interface Context
{
    /** Consent management switched on for this website (extension/addon active, feature on) */
    public function enabled(): bool;

    /** Key of the website (logs, status) */
    public function siteKey(): string;

    /** Domain id of the current request: 'main' or a host-specific id (e.g. 'landing:3') */
    public function domainId(): string;

    /** @return array<string, string> domain id => label, 'main' first */
    public function domains(): array;

    /** Host name of a domain id, without port and www (placeholder {{domain}}) */
    public function hostOf(string $domainId): string;

    /** @return list<string> own host names (never CSP sources of services) */
    public function ownHosts(): array;

    /** Public address of a route of the consent kit: '/consent/save', '/consent/js/', '/consent/style.css' */
    public function url(string $path): string;

    /** Public address of a file of the core (assets/js/consent.js …), with cache buster */
    public function asset(string $path): string;

    /** File path of a file of the core as the host publishes it (e.g. built/minified assets/css/consent.css) */
    public function assetPath(string $path): string;

    /** Absolute path of a writable folder for own presets (JSON) */
    public function presetsDir(): string;

    /** Current request is an admin/backend request */
    public function isAdmin(): bool;

    /** Current user may manage consent (admin, permission consent.manage / consent_kit[]) */
    public function canManage(): bool;
}
