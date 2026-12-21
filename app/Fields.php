<?php
declare(strict_types=1);

namespace Core;

/**
 * Schema-basierte Felder – gemeinsame Grundlage für
 *  - zentrale Einstellungen des Themes, Grundeinstellungen (System),
 *  - Block-Daten (Editor.js-Tools werden aus demselben Schema generiert),
 *  - öffentliche Formulare des Themes.
 *
 * Feld: ['name','label','type','required','help','default','options','fields','width','max','placeholder']
 * Rich-Text mit 'from_text' => true: Das Feld war früher textarea – Werte ohne HTML (is_plain_text()) zeigt der Editor als
 * Absätze (text_to_rich()), die Ausgabe des Kits entscheidet selbst (alter Klartext wie bisher, sonst rich()).
 * Typen: text textarea richtext inline email tel url link number bool select date time
 *        page pages (mehrere Seiten, Core\PagePicker) media file repeater secret heading icon (Symbolauswahl, Wert = Symbolname, Ausgabe: icon($wert))
 *        hotspots (Markierungen eines Bildes, Core\Hotspots – 'image_field' = Bildfeld desselben Formulars) hidden (verstecktes Feld)
 * Überschrift mit 'collapse' => true|'open': aufklappbarer Abschnitt bis zur nächsten Überschrift (geöffnet bei Fehlern darin
 * und bei leeren Pflichtfeldern); 'summary' = Kurztext im Kopf, 'count' => true = „3 von 7 ausgefüllt“ im Kopf,
 * 'variants' => [...] = ganzer Abschnitt nur bei diesen Varianten des Blocks.
 * Einstellungsseiten (renderGroups): Überschrift mit 'lead' (ein Satz zu Geltung/Rückfall), 'scope' => 'site'|'network',
 * 'summary' (Kurztext im eingeklappten Kopf); Feld mit 'danger' (Warnhinweis), 'effective' (wirksamer Wert), 'keep' (einmal
 * gesetzt, nicht leer speicherbar – prüft der Aufrufer, z. B. Core\SiteSettings), 'show_if' (nur sichtbar, wenn …).
 */
final class Fields
{
    public const TYPES = ['text', 'textarea', 'richtext', 'inline', 'email', 'tel', 'url', 'link', 'number',
        'bool', 'select', 'multiselect', 'iban', 'datatable', 'datafield', 'datafields', 'listtemplate', 'date', 'datetime', 'time', 'recurrence', 'color', 'icon', 'geo', 'page', 'pages', 'entrypick', 'media', 'file', 'collection', 'mediatext', 'blocks', 'repeater', 'group', 'hotspots', 'hidden', 'secret', 'heading'];

    /** Standardwerte eines Schemas als flaches Array */
    public static function defaults(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'heading') {
                continue;
            }
            $out[$f['name']] = $f['default'] ?? self::emptyValue($f);
        }
        return $out;
    }

    public static function emptyValue(array $f): mixed
    {
        return match ($f['type'] ?? 'text') {
            'bool' => false,
            'repeater', 'group', 'multiselect', 'datafields', 'blocks', 'entrypick' => [],
            'hotspots' => Hotspots::empty(),
            'pages' => ($f['store'] ?? 'ids') === 'paths' ? '' : [],
            'number', 'media', 'file', 'page', 'collection' => null,
            default => '',
        };
    }

    /**
     * Bereinigt & validiert Eingaben.
     * @return array{0: array, 1: array<string,string>} [Werte, Fehler je Pfad]
     */
    public static function sanitize(array $fields, array $input, array $current = [], string $path = ''): array
    {
        $values = [];
        $errors = [];

        foreach ($fields as $f) {
            $type = $f['type'] ?? 'text';
            if ($type === 'heading') {
                continue;
            }
            $name = $f['name'];
            $p = $path === '' ? $name : "$path.$name";
            // Fehlende Felder (z. B. nach einem Update neu hinzugekommen) erhalten ihren Standardwert
            $raw = array_key_exists($name, $input) ? $input[$name] : ($f['default'] ?? null);
            $label = $f['label'] ?? $name;

            if ($type === 'repeater') {
                $items = [];
                foreach (array_values(is_array($raw) ? $raw : []) as $i => $item) {
                    if (!is_array($item) || self::isBlankItem(array_diff_key($item, array_flip((array) ($f['blank_ignore'] ?? []))))) {
                        continue;
                    }
                    [$v, $e] = self::sanitize($f['fields'] ?? [], $item, [], "$p." . count($items));
                    $items[] = $v;
                    $errors += $e;
                }
                if (!empty($f['max_items'])) {
                    $items = array_slice($items, 0, (int) $f['max_items']);
                }
                if (!empty($f['required']) && !$items) {
                    $errors[$p] = self::msg('Bitte mindestens einen Eintrag für „{label}“ anlegen.', ['label' => $label]);
                }
                $values[$name] = $items;
                continue;
            }

            if ($type === 'blocks') {
                // Inhaltsblöcke (Datentabellen, Core\Data\EntryBlocks): Blöcke des Kits wie auf Seiten
                $values[$name] = \Core\Data\EntryBlocks::sanitize($f, $raw);
                if (!empty($f['required']) && !$values[$name]) {
                    $errors[$p] = self::msg('Bitte mindestens einen Block für „{label}“ anlegen.', ['label' => $label]);
                }
                continue;
            }

            if ($type === Hotspots::TYPE) {
                // Interaktives Bild: Formularzeilen des Marker-Editors oder das Format {v, items} (API, Grafik-Editor) → Format Version 1
                $values[$name] = Hotspots::fromForm($raw);
                if (!empty($f['required']) && !$values[$name]['items']) {
                    $errors[$p] = self::msg('Bitte mindestens eine Markierung für „{label}“ setzen.', ['label' => $label]);
                }
                continue;
            }

            if ($type === 'mediatext') {
                // Medien + Text: Abschnitte aus formatiertem Text (ohne Medien) und Bildern/Videos mit Anordnung
                $values[$name] = self::mediaTextSections($raw, !empty($f['sections']));
                if (!empty($f['required']) && !$values[$name]) {
                    $errors[$p] = self::msg('Bitte „{label}“ ausfüllen.', ['label' => $label]);
                }
                continue;
            }

            if ($type === 'group') {
                // Wiederholbare Gruppe (Datentabellen): leere Zeilen fallen weg; Fehler je Zeile unter „feld.position.unterfeld“
                // (Position wie gesendet, damit sie zur angezeigten Zeile passt), Anzahl unter „feld“
                $items = [];
                $itemLabel = $f['item_label'] ?? 'Eintrag';
                $list = is_array($raw) ? array_values($raw) : (is_scalar($raw) && trim((string) $raw) !== '' ? [[($f['fields'][0]['name'] ?? 'wert') => (string) $raw]] : []);
                foreach ($list as $i => $item) {
                    if (!is_array($item)) continue;
                    $item = array_intersect_key($item, array_flip(array_column($f['fields'] ?? [], 'name')));
                    if (self::isBlankItem($item)) continue;
                    [$v, $e] = self::sanitize($f['fields'] ?? [], $item, [], "$p.$i");
                    $items[] = $v;
                    foreach ($e as $k => $m) $errors[$k] = $itemLabel . ' ' . ($i + 1) . ': ' . $m;
                }
                $n = count($items);
                $min = (int) ($f['min'] ?? (!empty($f['required']) ? 1 : 0));
                $max = (int) ($f['max'] ?? 10);
                if ($n < max($min, !empty($f['required']) ? 1 : 0)) {
                    $errors[$p] = $n === 0 ? self::msg('Bitte „{label}“ ausfüllen.', ['label' => $label])
                        : self::msg('„{label}“: Bitte mindestens {min} angeben.', ['label' => $label, 'min' => $min]);
                } elseif ($max > 0 && $n > $max) {
                    $errors[$p] = self::msg('„{label}“: Höchstens {max} Einträge möglich.', ['label' => $label, 'max' => $max]);
                }
                $values[$name] = $items;
                continue;
            }

            if ($type === 'secret') {
                $raw = is_scalar($raw) ? (string) $raw : '';
                $values[$name] = $raw === '' ? ($current[$name] ?? '') : $raw;
                continue;
            }

            [$val, $err] = self::clean($f, $raw);
            $empty = $val === '' || $val === null || $val === [] || $val === false && $type !== 'bool';
            if ($err === null && !empty($f['required']) && ($empty || ($type === 'bool' && !$val))) {
                $err = $type === 'bool' ? self::msg('Bitte bestätigen: {label}.', ['label' => $label]) : self::msg('Bitte „{label}“ ausfüllen.', ['label' => $label]);
            }
            // Länge nur bei geänderten Werten prüfen: ein schon gespeicherter, zu langer Text (z. B. vor einer neuen Grenze im Kit)
            // soll das Speichern anderer Felder nicht blockieren – die Zeichenanzeige am Feld weist trotzdem darauf hin
            $unchanged = array_key_exists($name, $current) && is_string($current[$name]) && $current[$name] === $val;
            if ($err === null && !$unchanged && !empty($f['max']) && is_string($val) && mb_strlen(strip_tags($val)) > (int) $f['max']) {
                $err = self::msg('„{label}“ ist zu lang (max. {max} Zeichen).', ['label' => $label, 'max' => $f['max']]);
            }
            if ($err !== null) {
                $errors[$p] = $err;
            }
            $values[$name] = $val;
        }
        return [$values, $errors];
    }

    private static function isBlankItem(array $item): bool
    {
        foreach ($item as $k => $v) {
            if ($k === '_open') continue;
            if (is_array($v) ? $v : (trim((string) $v) !== '' && $v !== '0')) {
                return false;
            }
        }
        return true;
    }

    /** true = Meldungen für Besucher (Website-Formulare, Sprache der Seite), sonst Sprache der Verwaltung */
    public static bool $site = false;

    public static function msg(string $text, array $params = []): string
    {
        return self::$site ? lt($text, $params) : __($text, $params);
    }

    // ---------------------------------------------------------------- Mehrsprachigkeit

    /** Wird das Feld je Sprache gepflegt? 'translate' => true|false überschreibt; Standard: Textfelder ja, alles andere nein. */
    public static function translatable(array $f): bool
    {
        if (array_key_exists('translate', $f)) return (bool) $f['translate'];
        return in_array($f['type'] ?? 'text', ['text', 'textarea', 'richtext', 'inline'], true);
    }

    /**
     * Felder für die Übersetzungsansicht: nur übersetzbare (ohne Pflicht, Vorgabe = Wert der Standardsprache als Platzhalter),
     * Zwischenüberschriften nur, wenn danach etwas Übersetzbares folgt.
     */
    public static function forTranslation(array $fields, array $source = []): array
    {
        $out = [];
        $heading = null;
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'heading') { $heading = $f; continue; }
            if (!isset($f['name']) || !self::translatable($f)) continue;
            if ($heading) { $out[] = $heading; $heading = null; }
            unset($f['required'], $f['default']);
            $src = $source[$f['name']] ?? null;
            if (is_scalar($src) && trim((string) $src) !== '' && in_array($f['type'] ?? 'text', ['text', 'textarea', 'url', 'link', 'email', 'tel'], true)) {
                $f['placeholder'] = mb_strimwidth(strip_tags((string) $src), 0, 160, '…');
            }
            $f['width'] = $f['width'] ?? null;
            $out[] = $f;
        }
        return $out;
    }

    /** Editor-Profil eines Text-Felds ('profile', Core\EditorProfiles) – ohne Angabe „standard“ */
    public static function profile(array $f): string
    {
        $p = trim((string) ($f['profile'] ?? ''));
        return $p !== '' ? EditorProfiles::key($p) : EditorProfiles::DEFAULT;
    }

    /** data-profile für .rte bzw. data-edit-… (nur wenn nicht standard) */
    public static function profileAttr(array $f, string $attr = 'data-profile'): string
    {
        $p = self::profile($f);
        return $p === EditorProfiles::DEFAULT ? '' : ' ' . $attr . '="' . e($p) . '"';
    }

    /** @return array{0: mixed, 1: ?string} */
    public static function clean(array $f, mixed $raw): array
    {
        $type = $f['type'] ?? 'text';
        $label = $f['label'] ?? $f['name'];
        $s = is_scalar($raw) ? trim((string) $raw) : '';

        switch ($type) {
            case 'bool':
                return [in_array($raw, [true, 1, '1', 'on', 'true', 'yes'], true), null];
            case 'number':
                return [$s === '' ? null : (is_numeric($s) ? $s + 0 : null), $s !== '' && !is_numeric($s) ? self::msg('„{label}“ muss eine Zahl sein.', ['label' => $label]) : null];
            case 'media':
            case 'file':
            case 'page':
            case 'collection':
                return [$s === '' ? null : (int) $s, null];
            case 'email':
                $s = preg_replace('~^mailto:~i', '', str_replace(' ', '', $s));   // „mailto:“ und Leerzeichen aus kopierten Adressen
                if ($s === '') return ['', null];
                return [$s, filter_var($s, FILTER_VALIDATE_EMAIL) ? null : self::msg('„{label}“ ist keine gültige E-Mail-Adresse.', ['label' => $label])];
            case 'url':
                if ($s === '') return ['', null];
                $s = preg_replace('~^http://~i', 'https://', $s);
                // „www.beispiel.de“ bzw. „beispiel.de/seite“ ohne Schema → https:// ergänzen
                if (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $s) && preg_match('~^(?://)?[^\s/@:]+\.[^\s/@:]{2,}(?:[:/?#]\S*)?$~u', $s)) $s = 'https://' . ltrim($s, '/');
                $ok = str_starts_with(strtolower($s), 'https://') && Sanitizer::validHttpUrl($s);   // auch Umlaut-/IDN-Domains
                return [$s, $ok ? null : self::msg('„{label}“ muss mit https:// beginnen.', ['label' => $label])];
            case 'link':
                if ($s === '') return ['', null];
                // Sonderwerte des Themes (z. B. „doctolib“, „telefon“) und stabile Verweise „page:12“, „entry:news:5“, „media:9“ (Core\Links)
                if (in_array($s, (array) (app()->theme->def['link_keywords'] ?? []), true) || \Core\Links::isRef($s)) {
                    return [$s, null];
                }
                $safe = Sanitizer::safeHref($s);
                return [$safe ?? $s, $safe === null ? self::msg('„{label}“: nur https://, mailto:, tel:, #anker oder /seite erlaubt.', ['label' => $label]) : null];
            case 'tel':
                if ($s === '') return ['', null];
                $ok = str_starts_with($s, '[') || preg_match('~^[+\d][\d\s/()\-–.]{3,}$~u', $s);
                return [$s, $ok ? null : self::msg('„{label}“ ist keine gültige Telefonnummer.', ['label' => $label])];
            case 'iban':
                // Gespeichert ohne Leerzeichen in Großbuchstaben; Prüfung: Land, Länge (SEPA), Prüfziffer (ISO 13616)
                $s = Iban::normalize($s);
                if ($s === '') return ['', null];
                return [$s, match (Iban::error($s)) {
                    null => null,
                    'country' => self::msg('„{label}“: Diese IBAN beginnt nicht mit einem Ländercode aus dem SEPA-Raum (z. B. DE).', ['label' => $label]),
                    'length' => self::msg('„{label}“: Eine IBAN aus {country} hat {n} Zeichen – bitte prüfen.', ['label' => $label, 'country' => substr($s, 0, 2), 'n' => Iban::LENGTHS[substr($s, 0, 2)] ?? '?']),
                    'checksum' => self::msg('„{label}“: Die Prüfziffer stimmt nicht – bitte die IBAN auf Tippfehler prüfen.', ['label' => $label]),
                    default => self::msg('„{label}“ ist keine gültige IBAN (z. B. DE89 3704 0044 0532 0130 00).', ['label' => $label]),
                }];
            case 'date':
                if ($s === '') return ['', null];
                return [$s, preg_match('~^\d{4}-\d{2}-\d{2}$~', $s) ? null : self::msg('„{label}“: ungültiges Datum.', ['label' => $label])];
            case 'time':
                if ($s === '') return ['', null];
                return [$s, preg_match('~^\d{2}:\d{2}$~', $s) ? null : self::msg('„{label}“: Uhrzeit im Format HH:MM.', ['label' => $label])];
            case 'datetime':
                // Gespeichert „JJJJ-MM-TT HH:MM“ (Ortszeit der Website); akzeptiert auch „T“ und Sekunden (datetime-local, ISO).
                // Nur ein Datum (Eingabe ohne Uhrzeit bei 'date_only_if', z. B. ganztägiger Termin) = 00:00 Uhr
                if ($s === '') return ['', null];
                if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $s) && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))) return ["$s 00:00", null];
                if (preg_match('~^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?$~', $s, $m) && checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))
                    && (int) $m[2] < 24 && (int) $m[3] < 60) {
                    return ["$m[1] $m[2]:$m[3]", null];
                }
                return [$s, self::msg('„{label}“: Datum und Uhrzeit im Format JJJJ-MM-TT HH:MM.', ['label' => $label])];
            case 'recurrence':
                // RFC-5545-RRULE (+ Zeile „EXDATE:…“ mit Ausnahmen) – siehe Core\Data\Calendar
                [$v, $err] = \Core\Data\Calendar::normalize(is_array($raw) ? $raw : $s);
                return [$v, match ($err) {
                    null => null,
                    'freq' => self::msg('„{label}“: Wiederholung nur täglich, wöchentlich, monatlich oder jährlich (FREQ=DAILY|WEEKLY|MONTHLY|YEARLY).', ['label' => $label]),
                    'count' => self::msg('„{label}“: Anzahl der Wiederholungen zwischen 1 und 1000.', ['label' => $label]),
                    'until' => self::msg('„{label}“: Enddatum der Wiederholung ungültig (UNTIL=JJJJMMTT).', ['label' => $label]),
                    default => self::msg('„{label}“: ungültige Wiederholungsregel (RFC 5545, z. B. FREQ=WEEKLY;BYDAY=MO).', ['label' => $label]),
                }];
            case 'datatable':
                // Eingangs-Tabellen (verschlüsselte Anfragen) nur, wo das Feld sie ausdrücklich zulässt (Block „Formular“)
                $dt = $s === '' ? null : \Core\Data\Tables::find($s);
                return [$dt && (!\Core\Data\Tables::isInbox($dt) || !empty($f['inbox'])) ? $s : '', null];
            case 'listtemplate':
                // Listen-Vorlage (Core\Blocks\ListTemplates): Schlüssel der Website oder kit:…/ext:… (Kit, Erweiterung); leer = eigene Einstellungen
                return [preg_match('~^(?:(?:kit|ext):)?[a-z0-9][a-z0-9_-]{0,63}$~', $s) ? $s : '', null];
            case 'datafield':
                return [preg_match('~^[a-z][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$~', $s) ? $s : '', null];
            case 'datafields':
                return [array_values(array_filter(array_map('strval', is_array($raw) ? $raw : []), fn($v) => (bool) preg_match('~^[a-z][a-z0-9_]*\.[a-z_][a-z0-9_]*$~', $v))), null];
            case 'pages':
                return [PagePicker::clean($f, $raw), null];
            case 'entrypick':
                return [\Core\Data\EntryPick::clean($f, $raw), null];
            case 'multiselect':
                // Schlagworte (Core\Data\Tags): freie Eingabe, vorhandene Schreibweise, ohne Dubletten
                if (!empty($f['free'])) return [\Core\Data\Tags::canon((string) ($f['vocab_key'] ?? ''), is_array($raw) ? array_map('strval', $raw) : [$s]), null];
                $opts = self::options($f);
                $vals = array_values(array_unique(array_filter(array_map('strval', is_array($raw) ? $raw : ($s === '' ? [] : explode(',', $s))), fn($v) => $v !== '' && array_key_exists($v, $opts))));
                return [$vals, null];
            case 'color':
                if ($s === '') return [$f['default'] ?? '', null];
                if (!empty($f['transparent']) && strtolower($s) === 'transparent') return ['transparent', null];   // 'transparent' => true erlaubt „durchsichtig“
                if (preg_match('~^#?([0-9a-f]{3})$~i', $s, $m3)) $s = '#' . $m3[1][0] . $m3[1][0] . $m3[1][1] . $m3[1][1] . $m3[1][2] . $m3[1][2];
                if ($s[0] !== '#') $s = '#' . $s;
                return [strtoupper($s), preg_match('~^#[0-9A-F]{6}$~i', $s) ? null : self::msg('„{label}“: Farbe im Format #RRGGBB.', ['label' => $label])];
            case 'icon':
                // Symbolname (Core\Icons); alte Zeichen werden abgebildet, 'options' = weitere erlaubte Werte (z. B. Theme-eigene Symbole)
                if ($s === '') return [$f['default'] ?? '', null];
                if (array_key_exists($s, self::options($f))) return [$s, null];
                $n = Icons::resolve($s);
                return [$n ?? $s, $n !== null ? null : self::msg('„{label}“: unbekanntes Symbol.', ['label' => $label])];
            case 'geo':
                if ($s === '') return ['', null];
                $p = Maps::parse($s);
                return [$p ? Maps::format($p) : $s, $p ? null : self::msg('„{label}“: Koordinaten im Format Breite, Länge (z. B. 51.1634, 10.4477).', ['label' => $label])];
            case 'select':
                $opts = self::options($f);
                if ($s === '') return ['', null];   // leer: Pflichtprüfung meldet „Bitte … ausfüllen“
                return [$s, array_key_exists($s, $opts) ? null : self::msg('„{label}“: ungültige Auswahl.', ['label' => $label])];
            case 'richtext':
                return [Sanitizer::block($s, self::profile($f)), null];
            case 'inline':
                return [Sanitizer::inline($s, self::profile($f)), null];
            case 'textarea':
                return [str_replace("\r\n", "\n", $s), null];
            default:
                return [strip_tags($s), null];
        }
    }

    /** Optionen: ['a'=>'A'] oder ['a','b'] */
    /** Auswahlfenster für Einträge (resources/js/_picker.js, Core\Data\Picker) an Verknüpfungsfeldern */
    private static function pickerAttrs(array $rel): string
    {
        return !empty($rel['picker']) ? ' data-picker="' . e((string) $rel['picker']) . '" data-table="' . e((string) ($rel['handle'] ?? '')) . '" data-tname="' . e((string) $rel['table']) . '"' : '';
    }

    public static function options(array $f): array
    {
        $o = $f['options'] ?? [];
        if (is_string($o)) {
            $o = array_filter(array_map('trim', preg_split('~[\n,]~', $o)));
        }
        return array_is_list($o) ? array_combine($o, $o) : $o;
    }

    // ---------------------------------------------------------------- Rendering (Admin)

    /**
     * Merkmal „Öffentlich“/„Intern“ am Feld ('expose' => ['field' => Felddefinition der Tabelle, 'targets' => Ziele der Tabelle,
     * 'labels' => [ziel => Text]], gesetzt von Core\Data\Entries::formSchema) – im Feldkopf rechts neben der Beschriftung (in
     * derselben Zeile; nur bei sehr schmalen Feldern darunter). Was gilt, sagt allein Exposure::fieldReach():
     *  - immer, alle Ziele: nur ein kleines Weltkugel-Symbol (Text als Tooltip und für Screenreader) – der Formularkopf zählt
     *    diese Felder ohnehin auf,
     *  - immer mit weniger Zielen, nie: Merkmal mit Text („Öffentlich · Website“, Schloss „Intern“), nicht umschaltbar,
     *  - Redaktion entscheidet: Menü (<details>, ohne Skript bedienbar) mit einem Häkchen je Ziel → {prefix}[_exposure][feld][ziel].
     * Mehrfachfelder (Core\Combo::MULTI): Die Zeile ist der Ort der Entscheidung je Angabe. Ein Merkmal am Feld gibt es nur, wenn
     * das Feld selbst etwas regelt – „Ziele: Website, vCard“ (weniger Ziele bzw. Redaktion entscheidet) oder „Intern“ (nie).
     * Interne Felder sind getönt (admin.css .f-exp); resources/js/_exposure.js hält Text und Zusammenfassung aktuell.
     */
    private static function renderExpose(array $f, array $values, string $prefix, string $field): string
    {
        $x = (array) $f['expose'];
        $n = (string) $f['name'];
        $tf = (array) ($x['field'] ?? $f);
        $tg = array_values((array) ($x['targets'] ?? ['web']));
        $label = (string) ($f['label'] ?? $n);
        $r = \Core\Data\Exposure::fieldReach($tf, $values, $tg);
        $on = $r['targets'] !== [];
        $multi = \Core\Combo::isMulti((string) ($tf['type'] ?? ''));
        $all = $r['mode'] === 'always' && $on && $r['targets'] === $tg;   // immer, alle Ziele der Tabelle
        $sr = '<span class="adm-sr">' . e(__('„{label}“:', ['label' => $label])) . ' </span>';
        $cls = 'f-exp' . (($f['width'] ?? '') === 'half' ? ' f--half' : '');
        $attrs = ' data-expose data-exp-label="' . e(\Core\Data\Tables::label($tf)) . '"' . ($multi ? ' data-exp-multi' : '');
        $shorts = fn(array $k) => implode(', ', array_map([\Core\Data\Exposure::class, 'targetShort'], $k));
        if ($r['fixed']) {
            $attrs .= ' data-web="' . (in_array('web', $r['targets'], true) ? '1' : '0') . '"';
            if ($all && $multi) return '<div class="' . $cls . ' f-exp--fixed is-public"' . $attrs . '>' . $field . '</div>';   // Zeilen entscheiden
            $why = $r['mode'] === 'never' ? ($multi ? __('Festgelegt in den Feldern der Tabelle: nie öffentlich – auch freigegebene Angaben nicht.') : __('Festgelegt in den Feldern der Tabelle: nie öffentlich.'))
                : __('Festgelegt in den Feldern der Tabelle: nicht auf der Website.');
            // öffentlich: kein Merkmal – das Normale braucht keinen Hinweis; die Zusammenfassung „Auf der Website: …“
            // über den Feldern nennt diese Felder. Merkmale nur für Abweichungen („Intern“, weniger Ziele) bzw. wo die Redaktion entscheidet.
            if ($on) return '<div class="' . $cls . ' f-exp--fixed is-public"' . $attrs . '>' . $field . '</div>';   // öffentlich (auch nur einzelne Ziele): ohne Merkmal
            $text = \Core\Data\Exposure::reachText($r, $tg);
            $mark = '<span class="f-exp__mark"><span class="f-exp__tag" title="' . e($why) . '">' . icon('lock') . $sr
                . '<span>' . e($text) . '</span><span class="adm-sr"> – ' . e($why) . '</span></span></span>';
            return '<div class="' . $cls . ' f-exp--fixed is-internal"' . $attrs . ' data-exp-w="' . self::exposeWidth($text) . '">' . self::exposeInHead($field, $mark) . '</div>';
        }
        $boxes = '';
        foreach ($tg as $k) {
            $name = $prefix . '[' . \Core\Data\Exposure::STATE . '][' . e($n) . '][' . e((string) $k) . ']';
            $boxes .= '<input type="hidden" name="' . $name . '" value="0"><label class="f-check"><input type="checkbox" name="' . $name . '" value="1"'
                . (in_array($k, $r['targets'], true) ? ' checked' : '') . ' data-expose-target="' . e((string) $k) . '" data-short="' . e(\Core\Data\Exposure::targetShort((string) $k)) . '"> <span>'
                . e((string) ($x['labels'][$k] ?? $k)) . '</span></label>';
        }
        // Zustand ohne Skript: CSS (:has) zeigt „Öffentlich“ bzw. „Intern“ je nach Häkchen; das Skript hält die Kurzform der Ziele aktuell
        $word = $multi ? __('Ziele') : __('Öffentlich');
        $sep = $multi ? ': ' : ' · ';
        $short = (count($tg) > 1 || $multi) && $on ? $sep . $shorts($r['targets']) : '';
        $mark = '<details class="f-exp__mark f-exp__menu"><summary class="f-exp__btn" title="' . e($multi ? __('Ziele der öffentlichen Angaben für diesen Eintrag ändern') : __('Freigabe dieses Feldes für diesen Eintrag ändern')) . '">'
            . '<span class="f-exp__ico f-exp__ico--on">' . icon('globe') . '</span><span class="f-exp__ico f-exp__ico--off">' . icon('lock') . '</span>' . $sr
            . '<span class="f-exp__on">' . e($word) . '<span data-exp-to data-sep="' . e($sep) . '">' . e($short) . '</span></span><span class="f-exp__off">' . e(__('Intern')) . '</span>'
            . '<span class="f-exp__caret" aria-hidden="true">' . icon('caret-down') . '</span></summary>'
            . '<fieldset class="f-exp__pop"><legend>' . e($multi ? __('Öffentliche Angaben aus „{label}“ erscheinen in', ['label' => $label]) : __('„{label}“ erscheint in', ['label' => $label])) . '</legend>' . $boxes
            . '<p class="f-help">' . e($multi ? __('Welche Angaben öffentlich sind, legen Sie in jeder Zeile fest.') : __('Ohne Häkchen bleibt die Angabe intern.')) . '</p></fieldset></details>';
        return '<div class="' . $cls . ' f-exp--editor"' . $attrs . (count($tg) > 1 || $multi ? ' data-exp-short data-exp-w="l"' : ' data-exp-w="m"') . '>' . self::exposeInHead($field, $mark) . '</div>';
    }

    /** Platzbedarf des Merkmals (Container-Abfrage in admin.css: wann es unter die Beschriftung rückt) */
    private static function exposeWidth(string $text): string
    {
        $l = mb_strlen($text);
        return $l > 22 ? 'l' : ($l > 12 ? 'm' : 's');
    }

    /**
     * Merkmal in den Feldkopf setzen: direkt hinter die Beschriftung (<label>, Ja/Nein-Feld, Kopf von Wiederholern und Blöcken),
     * damit es in derselben Zeile steht (Raster in admin.css). Felder mit <legend> (Mehrfachauswahl) bekommen es oben rechts.
     */
    private static function exposeInHead(string $field, string $mark): string
    {
        if (!str_starts_with($field, '<fieldset')) {
            $pos = [];
            if (($p = strpos($field, '</label>')) !== false) $pos[] = $p + 8;
            if (preg_match('~<span class="f-label">(?:[^<]|<span class="req"[^>]*>\*</span>)*</span>~', $field, $m, PREG_OFFSET_CAPTURE)) $pos[] = $m[0][1] + strlen($m[0][0]);
            if ($pos) {
                $at = min($pos);
                return substr($field, 0, $at) . $mark . substr($field, $at);
            }
        }
        return str_replace('class="f-exp__mark', 'class="f-exp__mark f-exp__mark--abs', $mark) . $field;
    }

    /**
     * Freigabe einer Angabe in einer Mehrfachzeile (Core\Combo, Unterfeld 'expose_item'): dasselbe Merkmal wie am Feld, als Menü
     * mit Öffentlich / Nur Ort (Adressen) / Intern – Auswahlknöpfe, ohne Skript bedienbar; Zustand per CSS (:has).
     */
    private static function renderExposeItem(array $f, mixed $value, string $id, string $inputName): string
    {
        $opts = self::options($f);
        $v = in_array($value, [true, 1, '1', 'on', 'true', 'full'], true) ? '1' : ((string) $value === 'city' && isset($opts['city']) ? 'city' : '0');
        $radios = '';
        foreach ($opts as $k => $l) {
            $k = (string) $k;
            $radios .= '<label class="f-check"><input type="radio" name="' . $inputName . '" value="' . e($k) . '"' . ($k === $v ? ' checked' : '') . ' data-expose-item> <span>' . e((string) $l) . '</span></label>';
        }
        $states = '';
        foreach ($opts as $k => $l) $states .= '<span class="f-exp__st" data-st="' . e((string) $k) . '">' . e((string) $l) . '</span>';
        return '<div class="f f--expitem"><details class="f-exp__menu f-exp--item" id="' . $id . '"><summary class="f-exp__btn" title="' . e(__('Freigabe dieser Angabe ändern')) . '">'
            . '<span class="f-exp__ico f-exp__ico--on">' . icon('globe') . '</span><span class="f-exp__ico f-exp__ico--off">' . icon('lock') . '</span>'
            . '<span class="adm-sr">' . e(__('Sichtbarkeit dieser Angabe:')) . ' </span>' . $states
            . '<span class="f-exp__caret" aria-hidden="true">' . icon('caret-down') . '</span></summary>'
            . '<fieldset class="f-exp__pop"><legend>' . e(__('Sichtbarkeit dieser Angabe')) . '</legend>' . $radios . '</fieldset></details></div>';
    }

    /** Attribut data-show-if (' data-show-if="…"') aus 'show_if' eines Feldes oder Abschnitts; leer ohne Bedingung */
    private static function showIfAttr(array $f, string $prefix): string
    {
        if (empty($f['show_if']) || !is_array($f['show_if'])) return '';
        $cond = [];
        $root = strstr($prefix, '[', true) ?: $prefix;   // '/variant' = Feld des Blocks (z. B. Variante) aus einer Wiederholgruppe heraus
        foreach (array_is_list($f['show_if']) ? $f['show_if'] : [$f['show_if']] as $alt) {   // Liste = Alternativen (eine genügt)
            $c = [];
            foreach ((array) $alt as $n => $vals) $c[(str_starts_with((string) $n, '/') ? $root . '[' . substr((string) $n, 1) . ']' : $prefix . '[' . $n . ']')] = array_map('strval', (array) $vals);
            $cond[] = $c;
        }
        return ' data-show-if="' . e(json_encode($cond, JSON_UNESCAPED_UNICODE)) . '"';
    }

    public static function renderForm(array $fields, array $values, array $errors = [], string $prefix = 'f', string $path = ''): string
    {
        $html = '';
        $open = null;   // aufklappbarer Abschnitt: [Kopf, Inhalt, offen?, zählen?, Felder, ausgefüllt, Varianten, show_if-Attribut]
        $close = function () use (&$open, &$html): void {
            if ($open === null) return;
            // 'count' => true: „3 von 7 ausgefüllt“ im Kopf (resources/js/_fsec.js aktualisiert beim Tippen, ohne ausgeblendete Felder)
            $count = $open[3] && $open[4] > 0 ? '<span class="f-sec__hint f-sec__count" data-sec-count>' . e(__('{n} von {total} ausgefüllt', ['n' => $open[5], 'total' => $open[4]])) . '</span>' : '';
            $html .= '<details class="f-sec"' . ($open[2] ? ' open' : '') . ($count !== '' ? ' data-count="' . e(__('{n} von {total} ausgefüllt')) . '"' : '')
                . ($open[6] !== '' ? ' data-variants="' . e($open[6]) . '"' : '') . $open[7] . '>'
                . str_replace('</summary>', $count . '</summary>', $open[0]) . '<div class="f-sec__body">' . $open[1] . '</div></details>';
            $open = null;
        };
        $fields = array_values($fields);
        // Seitenleiste: aufeinanderfolgende Link-Paare (Beschriftung + Link) zu Zeilen zusammenfassen – Platzhalter-Feld '_lrows'
        if (self::$drawer && $path === '') {
            $out = [];
            for ($i = 0, $c = count($fields); $i < $c; $i++) {
                $rows = [];
                while ($i < $c && ($p = self::linkPair($fields[$i], $fields[$i + 1] ?? null)) !== null) { $rows[] = [$p, $fields[$i], $fields[$i + 1]]; $i += 2; }
                if ($rows) { $out[] = ['type' => '_lrows', 'rows' => $rows]; $i--; continue; }
                $out[] = $fields[$i];
            }
            $fields = $out;
        }
        foreach ($fields as $fi => $f) {
            if (($f['type'] ?? '') === '_lrows') {
                $one = self::renderLinkRows($f['rows'], $values, $errors, $prefix);
                if ($open !== null) $open[1] .= $one; else $html .= $one;
                continue;
            }
            // Hinweis ohne Überschrift (z. B. Freitext einer Datentabelle) bleibt im laufenden Abschnitt
            if (($f['type'] ?? '') === 'heading' && (trim((string) ($f['label'] ?? '')) !== '' || !empty($f['collapse']) || $open === null)) {
                $close();
                // Abschnitt heißt wie das Feld direkt darunter (z. B. „Text“ über „Text“): keine doppelte Überschrift
                $nx = $fields[$fi + 1] ?? null;
                if (empty($f['collapse']) && empty($f['help']) && empty($f['links']) && is_array($nx) && ($nx['type'] ?? '') !== 'heading'
                    && trim((string) $f['label']) !== '' && mb_strtolower(trim((string) $f['label'])) === mb_strtolower(trim(strip_tags((string) ($nx['label'] ?? ''))))) continue;
                if (!empty($f['collapse']) && $path === '') {
                    $help = (!empty($f['help']) ? '<p class="f-help">' . e($f['help']) . '</p>' : '')
                        . (!empty($f['links']) ? '<p class="f-help">' . implode(' · ', array_map(fn($l) => '<a href="' . e(url((string) $l['url'])) . '">' . e((string) $l['label']) . '</a>', (array) $f['links'])) . '</p>' : '');
                    $open = ['<summary class="f-sec__sum"><span class="f-sec__title">' . e($f['label']) . '</span>'
                        . (!empty($f['summary']) ? '<span class="f-sec__hint">' . e((string) $f['summary']) . '</span>' : '') . '</summary>', $help, $f['collapse'] === 'open', !empty($f['count']), 0, 0,
                        implode(' ', array_map('strval', (array) ($f['variants'] ?? []))),   // 'variants': ganzer Abschnitt nur bei diesen Varianten
                        self::showIfAttr($f, $prefix)];   // 'show_if': ganzer Abschnitt nur unter dieser Bedingung (z. B. ohne Listen-Vorlage)
                    continue;
                }
            }
            $v = $values[$f['name'] ?? ''] ?? ($f['default'] ?? self::emptyValue($f));
            if (!empty($f['date_only_if'])) $f['_date_only'] = !empty($values[$f['date_only_if']]);
            if (($f['type'] ?? '') === 'listtemplate') $f['_table'] = (string) ($values['table'] ?? '');   // Vorlagen der gewählten Tabelle   // Datum/Uhrzeit: „ganztägig“ gesetzt
            $one = self::renderField($f, $v, $errors, $prefix, $path);
            // Freigabe je Eintrag (Core\Data\Exposure, Feld im Modus „Redaktion entscheidet“): Schalter direkt am Feld
            if (!empty($f['expose']) && isset($f['name']) && $path === '') $one = self::renderExpose($f, $values, $prefix, $one);
            if ($open !== null) {
                $open[1] .= $one;
                $n = $f['name'] ?? null;
                if ($n !== null && array_filter(array_keys($errors), fn($k) => $k === $n || str_starts_with((string) $k, $n . '.'))) $open[2] = true;
                if ($n !== null && ($f['type'] ?? '') !== 'heading') {
                    $empty = $v === null || $v === '' || $v === [] || $v === false;
                    $open[4]++;
                    if (!$empty) $open[5]++;
                    if ($empty && !empty($f['required'])) $open[2] = true;   // Pflichtfeld leer (z. B. neuer Eintrag): Abschnitt offen
                }
            } else {
                $html .= $one;
            }
        }
        $close();
        return $html;
    }

    /**
     * Einstellungen als gruppierte Listen (Grundeinstellungen, angelehnt an die macOS-Systemeinstellungen): jede Zwischenüberschrift
     * ('heading') beginnt eine Gruppe – kleiner Titel, abgerundeter Kasten mit einer Zeile je Feld, Hilfe der Überschrift als
     * Fußnote darunter. 'collapse' => true|'open' macht die Gruppe aufklappbar (bei Fehlern darin offen). Felder wie renderForm.
     */
    public static function renderGroups(array $fields, array $values, array $errors = [], string $prefix = 'f'): string
    {
        $html = '';
        $g = null;   // ['head' => array|null, 'body' => string, 'err' => bool]
        $flush = function () use (&$g, &$html): void {
            if ($g === null) return;
            $h = $g['head'];
            if ($g['body'] === '' && $h === null) { $g = null; return; }
            $title = $h !== null && trim((string) ($h['label'] ?? '')) !== '' ? e((string) $h['label']) : '';
            $note = $h !== null ? (!empty($h['help']) ? '<p class="set-group__note">' . e((string) $h['help']) . '</p>' : '')
                . (!empty($h['links']) ? '<p class="set-group__note">' . implode(' · ', array_map(fn($l) => '<a href="' . e(url((string) $l['url'])) . '">' . e((string) $l['label']) . '</a>', (array) $h['links'])) . '</p>' : '') : '';
            $list = $g['body'] !== '' ? '<div class="set-list">' . $g['body'] . '</div>' : '';
            // 'scope' => 'site'|'network': Kennzeichen „Gilt für: diese Website“ bzw. „alle Websites“ (nur, wo es eine Rolle spielt)
            $scope = match ($h['scope'] ?? null) {
                'site' => ' <span class="set-scope">' . e(__('Gilt für: diese Website')) . '</span>',
                'network' => ' <span class="set-scope set-scope--net">' . e(__('Gilt für: alle Websites')) . '</span>',
                default => '',
            };
            // 'lead': ein Satz über der Gruppe – wofür sie gilt und was greift, wenn sie leer bleibt (Muster der E-Mail-Gruppen);
            // ohne Titel steht das Kennzeichen „Gilt für“ vor dem Satz
            $leadText = $h !== null && !empty($h['lead']) ? e((string) $h['lead']) : '';
            if ($title === '' && $scope !== '') { $leadText = ltrim($scope) . ($leadText !== '' ? ' ' . $leadText : ''); $scope = ''; }
            $lead = $leadText !== '' ? '<p class="set-group__lead">' . $leadText . '</p>' : '';
            // 'alert': deutlicher Warnhinweis über der Gruppe (z. B. „Die Live-Website ist für Suchmaschinen gesperrt“)
            if ($h !== null && !empty($h['alert'])) $lead = '<p class="adm-flash adm-flash--error" role="note">' . e((string) $h['alert']) . '</p>' . $lead;
            $collapse = $h['collapse'] ?? false;
            if ($collapse && $title !== '') {
                $html .= '<details class="set-group set-group--collapse"' . ($collapse === 'open' || $g['err'] ? ' open' : '') . '><summary class="set-group__title">' . $title . $scope
                    . (!empty($h['summary']) ? ' <span class="set-group__hint">' . e((string) $h['summary']) . '</span>' : '') . '</summary>'
                    . $lead . ($g['body'] !== '' ? $note . $list : $note) . '</details>';
            } else {
                $html .= '<section class="set-group">' . ($title !== '' ? '<h3 class="set-group__title">' . $title . $scope . '</h3>' : '')
                    . $lead . ($g['body'] !== '' ? $list . $note : $note) . '</section>';
            }
            $g = null;
        };
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'heading') {
                $flush();
                $g = ['head' => $f, 'body' => '', 'err' => false];
                continue;
            }
            $g ??= ['head' => null, 'body' => '', 'err' => false];
            $g['body'] .= self::renderField($f, $values[$f['name'] ?? ''] ?? ($f['default'] ?? self::emptyValue($f)), $errors, $prefix);
            $n = $f['name'] ?? null;
            if ($n !== null && array_filter(array_keys($errors), fn($k) => $k === $n || str_starts_with((string) $k, $n . '.'))) $g['err'] = true;
        }
        $flush();
        return $html;
    }

    /**
     * Eingabe „Datum und Uhrzeit“. 'date_only_if' => 'feld' (Ja/Nein-Feld desselben Formulars, z. B. „Ganztägig“): ist es
     * gesetzt, zeigt das Feld nur das Datum (gespeichert als 00:00 Uhr); resources/js/_dateonly.js schaltet beim Umschalten um
     * und merkt sich die Uhrzeit. renderForm setzt '_date_only' aus den Werten.
     */
    private static function datetimeInput(array $f, string $id, string $inputName, string $v, string $aria, string $prefix): string
    {
        $v = str_replace(' ', 'T', $v);
        if (empty($f['date_only_if'])) return '<input type="datetime-local" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '" step="60"' . $aria . '>';
        $only = !empty($f['_date_only']);
        $time = strlen($v) >= 16 ? substr($v, 11, 5) : '';
        return '<input type="' . ($only ? 'date' : 'datetime-local') . '" id="' . $id . '" name="' . $inputName . '" value="' . e($only ? substr($v, 0, 10) : $v) . '"'
            . ($only ? '' : ' step="60"') . ' data-date-only="' . e($prefix . '[' . $f['date_only_if'] . ']') . '"' . ($time !== '' && $time !== '00:00' ? ' data-time="' . e($time) . '"' : '') . $aria . '>';
    }

    /** Bindungs-Kontext im Editor für Detailseiten-Vorlagen: ['table' => array, 'bound' => [feld => quelle]] */
    public static ?array $binding = null;

    /** Seitenleiste des Editors: Link-Paare (Beschriftung + Link) als Zeilen mit „+ Weiterer …“ (renderForm), Hilfe beim Fokus */
    public static bool $drawer = false;

    /**
     * Gestaltungsfelder der Blöcke: landen in der Seitenleiste im Reiter „Darstellung“ statt „Inhalt“ (drawerSplit). Ein Feld
     * entscheidet selbst mit 'tab' => 'design'|'content'; ohne Angabe zählen diese Namen und Ja/Nein-/Auswahlfelder „show_…“.
     */
    public const DESIGN_FIELDS = ['ratio', 'size', 'cols', 'columns', 'layout', 'style', 'height', 'width', 'valign', 'align', 'split', 'measure',
        'dropcap', 'reveal', 'scrollspy', 'overlay', 'video_toggle', 'bleed_height', 'bleed_motion', 'card_pos', 'marker', 'colors', 'motion',
        'title_lines', 'text_lines', 'image_fit', 'form_width', 'form_align', 'zoom', 'transition', 'stacked', 'stack', 'single_size', 'tile',
        'reverse', 'lightbox', 'captions', 'card_link', 'view', 'table_view', 'theme', 'tone', 'density', 'shape', 'corners'];

    /** Gehören zum Medium und wandern in der Seitenleiste mit ihm nach oben (drawerSplit) – weitere Felder mit 'with_media' => true */
    public const MEDIA_FIELDS = ['caption', 'caption_credit', 'credit', 'before_label', 'after_label', 'video_url', 'video_file', 'audio'];

    public static function isDesignField(array $f): bool
    {
        if (isset($f['tab'])) return $f['tab'] === 'design';
        $n = (string) ($f['name'] ?? '');
        if (in_array($n, self::DESIGN_FIELDS, true)) return true;
        return str_starts_with($n, 'show_') && in_array($f['type'] ?? '', ['bool', 'select'], true);
    }

    /**
     * Felder eines Blocks für die Reiter der Seitenleiste: [Inhalt, Darstellung]. Aufklappbare Abschnitte (Überschrift mit
     * 'collapse') bleiben zusammen und gehen mit dem 'tab' ihrer Überschrift (Standard Inhalt). Im Inhalt stehen Bilder vor den
     * Texten (Reihenfolge der Ausgabe: zuerst sieht man das Bild) – nur Bildfelder außerhalb der Abschnitte, Bilder volle Breite;
     * Unterschrift, Bildnachweis, Videoadresse … (MEDIA_FIELDS) bleiben beim Medium.
     */
    public static function drawerSplit(array $fields): array
    {
        $content = $design = [];
        $sec = null;   // laufender Abschnitt: 'content'|'design'
        foreach (array_values($fields) as $f) {
            if (($f['type'] ?? '') === 'heading') {
                $sec = ($f['tab'] ?? 'content') === 'design' ? 'design' : 'content';
                if ($sec === 'design') $design[] = $f; else $content[] = $f;
                continue;
            }
            if ($sec !== null) { if ($sec === 'design') $design[] = $f; else $content[] = $f; continue; }
            if (self::isDesignField($f)) $design[] = $f; else $content[] = $f;
        }
        // Bilder nach vorn: vor das erste Textfeld (Dachzeile, Überschrift …), solange kein Abschnitt dazwischen liegt
        $firstText = null;
        foreach ($content as $i => $f) {
            $t = $f['type'] ?? '';
            if ($t === 'heading') break;
            if ($firstText === null && in_array($t, ['text', 'textarea', 'richtext', 'inline'], true)) $firstText = $i;
        }
        if ($firstText !== null) {
            $media = [];
            foreach ($content as $i => $f) {
                if (($f['type'] ?? '') === 'heading') break;
                $with = $f['with_media'] ?? in_array($f['name'] ?? '', self::MEDIA_FIELDS, true);
                if ($i > $firstText && (($f['type'] ?? '') === 'media' || $with)) $media[$i] = $f;
            }
            if (array_filter($media, fn($f) => ($f['type'] ?? '') === 'media')) {
                $rest = array_values(array_diff_key($content, $media));
                $media = array_map(function (array $f) { if (($f['type'] ?? '') === 'media') unset($f['width']); return $f; }, array_values($media));
                array_splice($rest, $firstText, 0, $media);
                $content = $rest;
            }
        }
        return [$content, $design];
    }

    /** Beschriftung + Link als Paar? ('x_label' gefolgt von Link 'x_link' oder 'x'; ohne Bedingungen) – nur Seitenleiste */
    private static function linkPair(array $a, ?array $b): ?string
    {
        if (!is_array($b) || ($a['type'] ?? '') !== 'text' || ($b['type'] ?? '') !== 'link') return null;
        $n = (string) ($a['name'] ?? '');
        if (!str_ends_with($n, '_label')) return null;
        $p = substr($n, 0, -6);
        if (!in_array((string) ($b['name'] ?? ''), [$p . '_link', $p], true)) return null;
        foreach ([$a, $b] as $f) if (!empty($f['show_if']) || !empty($f['variants']) || !empty($f['expose'])) return null;
        return $p;
    }

    /**
     * Link-Paare als Zeilen: „Button 1“, „Button 2“ … – weitere leere Zeilen stecken hinter „+ Weiterer Button“ (resources/js/_lrows.js).
     * Gespeichert wird wie bisher in den einzelnen Feldern (button_label, button_link, button2_label …).
     * @param list<array{0:string,1:array,2:array}> $rows [Präfix, Beschriftungsfeld, Linkfeld]
     */
    private static function renderLinkRows(array $rows, array $values, array $errors, string $prefix): string
    {
        $buttons = !array_filter($rows, fn($r) => !preg_match('/^button\d*$/', $r[0]));
        $clean = fn(string $l) => trim(preg_replace('/\s*(–\s*Beschriftung|\(optional\))\s*/u', ' ', $l) ?? $l);
        $title = $buttons ? (count($rows) > 1 ? __('Buttons') : __('Button')) : $clean((string) ($rows[0][1]['label'] ?? __('Link')));
        $filled = [];
        foreach ($rows as $i => $r) {
            $filled[$i] = trim((string) ($values[$r[1]['name']] ?? '')) !== '' || trim((string) ($values[$r[2]['name']] ?? '')) !== '';
        }
        $lastFilled = $filled ? max(array_keys(array_filter($filled)) ?: [0]) : 0;
        $multi = count($rows) > 1;
        $h = '<div class="f f-lrows" role="group" aria-label="' . e($title) . '" data-lrows><span class="f-label f-lrows__title">' . e($title) . '</span>';
        foreach ($rows as $i => [$p, $lf, $kf]) {
            $n = $i + 1;
            $name = $buttons ? __('Button {n}', ['n' => $n]) : ($multi ? $title . ' ' . $n : $title);
            $lf['label'] = __('Beschriftung'); $lf['width'] = 'half'; unset($lf['help']);
            $kf['label'] = __('Ziel'); $kf['width'] = 'half'; unset($kf['help']);
            $hide = $i > 0 && $i > $lastFilled;
            $h .= '<div class="f-lrow" data-lrow' . ($hide ? ' hidden' : '') . '>'
                . ($multi ? '<div class="f-lrow__head"><span class="f-lrow__name">' . e($name) . '</span>'
                    . '<button type="button" class="f-lrow__del" data-lrow-clear title="' . e(__('{name} leeren', ['name' => $name])) . '" aria-label="' . e(__('{name} leeren', ['name' => $name])) . '">' . icon('x') . '</button></div>' : '')
                . '<div class="f-lrow__fields">' . self::renderField($lf, $values[$lf['name']] ?? '', $errors, $prefix) . self::renderField($kf, $values[$kf['name']] ?? '', $errors, $prefix) . '</div></div>';
        }
        if ($multi) $h .= '<button type="button" class="f-lrows__add" data-lrow-add' . ($lastFilled >= count($rows) - 1 ? ' hidden' : '') . '>' . icon('plus') . ' '
            . e($buttons ? __('Weiterer Button') : __('Weiterer Link')) . '</button>';
        return $h . '</div>';
    }

    public static function renderField(array $f, mixed $value, array $errors, string $prefix, string $path = ''): string
    {
        // Feld nur auf Detailseiten-Vorlagen ('entry_only' => true, z. B. „Quelle“ des Einstiegs, Core\Blocks\EntryHero): sonst nur
        // der gespeicherte Wert als verstecktes Feld, damit er beim Speichern erhalten bleibt
        // 'entry_only' => 'knowledge': nur in Vorlagen von Tabellen dieser Art (Core\Data\Kinds), z. B. Kapitelnummer im Einstieg
        $kindOk = !is_string($f['entry_only'] ?? null) || (self::$binding && (string) (self::$binding['table']['settings']['kind'] ?? '') === $f['entry_only']);
        if (!empty($f['entry_only']) && (!self::$binding || !$kindOk) && $path === '' && isset($f['name'])) {
            return is_scalar($value) && (string) $value !== '' && $value !== ($f['default'] ?? '')
                ? '<input type="hidden" name="' . $prefix . '[' . e($f['name']) . ']" value="' . e((string) $value) . '">' : '';
        }
        // Feld nur bei bestimmten Varianten des Blocks ('variants' => ['search', …]): Seitenleiste blendet es sonst aus
        // (resources/js/editor.js; ohne Varianten-Auswahl bleibt es sichtbar). Wert bleibt beim Umschalten erhalten.
        if (!empty($f['variants']) && $path === '') {
            $vs = implode(' ', array_map('strval', (array) $f['variants']));
            unset($f['variants']);
            return '<div class="f-vis" data-variants="' . e($vs) . '">' . self::renderField($f, $value, $errors, $prefix, $path) . '</div>';
        }
        // Feld nur, wenn andere Felder bestimmte Werte haben ('show_if' => ['kind' => ['image', 'ui']], mehrere Felder = alle,
        // '/variant' = Feld des Blocks statt der eigenen Zeile; Liste von Bedingungen = eine genügt: [['kind' => ['image']], ['/variant' => ['grid']]];
        // '*' = ausgefüllt, '' = leer) – auch in Wiederholgruppen (Felder derselben Zeile). Nur Anzeige (resources/js/admin.js
        // initShowIf): der Wert bleibt beim Umschalten erhalten und wird gespeichert. Datentabellen nutzen 'visible_if' (Core\Data\Rules).
        if (!empty($f['show_if']) && is_array($f['show_if'])) {
            $attr = self::showIfAttr($f, $prefix);
            unset($f['show_if']);
            return '<div class="f-vis"' . $attr . '>' . self::renderField($f, $value, $errors, $prefix, $path) . '</div>';
        }
        if (self::$binding && $path === '' && isset($f['name']) && ($opts = \Core\Data\Entries::bindable(self::$binding['table'], $f['type'] ?? 'text'))) {
            $b = self::$binding;
            self::$binding = null;                           // Feld selbst normal rendern
            $inner = self::renderField($f, $value, $errors, $prefix, $path);
            self::$binding = $b;
            $cur = (string) ($b['bound'][$f['name']] ?? '');
            $sel = '<select name="' . $prefix . '[_bind][' . e($f['name']) . ']" aria-label="' . e(__('{label} aus dem Eintrag', ['label' => $f['label'] ?? $f['name']])) . '" data-bind-select>'
                . '<option value="">' . e(__('– nicht verknüpft –')) . '</option>';
            foreach ($opts as $k => $l) $sel .= '<option value="' . e($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . e($l) . '</option>';
            $sel .= '</select>';
            return '<div class="f-bindwrap' . (($f['width'] ?? '') === 'half' ? ' f-bindwrap--half' : '') . ($cur !== '' ? ' is-bound' : '') . '" data-bindwrap>'
                . '<button type="button" class="f-bindbtn" data-bind-toggle title="' . e(__('„{label}“ aus dem Eintrag übernehmen', ['label' => $f['label'] ?? $f['name']])) . '" aria-label="' . e(__('„{label}“ mit einem Feld des Eintrags verknüpfen', ['label' => $f['label'] ?? $f['name']])) . '" aria-pressed="' . ($cur !== '' ? 'true' : 'false') . '">' . icon('link') . '</button>'
                . $inner
                . '<div class="f-bind"><span class="f-bind__label">' . e(__('{label} aus', ['label' => $f['label'] ?? $f['name']])) . ' <b>' . e($b['table']['singular']) . '</b>:</span>' . $sel
                . '<p class="f-help">' . e(__('Zeigt auf jeder Detailseite den Wert des aufgerufenen Eintrags.')) . '</p></div></div>';
        }
        $type = $f['type'] ?? 'text';
        if ($type === 'heading') {
            // Ohne Beschriftung nur der Hinweis; 'html' = bereits bereinigter Rich-Text (z. B. Freitext einer Datentabelle, Core\Sanitizer)
            return (trim((string) ($f['label'] ?? '')) !== '' ? '<h3 class="f-heading">' . e($f['label']) . '</h3>' : '')
                . (!empty($f['html']) ? '<div class="f-help f-richnote">' . $f['html'] . '</div>' : '')
                . (!empty($f['help']) ? '<p class="f-help">' . e($f['help']) . '</p>' : '')
                // Optionale Links unter der Überschrift: 'links' => [['label' => …, 'url' => '/admin/…'], …]
                . (!empty($f['links']) ? '<p class="f-help">' . implode(' · ', array_map(fn($l) => '<a href="' . e(url((string) $l['url'])) . '">' . e((string) $l['label']) . '</a>', (array) $f['links'])) . '</p>' : '');
        }
        $name = $f['name'];
        $p = $path === '' ? $name : "$path.$name";
        $inputName = $prefix . '[' . $name . ']';
        $id = 'f-' . preg_replace('~[^a-z0-9]+~i', '-', $prefix . '-' . $name);
        $err = $errors[$p] ?? null;
        $req = !empty($f['required']);
        // 'keep' => true: darf nicht geleert werden, sobald ein Wert gesetzt ist (z. B. Impressum-Seite) – Stern wie Pflicht
        $label = e($f['label'] ?? $name) . ($req || !empty($f['keep']) ? ' <span class="req" aria-hidden="true">*</span>' : '');
        // Hilfe unter dem Feld: 'danger' (Warnhinweis vor dem Text, z. B. „sperrt die Website für Besucher“), 'help', 'effective'
        // (wirksamer Wert, wenn das Feld leer bleibt bzw. was gerade greift – „Wirksam: …“)
        $hasHelp = !empty($f['help']) || !empty($f['danger']) || (isset($f['effective']) && (string) $f['effective'] !== '');
        $help = $hasHelp ? '<p class="f-help" id="' . $id . '-h">'
            . (!empty($f['danger']) ? '<span class="f-danger">' . icon('warning') . '<span>' . e((string) $f['danger']) . '</span></span>' : '')
            . (!empty($f['help']) ? e($f['help']) : '')
            . (isset($f['effective']) && (string) $f['effective'] !== '' ? '<span class="f-eff">' . e(__('Wirksam:')) . ' <strong>' . e((string) $f['effective']) . '</strong></span>' : '')
            . '</p>' : '';
        $describedBy = trim(($hasHelp ? "$id-h " : '') . ($err ? "$id-e" : ''));
        $aria = ($describedBy ? ' aria-describedby="' . $describedBy . '"' : '') . ($err ? ' aria-invalid="true"' : '') . ($req ? ' required' : '');
        $errHtml = $err ? '<p class="f-error" id="' . $id . '-e">' . e($err) . '</p>' : '';
        $width = ($f['width'] ?? 'full') === 'half' ? ' f--half' : '';
        $ph = !empty($f['placeholder']) ? ' placeholder="' . e($f['placeholder']) . '"' : '';

        if (!empty($f['expose_item'])) {
            return self::renderExposeItem($f, $value, $id, $inputName);
        }

        if ($type === 'blocks') {
            return \Core\Data\EntryBlocks::renderInput($f, $inputName, $value, $errors, $p, $label, $errHtml);
        }

        if ($type === Hotspots::TYPE) {
            return Hotspots::renderInput($f, $value, $errors, $prefix, $path, $label);
        }

        if ($type === 'hidden') {
            return '<input type="hidden" name="' . $inputName . '" value="' . e(is_scalar($value) ? (string) $value : '') . '">';
        }

        if ($type === 'repeater' || $type === 'group') {
            // Gruppe mit altem Einzelwert (Feld war früher Text): als erste Zeile übernehmen
            $items = is_array($value) ? $value : ($type === 'group' && is_scalar($value) && trim((string) $value) !== '' ? [[($f['fields'][0]['name'] ?? '') => (string) $value]] : []);
            return self::renderRepeater($f, $items, $errors, $inputName, $p, $label, $errHtml);
        }

        if ($type === 'listtemplate') {
            return \Core\Blocks\ListTemplates::renderInput($f, $inputName, is_scalar($value) ? (string) $value : '', $label, $help, isset($f['_table']) ? (string) $f['_table'] : null);
        }

        if ($type === 'datafields') {
            // Felder aller Tabellen; das Skript blendet nur die der gewählten Tabelle ein (data-table)
            $sel = array_map('strval', is_array($value) ? $value : []);
            $h = '<fieldset class="f f--multi f--datafields' . $width . '" data-datafields><legend>' . $label . '</legend>'
                . '<input type="hidden" name="' . $inputName . '[]" value=""><div class="f-multi">';
            // 'types' => ['number', …]: nur Felder dieser Typen (z. B. Zahlenfelder als Reihen im Block „Diagramm“)
            $types = isset($f['types']) ? (array) $f['types'] : null;
            foreach (\Core\Data\Tables::content() as $t) {
                if ($types !== null) {
                    $opts = array_column(array_filter($t['fields'], fn($tf) => in_array($tf['type'], $types, true)), 'label', 'name');
                } else {
                    $opts = ['_title' => (\Core\Data\Tables::field($t, $t['settings']['title_field'])['label'] ?? 'Titel') . ' (Titel, verlinkt)'];
                    if (\Core\Data\Calendar::enabled($t)) $opts['_when'] = __('Termin (Datum, Uhrzeit, Wiederholung)');
                    foreach ($t['fields'] as $tf) {
                        if ($tf['name'] !== $t['settings']['title_field']) $opts[$tf['name']] = $tf['label'];
                    }
                    // Netzwerk: Zusatzfelder dieser Website (geteilte Tabellen) – gekennzeichnet
                    foreach ((array) ($t['site_fields'] ?? []) as $sf) if (!isset($opts[$sf['name']])) $opts[$sf['name']] = \Core\Data\Network::siteLabel($sf);
                    $opts['published_at'] = 'Veröffentlicht am';
                }
                foreach ($opts as $k => $l) {
                    $v = $t['handle'] . '.' . $k;
                    $h .= '<label class="f-check" data-table="' . e($t['handle']) . '"><input type="checkbox" name="' . $inputName . '[]" value="' . e($v) . '"'
                        . (in_array($v, $sel, true) ? ' checked' : '') . '> <span>' . e($l) . '</span></label>';
                }
            }
            return $h . '</div>' . $help . $errHtml . '</fieldset>';
        }

        if ($type === 'multiselect' && !empty($f['free'])) {
            // Schlagworte (Core\Data\Tags): Chips mit Vorschlägen und „Meinten Sie …?“ (resources/js/_tags.js); ohne JavaScript
            // Ankreuzfelder der vorhandenen Schlagworte plus Textfeld für neue (kommagetrennt)
            $sel = array_values(array_filter(array_map('strval', is_array($value) ? $value : [])));
            $opts = array_keys(self::options($f));
            $all = array_values(array_unique(array_merge($sel, $opts)));
            $h = '<fieldset class="f f--multi f--tags' . $width . ($err ? ' f--error' : '') . '" data-tags' . ($describedBy ? ' aria-describedby="' . $describedBy . '"' : '') . '><legend>' . $label . '</legend>'
                . '<input type="hidden" name="' . $inputName . '[]" value="">'
                . '<div class="f-multi f-tags__list" data-tags-list>';
            foreach ($all as $k) {
                $h .= '<label class="f-check"><input type="checkbox" name="' . $inputName . '[]" value="' . e($k) . '"' . (in_array($k, $sel, true) ? ' checked' : '') . '> <span>' . e($k) . '</span></label>';
            }
            return $h . '</div><label class="f-tags__new"><span>' . e(__('Neue Schlagworte (durch Komma getrennt)')) . '</span><input type="text" name="' . $inputName . '[]" value="" autocomplete="off" data-tags-new></label>'
                . $help . $errHtml . '</fieldset>';
        }

        if ($type === 'multiselect') {
            $sel = array_map('strval', is_array($value) ? $value : []);
            $rel = !empty($f['relation']) ? ' data-relation="' . e($f['relation']['create']) . '" data-singular="' . e($f['relation']['singular']) . '" data-name="' . e($inputName) . '[]"'
                . self::pickerAttrs($f['relation']) : '';
            $opts = self::options($f);
            // Verknüpfungen: gewählte zuerst in gespeicherter Reihenfolge (Chips im Skript, Reihenfolge = Pivot-Spalte sort)
            if ($rel) $opts = array_replace(array_intersect_key(array_flip($sel), $opts), $opts);
            $past = array_flip(array_map('strval', (array) ($f['past'] ?? [])));   // vergangene Termine (Entries::calendarChoices)
            $h = '<fieldset class="f f--multi' . ($rel ? ' f--relation' : '') . $width . ($err ? ' f--error' : '') . '"' . $rel . ($describedBy ? ' aria-describedby="' . $describedBy . '"' : '') . '><legend>' . $label . '</legend>'
                . '<input type="hidden" name="' . $inputName . '[]" value="">';
            // Lange Listen: Filterfeld (resources/js/admin.js, data-multi-filter); Kalender-Ziele: „Auch vergangene zeigen“ (nur CSS)
            if (count($opts) > 12 || $past) {
                $h .= '<div class="f-multi__tools">' . (count($opts) > 12 ? '<input type="search" class="f-multi__q" data-multi-filter placeholder="' . e(__('Filtern …')) . '" aria-label="' . e(__('{label} filtern', ['label' => strip_tags($label)])) . '">' : '')
                    . ($past ? '<label class="f-check f-multi__past"><input type="checkbox"> <span>' . e(__('Auch vergangene zeigen')) . '</span></label>' : '') . '</div>';
            }
            $h .= '<div class="f-multi">';
            foreach ($opts as $k => $l) {
                $h .= '<label class="f-check' . (isset($past[(string) $k]) ? ' f-check--past' : '') . '"><input type="checkbox" name="' . $inputName . '[]" value="' . e((string) $k) . '"'
                    . (in_array((string) $k, $sel, true) ? ' checked' : '') . '> <span>' . e((string) $l) . '</span></label>';
            }
            return $h . '</div>' . self::optSrcTools($f) . $help . $errHtml . '</fieldset>';
        }

        if ($type === 'entrypick') {
            return \Core\Data\EntryPick::render($f, $value, $id, $inputName, $label, $help, $errHtml, $describedBy, $width);
        }

        if ($type === 'pages') {
            return PagePicker::render($f, $value, $id, $inputName, $label, $help, $errHtml, $describedBy, $width);
        }

        if ($type === 'bool') {
            return '<div class="f f--bool' . $width . '"><input type="hidden" name="' . $inputName . '" value="0">'
                . '<label class="f-check"><input type="checkbox" id="' . $id . '" name="' . $inputName . '" value="1"'
                . ($value ? ' checked' : '') . $aria . '> <span>' . $label . '</span></label>' . $help . $errHtml . '</div>';
        }

        if ($type === 'recurrence') {
            // Wiederholung: Regel-Editor (resources/js/_rrule.js) über dem Rohfeld „Erweitert“ – ohne JavaScript bleibt das Rohfeld
            $start = !empty($f['start_field']) ? $prefix . '[' . $f['start_field'] . ']' : '';
            $allDay = !empty($f['all_day_field']) ? $prefix . '[' . $f['all_day_field'] . ']' : '';
            return '<fieldset class="f f--rrule' . $width . ($err ? ' f--error' : '') . '" data-rrule data-start="' . e($start) . '" data-allday="' . e($allDay) . '"'
                . ($describedBy ? ' aria-describedby="' . $describedBy . '"' : '') . '><legend>' . $label . '</legend>'
                . '<div class="rr" data-rrule-ui hidden></div>'
                . '<details class="rr-adv"' . ($err ? ' open' : '') . '><summary>' . e(__('Erweiterte Wiederholung (RRULE)')) . '</summary>'
                . '<label class="rr-adv__label" for="' . $id . '">' . e(__('Regel, optional zweite Zeile „EXDATE:“ mit Ausnahmen (JJJJ-MM-TT, durch Komma getrennt)')) . '</label>'
                . '<textarea id="' . $id . '" name="' . $inputName . '" rows="2" spellcheck="false" autocomplete="off" placeholder="FREQ=WEEKLY;BYDAY=MO;UNTIL=20261231" data-rrule-raw>' . e(is_scalar($value) ? (string) $value : '') . '</textarea></details>'
                . $help . $errHtml . '</fieldset>';
        }

        $v = is_scalar($value) ? (string) $value : '';
        // Rich-Text-Feld, das früher mehrzeiliger Text war ('from_text' => true): alter Klartext erscheint im Editor als Absätze;
        // gespeichert bleibt er unverändert, bis jemand den Text bearbeitet (das versteckte Feld behält den alten Wert)
        $shown = $type === 'richtext' && !empty($f['from_text']) && trim($v) !== '' && \is_plain_text($v) ? \text_to_rich($v) : $v;
        $control = match ($type) {
            'textarea' => '<textarea id="' . $id . '" name="' . $inputName . '" rows="' . ($f['rows'] ?? 4) . '"' . $aria . $ph . '>' . e($v) . '</textarea>',
            'richtext', 'inline' => '<div class="rte" data-mode="' . $type . '"' . self::profileAttr($f) . '><div class="rte-bar" role="toolbar" aria-label="Formatierung">'
                . '</div><div class="rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="' . $id . '-l">' . $shown . '</div>'
                . '<input type="hidden" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '"></div>',
            'select' => !empty($f['relation'])
                ? '<span class="f-relselect" data-relation="' . e($f['relation']['create']) . '" data-singular="' . e($f['relation']['singular']) . '"' . self::pickerAttrs($f['relation']) . '>' . self::renderSelect($id, $inputName, self::options($f), $v, $aria, !$req) . '</span>'
                : (!empty($f['tiles']) || !empty($f['previews']) ? self::renderTiles($id, $inputName, self::options($f), (array) ($f['tiles'] ?? []), $v, $aria, (array) ($f['previews'] ?? [])) : self::renderSelect($id, $inputName, self::options($f), $v, $aria, !$req) . self::optSrcTools($f)),
            'color' => !empty($f['transparent'])
                ? '<span class="f-color' . ($v === 'transparent' ? ' is-transparent' : '') . '"><input type="color" value="' . e($v && $v !== 'transparent' ? $v : '#FFFFFF') . '" aria-hidden="true" tabindex="-1" data-color-for="' . $id . '">'
                    . '<input type="text" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '" maxlength="11" pattern="#[0-9A-Fa-f]{6}|transparent" spellcheck="false"' . $aria . '>'
                    . '<label class="f-color__none"><input type="checkbox" data-color-none="' . $id . '"' . ($v === 'transparent' ? ' checked' : '') . '> ' . e(__('Transparent')) . '</label></span>'
                : '<span class="f-color"><input type="color" value="' . e($v ?: '#000000') . '" aria-hidden="true" tabindex="-1" data-color-for="' . $id . '">'
                    . '<input type="text" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '" maxlength="7" pattern="#[0-9A-Fa-f]{6}" spellcheck="false"' . $aria . '></span>',
            'icon' => Icons::picker($id, $inputName, $v, ['optional' => !$req, 'attrs' => $aria]),
            'geo' => self::renderGeo($id, $inputName, $v, $aria, $f),
            'iban' => '<input type="text" id="' . $id . '" name="' . $inputName . '" value="' . e($v !== '' ? Iban::format($v) : '') . '" maxlength="42" autocomplete="off" spellcheck="false" autocapitalize="characters" placeholder="DE00 0000 0000 0000 0000 00" data-iban' . $aria . '>',
            'datetime' => self::datetimeInput($f, $id, $inputName, $v, $aria, $prefix),
            'page' => self::renderSelect($id, $inputName, self::pageOptions(), $v, $aria, true),
            // Sammlung: Auswahl + Mediathek öffnen (anlegen, füllen, übernehmen – CMSMedia.pickCollection, resources/js/admin.js)
            'collection' => '<div class="col-field">' . self::renderSelect($id, $inputName, array_column(Media::collections(), 'name', 'id'), $v, $aria, true)
                . '<button type="button" class="btn btn--small" data-col-pick' . (($f['kind'] ?? '') === 'file' ? ' data-kind="file"' : '') . '>' . e(__('Medien öffnen …')) . '</button></div>',
            'datatable' => self::renderSelect($id, $inputName, array_column(!empty($f['inbox']) ? array_values(array_filter(\Core\Data\Tables::all(),
                fn($t) => !\Core\Data\Tables::isInbox($t) || \Core\Data\Inbox::available())) : \Core\Data\Tables::content(), 'name', 'handle'), $v, $aria . ' data-datatable', !$req),
            'datafield' => self::renderDataField($id, $inputName, $v, $aria, $f),
            'mediatext' => self::renderMediaText($id, $inputName, $value, $aria, $f),
            'media', 'file' => '<div class="media-field" data-accept="' . ($type === 'media' ? (($f['accept'] ?? '') === 'visual' ? 'visual' : 'image') : 'file') . '">'
                . '<input type="hidden" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '">'
                . '<div class="media-field-preview">' . self::mediaPreview($v === '' ? null : (int) $v) . '</div>'
                . '<div class="mf-actions"><button type="button" class="btn btn--small" data-media-pick>' . e(__('Auswählen …')) . '</button>'
                . '<button type="button" class="btn btn--small btn--ghost mf-clear" data-media-clear title="' . e(__('Entfernen')) . '">' . icon('trash') . '<span class="sr-only">' . e(__('Entfernen')) . '</span></button></div></div>',
            'link' => !empty($f['pick']) && $f['pick'] === 'entry' ? self::renderEntryLink($f, $id, $inputName, $v) : self::renderLink($id, $inputName, $v, $aria . $ph),
            'secret' => '<input type="password" id="' . $id . '" name="' . $inputName . '" value="" autocomplete="new-password"'
                . ' placeholder="' . ($v !== '' ? '•••••••• (gespeichert – leer lassen = unverändert)' : '') . '"' . $aria . '>',
            default => '<input type="' . match ($type) {
                'email' => 'email', 'tel' => 'tel', 'url' => 'url', 'number' => 'number', 'date' => 'date', 'time' => 'time', default => 'text'
            } . '" id="' . $id . '" name="' . $inputName . '" value="' . e($v) . '"' . $aria . $ph
                . ($type === 'link' ? ' list="cms-links"' : '')
                // Vorschläge ('suggest' => [Text, …]): eigene Liste je Feld (Funktionen je Person, Core\Data\Roles) – freie Eingabe bleibt
                . ($type === 'text' && !empty($f['suggest']) ? ' list="' . $id . '-dl" autocomplete="off"' : '')
                // Zahlen: Dezimalwerte erlauben (sonst meldet der Browser „0.4“ als ungültig); eigene Schrittweite per 'step'
                . ($type === 'number' ? ' step="' . e((string) ($f['step'] ?? 'any')) . '"' : '')
                // Höchstlänge: kurze Felder (< 40 Zeichen) begrenzt der Browser selbst, ohne Zähler; längere zeigen „n/max“ (admin.js initCounters)
                . (!empty($f['max']) ? ((int) $f['max'] < 40 ? ' maxlength="' . (int) $f['max'] . '"' : ' data-max="' . (int) $f['max'] . '"') : '')
                // Schmale Felder (Kürzel, Vorwahl, Zahlen): feste Breite statt ganzer Spalte (admin.css .f-in--short)
                . ((!empty($f['max']) && (int) $f['max'] <= 12) || $type === 'number' ? ' class="f-in--short"' : '') . '>',
        };
        // Zahl mit Einheit (Core\Data\Units): Einheit neben dem Eingabefeld, z. B. „€“, „kg“
        if ($type === 'number' && ($unitLabel = \Core\Data\Units::label($f)) !== '') $control = '<span class="f-unit">' . $control . '<span class="f-unit__u">' . e($unitLabel) . '</span></span>';

        if ($type === 'text' && !empty($f['suggest'])) {
            $control .= '<datalist id="' . $id . '-dl">' . implode('', array_map(fn($o) => '<option value="' . e((string) $o) . '"></option>', array_slice((array) $f['suggest'], 0, 60))) . '</datalist>';
        }
        // Kompakte Felder: in Einstellungslisten (renderGroups) Beschriftung links, Feld rechts in derselben Zeile
        $inline = in_array($type, ['select', 'number', 'color', 'date', 'time', 'datetime', 'text', 'email', 'tel', 'secret', 'iban'], true) && empty($f['relation']) ? ' f--inline' : '';
        return '<div class="f' . $width . $inline . ($err ? ' f--error' : '') . '"><label for="' . $id . '" id="' . $id . '-l">' . $label . '</label>'
            . $control . $help . $errHtml . '</div>';
    }

    /**
     * Link: Eingabefeld (Adresse von Hand) + „Auswählen …“ (Linkauswahl, resources/js/_links.js) + lesbare Anzeige des Ziels.
     * Werte: https://…, mailto:, tel:, #anker, /pfad, Sonderziele des Themes, stabile Verweise page:12, entry:news:5, media:9 (Core\Links).
     */
    public static function renderLink(string $id, string $name, string $v, string $attrs = ''): string
    {
        // Ziel gewählt: nur die lesbare Zeile (Art, Titel, Pfad, „Ändern“, ×) – Eingabe und „Auswählen …“ erst ohne Ziel (resources/js/_links.js)
        return '<div class="f-link' . (trim($v) !== '' ? ' is-set' : '') . '" data-link-field><div class="f-link__row">'
            . '<input type="text" id="' . $id . '" name="' . $name . '" value="' . e($v) . '" list="cms-links" autocomplete="off" spellcheck="false"' . $attrs . '>'
            . '<button type="button" class="btn btn--small" data-link-pick aria-haspopup="dialog">' . e(__('Auswählen …')) . '</button></div>'
            . self::linkChip($v) . '</div>';
    }

    /**
     * Link-Feld als Eintragsauswahl ('pick' => 'entry'): kein Link-Dialog und kein Rohwert, sondern das Auswahlfenster für Einträge
     * (resources/js/_picker.js) – Tabelle aus einem Nachbarfeld ('table_from', z. B. 'table' des Blocks) bzw. fest ('table').
     * Wert bleibt „entry:tabelle:id“ (wie beim Link-Feld), angezeigt wird der Titel des Eintrags.
     */
    private static function renderEntryLink(array $f, string $id, string $name, string $v): string
    {
        return '<div class="f-link f-link--entry" data-entry-link data-table-from="' . e((string) ($f['table_from'] ?? '')) . '" data-table="' . e((string) ($f['table'] ?? '')) . '"'
            . ' data-picker-base="' . e(url('/admin/api/picker/')) . '">'
            . '<input type="hidden" id="' . $id . '" name="' . $name . '" value="' . e($v) . '">'
            . self::linkChip($v)
            . '<button type="button" class="btn btn--small" data-entry-link-pick aria-haspopup="dialog">' . e((string) ($f['pick_label'] ?? __('Eintrag wählen …'))) . '</button></div>';
    }

    /** Anzeige des gewählten Linkziels (Art · Titel · Adresse) mit Entfernen-Knopf */
    public static function linkChip(string $v): string
    {
        if (trim($v) === '') return '<p class="f-link__chip" data-link-chip hidden></p>';
        try {
            $d = Links::describe($v);
        } catch (\Throwable) {
            $d = ['type' => __('Adresse'), 'label' => $v, 'href' => $v, 'missing' => false, 'kind' => 'url'];
        }
        // Tooltip mit dem ganzen Ziel – in schmalen Spalten werden Titel und Pfad gekürzt
        $tip = $d['type'] . ': ' . $d['label'] . ($d['href'] !== '' && $d['href'] !== $d['label'] ? ' – ' . $d['href'] : '');
        return '<p class="f-link__chip' . ($d['missing'] ? ' is-missing' : '') . '" data-link-chip data-kind="' . e($d['kind']) . '" title="' . e($tip) . '">'
            . '<span class="f-link__type">' . e($d['type']) . '</span> <span class="f-link__label" data-link-pick>' . e($d['label']) . '</span>'
            . ($d['href'] !== '' && $d['href'] !== $d['label'] && $d['kind'] !== 'url' ? ' <span class="f-link__href">' . e($d['href']) . '</span>' : '')
            . ($d['missing'] ? ' <span class="f-link__warn">' . e(__('Ziel nicht gefunden – bitte neu wählen')) . '</span>' : '')
            . ' <button type="button" class="f-link__edit" data-link-pick aria-haspopup="dialog">' . e(__('Ändern')) . '</button>'
            . '<button type="button" class="f-link__clear" data-link-clear aria-label="' . e(__('Link entfernen')) . '" title="' . e(__('Link entfernen')) . '">×</button></p>';
    }

    /** Ort: Koordinaten + Adresssuche + Karte zum Klicken (MapLibre über den eigenen Proxy) */
    private static function renderGeo(string $id, string $name, string $v, string $aria, array $f): string
    {
        $cfg = [
            'style' => Maps::styleUrl(), 'lib' => Maps::lib(), 'css' => asset('vendor/maplibre/maplibre-gl.css'),
            'geocode' => url('/admin/api/geocode'), 'address' => array_values((array) ($f['address_fields'] ?? [])),
        ];
        return '<div class="geo" data-geo="' . e(json_encode($cfg, JSON_UNESCAPED_SLASHES)) . '">'
            . '<div class="geo-row"><input type="text" id="' . $id . '" name="' . $name . '" value="' . e($v) . '" placeholder="51.1634, 10.4477" inputmode="decimal" spellcheck="false" autocomplete="off"' . $aria . '>'
            . '<button type="button" class="btn btn--small" data-geo-clear>' . e(__('Entfernen')) . '</button></div>'
            . '<div class="geo-row geo-search"><input type="search" data-geo-q placeholder="' . e(__('Adresse suchen, z. B. Hauptstraße 1, Musterstadt')) . '" aria-label="' . e(__('Adresse suchen')) . '">'
            . '<button type="button" class="btn btn--small" data-geo-find>' . e(__('Suchen')) . '</button></div>'
            . '<ul class="geo-results" data-geo-results hidden></ul>'
            . '<div class="geo-map" data-geo-map role="application" aria-label="' . e(__('Karte: klicken, um den Ort zu setzen')) . '"></div>'
            . '<p class="geo-status" data-geo-status aria-live="polite"></p></div>';
    }

    /** Feldauswahl gruppiert nach Tabelle (optgroup data-table); System-Sortierungen optional */
    private static function renderDataField(string $id, string $name, string $v, string $aria, array $f): string
    {
        $h = '<select id="' . $id . '" name="' . $name . '"' . $aria . ' data-datafield><option value="">' . e($f['empty_label'] ?? '– keine –') . '</option>';
        // 'entry' => true: nur Felder der Tabelle dieser Detailseiten-Vorlage (Fields::$binding bzw. Vorschau-Eintrag), z. B. Einstieg mit Quelle „Eintrag“
        $only = !empty($f['entry']) ? (self::$binding['table'] ?? app()->entry['table'] ?? null) : null;
        foreach ($only ? [$only] : \Core\Data\Tables::content() as $t) {
            $opts = [];
            // 'special' => ['_none', '_chapter', '_when']: „nichts“, Kapitelnummer (Wissen), Termin (Kalender) – nur, wo es sie gibt
            foreach ((array) ($f['special'] ?? []) as $sp) {
                if ($sp === '_none') $opts['_none'] = '– nichts –';
                elseif ($sp === '_chapter' && \Core\Data\Knowledge::is($t)) $opts['_chapter'] = 'Kapitelnummer („Kapitel 2.1“)';
                elseif ($sp === '_when' && \Core\Data\Calendar::enabled($t)) $opts['_when'] = 'Termin (Datum und Uhrzeit)';
            }
            if (!empty($f['system'])) {
                $opts += ['sort' => 'Manuelle Reihenfolge', 'published_at' => 'Veröffentlicht am', 'created_at' => 'Angelegt am'];
            }
            // 'types' => ['media', 'text', '_title', '_url', …]: nur Felder dieser Typen (Zuordnung, z. B. Block „Partner & Logos“)
            $types = isset($f['types']) ? (array) $f['types'] : null;
            if ($types !== null) {
                if (in_array('_title', $types, true)) $opts['_title'] = 'Titel des Eintrags';
                if (in_array('_url', $types, true) && ($t['settings']['route'] ?? '') !== '') $opts['_url'] = 'Adresse der Detailseite';
            }
            foreach ($t['fields'] as $tf) {
                if ($types !== null ? in_array($tf['type'], $types, true) : !in_array($tf['type'], ['richtext', 'textarea', 'media', 'file'], true)) $opts[$tf['name']] = $tf['label'];
            }
            // Netzwerk: Zusatzfelder dieser Website (geteilte Tabellen) – gekennzeichnet
            foreach ((array) ($t['site_fields'] ?? []) as $sf) {
                if (isset($opts[$sf['name']])) continue;
                if ($types !== null ? in_array($sf['type'], $types, true) : !in_array($sf['type'], ['richtext', 'textarea'], true)) $opts[$sf['name']] = \Core\Data\Network::siteLabel($sf);
            }
            $h .= '<optgroup label="' . e($t['name']) . '" data-table="' . e($t['handle']) . '">';
            foreach ($opts as $k => $l) {
                $val = $t['handle'] . '.' . $k;
                $h .= '<option value="' . e($val) . '"' . ($val === $v ? ' selected' : '') . '>' . e($l) . '</option>';
            }
            $h .= '</optgroup>';
        }
        return $h . '</select>';
    }

    /**
     * Auswahl als Kacheln mit Mini-Raster ('tiles' => [Wert => [Gewichte je Spalte]], z. B. Layout-Raster): Schaltflächen setzen das
     * (ausgeblendete) Auswahlfeld, das weiter gesendet wird – resources/js/_tiles.js. Ohne JavaScript bleibt das Auswahlfeld sichtbar.
     */
    /** Auswahl als Kacheln: 'tiles' (Spalten-Raster, z. B. Layout) oder 'previews' (Schemabild je Wert, Core\Blocks\VariantPreview) */
    private static function renderTiles(string $id, string $name, array $opts, array $tiles, string $v, string $aria, array $previews = []): string
    {
        $h = '<div class="f-tiles' . ($previews ? ' f-tiles--previews' : '') . '" data-tiles="' . $id . '" role="group">';
        foreach ($opts as $k => $l) {
            $k = (string) $k;
            if (isset($previews[$k])) {
                $pic = \Core\Blocks\VariantPreview::svg((string) $previews[$k]);
            } else {
                $cols = '';
                foreach ((array) ($tiles[$k] ?? [1]) as $w) $cols .= '<span class="f-tile__c f-tile__c--w' . max(1, min(4, (int) $w)) . '"></span>';
                $pic = '<span class="f-tile__grid" aria-hidden="true">' . $cols . '</span>';
            }
            $h .= '<button type="button" class="f-tile" data-value="' . e($k) . '" aria-pressed="' . ($k === $v ? 'true' : 'false') . '" title="' . e((string) $l) . '">'
                . $pic . '<span class="f-tile__label">' . e((string) $l) . '</span></button>';
        }
        $h .= '</div>';
        // Schemabilder: zugeklappt nur die gewählte Variante als Zeile („Ändern“ klappt die Kacheln auf) – spart Platz in der Seitenleiste
        if ($previews) {
            $cur = isset($opts[$v]) ? $v : (string) array_key_first($opts);
            $h = '<details class="f-vpick"><summary class="f-vpick__sum"><span class="f-vpick__cur">'
                . (isset($previews[$cur]) ? \Core\Blocks\VariantPreview::svg((string) $previews[$cur]) : '')
                . '<span class="f-vpick__lbl">' . e((string) ($opts[$cur] ?? '')) . '</span></span><span class="f-vpick__chg">' . e(__('Ändern')) . '</span></summary>' . $h . '</details>';
        }
        return $h . '<div class="f-tiles__select">' . self::renderSelect($id, $name, $opts, $v, $aria, false) . '</div>';
    }

    /**
     * Auswahl aus einer Liste (Core\Data\OptionSource, options_from): „+ … neu“ und „Liste bearbeiten“ am Feld – nur in der Verwaltung
     * und mit Recht auf die Liste; resources/js/_optsrc.js öffnet beides im Dialog und lädt danach die Möglichkeiten neu.
     */
    private static function optSrcTools(array $f): string
    {
        $src = (string) ($f['options_from'] ?? '');
        if ($src === '' || !app()->auth->check() || !str_starts_with((string) (app()->request->path ?? ''), '/admin') || !can('data.edit', $src)) return '';
        $st = \Core\Data\Tables::findContent($src);
        if (!$st) return '';
        $sing = (string) ($st['singular'] ?? $st['name']);
        return '<span class="f-optsrc" data-optsrc="' . e($src) . '" data-optsrc-api="' . e(url('/admin/api/optionen/' . $src)) . '">'
            . '<a class="adm-btn adm-btn--small adm-btn--ghost" data-optsrc-new href="' . e(url('/admin/data/' . $src . '/new')) . '">+ ' . e(__('{singular} neu', ['singular' => $sing])) . '</a>'
            . '<a class="adm-btn adm-btn--small adm-btn--ghost" data-optsrc-list href="' . e(url('/admin/data/' . $src)) . '">' . e(__('Liste bearbeiten')) . '</a></span>';
    }

    private static function renderSelect(string $id, string $name, array $opts, string $v, string $aria, bool $empty): string
    {
        $h = '<select id="' . $id . '" name="' . $name . '"' . $aria . '>' . ($empty && !array_key_exists('', $opts) ? '<option value="">– keine Auswahl –</option>' : '');   // eigene Leer-Option („Automatisch“) ersetzt den Platzhalter
        foreach ($opts as $k => $l) {
            $h .= '<option value="' . e((string) $k) . '"' . ((string) $k === $v ? ' selected' : '') . '>' . e((string) $l) . '</option>';
        }
        return $h . '</select>';
    }

    private static function renderRepeater(array $f, array $items, array $errors, string $inputName, string $p, string $label, string $errHtml): string
    {
        $sub = $f['fields'] ?? [];
        $itemLabel = $f['item_label'] ?? 'Eintrag';
        $title = $f['title_field'] ?? ($sub[0]['name'] ?? null);
        $renderItem = function (array $item, string $idx) use ($f, $sub, $errors, $inputName, $p, $itemLabel, $title) {
            // 'rows' => true: kompakte Zeile ohne Kopf (beschriftete Mehrfachfelder, Core\Combo) – Unterfelder nebeneinander, Entfernen am Ende
            if (!empty($f['rows'])) {
                return '<div class="rep-item rep-row" data-index="' . e($idx) . '"><span class="rep-title" hidden></span>'
                    . '<div class="rep-fields rep-row__fields">' . self::renderForm($sub, $item, $errors, $inputName . '[' . $idx . ']', "$p.$idx") . '</div>'
                    . '<div class="rep-tools rep-row__tools"><button type="button" class="icon-btn icon-btn--danger" data-rep="remove" aria-label="' . e(__('{item} entfernen', ['item' => $itemLabel])) . '" title="' . e(__('{item} entfernen', ['item' => $itemLabel])) . '">' . icon('trash') . '</button></div></div>';
            }
            $head = $title && isset($item[$title]) && is_scalar($item[$title]) && $item[$title] !== '' ? strip_tags((string) $item[$title]) : $itemLabel;
            // Titelfeld ist ein Verweis (page:/entry:/media:) → Name des Ziels statt der Kennung, z. B. Name der gewählten Person
            if ($title && \Core\Links::isRef((string) ($item[$title] ?? ''))) {
                $ref = \Core\Links::describe((string) $item[$title]);
                $head = !$ref['missing'] && $ref['label'] !== '' ? $ref['label'] : $itemLabel;
                // Zweite Angabe der Zeile (z. B. Funktion an dieser Stelle) dahinter
                foreach ($sub as $sf) if (($sf['name'] ?? '') !== $title && in_array($sf['type'] ?? '', ['text', 'inline'], true) && trim((string) ($item[$sf['name']] ?? '')) !== '') { $head .= ' – ' . strip_tags((string) $item[$sf['name']]); break; }
            }
            if (isset($item['tag']) && $title === 'tag') {
                $head = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 0 => 'Sonntag'][(int) $item['tag']] ?? $head;
            }
            $head = mb_strimwidth(html_entity_decode($head), 0, 60, '…');
            // Einklappbar: Kopfzeile mit Titel + Kurzinfo (Status, Zeitraum, Bild – per JS aus den Feldern)
            $hasErr = (bool) array_filter(array_keys($errors), fn($k) => str_starts_with((string) $k, "$p.$idx."));
            return '<fieldset class="rep-item" data-index="' . $idx . '"' . ($hasErr ? ' data-open' : '') . '><legend>'
                . '<button type="button" class="rep-toggle" data-rep="toggle" aria-expanded="true"><span class="rep-chev" aria-hidden="true"></span><span class="rep-title">' . e($head) . '</span></button></legend>'
                . '<span class="rep-meta" data-rep-meta aria-hidden="true"></span>'
                . '<div class="rep-tools">' . (!empty($f['preview']) ? '<button type="button" class="icon-btn rep-pv" data-rep="preview" aria-label="' . e(__('Vorschau dieses Eintrags')) . '" title="' . e(__('Vorschau dieses Eintrags')) . '">◉</button>' : '')
                . '<button type="button" class="icon-btn" data-rep="up" aria-label="Nach oben">↑</button>'
                . '<button type="button" class="icon-btn" data-rep="down" aria-label="Nach unten">↓</button>'
                . '<button type="button" class="icon-btn icon-btn--danger" data-rep="remove" aria-label="Eintrag entfernen">✕</button></div>'
                . '<div class="rep-fields">' . self::renderForm($sub, $item, $errors, $inputName . '[' . $idx . ']', "$p.$idx") . '</div></fieldset>';
        };

        // Marker „Feld im Formular“ (wie bei Blöcken): leere Liste wird als leer gespeichert statt als „unverändert“
        $h = '<div class="f f--repeater"><input type="hidden" name="' . e($inputName) . '[_]" value=""><div class="rep" data-name="' . e($inputName) . '">'
            . '<div class="rep-head"><span class="f-label">' . $label . '</span>'
            . (count($items) > 1 && empty($f['rows']) ? ' <button type="button" class="adm-link rep-all" data-rep="all">' . e(__('Alle aufklappen')) . '</button>' : '')
            . (!empty($f['help']) ? '<p class="f-help">' . e($f['help']) . '</p>' : '') . '</div><div class="rep-items">';
        foreach (array_values($items) as $i => $item) {
            $h .= $renderItem(is_array($item) ? $item : [], (string) $i);
        }
        // Mehrfachauswahl ('pick_many' => Name des Bildfeldes der Zeile): je gewähltem Bild eine neue Zeile (resources/js/admin.js initRepeaters)
        $many = '';
        if (!empty($f['pick_many'])) {
            $mf = array_values(array_filter((array) ($f['fields'] ?? []), fn($x) => ($x['name'] ?? '') === $f['pick_many']))[0] ?? [];
            $files = ($mf['type'] ?? '') === 'file';   // Downloads (Core\Combo): beliebige Dateien
            $many = '<button type="button" class="btn btn--small" data-rep="many" data-rep-sub="' . e((string) $f['pick_many']) . '" data-accept="' . ($files ? 'file' : (($mf['accept'] ?? '') === 'visual' ? 'visual' : 'image')) . '"'
                . (!empty($f['max_items']) ? ' data-max="' . (int) $f['max_items'] . '"' : '') . '>' . icon($files ? 'files' : 'images') . ' ' . e($files ? __('Dateien auswählen …') : __('Bilder auswählen …')) . '</button> ';
        }
        $h .= '</div><template>' . $renderItem([], '__i__') . '</template>' . $many
            . '<button type="button" class="btn btn--small btn--ghost" data-rep="add">+ ' . (($f['add_label'] ?? '') !== '' ? e($f['add_label']) : e($itemLabel) . ' hinzufügen') . '</button>'
            . (($f['type'] ?? '') === 'group' && !empty($f['max']) ? '<p class="f-help">' . e(__('{min}–{max} Einträge', ['min' => (int) ($f['min'] ?? 0), 'max' => (int) $f['max']])) . '</p>' : '')
            . $errHtml . '</div></div>';
        return $h;
    }

    public static function pageOptions(): array
    {
        $o = [];
        // ohne die Seite „Nicht gefunden (404)“ (Core\NotFound) – sie hat keine erreichbare Adresse
        foreach (app()->db->fetchAll('SELECT id, title, slug FROM pages WHERE COALESCE(template_for, \'\') != ? ORDER BY is_home DESC, sort, title', [NotFound::MARK]) as $r) {
            $o[$r['id']] = $r['title'] . ' (/' . ($r['slug'] === 'home' ? '' : $r['slug']) . ')';
        }
        return $o;
    }

    // ------------------------------------------------------------------ Medien + Text (Feldtyp „mediatext“)

    /** Anordnung der Medien: über dem Text, links oder rechts daneben */
    public const MT_POS = ['top', 'left', 'right'];
    /** Breite der Medien neben dem Text */
    public const MT_WIDTH = ['third', 'half'];
    /** Ansicht: untereinander, Raster mit Großansicht, Slider */
    public const MT_VIEW = ['stack', 'grid', 'slider'];
    /** Höchstzahl der Abschnitte („Mehrere Abschnitte“) */
    public const MT_MAX = 30;

    /**
     * Ein Abschnitt von „Medien + Text“: title (Zwischenüberschrift, optional, nur bei mehreren Abschnitten), text (Rich-Text,
     * nie Bilder – Core\Sanitizer), media (IDs vorhandener Bilder/Videos in gewählter Reihenfolge, höchstens 40), pos, width,
     * wrap (Text fließt unter den Medien weiter), view. Nur Text (ohne Medien) ist erlaubt.
     */
    public static function mediaText(mixed $raw): array
    {
        if (is_string($raw)) $raw = json_decode($raw, true);
        $raw = is_array($raw) ? $raw : [];
        $ids = [];
        foreach ((array) ($raw['media'] ?? []) as $id) {
            $id = (int) $id;
            if ($id <= 0 || isset($ids[$id]) || count($ids) >= 40) continue;
            $m = Media::find($id);
            if ($m && (str_starts_with((string) $m['mime'], 'image/') || str_starts_with((string) $m['mime'], 'video/'))) $ids[$id] = true;
        }
        $pick = fn(string $k, array $allowed) => in_array($raw[$k] ?? '', $allowed, true) ? (string) $raw[$k] : $allowed[0];
        $pos = $pick('pos', self::MT_POS);
        return [
            'title' => mb_substr(trim(strip_tags((string) ($raw['title'] ?? ''))), 0, 150),
            'text' => trim(Sanitizer::block((string) ($raw['text'] ?? ''))),
            'media' => array_keys($ids),
            'pos' => $pos,
            'width' => $pick('width', self::MT_WIDTH),
            'wrap' => $pos !== 'top' && in_array($raw['wrap'] ?? false, [true, 1, '1', 'on', 'true'], true),
            'view' => $pick('view', self::MT_VIEW),
            // Bildformat der Bilder: '' = Original, sonst ein Format des Kits (Zuschnitte der Mediathek bzw. Fokuspunkt)
            'ratio' => isset(Media::ratios()[(string) ($raw['ratio'] ?? '')]) ? (string) $raw['ratio'] : '',
            'buttons' => self::mediaTextButtons($raw['buttons'] ?? []),
        ];
    }

    /** Buttons unter dem Text: [label, link (Seite/Eintrag/Datei wie im Link-Dialog oder Adresse), style primary|secondary], höchstens 4 */
    private static function mediaTextButtons(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $b) {
            if (!is_array($b)) continue;
            $label = mb_substr(trim(strip_tags((string) ($b['label'] ?? ''))), 0, 60);
            $link = trim((string) ($b['link'] ?? ''));
            if ($link !== '' && !\Core\Links::isRef($link) && !in_array($link, (array) (app()->theme->def['link_keywords'] ?? []), true)) $link = (string) (Sanitizer::safeHref($link) ?? '');
            if ($label === '' || $link === '') continue;
            $out[] = ['label' => $label, 'link' => $link, 'style' => ($b['style'] ?? '') === 'secondary' ? 'secondary' : 'primary'];
            if (count($out) >= 4) break;
        }
        return $out;
    }

    /**
     * Wert von „Medien + Text“: Liste von Abschnitten (gespeichert als JSON). Nimmt Formular, JSON, eine Liste oder einen einzelnen
     * Abschnitt (frühere Form). Leere Abschnitte fallen weg; $multi = false: nur der erste.
     */
    public static function mediaTextSections(mixed $raw, bool $multi = true): array
    {
        if (is_string($raw)) $raw = json_decode($raw, true);
        if (!is_array($raw) || !$raw) return [];
        $out = [];
        // Ein einzelner Abschnitt (frühere Form) hat eigene Schlüssel; sonst Liste – auch mit Formular-Schlüsseln wie „n5“ (neu hinzugefügt)
        $single = (bool) array_intersect(['title', 'text', 'media', 'pos', 'width', 'wrap', 'view'], array_keys($raw));
        foreach ($single ? [$raw] : array_values($raw) as $sec) {
            if (!is_array($sec)) continue;
            $v = self::mediaText($sec);
            if ($v['title'] === '' && $v['text'] === '' && !$v['media'] && !$v['buttons']) continue;
            if (!$multi) $v['title'] = '';
            $out[] = $v;
            if (!$multi || count($out) >= self::MT_MAX) break;
        }
        return $out;
    }

    /** Eingabe „Medien + Text“: je Abschnitt Text mit Formatierungsleiste, Medienleiste (sortierbar, Mehrfachauswahl), Anordnung; mehrere Abschnitte wie eine Wiederholgruppe (resources/js/admin.js initMediaText) */
    private static function renderMediaText(string $id, string $name, mixed $value, string $aria, array $f): string
    {
        $multi = !empty($f['sections']);
        $secs = self::mediaTextSections($value, $multi) ?: [self::mediaText([])];
        $fattr = ' data-mt-field="' . e((string) ($f['name'] ?? '')) . '"';   // Seitenleiste auf der Website springt hierher (_entry_edit.js focusSection)
        if (!$multi) return '<div class="mt-sections"' . $fattr . '>' . self::renderMediaTextSection($id, $name . '[0]', $secs[0], false, $aria) . '</div>';
        $item = fn(array $sec, string $idx) => '<fieldset class="rep-item mt-sec" data-index="' . $idx . '"><legend>'
            . '<button type="button" class="rep-toggle" data-rep="toggle" aria-expanded="true"><span class="rep-chev" aria-hidden="true"></span><span class="rep-title">' . e($sec['title'] !== '' ? $sec['title'] : __('Abschnitt')) . '</span></button></legend>'
            . '<span class="rep-meta" data-rep-meta aria-hidden="true"></span>'
            . '<div class="rep-tools"><button type="button" class="icon-btn" data-rep="up" aria-label="' . e(__('Nach oben')) . '">↑</button>'
            . '<button type="button" class="icon-btn" data-rep="down" aria-label="' . e(__('Nach unten')) . '">↓</button>'
            . '<button type="button" class="icon-btn icon-btn--danger" data-rep="remove" aria-label="' . e(__('Abschnitt entfernen')) . '">✕</button></div>'
            . '<div class="rep-fields">' . self::renderMediaTextSection($id . '-' . $idx, $name . '[' . $idx . ']', $sec, true, '') . '</div></fieldset>';
        $h = '<div class="mt-sections rep"' . $fattr . ' data-name="' . e($name) . '"><div class="rep-items">';
        foreach ($secs as $i => $sec) $h .= $item($sec, (string) $i);
        return $h . '</div><template>' . $item(self::mediaText([]), '__i__') . '</template>'
            . '<button type="button" class="btn btn--small btn--ghost" data-rep="add">+ ' . e(__('Abschnitt hinzufügen')) . '</button></div>';
    }

    private static function renderMediaTextSection(string $id, string $name, array $v, bool $multi, string $aria): string
    {
        $seg = function (string $key, array $opts, string $label) use ($name, $v): string {
            $h = '<fieldset class="mt-seg" data-mt-' . $key . '><legend>' . e($label) . '</legend><span class="mt-seg__opts">';
            foreach ($opts as $k => $l) {
                $h .= '<label><input type="radio" name="' . e($name) . '[' . $key . ']" value="' . e($k) . '"' . ((string) $v[$key] === $k ? ' checked' : '') . '><span>' . e($l) . '</span></label>';
            }
            return $h . '</span></fieldset>';
        };
        $items = '';
        foreach ($v['media'] as $mid) $items .= self::mediaTextItem($mid, $name);
        // Text über die volle Breite; Medien, Darstellung und Buttons in einer Leiste darunter – je ein aufklappbarer Bereich (admin.js initMediaText)
        $tab = fn(string $key, string $ico, string $label, int $n = -1, bool $hidden = false): string => '<button type="button" class="mt-tab" data-mt-tab="' . $key . '" aria-expanded="false"' . ($hidden ? ' hidden' : '') . '>'
            . icon($ico) . '<span>' . e($label) . '</span>' . ($n >= 0 ? '<span class="mt-tab__n" data-mt-n' . ($n ? '' : ' hidden') . '>' . $n . '</span>' : '') . '</button>';
        return '<div class="mt-field" data-mt data-name="' . e($name) . '">'
            . ($multi ? '<label class="mt-title"><span>' . e(__('Zwischenüberschrift (optional)')) . '</span><input type="text" name="' . e($name) . '[title]" value="' . e($v['title']) . '" maxlength="150" data-mt-title></label>' : '')
            . '<div class="rte" data-mode="richtext"><div class="rte-bar" role="toolbar" aria-label="Formatierung"></div>'
            . '<div class="rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="' . e(__('Text')) . '">' . $v['text'] . '</div>'
            . '<input type="hidden" id="' . e($id) . '" name="' . e($name) . '[text]" value="' . e($v['text']) . '"' . $aria . '></div>'
            . '<div class="mt-tabs">' . $tab('media', 'images', __('Bilder & Videos'), count($v['media'])) . $tab('layout', 'layout', __('Darstellung'), -1, !$v['media'])
            . $tab('buttons', 'link', __('Buttons'), count($v['buttons'])) . '</div>'
            . '<div class="mt-panel" data-mt-panel="media" hidden><div class="mt-field__media"><ul class="mt-list" data-mt-list aria-label="' . e(__('Medien (ziehen zum Sortieren)')) . '">' . $items . '</ul>'
            . '<button type="button" class="btn btn--small" data-mt-pick>' . icon('plus') . ' ' . e(__('Medien hinzufügen …')) . '</button>'
            . '<input type="hidden" name="' . e($name) . '[media][]" value=""></div></div>'
            . '<div class="mt-panel" data-mt-panel="layout" hidden><div class="mt-field__opts" data-mt-opts>'
            . $seg('pos', ['top' => __('Über dem Text'), 'left' => __('Links'), 'right' => __('Rechts')], __('Anordnung'))
            . '<span class="mt-side"' . ($v['pos'] === 'top' ? ' hidden' : '') . ' data-mt-side>'
            . $seg('width', ['third' => '⅓', 'half' => '½'], __('Breite'))
            . '<label class="mt-wrap"><input type="checkbox" name="' . e($name) . '[wrap]" value="1"' . ($v['wrap'] ? ' checked' : '') . '> ' . e(__('Text fließt unter den Medien weiter')) . '</label></span>'
            . $seg('view', ['stack' => __('Untereinander'), 'grid' => __('Raster mit Großansicht'), 'slider' => __('Slider')], __('Ansicht'))
            . $seg('ratio', ['' => __('Original')] + array_combine(array_keys(Media::ratios()), array_map('strval', array_keys(Media::ratios()))), __('Bildformat'))
            . '</div></div>'
            . '<div class="mt-panel" data-mt-panel="buttons" hidden>' . self::renderMediaTextButtons($id, $name, $v['buttons']) . '</div>'
            . '</div>';
    }

    /** Buttons eines Abschnitts: Beschriftung, Ziel (Link-Dialog: Seiten, Einträge, Dokumente – PDFs öffnen im Viewer), Stil */
    private static function renderMediaTextButtons(string $id, string $name, array $buttons): string
    {
        $row = function (array $b, string $k) use ($id, $name): string {
            $n = $name . '[buttons][' . $k . ']';
            return '<div class="mt-btn" data-mt-btn>'
                . '<input type="text" name="' . e($n) . '[label]" value="' . e($b['label'] ?? '') . '" maxlength="60" placeholder="' . e(__('Beschriftung, z. B. Merkblatt öffnen')) . '" aria-label="' . e(__('Beschriftung')) . '">'
                . self::renderLink($id . '-b' . $k, e($n) . '[link]', (string) ($b['link'] ?? ''), ' aria-label="' . e(__('Ziel')) . '" placeholder="' . e(__('Seite, Eintrag, Dokument oder Adresse')) . '"')
                . '<select name="' . e($n) . '[style]" aria-label="' . e(__('Stil')) . '"><option value="primary"' . (($b['style'] ?? '') !== 'secondary' ? ' selected' : '') . '>' . e(__('Hauptbutton')) . '</option>'
                . '<option value="secondary"' . (($b['style'] ?? '') === 'secondary' ? ' selected' : '') . '>' . e(__('Zweitbutton')) . '</option></select>'
                . '<button type="button" class="icon-btn icon-btn--danger" data-mt-btn-remove aria-label="' . e(__('Button entfernen')) . '">✕</button></div>';
        };
        $h = '<div class="mt-btns" data-mt-btns><span class="mt-btns__h">' . e(__('Erscheinen unter dem Text – höchstens vier.')) . '</span><div class="mt-btns__list" data-mt-btn-list>';
        foreach (array_values($buttons) as $i => $b) $h .= $row($b, (string) $i);
        return $h . '</div><template data-mt-btn-tpl>' . $row([], '__b__') . '</template>'
            . '<button type="button" class="btn btn--small btn--ghost" data-mt-btn-add' . (count($buttons) >= 4 ? ' hidden' : '') . '>+ ' . e(__('Button')) . '</button></div>';
    }

    /** Ein Medium in der Leiste von „Medien + Text“ (auch für admin.js: gleiche Struktur) */
    public static function mediaTextItem(int $mid, string $name): string
    {
        $m = Media::find($mid);
        if (!$m) return '';
        $j = Media::toJson($m);
        $thumb = $j['thumb'] ?? null;
        $isVideo = str_starts_with((string) $m['mime'], 'video/');
        return '<li class="mt-item" draggable="true" data-id="' . $mid . '">'
            . ($thumb ? '<img src="' . e($thumb) . '" alt="" loading="lazy">' : '<span class="mt-item__ph">' . icon($isVideo ? 'play-circle' : 'image') . '</span>')
            . ($isVideo ? '<span class="mt-item__badge">' . icon('play-circle') . '</span>' : '')
            . '<span class="sr-only">' . e(Media::displayName($m)) . '</span>'
            . '<input type="hidden" name="' . e($name) . '[media][]" value="' . $mid . '">'
            . '<button type="button" class="mt-item__x" data-mt-remove aria-label="' . e(__('„{name}“ entfernen', ['name' => Media::displayName($m)])) . '">✕</button></li>';
    }

    public static function mediaPreview(?int $id): string
    {
        if (!$id || !($m = Media::find($id))) {
            return '<span class="media-empty">Keine Datei gewählt</span>';
        }
        if (str_starts_with($m['mime'], 'image/')) {
            return '<img src="' . e(Media::url($m, 480)) . '" alt="" width="120" height="' . (int) round(120 * ($m['height'] ?: 1) / max(1, $m['width'])) . '"><span>' . e($m['alt'] ?: $m['original_name']) . '</span>';
        }
        // Video: Poster bzw. automatisches Vorschaubild; fehlt es (ffmpeg vorhanden), lädt die Verwaltung es nach (data-vthumb, _media.js)
        // PDF: 1. Seite als Vorschaubild (pdftoppm), sonst Dateiname
        if (str_starts_with($m['mime'], 'video/') || $m['mime'] === 'application/pdf') {
            $j = Media::toJson($m);
            $label = '<span>' . e(Media::displayName($m)) . ' · ' . e(Media::humanSize((int) $m['size'])) . '</span>';
            if ($j['thumb']) return '<img src="' . e($j['thumb']) . '" alt="" width="120" height="68" class="media-vthumb' . ($m['mime'] === 'application/pdf' ? ' media-vthumb--doc' : '') . '">' . $label;
            if ($j['thumb_gen']) return '<span class="fx-vthumb media-vthumb' . ($m['mime'] === 'application/pdf' ? ' fx-vthumb--doc' : '') . '" data-vthumb="' . e($j['thumb_gen']) . '">' . icon($m['mime'] === 'application/pdf' ? 'file-pdf' : 'video-camera') . '</span>' . $label;
        }
        return '<span class="media-file">' . e($m['original_name']) . ' · ' . e(Media::humanSize((int) $m['size'])) . '</span>';
    }
}
