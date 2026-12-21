<?php
declare(strict_types=1);

namespace Core\Data;

use Core\Format;

/**
 * Einheit und Nachkommastellen für Felder vom Typ „Zahl“ – der Wert bleibt eine Zahl (Sortieren, Filtern „ab/bis“, Rechnen,
 * schema.org-Preis), nur die Ausgabe trägt die Einheit: „10,00 €“ (de) bzw. „€10.00“ (en), „2,5 kg“, „120 m²“.
 *
 * Feld-Eigenschaften (Tables::validate): unit (bis 12 Zeichen; Währungen € $ £ CHF bzw. EUR USD GBP CHF werden nach Sprache gesetzt),
 * unit_pos (after | before, nur ohne Währung), decimals (null = automatisch, höchstens 2 ohne Nullen am Ende; 0–4 = fest).
 * Ohne Einheit und ohne feste Stellen bleibt die Ausgabe wie bisher (Format::decimal).
 */
final class Units
{
    /** Vorschläge in der Verwaltung (datalist) – frei ergänzbar */
    public const SUGGEST = ['€', '$', '£', 'CHF', 'kg', 'g', 't', 'l', 'ml', 'm', 'cm', 'mm', 'km', 'm²', 'm³', 'Stück', '%', 'h', 'min', 'Tage'];
    /** Währungen: Symbol bzw. Kürzel → ISO-Code für Format::currency */
    private const CURRENCY = ['€' => 'EUR', 'EUR' => 'EUR', '$' => 'USD', 'USD' => 'USD', '£' => 'GBP', 'GBP' => 'GBP', 'CHF' => 'CHF'];
    private const MAX_DECIMALS = 4;

    /** Eigenschaften eines Zahlfelds aus der Eingabe des Tabellen-Designers (nur gesetzte Werte) */
    public static function validate(array $f): array
    {
        $out = [];
        $unit = trim(strip_tags((string) ($f['unit'] ?? '')));
        $unit = mb_substr((string) preg_replace('~[\x00-\x1F<>"]~u', '', $unit), 0, 12);
        if ($unit !== '') {
            $out['unit'] = $unit;
            if (($f['unit_pos'] ?? '') === 'before' && !self::currency($unit)) $out['unit_pos'] = 'before';
        }
        $dec = $f['decimals'] ?? '';
        if ($dec !== '' && is_numeric($dec)) $out['decimals'] = max(0, min(self::MAX_DECIMALS, (int) $dec));
        return $out;
    }

    /** ISO-Code, wenn die Einheit eine Währung ist, sonst null */
    public static function currency(string $unit): ?string
    {
        return self::CURRENCY[$unit] ?? self::CURRENCY[strtoupper($unit)] ?? null;
    }

    /** Zahl mit Einheit als Text (ohne HTML) – $fmt: Sprache der Ausgabe (Standard: aktuelle) */
    public static function format(array $f, mixed $v, ?Format $fmt = null): string
    {
        if ($v === null || $v === '' || !is_numeric($v)) return is_scalar($v) ? (string) $v : '';
        $fmt ??= fmt();
        $unit = (string) ($f['unit'] ?? '');
        $dec = isset($f['decimals']) && $f['decimals'] !== '' ? (int) $f['decimals'] : null;
        if ($unit !== '' && ($code = self::currency($unit)) !== null) return $fmt->currency($v, $code, $dec);
        $n = $dec === null ? $fmt->decimal($v) : $fmt->number($v, $dec);
        if ($unit === '') return $n;
        return ($f['unit_pos'] ?? 'after') === 'before' ? $unit . "\u{00A0}" . $n : $n . "\u{00A0}" . $unit;
    }

    /** Einheit für die Eingabe (neben dem Feld) – Währungen als Symbol */
    public static function label(array $f): string
    {
        $unit = (string) ($f['unit'] ?? '');
        $code = $unit !== '' ? self::currency($unit) : null;
        return $code !== null ? (['EUR' => '€', 'USD' => '$', 'GBP' => '£'][$code] ?? $code) : $unit;
    }

    /** Selbsttest (data:selftest) */
    public static function selftest(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails);
        $de = Format::for('de');
        $en = Format::for('en');
        $eq('ohne Einheit wie bisher', self::format([], 2.5, $de), '2,5');
        $eq('Euro, ganze Zahl automatisch', self::format(['unit' => '€'], 10, $de), '10 €');
        $eq('Euro, zwei Stellen', self::format(['unit' => '€', 'decimals' => 2], 10, $de), '10,00 €');
        $eq('Euro englisch', self::format(['unit' => 'EUR', 'decimals' => 2], 1234.5, $en), '€1,234.50');
        $eq('Kilogramm', self::format(['unit' => 'kg'], 2.5, $de), "2,5\u{00A0}kg");
        $eq('Einheit davor', self::format(['unit' => 'ca.', 'unit_pos' => 'before', 'decimals' => 0], 3.4, $de), "ca.\u{00A0}3");
        $eq('leerer Wert', self::format(['unit' => '€'], null, $de), '');
        $eq('Bereinigen: Zeichen, Länge, Stellen', self::validate(['unit' => '<b>Quadratmeter-Fläche</b>', 'decimals' => '9', 'unit_pos' => 'before']),
            ['unit' => 'Quadratmeter', 'unit_pos' => 'before', 'decimals' => 4]);
        $eq('Währung immer nach Sprache', self::validate(['unit' => '€', 'unit_pos' => 'before']), ['unit' => '€']);
        $eq('ohne Angaben nichts', self::validate(['unit' => ' ', 'decimals' => '']), []);
        $eq('Einheit im Formular', self::label(['unit' => 'EUR']), '€');
        return ['ok' => $ok, 'fails' => $fails];
    }
}
