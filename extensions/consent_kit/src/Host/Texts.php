<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

use Core\I18n;
use Core\Lang;

/** Sprachen der Website und der Verwaltung (Port Texts) – die festen Texte übersetzt der Kern selbst */
final class Texts implements \Klxm\ConsentKitBase\Port\Texts
{
    public function languages(): array
    {
        $all = array_keys((array) Lang::all());
        return $all ?: [Lang::default()];
    }

    public function defaultLanguage(): string
    {
        return Lang::default();
    }

    public function currentLanguage(): string
    {
        return Lang::norm(Lang::current()) ?: Lang::default();
    }

    public function adminLanguage(): string
    {
        return I18n::locale();
    }

    public function normalize(string $code): ?string
    {
        $n = Lang::norm($code);
        return $n !== '' && in_array($n, $this->languages(), true) ? $n : null;
    }
}
