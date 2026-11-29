<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

/**
 * Languages of the host. The fixed texts of the banner and the admin are translated by the core
 * ({@see \Klxm\ConsentKitBase\I18n}, German source texts as keys); the host only says which languages exist.
 */
interface Texts
{
    /** @return list<string> language codes of the website (e.g. de, en, de-ch) */
    public function languages(): array;

    public function defaultLanguage(): string;

    /** Language of the current request (website) */
    public function currentLanguage(): string;

    /** Language of the admin user (backend texts, CLI) */
    public function adminLanguage(): string;

    /** Normalize a code to one of languages() or null */
    public function normalize(string $code): ?string;
}
