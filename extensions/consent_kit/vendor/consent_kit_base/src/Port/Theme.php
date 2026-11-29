<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/**
 * Design tokens of the website (Studio: Core\Design, REDAXO 6: fluid design of the kit) – the banner takes its
 * colours and fonts from there unless overridden. Without a design system: available() false.
 */
interface Theme
{
    /** The website has design tokens (otherwise the banner uses its own defaults) */
    public function available(): bool;

    /**
     * Design tokens of the website by their names: colours as hex (optionally „name@dark“), numbers such as radius.
     * The core picks what it knows (background/bg, text/ink, muted, line/border, accent/primary, on_accent, radius).
     *
     * @return array<string, string|float|int>
     */
    public function values(): array;

    /** CSS selector of the dark scheme when it is set by the site (e.g. ':root[data-theme="dark"]'), '' = media query only */
    public function darkScope(): string;

    /** Changes when the design changes (cache buster of /consent/style.css) */
    public function version(): string;
}
