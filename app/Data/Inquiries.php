<?php
declare(strict_types=1);

namespace Core\Data;

/**
 * Anfragen zu einem Eintrag – allgemein für jede Inhaltstabelle (Produkte, Kurse, Räume, Fahrzeuge …), Vorbild ist die
 * Bewerbung auf eine Stelle (Core\Data\Jobs):
 *
 *  - settings.inquiry der Inhaltstabelle: form (Kurzname eines Eingangs, „_new“ = beim Speichern anlegen), field (Feld „Anfrage zu“
 *    im Eingang), show (Felder des Eintrags, die mit übernommen werden, z. B. Preis, Artikelnummer).
 *  - Auf der Detailseite (Block „Anfrage zum Eintrag“, entry_inquiry) erscheint das Formular des Eingangs – oder ein Knopf, der zur
 *    Formularseite /formular/{eingang}?zu={tabelle}:{id} führt. Das Feld „Anfrage zu“ ist vorbelegt und gesperrt.
 *  - Den Wert setzt immer der Server (applyPost): aus `_ref` ({tabelle}:{id}), nur für veröffentlichte Einträge einer Tabelle, die
 *    genau diesen Eingang nutzt. Manipulierte Werte im Feld werden überschrieben, fremde Verweise ignoriert.
 *  - Versand wie jeder Eingang (Core\Data\Delivery: nur Verwaltung, E-Mail oder beides, Empfänger, Antwort-an, Eingangsbestätigung);
 *    der Betreff nennt den Eintrag, wenn er ihn nicht selbst als {feld} enthält.
 */
final class Inquiries
{
    public const FIELD = 'anfrage_zu';
    public const DEFAULTS = ['form' => '', 'field' => self::FIELD, 'show' => []];
    /** Feldtypen, die als Angabe in „Anfrage zu“ übernommen werden können */
    public const SHOW_TYPES = ['text', 'textarea', 'number', 'bool', 'date', 'datetime', 'time', 'select', 'multiselect', 'email', 'tel', 'url'];
    private const MAX_SHOW = 4;

    public static function config(array $t): array
    {
        return (array) ($t['settings']['inquiry'] ?? []) + self::DEFAULTS;
    }

    /** Inhaltstabelle mit verknüpftem Anfrage-Eingang (Stellen nutzen ihre eigene Bewerbung) */
    public static function is(?array $t): bool
    {
        return $t !== null && !Tables::isInbox($t) && !Jobs::is($t) && self::formTable($t) !== null;
    }

    /** settings.inquiry prüfen (Tables::validate) */
    public static function validateSettings(array $s, array $fields, ?array $existing): array
    {
        $out = (array) ($existing ?? []) + self::DEFAULTS;
        if (array_key_exists('form', $s)) {
            $form = (string) $s['form'];
            $out['form'] = $form === '_new' || $form === '' || (($x = Tables::find($form)) && Tables::isInbox($x)) ? $form : '';
        }
        if (array_key_exists('field', $s)) $out['field'] = Tables::normName((string) $s['field']) ?: self::FIELD;
        if (array_key_exists('show', $s)) {
            $ok = array_column(array_filter($fields, fn($f) => in_array($f['type'] ?? '', self::SHOW_TYPES, true)), 'name');
            $out['show'] = array_slice(array_values(array_unique(array_filter(array_map('strval', (array) $s['show']), fn($n) => in_array($n, $ok, true)))), 0, self::MAX_SHOW);
        }
        return array_intersect_key($out, self::DEFAULTS);
    }

    /** Eingang der Tabelle (nur wenn er Einsendungen annimmt) */
    public static function formTable(array $t): ?array
    {
        $h = (string) self::config($t)['form'];
        if ($h === '' || $h === '_new') return null;
        $x = Tables::find($h);
        return $x && Tables::isInbox($x) && DataForms::enabled($x) ? $x : null;
    }

    /** Inhaltstabellen, die diesen Eingang für Anfragen nutzen */
    public static function sourcesFor(array $inbox): array
    {
        return array_values(array_filter(Tables::content(), fn($t) => !Jobs::is($t) && self::config($t)['form'] === $inbox['handle']));
    }

    /** Feld „Anfrage zu“ eines Eingangs (Betreff, gesperrtes Feld) – null, wenn keine Tabelle ihn für Anfragen nutzt */
    public static function fieldFor(array $inbox): ?string
    {
        foreach (self::sourcesFor($inbox) as $t) {
            $f = (string) self::config($t)['field'];
            if (Tables::field($inbox, $f)) return $f;
        }
        return null;
    }

    /** Text im gesperrten Feld: Titel und gewählte Angaben („Keramikbecher · Preis: 10“) */
    public static function label(array $t, array $e): string
    {
        $parts = [Entries::title($t, $e)];
        foreach ((array) self::config($t)['show'] as $name) {
            $f = Tables::field($t, (string) $name);
            $v = $f ? trim((string) preg_replace('~\s+~', ' ', Entries::text($t, $e, (string) $name))) : '';
            if ($v !== '') $parts[] = Tables::label($f) . ': ' . $v;
        }
        // Ohne Adresse der Seite: Links in Formularfeldern hält der Spamschutz zurück (Core\SpamGuard)
        return mb_substr(implode(' · ', $parts), 0, 250);
    }

    public static function ref(array $t, array $e): string
    {
        return $t['handle'] . ':' . (int) $e['id'];
    }

    /** Verweis {tabelle}:{id} auflösen – nur veröffentlichte Einträge einer Tabelle, die diesen Eingang nutzt: [Tabelle, Eintrag] oder null */
    public static function resolve(array $inbox, string $ref): ?array
    {
        if (!preg_match('~^([a-z][a-z0-9_]{0,40}):(\d{1,10})$~', $ref, $m)) return null;
        $t = Tables::findContent($m[1]);
        if (!$t || Jobs::is($t) || self::config($t)['form'] !== $inbox['handle']) return null;
        $e = Entries::find($t, (int) $m[2]);
        return $e && $e['status'] === 'published' ? [$t, $e] : null;
    }

    /** Einsendung an einen Anfrage-Eingang: Feld „Anfrage zu“ aus `_ref` setzen – der Server bestimmt den Text, nie das Formular */
    public static function applyPost(array $inbox, array $post): array
    {
        $field = self::fieldFor($inbox);
        if ($field === null) return $post;
        $hit = self::resolve($inbox, (string) ($post['_ref'] ?? ''));
        // Ohne gültigen Verweis: Feld leeren statt einen Text aus dem Formular zu übernehmen (es ist gesperrt, nie frei ausfüllbar)
        $own = $hit ? (string) self::config($hit[0])['field'] : $field;
        $post[$own] = $hit && Tables::field($inbox, $own) ? self::label($hit[0], $hit[1]) : '';
        return $post;
    }

    /** Werte für DataForms::render: gesperrtes Feld + versteckter Verweis (leer, wenn der Eintrag nicht passt) */
    public static function formOptions(array $inbox, array $t, array $e): array
    {
        $field = (string) self::config($t)['field'];
        if (!Tables::field($inbox, $field)) return [];
        return ['locked' => [$field => self::label($t, $e)], 'hidden' => ['_ref' => self::ref($t, $e)]];
    }

    /**
     * Optionen für ein Formular dieses Eingangs (Block „Formular (Datentabelle)“, Formularseite): Bezug aus der Detailseite
     * (app()->entry) oder aus dem Verweis ?zu=… – sonst wird das Feld „Anfrage zu“ ausgelassen.
     */
    public static function blockOptions(array $inbox, string $ref = ''): array
    {
        $field = self::fieldFor($inbox);
        if ($field === null) return [];
        $ctx = app()->entry ?? null;
        if (is_array($ctx) && isset($ctx['table'], $ctx['entry']) && !Jobs::is($ctx['table']) && self::config($ctx['table'])['form'] === $inbox['handle']
            && ($ctx['entry']['status'] ?? '') === 'published') {
            return self::formOptions($inbox, $ctx['table'], $ctx['entry']);
        }
        if ($ref !== '' && ($hit = self::resolve($inbox, $ref))) return self::formOptions($inbox, $hit[0], $hit[1]);
        return ['omit' => [$field]];
    }

    /** Vorlage des Eingangs „Anfragen“ (Feld „Anfrage zu“ zuerst, Versand per E-Mail an die Adresse der Website) */
    public static function preset(): array
    {
        $to = (string) setting('sys.mail_to', '');
        // Mit Schlüssel: im System (verschlüsselt) und per E-Mail; ohne Schlüssel nur per E-Mail – sonst bliebe das Formular gesperrt
        $mail = $to !== '' && Delivery::available();
        $mode = \Core\FormCrypto::ready() ? ($mail ? 'both' : 'system') : ($mail ? 'mail' : 'system');
        return ['name' => 'Anfragen', 'singular' => 'Anfrage', 'icon' => 'envelope-simple', 'route' => '', 'sort' => ['created_at', 'desc'], 'kind' => 'inbox',
            'fields' => [
                ['label' => 'Anfrage zu', 'type' => 'text', 'labels' => ['en' => 'Enquiry about'], 'help' => 'Wird auf der Seite des Eintrags automatisch ausgefüllt.'],
                ['label' => 'Name', 'type' => 'text', 'required' => 1, 'width' => 'half', 'labels' => ['en' => 'Name']],
                ['label' => 'E-Mail', 'type' => 'email', 'required' => 1, 'width' => 'half', 'labels' => ['en' => 'E-mail']],
                ['label' => 'Telefon', 'type' => 'tel', 'width' => 'half', 'labels' => ['en' => 'Phone']],
                ['label' => 'Anzahl', 'type' => 'number', 'width' => 'half', 'labels' => ['en' => 'Quantity']],
                ['label' => 'Nachricht', 'type' => 'textarea', 'labels' => ['en' => 'Message']],
            ], 'title' => '', 'image' => '', 'desc' => '',
            'inbox' => ['title' => 'Anfrage', 'intro' => '', 'retention_days' => 90],
            'delivery' => ['mode' => $mode, 'to' => $to, 'subject' => 'Anfrage: {' . self::FIELD . '}'],
            'form' => ['success' => 'Vielen Dank für Ihre Anfrage – wir melden uns bei Ihnen.', 'submit' => 'Anfrage senden', 'upload_mb' => 5]];
    }

    /**
     * Eingang anlegen bzw. vorhandenen nutzen: Kurzname „anfragen“ (belegt durch eine andere Tabelle → „anfragen_2“ …).
     * Fehlt einem vorhandenen Eingang das Feld „Anfrage zu“, wird es vorn ergänzt. Rückgabe: Eingang oder null.
     */
    public static function ensureForm(string $handle = 'anfragen', ?callable $log = null): ?array
    {
        $log ??= fn(string $s) => null;
        for ($i = 2; ($x = Tables::find($handle)) && !Tables::isInbox($x) && $i < 20; $i++) $handle = preg_replace('~_\d+$~', '', $handle) . '_' . $i;
        if ($x = Tables::find($handle)) {
            if (!Tables::field($x, self::FIELD)) {
                $in = Tables::toInput($x);
                array_unshift($in['fields'], self::preset()['fields'][0]);
                [$def, $errors] = Tables::validate($in, $x);
                if ($errors) { $log('! Feld „Anfrage zu“ nicht ergänzt: ' . implode(' ', $errors)); return $x; }
                Tables::update($x, $def);
                $log("✓ Eingang „{$x['name']}“: Feld „Anfrage zu“ ergänzt");
                $x = Tables::find($handle);
            }
            return $x;
        }
        if (!Inbox::available()) { $log('! Eingänge (Funktion „requests“) sind aus – kein Anfrageformular angelegt.'); return null; }
        $def = \Core\Http\Controllers\Admin\DataController::presetDef('inquiries');
        $def['handle'] = $handle;
        [$clean, $errors] = Tables::validate($def);
        if ($errors) { $log('! Eingang „Anfragen“ nicht angelegt: ' . implode(' ', $errors)); return null; }
        Tables::create($clean);
        $x = Tables::find($handle);
        if ($x) $log("✓ Eingang „{$x['name']}“ angelegt (" . Delivery::modeLabel(Delivery::mode($x)) . ')');
        return $x;
    }

    /** Inhaltstabelle mit dem Eingang verknüpfen (settings.inquiry.form) */
    public static function linkForm(array $t, string $form): void
    {
        $in = Tables::toInput($t);
        $in['settings']['inquiry'] = ['form' => $form] + self::config($t);
        $in['settings']['inquiry']['form'] = $form;
        [$def, $errors] = Tables::validate($in, $t);
        if (!$errors) Tables::update($t, $def);
    }

    /** „_new“ gewählt: Eingang anlegen bzw. „Anfragen“ nutzen und verknüpfen (Verwaltung: Tabelle speichern) */
    public static function settle(array $t): void
    {
        if (Tables::isInbox($t) || Jobs::is($t) || self::config($t)['form'] !== '_new') return;
        self::linkForm($t, self::ensureForm('anfragen')['handle'] ?? '');
    }

    /** Adresse der Formularseite mit Verweis – für den Knopf statt Formular */
    public static function formUrl(array $inbox, array $t, array $e): string
    {
        return url('/formular/' . $inbox['handle']) . '?zu=' . rawurlencode(self::ref($t, $e));
    }

    // ================================================================= Selbsttest (php bin/console inquiries:selftest)

    public static function selftest(): array
    {
        $ok = 0;
        $fails = [];
        $eq = \Core\Testing\Check::eq($ok, $fails);
        $fields = [['name' => 'name', 'type' => 'text'], ['name' => 'preis', 'type' => 'number'], ['name' => 'bild', 'type' => 'media'], ['name' => 'beschreibung', 'type' => 'richtext']];
        $v = self::validateSettings(['form' => '', 'show' => ['preis', 'bild', 'gibtsnicht', 'preis']], $fields, null);
        $eq('Angaben: nur passende Felder, ohne Doppelte', $v['show'], ['preis']);
        $eq('Feld „Anfrage zu“ als Standard', $v['field'], self::FIELD);
        $eq('Unbekannter Eingang wird verworfen', self::validateSettings(['form' => 'gibtsnicht_' . bin2hex(random_bytes(3))], $fields, null)['form'], '');
        $eq('„_new“ bleibt bis zum Speichern', self::validateSettings(['form' => '_new'], $fields, null)['form'], '_new');
        $eq('Vorlage: erstes Feld „Anfrage zu“', Tables::normName((string) self::preset()['fields'][0]['label']), self::FIELD);
        $eq('Vorlage: Betreff nennt den Eintrag', str_contains((string) self::preset()['delivery']['subject'], '{' . self::FIELD . '}'), true);
        $eq('Verweis: ungültiges Format', self::resolve(['handle' => 'x'], '../1'), null);
        $eq('Verweis: fremde Tabelle', self::resolve(['handle' => 'x'], 'gibtsnicht:1'), null);
        $eq('applyPost: Eingang ohne Anfragen bleibt unverändert', self::applyPost(['handle' => 'gibtsnicht', 'fields' => []], [self::FIELD => 'frei']), [self::FIELD => 'frei']);

        // Rundlauf mit echter Tabelle und echtem Eingang (vorübergehend, danach entfernt)
        if (!Inbox::available()) return ['ok' => $ok, 'fails' => $fails, 'skipped' => 'Eingänge (Funktion „requests“) sind aus – Rundlauf übersprungen'];
        $sfx = bin2hex(random_bytes(3));
        $made = [];
        try {
            $ib = self::ensureForm('st_anfragen_' . $sfx);
            $eq('Eingang angelegt', $ib !== null && Tables::isInbox($ib), true);
            if (!$ib) return ['ok' => $ok, 'fails' => $fails];
            $made[] = $ib;
            $eq('Eingang: Feld „Anfrage zu“', Tables::field($ib, self::FIELD) !== null, true);
            [$def, $errors] = Tables::validate(['name' => 'Selbsttest Produkte', 'singular' => 'Produkt', 'handle' => 'st_produkte_' . $sfx, 'icon' => 'package',
                'fields' => [['label' => 'Name', 'type' => 'text', 'required' => 1], ['label' => 'Preis', 'type' => 'number']],
                'settings' => ['route' => '', 'title_field' => 'name', 'sort_field' => 'sort', 'sort_dir' => 'asc', 'workflow' => true, 'kind' => 'content',
                    'inquiry' => ['form' => $ib['handle'], 'show' => ['preis']]]]);
            $eq('Tabelle gültig', $errors, []);
            Tables::create($def);
            $t = Tables::find($def['handle']);
            $made[] = $t;
            $eq('Tabelle nutzt den Eingang', self::is($t), true);
            $eq('Eingang kennt das Feld', self::fieldFor($ib), self::FIELD);
            [$id] = Entries::save($t, null, ['name' => 'Keramikbecher', 'preis' => 10, 'status' => 'published']);
            [$draft] = Entries::save($t, null, ['name' => 'Entwurf', 'preis' => 1, 'status' => 'draft']);
            $e = Entries::find($t, (int) $id);
            $eq('Text: Titel + Angabe', str_starts_with(self::label($t, (array) $e), 'Keramikbecher · Preis: 10'), true);
            $post = self::applyPost($ib, ['_ref' => $t['handle'] . ':' . $id, self::FIELD => 'Manipuliert', 'name' => 'Erika']);
            $eq('applyPost: Server setzt den Text', str_starts_with((string) $post[self::FIELD], 'Keramikbecher'), true);
            $eq('applyPost: übrige Felder bleiben', $post['name'], 'Erika');
            $eq('applyPost: Entwurf wird nicht übernommen', self::applyPost($ib, ['_ref' => $t['handle'] . ':' . $draft, self::FIELD => 'x'])[self::FIELD], '');
            $eq('applyPost: ohne Verweis bleibt das Feld leer', self::applyPost($ib, [self::FIELD => 'frei getippt'])[self::FIELD], '');
            $eq('Formular: gesperrtes Feld + Verweis', array_keys(self::formOptions($ib, $t, (array) $e)), ['locked', 'hidden']);
            $eq('Formularseite mit Verweis', str_ends_with(self::formUrl($ib, $t, (array) $e), '?zu=' . rawurlencode($t['handle'] . ':' . $id)), true);
            $html = DataForms::render($ib, ['uid' => 'st'] + self::formOptions($ib, $t, (array) $e));
            if (Inbox::needsKey($ib) && !\Core\FormCrypto::ready()) {
                // Website ohne Schlüssel für verschlüsselte Anfragen: das Formular zeigt nur den Hinweis – kein Fehler der Anfragen
                $eq('Formular ohne Schlüssel: Hinweis statt Formular', str_contains($html, 'dff-off'), true);
            } else {
                $eq('Formular: Feld gesperrt und vorbelegt', (bool) preg_match('~name="' . self::FIELD . '"[^>]*value="Keramikbecher[^"]*"[^>]*readonly|readonly[^>]*name="' . self::FIELD . '"~', $html), true);
                $eq('Formular: versteckter Verweis', str_contains($html, 'name="_ref" value="' . e($t['handle'] . ':' . $id) . '"'), true);
            }
        } finally {
            foreach (array_reverse($made) as $x) if ($x) Tables::delete($x);
        }
        return ['ok' => $ok, 'fails' => $fails];
    }
}
