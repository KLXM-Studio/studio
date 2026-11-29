<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/** Links of the website: legal pages and the page of the current request */
interface Links
{
    /**
     * Privacy policy or imprint in a language. $setting is the stored value of the consent settings (page reference
     * of the host, URL or empty – then the host may fall back to its own website settings).
     *
     * @param 'privacy'|'imprint' $which
     * @return array{0: ?string, 1: ?int} [URL, page id] – the page id marks the page itself (banner stays quiet there)
     */
    public function legal(string $which, string $setting, string $lang): array;

    /** Id of the page of the current request (null outside of pages) */
    public function currentPageId(): ?int;
}
