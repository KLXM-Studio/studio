<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core\Data;

/**
 * Selbsttest „Erscheint am“ (Tabellen-Einstellung publish_field, Entries::publishField) – Teil von `php bin/console data:selftest`.
 * Vorübergehende Tabelle; geprüft: „Online ab“ folgt dem Datumsfeld beim Speichern (auch gegen eine Eingabe im Zeitplan),
 * Datum erreicht → sofort online, Offline → kein Zeitplan, Sammelaktion plant statt zu veröffentlichen, Bestand wird beim
 * Einschalten nachgezogen, Einstellung bleibt ohne Formularabschnitt erhalten und gilt nur für Datumsfelder.
 */
final class PublishFieldSelfTest
{
    public static function run(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails, 'Erscheint am – ');
        $h = 'selftest_publish_' . bin2hex(random_bytes(3));
        $future = (new \DateTimeImmutable('+20 days'))->format('Y-m-d');
        $past = (new \DateTimeImmutable('-3 days'))->format('Y-m-d');
        try {
            [$def, $errors] = Tables::validate(['name' => 'Selbsttest Nachrichten', 'handle' => $h, 'fields' => [
                ['label' => 'Titel', 'type' => 'text', 'required' => 1],
                ['label' => 'Datum', 'type' => 'date'],
            ], 'settings' => ['title_field' => 'titel']]);
            $eq('Tabelle angelegt', $errors, []);
            Tables::create($def);
            $t = Tables::find($h);
            // Bestand vor dem Einschalten: online mit künftigem Datum
            [$old] = Entries::save($t, null, ['titel' => 'Alt', 'datum' => $future, 'status' => 'published']);
            $eq('Ohne Einstellung: künftiges Datum ist sofort online', Entries::find($t, (int) $old)['status'], 'published');

            $in = Tables::toInput($t);
            $in['settings']['publish_field'] = 'titel';
            $eq('Nur Datumsfelder wählbar', Tables::validate($in, $t)[0]['settings']['publish_field'] ?? '', '');
            $in['settings']['publish_field'] = 'datum';
            [$def2, $errors] = Tables::validate($in, $t);
            Tables::update($t, $def2);
            $t = Tables::find($h);
            $eq('Einstellung gespeichert', Entries::publishField($t), 'datum');
            $e = Entries::find($t, (int) $old);
            $eq('Bestand nachgezogen: geplant', [$e['status'], substr((string) $e['online_from'], 0, 10), Entries::intended($e)], ['draft', $future, 'published']);

            $in = Tables::toInput($t);
            unset($in['settings']['publish_field']);
            $eq('Ohne Formularabschnitt bleibt die Einstellung', Tables::validate($in, $t)[0]['settings']['publish_field'] ?? '', 'datum');

            [$id] = Entries::save($t, null, ['titel' => 'Neu', 'datum' => $future, 'status' => 'published', 'online_from' => '2099-01-01T08:00']);
            $e = Entries::find($t, (int) $id);
            $eq('Online + künftiges Datum → geplant, Datum vor Eingabe', [$e['status'], (string) $e['online_from']], ['draft', $future . ' 00:00:00']);
            Entries::save($t, (int) $id, ['datum' => $past]);
            $e = Entries::find($t, (int) $id);
            $eq('Datum erreicht → sofort online (ohne Status in der Eingabe)', [$e['status'], $e['online_from'] ?? null], ['published', null]);
            Entries::save($t, (int) $id, ['datum' => $future]);
            $eq('Wieder künftig → geplant', Entries::find($t, (int) $id)['status'], 'draft');
            Entries::save($t, (int) $id, ['status' => 'draft']);
            $e = Entries::find($t, (int) $id);
            $eq('Offline → kein Zeitplan', [$e['status'], $e['online_from'] ?? null, Entries::intended($e)], ['draft', null, 'draft']);
            Entries::setStatus($t, [(int) $id], 'published');
            $e = Entries::find($t, (int) $id);
            $eq('Sammelaktion „Veröffentlichen“ plant', [$e['status'], substr((string) $e['online_from'], 0, 10)], ['draft', $future]);
            Entries::setStatus($t, [(int) $id], 'draft');
            $eq('Sammelaktion „Offline“ entfernt den Zeitplan', Entries::find($t, (int) $id)['online_from'] ?? null, null);
            $eq('Datum mit Uhrzeit', Entries::publishAt($t, ['datum' => '2030-05-01T09:30']), '2030-05-01 09:30:00');
        } catch (\Throwable $e) {
            $fails[] = 'Erscheint am – Ausnahme: ' . $e->getMessage();
        } finally {
            if ($x = Tables::find($h)) Tables::delete($x);
        }
        return ['ok' => $ok, 'fails' => $fails];
    }
}
