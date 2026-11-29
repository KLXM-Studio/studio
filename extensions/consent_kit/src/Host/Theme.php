<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent\Host;

use Core\Design;

/**
 * Design-Werte der Website (Port Theme): Farb-Tokens als Hex (mit „name@dark“, wenn das Kit einen Dunkelmodus hat) und
 * Zahlen. Auf Seiten mit eigenem Stil (Core\DesignAreas) die Werte des Bereichs – Design::values().
 */
final class Theme implements \Klxm\ConsentKitBase\Port\Theme
{
    public function available(): bool
    {
        return Design::enabled();
    }

    public function values(): array
    {
        $tokens = Design::tokens();
        $values = Design::values();
        $dark = !empty(Design::def()['dark']);
        $out = [];
        foreach ($tokens as $n => $t) {
            $type = $t['type'] ?? 'color';
            $v = $values[$n] ?? null;
            if ($type === 'color' && is_string($v)) {
                $out[$n] = $v;
                if ($dark && is_string($values[$n . '@dark'] ?? null)) $out[$n . '@dark'] = $values[$n . '@dark'];
            } elseif ($type === 'range' && is_numeric($v)) {
                $out[$n] = $v + 0;
            }
        }
        return $out;
    }

    public function darkScope(): string
    {
        $d = (array) (Design::def()['dark'] ?? []);
        return (string) ($d['scope'] ?? '');
    }

    public function version(): string
    {
        return substr(sha1(app()->theme->name . json_encode($this->values())), 0, 10);
    }
}
