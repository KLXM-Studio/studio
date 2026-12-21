<?php
declare(strict_types=1);

namespace Core\Data;

use Core\Fields;
use Core\Media;
use Core\PageCache;
use Core\Pages;
use Core\Sanitizer;

/**
 * Einträge einer Datentabelle: Abfragen, Speichern, Ausgabe-Formatierung, Detail-URLs.
 */
final class Entries
{
    /**
     * Schutz: Eingangs-Tabellen (verschlüsselte Anfragen) laufen nie über Entries – weder lesen noch schreiben.
     * Greift zentral für Blöcke, Sitemap, Suche, API, MCP, DAV und Feldbindung (siehe Core\Data\Inbox).
     */
    private static function guard(array $table): void
    {
        if (Tables::isInbox($table)) {
            throw new \LogicException("„{$table['handle']}“ ist eine Eingangs-Tabelle – Zugriff nur über Core\\Data\\Inbox.");
        }
    }

    /**
     * Einträge abfragen.
     * $o: status (published|draft|all), q (Suche), where [[feld, op, wert], …] (op: = != > < >= <= contains),
     *     sort (Feld), dir (asc|desc), limit, offset, ids (nur diese IDs)
     * Geteilte Tabellen (Core\Data\Shared) zusätzlich: source (site = wie für die Website eingestellt [Standard], own, owner,
     *     members, own_owner, all, featured), suggested (true | 'pending'), pick (Auswahl dieser Website), origin (Website), featured_first
     * „Auf der Startseite hervorheben“ (Core\Data\Featured): featured ('date' | 'order') – nur gerade hervorgehobene, so sortiert
     */
    public static function query(array $table, array $o = []): array
    {
        // Geschützte Tabelle (Core\PageAccess, z. B. Mitgliederbereich): Besucher öffentlicher Seiten sehen keine Einträge bzw. nur,
        // was eine Erweiterung freigibt; auf geschützten Seiten ggf. gekürzt
        if (\Core\PageAccess::hidesTable($table)) return [];
        $audience = \Core\PageAccess::audience($table);
        if ($audience !== 'all') {
            $limit = (int) ($o['limit'] ?? 0);
            $offset = (int) ($o['offset'] ?? 0);
            unset($o['limit'], $o['offset']);
            $rows = \Core\PageAccess::filterEntries($table, self::queryAll($table, $o), $audience);
            return $limit ? array_slice($rows, $offset, $limit) : $rows;
        }
        return self::queryAll($table, $o);
    }

    private static function queryAll(array $table, array $o): array
    {
        [$where, $params] = self::where($table, $o);
        $sort = (string) ($o['sort'] ?? $table['settings']['sort_field']);
        $dir = strtolower((string) ($o['dir'] ?? $table['settings']['sort_dir'])) === 'desc' ? 'DESC' : 'ASC';
        $pre = [];
        $post = [];
        // Netzwerk: Sortieren nach einem Zusatzfeld dieser Website (Wert aus share_extra)
        if (!in_array($sort, array_merge(Tables::SYSTEM, array_column($table['fields'], 'name')), true) && ($sx = Network::sortSql($table, $sort, $post)) !== null) {
            $order = "$sx $dir, id $dir";
        } else {
            if (!in_array($sort, array_merge(Tables::SYSTEM, array_column($table['fields'], 'name')), true)) $sort = 'sort';
            $order = "$sort $dir, id $dir";
        }
        if (Tables::isShared($table) && !empty($o['featured_first'])) $order = "CASE WHEN _pick = 'featured' THEN 0 ELSE 1 END, " . $order;
        // „Auf der Startseite hervorheben“ (Core\Data\Featured): Reihenfolge bzw. neueste zuerst
        if (!empty($o['featured'])) $order = Featured::orderSql((string) $o['featured']);
        $sql = 'SELECT ' . self::select($table, $pre) . " FROM {$table['table']}" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY $order";
        if (!empty($o['limit'])) {
            $sql .= ' LIMIT ' . max(1, (int) $o['limit']) . ' OFFSET ' . max(0, (int) ($o['offset'] ?? 0));
        }
        return self::attach($table, array_map(fn($r) => self::decode($table, $r), Tables::db($table)->fetchAll($sql, array_merge($pre, $params, $post))));
    }

    /** Spalten: bei geteilten Tabellen zusätzlich die Auswahl dieser Website (_pick: visible|featured|hidden|rejected) */
    private static function select(array $table, array &$params): string
    {
        if (!Tables::isShared($table)) return '*';
        $params[] = site()->key;
        return "*, (SELECT pick_state FROM share_picks WHERE pick_site = ? AND pick_entry = {$table['table']}.id) AS _pick";
    }

    /** Nach Änderungen: Seiten-Cache dieser Website bzw. aller Websites einer geteilten Tabelle leeren */
    public static function changed(array $table): void
    {
        PageCache::clear();
        \Core\Live::touch('data:' . $table['handle']);   // Live-Blöcke (Core\Live)
        // Options-Tabelle (Core\Data\OptionSource): Optionen der nutzenden Tabellen neu lesen
        if (OptionSource::isSource($table)) Tables::flush();
        Tags::flush();   // Schlagworte: vorhandene Werte neu zählen
        if (Tables::isShared($table)) {
            Shared::clearCaches($table['shared']['key']);
            Shared::touch($table);
            \Core\Live::touch('g:shared:' . $table['shared']['key']);
        }
    }

    /** n:m-Verknüpfungen für mehrere Einträge auf einmal laden */
    private static function attach(array $table, array $rows): array
    {
        if (!$rows) return $rows;
        $ids = implode(',', array_map(fn($r) => (int) $r['id'], $rows));
        foreach ($table['fields'] as $f) {
            if ($f['type'] !== 'relations') continue;
            $map = [];
            foreach (Tables::db($table)->fetchAll('SELECT entry_id, target_id FROM ' . Tables::pivot($table, $f['name']) . " WHERE entry_id IN ($ids) ORDER BY sort, target_id") as $p) {
                $map[(int) $p['entry_id']][] = (int) $p['target_id'];
            }
            foreach ($rows as &$r) $r[$f['name']] = $map[$r['id']] ?? [];
            unset($r);
        }
        // Netzwerk: Zusatzfelder dieser Website (Core\Data\Network, Werte je Website in share_extra)
        if (!empty($table['site_fields'])) $rows = Network::loadExtras($table, $rows);
        return $rows;
    }

    public static function count(array $table, array $o = []): int
    {
        if (\Core\PageAccess::hidesTable($table)) return 0;
        if (\Core\PageAccess::audience($table) !== 'all') return count(self::query($table, $o));
        [$where, $params] = self::where($table, $o);
        return (int) Tables::db($table)->fetchValue("SELECT COUNT(*) FROM {$table['table']}" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $params);
    }

    /**
     * Trefferzahlen für Besucher-Filter (Core\Blocks\ListFilter): Anzahl der Einträge zu $o (wie count, ohne limit/offset) und je
     * Auswahl-/Mehrfachauswahl-Feld die Einträge je Option – eine einzige Abfrage über die Filterspalten, kein N+1.
     * @param list<string> $fields Feldnamen (andere Typen werden übergangen)
     * @return array{total: int, counts: array<string, array<string, int>>}
     */
    public static function facets(array $table, array $fields, array $o = []): array
    {
        unset($o['limit'], $o['offset']);
        $cols = [];
        $extra = [];
        foreach ($fields as $n) {
            $f = Tables::field($table, (string) $n);
            if ($f && in_array($f['type'], ['select', 'multiselect', 'relation', 'relations'], true)) $cols[$f['name']] = $f['type'];
            // Netzwerk: Auswahl-Zusatzfelder dieser Website (Werte in share_extra)
            elseif (!$f && ($sf = Network::siteField($table, (string) $n)) && in_array($sf['type'], ['select', 'multiselect'], true)) { $cols[$sf['name']] = $sf['type']; $extra[] = $sf['name']; }
        }
        $counts = array_fill_keys(array_keys($cols), []);
        if (\Core\PageAccess::hidesTable($table)) return ['total' => 0, 'counts' => $counts];
        if (!$cols) return ['total' => self::count($table, $o), 'counts' => []];
        if (\Core\PageAccess::audience($table) !== 'all') {
            $rows = self::query($table, $o);   // geschützte Tabelle: nur, was dieser Besucher sieht (bereits dekodiert)
        } else {
            [$where, $params] = self::where($table, $o);
            $rows = Tables::db($table)->fetchAll('SELECT ' . implode(', ', ['id', ...array_diff(array_keys(array_filter($cols, fn($ty) => $ty !== 'relations')), $extra)]) . " FROM {$table['table']}"
                . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $params);
            if ($extra) $rows = Network::withExtras($table, $rows, $extra);
        }
        // Mehrfach-Verknüpfungen: Werte aus der Zwischentabelle (eine Abfrage je Feld)
        $piv = [];
        foreach (array_keys(array_filter($cols, fn($ty) => $ty === 'relations')) as $n) {
            $piv[$n] = [];
            $ids = array_map('intval', array_column($rows, 'id'));
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (Tables::db($table)->fetchAll('SELECT entry_id, target_id FROM ' . Tables::pivot($table, $n) . ' WHERE entry_id IN (' . implode(',', $chunk) . ')') as $pr) {
                    $piv[$n][(int) $pr['entry_id']][] = (int) $pr['target_id'];
                }
            }
        }
        foreach ($rows as $r) {
            foreach ($cols as $n => $type) {
                if ($type === 'relations') {
                    foreach (array_unique($piv[$n][(int) $r['id']] ?? []) as $k) $counts[$n][(string) $k] = ($counts[$n][(string) $k] ?? 0) + 1;
                    continue;
                }
                $v = $r[$n] ?? null;
                $vals = $type === 'multiselect' ? (is_array($v) ? $v : (json_decode((string) $v, true) ?: [])) : [$v];
                foreach (array_unique(array_map('strval', array_filter((array) $vals, fn($x) => $x !== null && $x !== ''))) as $k) {
                    $counts[$n][$k] = ($counts[$n][$k] ?? 0) + 1;
                }
            }
        }
        return ['total' => count($rows), 'counts' => $counts];
    }

    /**
     * Auswahl aus den Einträgen der Zieltabelle eines Verknüpfungsfeldes (relation, relations) – für Besucher-Filter und Menüpunkte:
     * [id => Titel], veröffentlicht, in der Sortierung der Zieltabelle. Eine Kategorie-Tabelle („Themen“) wirkt so wie eine Auswahlliste.
     * @return array<int, string>
     */
    public static function relationOptions(array $f, int $limit = 200): array
    {
        static $memo = [];
        $target = Tables::findContent((string) ($f['target'] ?? ''));
        if (!$target) return [];
        $key = $target['handle'] . ':' . $limit . ':' . \Core\Lang::current();
        if (isset($memo[$key])) return $memo[$key];
        $out = [];
        foreach (self::query($target, ['status' => 'published', 'limit' => $limit]) as $e) $out[(int) $e['id']] = self::title($target, $e);
        return $memo[$key] = $out;
    }

    private static function where(array $table, array $o): array
    {
        self::guard($table);
        $where = [];
        $params = [];
        // Sprache: Standard = aktuelle Sprache (nur wenn mehrere Sprachen aktiv sind); 'all' = alle
        // Einsprachige Website mit geteilter Tabelle: nur Einträge der Standardsprache – sonst erschienen z. B. die englischen
        // Glossar-Begriffe einer mehrsprachigen Partner-Website auf einer rein deutschen Website (eigene Tabellen haben ohnehin nur sie)
        $default = !empty($o['ids']) ? 'all' : (!\Core\Lang::multi() ? (isset($table['shared']) ? \Core\Lang::default() : 'all') : \Core\Lang::current());
        $lang = $o['lang'] ?? $default;
        if ($lang !== 'all') {
            $where[] = \Core\Lang::sql();
            $params[] = \Core\Lang::norm($lang);
        }
        $status = $o['status'] ?? 'published';
        if ($status !== 'all') {
            $where[] = 'status = ?';
            $params[] = $status === 'draft' ? 'draft' : 'published';
        }
        // Kontakte (Core\Data\Exposure): auf der Website nur Kontakte mit „Auf der Website zeigen“ – in jeder Abfrage (Blöcke, Kits mit
        // eigenen Abfragen, Detailseite, Feeds, Sitemap); Verwaltung, API, MCP, CardDAV und 'internal' => true sehen alle
        if (empty($o['internal']) && ($vis = Exposure::visibleSql($table)) !== '') $where[] = $vis;
        if (!empty($o['exclude'])) {
            $where[] = 'id != ?';
            $params[] = (int) $o['exclude'];
        }
        if (!empty($o['ids'])) {
            $ids = array_values(array_filter(array_map('intval', (array) $o['ids'])));
            $where[] = $ids ? 'id IN (' . implode(',', $ids) . ')' : '1 = 0';
        }
        // Mehrere Einträge ausschließen (z. B. Personen mit beendeter Funktion, Core\Data\Roles::listQuery) – Sprache bleibt wie gewählt
        if (!empty($o['exclude_ids']) && ($xids = array_values(array_filter(array_map('intval', (array) $o['exclude_ids']))))) {
            $where[] = 'id NOT IN (' . implode(',', $xids) . ')';
        }
        // Kalender mit Serien (Art calendar): abweichende Einzeltermine (Core\Data\Series) erscheinen nicht als eigene Einträge in Listen,
        // Suche, Sitemap, Feeds und Verwaltung – nur über ihre Serie bzw. die Vorkommen. 'overrides' => true: mit, 'only': nur sie; Abfrage
        // nach IDs: mit
        if (Kinds::isCalendar($table)) {
            $ov = $o['overrides'] ?? (!empty($o['ids']) ? true : false);
            if ($ov === 'only') $where[] = Series::SERIES . ' > 0';
            elseif ($ov !== true) $where[] = '(' . Series::SERIES . ' IS NULL OR ' . Series::SERIES . ' = 0)';
        }
        $q = trim((string) ($o['q'] ?? ''));
        if ($q !== '') {
            // q_public (Besucher-Suche in Blöcken): „Nie öffentlich“-Felder (Core\Data\Exposure) nicht durchsuchen – sonst verriete ein Treffer den Wert
            // Mehrfachfelder (Telefon, E-Mail …) nur in der Verwaltung: ihr JSON enthält auch interne Angaben
            $cols = array_column(array_filter($table['fields'], fn($f) => (!empty($f['searchable']) || in_array($f['type'], ['text', 'mediatext', 'person', 'faq', 'address', 'downloads'], true))
                && (empty($o['q_public']) || (Exposure::alwaysFor($f, 'web') && !\Core\Combo::isMulti($f['type'])))), 'name');
            $cols[] = 'slug';
            $or = array_map(fn($c) => "$c LIKE ?", $cols);
            array_push($params, ...array_fill(0, count($cols), '%' . $q . '%'));
            // Angehängte PDFs (Dateifelder): Titel, Dateiname und Inhalt (Media::pdfText) – fehlender Text wird vorher nachgeholt
            $fileCols = array_column(array_filter($table['fields'], fn($f) => in_array($f['type'], ['file', 'media'], true)), 'name');
            if ($fileCols) {
                try {
                    $ids = [];
                    foreach (app()->db->fetchAll('SELECT ' . implode(', ', $fileCols) . " FROM {$table['table']}" . ($status !== 'all' ? " WHERE status = 'published'" : '')) as $r) {
                        foreach ($r as $v) if ((int) $v > 0) $ids[] = (int) $v;
                    }
                    if ($ids) \Core\Media::pdfTextBackfill($ids);
                } catch (\Throwable) {
                }
                foreach ($fileCols as $c) {
                    $or[] = "$c IN (SELECT id FROM media WHERE mime = 'application/pdf' AND deleted_at IS NULL AND (title LIKE ? OR original_name LIKE ? OR text_content LIKE ?))";
                    array_push($params, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
                }
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        array_push($where, ...self::conditions($table, (array) ($o['where'] ?? []), $params));
        // Kalender-Tabellen (Core\Data\Calendar): 'when' => 'upcoming' (endet heute oder später, Serien immer) | 'past' (vorbei, ohne Serien) –
        // Liste der Verwaltung „Kommende | Vergangene“; ohne Ende zählt der Tag des Beginns
        if (in_array($o['when'] ?? '', ['upcoming', 'past'], true) && Calendar::enabled($table)) {
            $cc = Calendar::config($table);
            $cs = (string) $cc['start'];
            if ($cs !== '' && preg_match('~^[a-z_][a-z0-9_]*$~', $cs)) {
                $ce = (string) $cc['end'] !== '' && preg_match('~^[a-z_][a-z0-9_]*$~', (string) $cc['end']) ? "COALESCE(NULLIF({$cc['end']}, ''), $cs)" : $cs;
                $rr = (string) $cc['recurrence'] !== '' && preg_match('~^[a-z_][a-z0-9_]*$~', (string) $cc['recurrence']) ? (string) $cc['recurrence'] : '';
                $params[] = date('Y-m-d');
                $where[] = $o['when'] === 'upcoming'
                    ? "(substr($ce, 1, 10) >= ?" . ($rr !== '' ? " OR COALESCE($rr, '') != ''" : '') . ')'
                    : "(substr($ce, 1, 10) < ?" . ($rr !== '' ? " AND COALESCE($rr, '') = ''" : '') . ')';
            }
        }
        // Nur gerade hervorgehobene Einträge (Core\Data\Featured, Option 'featured' => 'date'|'order'; „bis“-Datum einschließlich)
        if (!empty($o['featured'])) $where[] = Featured::sql($params);
        // Stellenangebote (Core\Data\Jobs): abgelaufene („Gültig bis“ vor heute) erscheinen auf der Website nicht – in Listen, Sitemap,
        // Suche und API; Ausnahmen: Verwaltung, Abfragen nach IDs, ausdrücklich 'expired' => true
        if ($status === 'published' && empty($o['expired']) && empty($o['ids']) && Jobs::is($table) && !(app()->request?->isAdminPath() ?? false)
            && ($sql = Jobs::currentSql($table, $params))) {
            $where[] = $sql;
        }
        // Geteilte Tabellen: Quelle (eigene, Eigentümer, Mitglieder, wie eingestellt …), Vorschläge, Auswahl, Herkunft
        if (Tables::isShared($table)) {
            $src = (string) ($o['source'] ?? 'site');
            $where[] = Shared::sourceSql($table, in_array($src, Shared::SOURCES, true) ? $src : 'site', $params,
                fn(array $w, array &$p) => self::conditions($table, $w, $p), (array) ($o['source_sites'] ?? []));
            if (!empty($o['suggested'])) {
                $where[] = 'suggest = 1';
                if ($o['suggested'] === 'pending') {
                    $where[] = 'id NOT IN (SELECT pick_entry FROM share_picks WHERE pick_site = ?)';
                    $params[] = $table['shared']['owner'];
                }
            }
            if (!empty($o['pick'])) {
                $where[] = 'id IN (SELECT pick_entry FROM share_picks WHERE pick_site = ? AND pick_state = ?)';
                array_push($params, site()->key, (string) $o['pick']);
            }
            if (!empty($o['origin'])) {
                $where[] = 'origin_site = ?';
                $params[] = (string) $o['origin'];
            }
        }
        return [$where, $params];
    }

    /**
     * Auswahl der Einträge als Unterabfrage „SELECT id FROM … WHERE …“ mit denselben Optionen wie query() (Status, Sprache, Suche, where,
     * Quelle geteilter Tabellen, Freigabe auf der Website) – für Abfragen, die in einer anderen Tabelle filtern (Vorkommens-Index).
     * @return array{0: string, 1: array}
     */
    public static function filterSql(array $table, array $o): array
    {
        [$where, $params] = self::where($table, $o);
        return ["SELECT id FROM {$table['table']}" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $params];
    }

    /** Bedingungen [[feld, op, wert], …] als SQL-Teile (Parameter werden an $params angehängt) */
    public static function conditions(array $table, array $list, array &$params): array
    {
        $where = [];
        $names = array_merge(Tables::SYSTEM, array_column($table['fields'], 'name'));
        foreach ($list as $w) {
            [$f, $op, $v] = array_pad(array_values((array) $w), 3, '');
            // „ist leer“ / „ist nicht leer“ (ohne Wert): Mehrfachauswahl/JSON auch „[]“, Verknüpfungen (mehrere) über die Zwischentabelle
            if (($op === 'empty' || $op === 'notempty') && in_array($f, $names, true)) {
                $field = Tables::field($table, (string) $f);
                $isEmpty = ($field['type'] ?? '') === 'relations' ? 'id NOT IN (SELECT entry_id FROM ' . Tables::pivot($table, (string) $f) . ')' : "($f IS NULL OR $f = '' OR $f = '[]')";
                $where[] = $op === 'empty' ? $isEmpty : 'NOT ' . $isEmpty;
                continue;
            }
            // Netzwerk: Zusatzfelder dieser Website (Core\Data\Network, Werte in share_extra) – z. B. „Termine der Regionalgruppe“
            if (!in_array($f, $names, true) && !empty($table['site_fields']) && $v !== '' && $v !== null && is_string($f)
                && ($sql = Network::extraCondition($table, $f, (string) $op, $op === 'in' ? (array) $v : (is_array($v) ? ($v[0] ?? '') : $v), $params)) !== null) {
                $where[] = $sql;
                continue;
            }
            if (!in_array($f, $names, true) || $v === '' || $v === null) continue;
            $field = Tables::field($table, (string) $f);
            // „eine von“ (Besucher-Filter mit Mehrfachauswahl, Datenliste): Auswahl = eine der Optionen, Mehrfachauswahl = enthält eine davon
            if ($op === 'in') {
                $vals = array_values(array_unique(array_filter(array_map('strval', (array) $v), fn($x) => $x !== '')));
                if (!$vals) continue;
                if (($field['type'] ?? '') === 'multiselect') {
                    $where[] = '(' . implode(' OR ', array_fill(0, count($vals), "$f LIKE ?")) . ')';
                    foreach ($vals as $x) $params[] = '%' . json_encode($x, JSON_UNESCAPED_UNICODE) . '%';
                } elseif (($field['type'] ?? '') === 'relations') {
                    // Mehrfach-Verknüpfung: verknüpft mit einem der Einträge (IDs)
                    $where[] = 'id IN (SELECT entry_id FROM ' . Tables::pivot($table, $f) . ' WHERE target_id IN (' . implode(',', array_fill(0, count($vals), '?')) . '))';
                    array_push($params, ...array_map('intval', $vals));
                } else {
                    $where[] = "$f IN (" . implode(',', array_fill(0, count($vals), '?')) . ')';
                    array_push($params, ...$vals);
                }
                continue;
            }
            // Verknüpfungen: Wert = ID, Slug oder Titel des verknüpften Eintrags
            if (in_array($field['type'] ?? '', ['relation', 'relations'], true)) {
                $target = Tables::findContent($field['target'] ?? '');
                $tid = ctype_digit((string) $v) ? (int) $v : ($target ? (int) (Tables::db($target)->fetchValue("SELECT id FROM {$target['table']} WHERE slug = ?", [Pages::slugify((string) $v)]) ?: 0) : 0);
                $neg = $op === '!=';
                if ($field['type'] === 'relation') {
                    $where[] = $neg ? "($f IS NULL OR $f != ?)" : "$f = ?";
                } else {
                    $where[] = 'id ' . ($neg ? 'NOT ' : '') . 'IN (SELECT entry_id FROM ' . Tables::pivot($table, $f) . ' WHERE target_id = ?)';
                }
                $params[] = $tid;
                continue;
            }
            // Funktionen (Core\Data\Roles, JSON): Wert = Schlüssel einer Liste, Verknüpfung entry:… oder Funktionstext (enthält)
            if (($field['type'] ?? '') === Roles::TYPE) {
                $where[] = ($op === '!=' ? 'COALESCE(' . $f . ", '') NOT LIKE ?" : "$f LIKE ?");
                $params[] = '%' . ($op === 'contains' ? (string) $v : json_encode((string) $v, JSON_UNESCAPED_UNICODE)) . '%';
                continue;
            }
            if (($field['type'] ?? '') === 'multiselect' || $op === 'contains') {
                $where[] = "$f LIKE ?";
                $params[] = '%' . (($field['type'] ?? '') === 'multiselect' ? json_encode((string) $v) : $v) . '%';
                continue;
            }
            $sqlOp = match ($op) { '!=' => '!=', '>' => '>', '<' => '<', '>=' => '>=', '<=' => '<=', default => '=' };
            // „heute“ als Wert für Datumsfelder (z. B. nur künftige Termine)
            $where[] = "$f $sqlOp ?";
            $params[] = $v === 'heute' ? date('Y-m-d') : $v;
        }
        return $where;
    }

    public static function find(array $table, int $id): ?array
    {
        self::guard($table);
        $params = [];
        $sel = self::select($table, $params);
        $params[] = $id;
        $r = Tables::db($table)->fetch("SELECT $sel FROM {$table['table']} WHERE id = ?", $params);
        return $r ? self::attach($table, [self::decode($table, $r)])[0] : null;
    }

    /** $source (nur geteilte Tabellen): nur Einträge dieser Quelle, z. B. 'site' für Detailseiten der Website */
    public static function bySlug(array $table, string $slug, bool $publishedOnly = true, ?string $lang = null, ?string $source = null): ?array
    {
        self::guard($table);
        $params = [];
        $sql = 'SELECT ' . self::select($table, $params) . " FROM {$table['table']} WHERE slug = ?" . ($publishedOnly ? " AND status = 'published'" : '')
            . (($vis = Exposure::visibleSql($table)) !== '' ? ' AND ' . $vis : '');   // Kontakte: Detailseite/Visitenkarte nur mit Freigabe
        $params[] = $slug;
        if ($lang !== null) {
            $sql .= ' AND ' . \Core\Lang::sql();
            $params[] = \Core\Lang::norm($lang);
        }
        if ($source !== null && Tables::isShared($table)) {
            $sql .= ' AND ' . Shared::sourceSql($table, $source, $params, fn(array $w, array &$p) => self::conditions($table, $w, $p));
        }
        $r = Tables::db($table)->fetch($sql, $params);
        return $r ? self::attach($table, [self::decode($table, $r)])[0] : null;
    }

    private static function decode(array $table, array $r): array
    {
        $shared = Tables::isShared($table);
        foreach ($table['fields'] as $f) {
            if ($shared && in_array($f['type'], ['media', 'file'], true)) {
                // Geteilt: gespeichert ist die Pool-ID – für diese Website als eigener Verweis (Medien-ID der Website)
                $r[$f['name']] = Shared::fromPool($table, $r[$f['name']] ?? null);
                continue;
            }
            if ($f['type'] === 'multiselect') {
                $r[$f['name']] = json_decode((string) ($r[$f['name']] ?? ''), true) ?: [];
            } elseif ($f['type'] === 'group') {
                $r[$f['name']] = self::groupRows($f, $r[$f['name']] ?? null);
            } elseif ($f['type'] === 'mediatext') {
                $r[$f['name']] = \Core\Fields::mediaTextSections($r[$f['name']] ?? null, !empty($f['sections']));
            } elseif ($f['type'] === \Core\Hotspots::TYPE) {
                $r[$f['name']] = \Core\Hotspots::normalize($r[$f['name']] ?? null);
            } elseif (\Core\Combo::is($f['type'])) {
                $r[$f['name']] = \Core\Combo::items($r[$f['name']] ?? null);
            } elseif ($f['type'] === EntryBlocks::TYPE) {
                $r[$f['name']] = EntryBlocks::items($r[$f['name']] ?? null);
            } elseif ($f['type'] === 'bool') {
                $r[$f['name']] = (bool) ($r[$f['name']] ?? false);
            } elseif (in_array($f['type'], ['media', 'file', 'relation'], true)) {
                $r[$f['name']] = $r[$f['name']] !== null ? (int) $r[$f['name']] : null;
            }
        }
        $r['id'] = (int) $r['id'];
        // Freigabe je Eintrag (Core\Data\Exposure, Modus „Redaktion entscheidet“)
        if (array_key_exists(Exposure::STATE, $r)) $r[Exposure::STATE] = Exposure::entryState($r);
        if ($shared) {
            $r['suggest'] = !empty($r['suggest']);
            $r['_pick'] ??= null;
            // Netzwerk mit Weitergabe-Stufen: fremde Einträge überall nur in der öffentlichen Fassung (Verwaltung, API, Apps, Website)
            if (Network::levelsOn($table) && Shared::isForeign($table, $r)) $r = Network::foreignView($table, $r);
        }
        return $r;
    }

    // ================================================================= Formular-Schema

    /** Felder der Tabelle als Fields-Schema (für Formulare und Bereinigung) */
    public static function schema(array $table, ?array $e = null): array
    {
        $out = [];
        foreach ($table['fields'] as $f) {
            $def = ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required'],
                'help' => $f['help'] ?? '', 'width' => $f['width'] ?? ''];
            if (in_array($f['type'], ['select', 'multiselect'], true)) {
                $def['options'] = $f['options'] ?? [];
                if (!empty($f['options_from'])) $def['options_from'] = (string) $f['options_from'];   // Liste: „+ neu“, „Liste bearbeiten“ (Core\Fields)
                if (Tags::isFree($f)) { $def['free'] = true; $def['vocab_key'] = Tags::vocab($table['handle'], $f); }   // Schlagworte (Core\Data\Tags)
            }
            if ($f['type'] === 'group') {
                $def = self::groupSchema($f) + $def;
            }
            // Zahl mit Einheit (Core\Data\Units): Einheit neben dem Eingabefeld, Schrittweite nach Nachkommastellen
            if ($f['type'] === 'number') {
                foreach (['unit', 'unit_pos', 'decimals'] as $uk) if (isset($f[$uk])) $def[$uk] = $f[$uk];
                if (isset($f['decimals'])) $def['step'] = (int) $f['decimals'] > 0 ? '0.' . str_repeat('0', (int) $f['decimals'] - 1) . '1' : '1';
            }
            if ($f['type'] === 'media') $def['accept'] = 'visual';   // Medienfelder: Bild oder Video (Media::visual)
            if ($f['type'] === 'mediatext') $def['sections'] = !empty($f['sections']);   // „Mehrere Abschnitte“
            if ($f['type'] === 'richtext' && !empty($f['profile'])) $def['profile'] = (string) $f['profile'];   // Editor-Profil
            if ($f['type'] === \Core\Hotspots::TYPE) $def['image_field'] = (string) \Core\Hotspots::imageField($table, $f);   // Marker-Editor: Bild des Eintrags
            if (\Core\Combo::is($f['type'])) $def = \Core\Combo::schema($f, $table) + $def;
            if ($f['type'] === EntryBlocks::TYPE) $def['blocks'] = (array) ($f['blocks'] ?? []);   // erlaubte Blocktypen   // Kombifeld: Eingabe als Wiederholer mit festen Unterfeldern
            if ($f['type'] === 'datetime' && Calendar::enabled($table)) {
                // Kalender: Beginn/Ende zeigen bei „ganztägig“ nur das Datum (Core\Fields 'date_only_if', resources/js/_dateonly.js)
                $cal = Calendar::config($table);
                if ((string) $cal['all_day'] !== '' && in_array($f['name'], [$cal['start'], $cal['end']], true)) $def['date_only_if'] = (string) $cal['all_day'];
            }
            if ($f['type'] === 'recurrence') {
                // Regel-Editor liest Beginn (Wochentag, Tag im Monat) und „ganztägig“ aus dem Formular
                $cal = Calendar::config($table);
                $def['start_field'] = $cal['start'] ?: (array_values(array_filter($table['fields'], fn($x) => in_array($x['type'], ['datetime', 'date'], true)))[0]['name'] ?? '');
                $def['all_day_field'] = $cal['all_day'];
            }
            // Termin (Core\Data\EventRef): Auswahl aus Terminen und Vorkommen des Kalenders
            if ($f['type'] === EventRef::TYPE) {
                $def['type'] = 'select';
                $def['options'] = ($ct = Tables::findContent($f['target'] ?? '')) ? EventRef::options($ct, $e[$f['name']] ?? null) : [];
            }
            if (in_array($f['type'], ['relation', 'relations'], true)) {
                $target = Tables::findContent($f['target'] ?? '');
                $def['type'] = $f['type'] === 'relation' ? 'select' : 'multiselect';
                $def['options'] = $target ? self::titles($target) : [];
                // Ziel mit Datum (Kalender; ohne Ende zählt der Tag des Beginns): Datum in der Auswahl, kommende zuerst, vergangene erst auf Wunsch (Fields: 'past')
                if ($target && Calendar::enabled($target)) [$def['options'], $def['past']] = self::calendarChoices($target);
                if ($target) {
                    $def['relation'] = ['table' => $target['name'], 'singular' => $target['singular'], 'create' => url('/admin/data/' . $target['handle'] . '/quick'),
                        'handle' => $target['handle'], 'picker' => url('/admin/api/picker/' . $target['handle'])];
                }
            }
            $out[] = $def;
        }
        return $out;
    }

    /**
     * Eingabemaske der Redaktion (Verwaltung, Seitenleiste „Eintrag bearbeiten“): Datenfelder wie schema(), dazwischen die
     * Abschnitte als Zwischenüberschrift (Beschreibung als Hilfe; Darstellung „eingeklappt“ als aufklappbarer Abschnitt mit
     * „3 von 7 ausgefüllt“) und Freitext als Hinweis – gleiche Gliederung wie das Formular.
     * Gespeichert und geprüft wird weiter mit schema() (Gestaltung hat keine Werte; Fields überspringt 'heading').
     */
    public static function formSchema(array $table, ?array $e = null): array
    {
        $data = array_column(self::schema($table, $e), null, 'name');
        // Verknüpfung (ein Eintrag) auf eine Tabelle ohne Einträge und ohne Wert: im Formular ausblenden – eine leere Auswahl verwirrt
        // (z. B. „Ort aus der Liste“ neben Ort und Standort); sobald die Zieltabelle Einträge hat, erscheint das Feld wieder
        foreach ($data as $k => $df) {
            if (($df['type'] ?? '') === 'select' && !empty($df['relation']) && empty($df['options']) && ($e === null || ($e[$k] ?? null) === null || ($e[$k] ?? '') === '')) unset($data[$k]);
        }
        // Merkmal „Öffentlich“/„Intern“ an jedem Datenfeld (Core\Fields::renderExpose, Regeln aus Exposure::fieldReach): fest bei
        // „immer“/„nie“, umschaltbar bei „Redaktion entscheidet“. Nicht in Eingängen und nicht am Schalter „Auf der Website zeigen“.
        if (!Tables::isInbox($table)) {
            $tg = Exposure::targets($table);
            $labels = array_combine($tg, array_map([Exposure::class, 'targetLabel'], $tg));
            foreach ($table['fields'] as $f) {
                $n = (string) ($f['name'] ?? '');
                if (!isset($data[$n]) || Tables::isLayout($f) || (Exposure::perEntry($table) && $n === Kinds::PUBLIC_FIELD)) continue;
                $data[$n]['expose'] = ['field' => $f, 'targets' => $tg, 'labels' => $labels];
            }
        }
        $out = [];
        // Kontakte (Core\Data\Kinds): Felder „Nur Website“ (Vita, Über mich …) gesammelt im Abschnitt „Für die Website“ am Ende
        $web = [];
        $contacts = Kinds::isContacts($table);
        $roles = $contacts && Roles::has($table);
        foreach (Tables::allFields($table) as $f) {
            $type = $f['type'] ?? '';
            if (!empty($f['legacy'])) continue;            // Altfelder nach data:convert: ausgeblendet (Werte bleiben für --revert)
            if ($roles && ($f['name'] ?? '') === 'position') continue;   // Hauptfunktion: kommt aus den Funktionen (Core\Data\Roles)
            if ($type === 'section') $out[] = ['type' => 'heading', 'label' => (string) $f['label'], 'help' => (string) ($f['help'] ?? '')]
                + (($f['style'] ?? '') === 'collapsed' ? ['collapse' => true, 'count' => true] : []);   // eingeklappt mit Zählung (Core\Fields)
            elseif ($type === 'content') $out[] = ['type' => 'heading', 'label' => '', 'html' => \Core\Sanitizer::block((string) ($f['text'] ?? ''))];
            elseif ($contacts && Exposure::isWebsiteOnly($f) && isset($f['name'], $data[$f['name']])) $web[] = $data[$f['name']];
            elseif (isset($f['name'], $data[$f['name']])) {
                $out[] = $data[$f['name']];
                // Wissen (Core\Data\Knowledge::addOptions): neue Bereiche/Schlagworte direkt beim Eintrag anlegen – vorhandene sind Vorschläge
                if (Kinds::isKnowledge($table) && in_array($f['name'], ['bereich', 'schlagworte'], true) && empty($f['options_from']) && empty($f['free'])) $out[] = ['name' => Knowledge::NEW_PREFIX . $f['name'], 'type' => 'text',
                    'label' => $f['name'] === 'bereich' ? __('Neuer Bereich') : __('Neue Schlagworte'), 'width' => 'half', 'maxlength' => 300,
                    'help' => $f['name'] === 'bereich' ? __('Nur ausfüllen, wenn der Bereich oben noch fehlt – er wird angelegt und gewählt.') : __('Durch Komma getrennt, z. B. „Beratung, Veranstaltung“. Vorhandene Schlagworte oben ankreuzen.')];
            }
        }
        if ($web) $out = [...$out, ['type' => 'heading', 'label' => __('Für die Website'), 'help' => __('Erscheint nur auf der Website (je nach Freigabe des Kontakts) – nicht in Adressbuch-Apps, Visitenkarten oder Exporten.')], ...$web];
        return $out;
    }

    /**
     * Wiederholbare Gruppe als Fields-Schema: fields (Unterfelder), min, max, item_label, add_label.
     * $site = true: Beschriftungen in der Sprache der Seite (Übersetzung der Definition, sonst lt()) – für öffentliche Formulare.
     */
    public static function groupSchema(array $f, bool $site = false): array
    {
        $tr = fn(string $s) => $site && $s !== '' ? lt($s) : $s;
        $subs = [];
        foreach ((array) ($f['fields'] ?? []) as $sf) {
            $label = $site ? (isset($sf['labels'][\Core\Lang::current()]) ? Tables::label($sf) : $tr((string) $sf['label'])) : (string) $sf['label'];
            $d = ['name' => $sf['name'], 'label' => $label, 'type' => $sf['type'], 'required' => !empty($sf['required']), 'width' => $sf['width'] ?? ''];
            if ($sf['type'] === 'select') {
                $d['options'] = [];
                foreach ((array) ($sf['options'] ?? []) as $k => $v) {
                    $d['options'][$k] = $site ? (isset($sf['options_i18n'][\Core\Lang::current()][$k]) ? Tables::optionLabel($sf, (string) $k) : $tr((string) $v)) : $v;
                }
            }
            if (in_array($sf['type'], ['text', 'email', 'tel'], true)) $d['max'] = 255;
            if ($sf['type'] === 'textarea') $d['max'] = 1000;
            $subs[] = $d;
        }
        return ['fields' => $subs, 'min' => (int) ($f['min'] ?? 0), 'max' => (int) ($f['max'] ?? 10),
            'item_label' => $tr((string) ($f['item_label'] ?? '')) ?: ($site ? lt('Eintrag') : 'Eintrag'), 'add_label' => $tr((string) ($f['add_label'] ?? ''))];
    }

    /** Wert einer Gruppe als Liste von Zeilen (alte Einzelwerte = eine Zeile im ersten Unterfeld) */
    public static function groupRows(array $f, mixed $v): array
    {
        if (is_string($v) && $v !== '' && ($j = json_decode($v, true)) !== null && is_array($j)) $v = $j;
        if (is_scalar($v) && trim((string) $v) !== '') return [[($f['fields'][0]['name'] ?? 'wert') => (string) $v]];
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    /**
     * Unterfeld-Wert als Klartext (Verwaltung, Ausgabe). $lang: Sprache der Auswahltexte (null = aktuelle).
     */
    public static function groupCell(array $sf, mixed $v, ?string $lang = null): string
    {
        if ($v === null || $v === '' || $v === []) return '';
        return match ($sf['type'] ?? 'text') {
            'bool' => $v ? '✓' : '',
            'select' => Tables::optionLabel($sf, (string) $v, $lang),
            'date' => preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) $v) ? ($lang ? \Core\Format::for($lang) : fmt())->date((string) $v) : (string) $v,
            'number' => ($lang ? \Core\Format::for($lang) : fmt())->decimal($v),
            'iban' => \Core\Iban::format((string) $v),
            default => is_scalar($v) ? (string) $v : '',
        };
    }

    /** Kurzfassung für Listen: „Ibuprofen, Paracetamol +1“ bzw. „3 Einträge“ */
    public static function groupSummary(array $f, mixed $v): string
    {
        $rows = self::groupRows($f, $v);
        if (!$rows) return '';
        $first = $f['fields'][0] ?? null;
        $vals = $first ? array_values(array_filter(array_map(fn($r) => self::groupCell($first, $r[$first['name']] ?? null), $rows), fn($s) => $s !== '')) : [];
        if (!$vals) return count($rows) === 1 ? __('1 Eintrag') : __('{n} Einträge', ['n' => count($rows)]);
        $shown = array_slice($vals, 0, 2);
        return mb_strimwidth(implode(', ', $shown), 0, 80, '…') . (count($rows) > count($shown) ? ' +' . (count($rows) - count($shown)) : '');
    }

    /** id → Titel aller Einträge (für Verknüpfungen) */
    /**
     * Auswahl aus einer Kalender-Tabelle: „Titel · Datum“, kommende Termine aufsteigend, danach vergangene absteigend.
     * @return array{0: array<int, string>, 1: list<int>} Optionen, IDs vergangener Termine
     */
    public static function calendarChoices(array $table): array
    {
        $now = new \DateTimeImmutable('today');
        $up = $down = [];
        foreach (self::query($table, ['status' => 'all', 'limit' => 1000, 'source' => 'all']) as $e) {
            $span = Calendar::span($table, $e);
            $label = self::title($table, $e) . ($span ? ' · ' . fmt()->date($span['start']->format('Y-m-d')) : '');
            $end = $span ? ($span['has_end'] ? $span['end'] : $span['start']->setTime(0, 0)->modify('+1 day')) : null;
            $row = [(int) $e['id'], $label, $span ? $span['start']->getTimestamp() : 0];
            if ($end === null || $end > $now) $up[] = $row; else $down[] = $row;
        }
        usort($up, fn($a, $b) => $a[2] <=> $b[2]);
        usort($down, fn($a, $b) => $b[2] <=> $a[2]);
        $opts = [];
        foreach ([...$up, ...$down] as [$id, $label]) $opts[$id] = $label;
        return [$opts, array_map(fn($r) => $r[0], $down)];
    }

    public static function titles(array $table): array
    {
        $out = [];
        foreach (self::query($table, ['status' => 'all', 'limit' => 1000, 'source' => 'all']) as $e) {
            $out[$e['id']] = self::title($table, $e);
        }
        return $out;
    }

    // ================================================================= Speichern

    /**
     * Eintrag anlegen oder ändern.
     * $in: Feldwerte + optional slug, status. $note: Notiz der Version (Core\Data\Revisions). @return array{0: ?int, 1: array} [id, errors]
     */
    public static function save(array $table, ?int $id, array $in, string $note = ''): array
    {
        self::guard($table);
        $current = $id ? self::find($table, $id) : null;
        if ($id && !$current) {
            return [null, ['_' => 'Eintrag nicht gefunden.']];
        }
        // Bearbeitungssperre (Core\EditLock): jemand anderes bearbeitet diesen Eintrag gerade
        if ($id && ($lockedBy = \Core\EditLock::blockedFor('entry', $table['handle'] . ':' . $id))) {
            return [null, ['_' => \Core\EditLock::message($lockedBy)]];
        }
        // Geteilte Tabelle: jede Website ändert nur ihre eigenen Einträge
        $shared = Tables::isShared($table);
        if ($current && $shared && Shared::isForeign($table, $current)) {
            return [null, ['_' => __('Dieser Eintrag gehört zu einer anderen Website und lässt sich hier nicht ändern.')]];
        }
        // Externe Quellen (Core\Sources): übernommene Einträge ändert nur der Abgleich – Verwaltung, API, MCP, DAV sind schreibgeschützt
        // (auch Termine aus Kalender-Abos in geteilten Tabellen: Herkunft am Eintrag, Core\Data\Network::external)
        if ($current && !\Core\Sources\Sync::$writing && (\Core\Sources\Sources::isExternal($table, (int) $id) || Network::external($current) !== null)) {
            return [null, ['_' => __('Dieser Eintrag stammt aus einer externen Quelle und wird bei jedem Abruf aktualisiert – Änderungen bitte in der Quelle vornehmen.')]];
        }
        $db = Tables::db($table);
        // Teilaktualisierung (z. B. per API): fehlende Felder behalten ihren Wert
        if ($current) {
            foreach ($table['fields'] as $f) {
                if (!array_key_exists($f['name'], $in)) $in[$f['name']] = $current[$f['name']];
            }
        }
        // Tabellenarten (Core\Data\Kinds): Kontakte – Anzeigename aus Vor-/Nachname, neue Kontakte zuerst nicht öffentlich
        $in = Kinds::beforeSave($table, $current, $in);
        [$values, $errors] = Fields::sanitize(self::schema($table, $in + ($current ?? [])), $in, $current ?? []);
        // Funktionen je Person (Core\Data\Roles): Verknüpfungen prüfen, Listen ableiten, Hauptfunktion in position
        if (!$errors) [$values, $errors] = Roles::apply($table, $current, $values);
        // Bedingungen: ausgeblendete Felder leeren, „Pflicht wenn“ und Vergleiche prüfen (gilt für Verwaltung, API, MCP, DAV, Formulare)
        [$values, $errors] = Rules::apply($table['fields'], $values, $errors);
        // Inhaltsblöcke (Feldtyp „blocks“): Rollenrechte an Blöcken wie auf Seiten (Core\BlockGuard) – Verwaltung, Website, API, MCP
        foreach ($errors ? [] : $table['fields'] as $f) {
            if ($f['type'] !== EntryBlocks::TYPE) continue;
            try {
                $values[$f['name']] = \Core\BlockGuard::forSave(EntryBlocks::items($current[$f['name']] ?? null), (array) ($values[$f['name']] ?? []), \Core\EditLock::apiActor() ?: null);
            } catch (\Core\BlockDenied $e) {
                $errors[$f['name']] = $e->getMessage();
            }
        }
        if ($errors) {
            return [null, $errors];
        }
        $row = [];
        $pivots = [];
        foreach ($table['fields'] as $f) {
            $v = $values[$f['name']] ?? null;
            if ($f['type'] === 'relations') {
                $pivots[$f['name']] = array_values(array_unique(array_filter(array_map('intval', (array) $v))));
                continue;
            }
            $row[$f['name']] = match (true) {
                $f['type'] === 'multiselect' => json_encode(array_values((array) $v), JSON_UNESCAPED_UNICODE),
                $f['type'] === 'group', \Core\Combo::is($f['type']), $f['type'] === EntryBlocks::TYPE => $v ? json_encode(array_values((array) $v), JSON_UNESCAPED_UNICODE) : null,
                $f['type'] === \Core\Hotspots::TYPE => ($hs = \Core\Hotspots::normalize($v)) && $hs['items'] ? json_encode($hs, JSON_UNESCAPED_UNICODE) : null,
                $f['type'] === 'mediatext' => ($secs = \Core\Fields::mediaTextSections($v, !empty($f['sections']))) ? json_encode($secs, JSON_UNESCAPED_UNICODE) : null,
                $f['type'] === 'bool' => $v ? 1 : 0,
                in_array($f['type'], ['media', 'file', 'relation'], true) => $v !== null && $v !== '' ? (int) $v : null,
                $f['type'] === 'number' => $v === null || $v === '' ? null : (float) $v,
                default => $v === null ? null : (string) $v,
            };
            // Geteilt: Bilder/Dateien liegen im Pool der Tabelle, gespeichert wird die Pool-ID
            if ($shared && in_array($f['type'], ['media', 'file'], true) && $row[$f['name']] !== null) {
                try {
                    $row[$f['name']] = Shared::toPool($table, $row[$f['name']]);
                } catch (\Throwable $ex) {
                    return [null, [$f['name'] => __('„{label}“: Datei konnte nicht in die geteilten Medien übernommen werden ({error}).', ['label' => $f['label'], 'error' => $ex->getMessage()])]];
                }
            }
        }
        // Slug: aus Eingabe oder Titel, je Tabelle eindeutig
        $title = (string) ($values[$table['settings']['title_field']] ?? '');
        // Adresse bewusst geleert (Feld übergeben, aber leer) → neu aus dem Titel; nicht übergeben → bisherige behalten
        $keep = array_key_exists('slug', $in) && trim((string) $in['slug']) === '' ? '' : ($current['slug'] ?? '');
        $slug = Pages::slugify((string) ($in['slug'] ?? '') ?: $keep ?: strip_tags($title) ?: 'eintrag');
        $base = $slug;
        $lang = array_key_exists('lang', $in) ? (\Core\Lang::valid((string) $in['lang']) && $in['lang'] !== \Core\Lang::default() ? (string) $in['lang'] : null) : ($current['lang'] ?? null);
        $row['lang'] = $lang;
        for ($n = 2; $db->fetchValue("SELECT id FROM {$table['table']} WHERE slug = ? AND id != ? AND " . \Core\Lang::sql(), [$slug, (int) $id, \Core\Lang::norm($lang)]); $n++) {
            $slug = $base . '-' . $n;
        }
        $row['slug'] = $slug;
        $status = ($in['status'] ?? ($current['status'] ?? 'published')) === 'draft' ? 'draft' : 'published';
        if (!$table['settings']['workflow']) $status = 'published';
        // Zeitplan (Core\Schedule): „Online ab“ in der Zukunft hält den Eintrag offline, bis der Zeitpunkt erreicht ist
        if (array_key_exists('online_from', $in) || array_key_exists('online_until', $in)) {
            [$from, $until, $sErr] = \Core\Schedule::check($in['online_from'] ?? ($current['online_from'] ?? null), $in['online_until'] ?? ($current['online_until'] ?? null));
            if ($sErr) return [null, $sErr];
            \Core\Schedule::ensure($table);
            $row['online_from'] = $from;
            $row['online_until'] = $until;
            $scheduled = true;
        }
        // „Erscheint am“ (Einstellung publish_field, z. B. News-Datum): „Online ab“ folgt immer dem Datumsfeld – auch gegen eine
        // Eingabe im Zeitplan. Online + Datum in der Zukunft → geplant; Datum erreicht → sofort online; Offline → kein Zeitplan.
        if (self::publishField($table) !== null && \Core\Schedule::ensure($table)) {
            $want = in_array($in['status'] ?? null, ['draft', 'published'], true) ? (string) $in['status'] : ($current ? self::intended($current) : 'published');
            $at = self::publishAt($table, $values);
            $row['online_from'] = $want === 'published' && $at !== null && $at > now() ? $at : null;
            $status = $want;
            $scheduled = true;
        }
        // „Auf der Startseite hervorheben“ (Core\Data\Featured): nur, wenn das Formular die Angaben mitschickt – sonst bleibt der Stand
        if (array_key_exists(Featured::COL, $in) && Featured::enabled($table)) {
            [$fv, $fErr] = Featured::input($in);
            if ($fErr) return [null, $fErr];
            Featured::ensure($table);
            $row += $fv;
        }
        if (\Core\Schedule::pending($row + ($current ?? []))) $status = 'draft';
        $row['status'] = $status;
        $row['updated_at'] = now();
        if ($status === 'published' && empty($current['published_at'])) {
            $row['published_at'] = now();
        }
        // Freigabe je Eintrag: Schalter an den Feldern („Redaktion entscheidet“); ohne Angabe bleibt der Stand, neue Einträge den Standard
        if (Exposure::hasEditorChoice($table)) {
            $row[Exposure::STATE] = json_encode(Exposure::cleanState($table, $in[Exposure::STATE] ?? null, $current), JSON_UNESCAPED_UNICODE);
        }
        // Serien (Art calendar, Core\Data\Series): Verweis auf den Serienkopf, ersetztes Vorkommen, UID aus Kalender-Apps – nur interne Aufrufer
        if (Kinds::isCalendar($table)) {
            foreach ([Series::SERIES, Series::RID, Series::UID] as $k) {
                if (!array_key_exists($k, $in)) continue;
                $row[$k] = $k === Series::SERIES ? ((int) $in[$k] > 0 ? (int) $in[$k] : null) : (($v = trim((string) $in[$k])) !== '' ? mb_substr($v, 0, $k === Series::RID ? 20 : 255) : null);
            }
        }
        // Kontakte (Art contacts, Core\Data\VCards): UID aus App/Import und unbekannte vCard-Eigenschaften – nur interne Aufrufer
        if (Kinds::isContacts($table)) {
            if (array_key_exists(VCards::UID, $in)) $row[VCards::UID] = ($v = trim((string) $in[VCards::UID])) !== '' ? mb_substr($v, 0, 255) : null;
            if (array_key_exists(VCards::EXTRA, $in)) $row[VCards::EXTRA] = $in[VCards::EXTRA] === null ? null : mb_strcut((string) $in[VCards::EXTRA], 0, VCards::MAX_EXTRA);
        }
        // Netzwerk (Core\Data\Network): Weitergabe-Stufe je Eintrag – nur mit Schalter; ohne Angabe bleibt der Stand bzw. der Standard
        if ($shared && Network::levelsOn($table)) $row += Network::row($table, $in, $current);
        // Herkunft aus einem Kalender-Abo (nur der Abgleich setzt sie)
        if (\Core\Sources\Sync::$writing && array_key_exists(Network::EXTERNAL, $in)) $row[Network::EXTERNAL] = $in[Network::EXTERNAL];
        if ($shared && array_key_exists('_suggest', $in)) {
            // „Dem Verband vorschlagen“ – nur Mitglieder, nicht die Eigentümer-Website
            $row['suggest'] = !Shared::isOwner($table) && !empty($in['_suggest']) && $in['_suggest'] !== '0' ? 1 : 0;
        }
        // Versionen: vor der ersten Änderung den bisherigen Stand sichern (Abgleich externer Quellen ausgenommen)
        $versioned = !\Core\Sources\Sync::$writing;
        if ($current && $versioned && !Revisions::has($table, (int) $id)) Revisions::record($table, $current, __('Ausgangsstand'));
        if ($current) {
            $db->update($table['table'], $row, 'id = :id', ['id' => $id]);
            // Options-Tabelle (Core\Data\OptionSource): neuer Kurzname → gespeicherte Werte nachziehen
            if (($current['slug'] ?? '') !== '' && $current['slug'] !== ($row['slug'] ?? $current['slug']) && \Core\Lang::norm($current['lang'] ?? null) === \Core\Lang::default()) {
                OptionSource::renamed($table, (string) $current['slug'], (string) $row['slug']);
            }
            // Detailseite: alte Adresse leitet weiter (Core\Redirects\Redirects::entryMoved – nur veröffentlichte Einträge, Website live)
            if (isset($row['slug']) && ($current['slug'] ?? '') !== $row['slug']) {
                try {
                    \Core\Redirects\Redirects::entryMoved($table, $current, (string) $row['slug']);
                } catch (\Throwable $ex) {
                    error_log('[redirects] ' . $ex->getMessage());   // Speichern des Eintrags geht vor
                }
            }
        } else {
            $row['created_at'] = now();
            $row['sort'] = (int) $db->fetchValue("SELECT COALESCE(MAX(sort), 0) + 10 FROM {$table['table']}");
            if ($shared) $row['origin_site'] = site()->key;
            $id = $db->insert($table['table'], $row);
        }
        foreach ($pivots as $name => $ids) {
            $pv = Tables::pivot($table, $name);
            $db->query("DELETE FROM $pv WHERE entry_id = ?", [$id]);
            foreach ($ids as $i => $tid) {
                $db->insert($pv, ['entry_id' => $id, 'target_id' => $tid, 'sort' => $i]);
            }
        }
        self::changed($table);
        Occurrences::changed($table, (int) $id);          // Vorkommens-Index der Serie (Kalender)
        if (!empty($scheduled)) \Core\Schedule::refresh();
        if ($versioned && ($saved = self::find($table, (int) $id))) {
            $was = $current['status'] ?? null;
            $note = $note !== '' ? $note : (!$current ? __('Angelegt') : ($was !== $status ? ($status === 'published' ? __('Veröffentlicht') : __('Als Entwurf gespeichert')) : ''));
            Revisions::record($table, $saved, $note);
        }
        self::events($table, (int) $id, $current, $status);
        // Push: zum ersten Mal veröffentlicht → Mitteilung an die Abos der Tabelle (Core\Push\Topics, nur wenn eingeschaltet)
        if ($status === 'published' && empty($current['published_at'])) \Core\Push\Topics::published($table, (int) $id, null);
        return [$id, []];
    }

    /**
     * Ereignisse für Erweiterungen (Extension::on) nach dem Speichern: entry.saved ($table, $entry, $created, $old) und bei einem
     * Wechsel des Status entry.published bzw. entry.unpublished ($table, $entry). Eintrag nur laden, wenn jemand zuhört.
     */
    private static function events(array $table, int $id, ?array $old, string $status): void
    {
        $was = $old['status'] ?? null;
        $pub = $status === 'published' && $was !== 'published' ? 'entry.published' : ($status !== 'published' && $was === 'published' ? 'entry.unpublished' : null);
        // immer senden: Aktionslog (Core\Activity) und Erweiterungen
        $e = self::find($table, $id);
        if (!$e) return;
        \Core\Extensions::emit(new \Core\Events\EntrySaved($table, $e, $old));
        if ($pub) \Core\Extensions::emit($pub === 'entry.published' ? new \Core\Events\EntryPublished($table, $e) : new \Core\Events\EntryUnpublished($table, $e));
    }

    public static function delete(array $table, int $id): void
    {
        self::guard($table);
        $db = Tables::db($table);
        // Stand vor dem Löschen für Erweiterungen (Core\Events\EntryDeleted) – nur laden, wenn jemand zuhört
        $before = \Core\Extensions::listens('entry.deleted') ? self::find($table, $id) : null;
        // Serienkopf (Art calendar): abweichende Einzeltermine der Serie gehören dazu und gehen mit
        if (Kinds::isCalendar($table)) {
            foreach ($db->fetchAll("SELECT id FROM {$table['table']} WHERE " . Series::SERIES . ' = ? AND id != ?', [$id, $id]) as $ov) self::delete($table, (int) $ov['id']);
        }
        Revisions::forget($table, $id);
        // Options-Tabelle (Core\Data\OptionSource): Kurzname merken – Werte, die nicht neu zugeordnet wurden, danach leeren
        $optSlug = null;
        if (!Tables::isShared($table) && OptionSource::isSource($table) && ($or = $db->fetch("SELECT slug, lang FROM {$table['table']} WHERE id = ?", [$id]))
            && \Core\Lang::norm($or['lang'] ?? null) === \Core\Lang::default()) $optSlug = (string) $or['slug'];
        if (Tables::isShared($table)) {
            // Geteilt: nur eigene Einträge; Auswahl aller Websites mit entfernen
            if ($db->query("DELETE FROM {$table['table']} WHERE id = ? AND origin_site = ?", [$id, site()->key])->rowCount() === 0) return;
            $db->query('DELETE FROM share_picks WHERE pick_entry = ?', [$id]);
            // Netzwerk: Zusatzangaben aller Websites zu diesem Eintrag (Core\Data\Network)
            if ($db->fetchValue("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'share_extra'")) $db->query('DELETE FROM share_extra WHERE extra_entry = ?', [$id]);
        } else {
            $db->query("DELETE FROM {$table['table']} WHERE id = ?", [$id]);
        }
        foreach ($table['fields'] as $f) {
            if ($f['type'] === 'relations') $db->query('DELETE FROM ' . Tables::pivot($table, $f['name']) . ' WHERE entry_id = ?', [$id]);
        }
        // Verweise anderer Tabellen lösen (jeweils in deren Datenbank)
        foreach (Tables::referencing($table) as [$t, $f]) {
            if ($f['type'] === 'relation') Tables::db($t)->query("UPDATE {$t['table']} SET {$f['name']} = NULL WHERE {$f['name']} = ?", [$id]);
            else Tables::db($t)->query('DELETE FROM ' . Tables::pivot($t, $f['name']) . ' WHERE target_id = ?', [$id]);
        }
        if ($optSlug !== null && $optSlug !== '') OptionSource::rewrite($table, $optSlug, '');
        self::changed($table);
        Occurrences::changed($table, $id);
        \Core\Extensions::emit(new \Core\Events\EntryDeleted($table, $id, $before));   // Erweiterungen (Extension::on)
    }

    /**
     * Beschriftung einer Auswahl – auf der Website als Link, wenn es ein Ziel gibt: freie Schlagworte → /schlagwort/…, Liste mit Detailseiten
     * (Core\Data\OptionSource) → Detailseite des Listen-Eintrags. Ohne Link in der Verwaltung, mit $o['link'] = false und in reinem Text.
     */
    private static function optionHtml(array $f, string $key, array $o): string
    {
        $label = e(Tables::optionLabel($f, $key));
        if (empty($o['_opt_link']) || !empty($o['plain']) || (app()->request?->isAdminPath() ?? false)) return $label;
        $href = self::optionLink($f, $key);
        return $href ? '<a class="opt-link" href="' . e($href) . '">' . $label . '</a>' : $label;
    }

    /** Ziel einer Auswahl: Seite des Schlagworts bzw. Detailseite des Listen-Eintrags (null = keins) */
    public static function optionLink(array $f, string $key): ?string
    {
        if (Tags::isFree($f)) return Tags::url($key);
        if (!empty($f['options_from'])) return self::listHref((string) $f['options_from'], $key);
        return null;
    }

    /** Detailseite eines Listen-Eintrags (Kurzname) – null ohne Detailseiten */
    public static function listHref(string $handle, string $slug): ?string
    {
        static $memo = [];
        $k = $handle . ':' . $slug . ':' . \Core\Lang::current();
        if (array_key_exists($k, $memo)) return $memo[$k];
        $t = Tables::findContent($handle);
        if (!$t || empty($t['settings']['detail_page_id']) || trim((string) ($t['settings']['route'] ?? ''), '/') === '') return $memo[$k] = null;
        $e = self::bySlug($t, $slug, true, \Core\Lang::multi() ? \Core\Lang::current() : null);
        return $memo[$k] = $e ? self::href($t, $e) : null;
    }

    /** Wer verweist auf diesen Eintrag? [['table' => …, 'field' => …, 'entries' => […]], …] */
    public static function backlinks(array $table, int $id): array
    {
        $out = [];
        foreach (Tables::referencing($table) as [$t, $f]) {
            $rows = self::query($t, ['status' => 'all', 'where' => [[$f['name'], '=', (string) $id]], 'limit' => 50, 'source' => 'all']);
            if ($rows) $out[] = ['table' => $t, 'field' => $f, 'entries' => $rows];
        }
        return $out;
    }

    /** Übersetzungen eines Eintrags: [sprache => eintrag] */
    public static function translations(array $table, array $e): array
    {
        $group = (int) (($e['translation_group'] ?? null) ?: $e['id']);
        $out = [];
        foreach (self::query($table, ['status' => 'all', 'lang' => 'all', 'where' => [], 'source' => 'all', 'ids' => array_map('intval', array_column(
            Tables::db($table)->fetchAll("SELECT id FROM {$table['table']} WHERE id = ? OR translation_group = ?", [$group, $group]), 'id'))]) as $r) {
            $out[\Core\Lang::norm($r['lang'] ?? null)] = $r;
        }
        return $out;
    }

    /** Übersetzung eines Eintrags anlegen (Kopie als Entwurf in der Zielsprache, verknüpft) */
    public static function translate(array $table, int $id, string $lang): array
    {
        $e = self::find($table, $id) ?? throw new \RuntimeException('Eintrag nicht gefunden.');
        if (Shared::isForeign($table, $e)) throw new \RuntimeException(__('Dieser Eintrag gehört zu einer anderen Website und lässt sich hier nicht ändern.'));
        if (!\Core\Lang::valid($lang)) throw new \RuntimeException('Unbekannte Sprache.');
        if ($existing = self::translations($table, $e)[$lang] ?? null) return $existing;
        $group = (int) (($e['translation_group'] ?? null) ?: $e['id']);
        Tables::db($table)->update($table['table'], ['translation_group' => $group], 'id = :id', ['id' => $group]);
        $in = [];
        foreach ($table['fields'] as $f) $in[$f['name']] = $e[$f['name']] ?? null;
        [$newId, $errors] = self::save($table, null, $in + ['slug' => $e['slug'], 'status' => 'draft', 'lang' => $lang]);
        if ($errors) throw new \RuntimeException(implode(' ', $errors));
        Tables::db($table)->update($table['table'], ['translation_group' => $group], 'id = :id', ['id' => $newId]);
        return self::find($table, $newId);
    }

    /** Schnell einen Eintrag nur mit Titel anlegen (z. B. neues Schlagwort im Formular) */
    /**
     * Eintrag duplizieren: alle Felder (auch Inhaltsblöcke, Verweise auf Bilder/Dateien – die Dateien selbst nicht), Titel mit
     * „(Kopie)“, eigene Adresse, als Entwurf (Tabellen ohne Freigabe-Ablauf: sofort online). Nicht übernommen: Zeitplan,
     * Übersetzungs-Verknüpfung. Fremde Einträge geteilter Tabellen und Einträge externer Quellen lassen sich nicht duplizieren.
     * Optionale Felder mit Werten, die heute nicht mehr gültig sind (z. B. eine entfernte Auswahl), bleiben in der Kopie leer.
     * @return array{0: ?int, 1: array<string, string>, 2: list<string>} [neue ID, Fehler, Bezeichnungen leer gelassener Felder]
     */
    public static function duplicate(array $table, int $id): array
    {
        self::guard($table);
        $src = self::find($table, $id);
        if (!$src) return [null, ['_' => __('Eintrag nicht gefunden.')], []];
        if (Tables::isShared($table) && Shared::isForeign($table, $src)) return [null, ['_' => __('Dieser Eintrag gehört zu einer anderen Website und lässt sich hier nicht duplizieren.')], []];
        if (\Core\Sources\Sources::isExternal($table, $id)) return [null, ['_' => __('Einträge aus einer externen Quelle lassen sich nicht duplizieren.')], []];
        $in = [];
        foreach ($table['fields'] as $f) if (array_key_exists($f['name'], $src)) $in[$f['name']] = $src[$f['name']];
        $tf = (string) ($table['settings']['title_field'] ?? '');
        if ($tf !== '' && isset($in[$tf]) && is_string($in[$tf]) && trim($in[$tf]) !== '') $in[$tf] = trim($in[$tf]) . ' ' . __('(Kopie)');
        $in['status'] = 'draft';
        $in['slug'] = '';
        if (!empty($src['lang'])) $in['lang'] = $src['lang'];
        [$newId, $errors] = self::save($table, null, $in, __('Kopie von #{id}', ['id' => $id]));
        // Titel mit „(Kopie)“ zu lang (Höchstlänge des Feldes) → mit dem Originaltitel anlegen
        if (!$newId && $tf !== '' && isset($errors[$tf]) && isset($src[$tf])) {
            $in[$tf] = $src[$tf];
            [$newId, $errors] = self::save($table, null, $in, __('Kopie von #{id}', ['id' => $id]));
        }
        // Heute ungültige Werte optionaler Felder (Altdaten, entfernte Auswahl) leer lassen statt die Kopie zu verweigern
        $dropped = [];
        if (!$newId && $errors) {
            foreach ($table['fields'] as $f) {
                $hit = array_filter(array_keys($errors), fn($k) => $k === $f['name'] || str_starts_with((string) $k, $f['name'] . '.'));
                if (!$hit || !empty($f['required'])) continue;
                $in[$f['name']] = null;
                $dropped[] = (string) ($f['label'] ?? $f['name']);
            }
            if ($dropped) [$newId, $errors] = self::save($table, null, $in, __('Kopie von #{id}', ['id' => $id]));
        }
        return [$newId, $errors, $newId ? $dropped : []];
    }

    public static function quickCreate(array $table, string $title): array
    {
        $title = trim(strip_tags($title));
        $tf = $table['settings']['title_field'];
        if ($title === '' || $tf === '') return [null, 'Bitte einen Namen angeben.'];
        $existing = Tables::db($table)->fetchValue("SELECT id FROM {$table['table']} WHERE $tf = ?", [$title]);
        if ($existing) return [(int) $existing, null];
        $in = [$tf => $title, 'status' => 'published'];
        foreach ($table['fields'] as $f) {
            if ($f['required'] && $f['name'] !== $tf) return [null, "„{$table['name']}“ hat weitere Pflichtfelder – bitte dort anlegen."];
        }
        [$id, $errors] = self::save($table, null, $in);
        return [$id, $errors ? implode(' ', $errors) : null];
    }

    /**
     * „Auf der Startseite hervorheben“ direkt setzen (Stern in der Liste, Werkzeugleiste, Folien) – ohne das ganze Formular.
     * $on: null = unverändert; $order: null = unverändert, '' = leeren, Zahl = setzen. Nur eigene Einträge (geteilte Tabellen).
     * @return ?array der Eintrag danach (null: nicht gefunden)
     */
    public static function setFeatured(array $table, int $id, ?bool $on, int|string|null $order = null): ?array
    {
        self::guard($table);
        if (!Featured::enabled($table)) return null;
        Featured::ensure($table);
        $db = Tables::db($table);
        [$own, $op] = Tables::isShared($table) ? [' AND origin_site = :origin', ['origin' => site()->key]] : ['', []];
        $set = [];
        $p = ['id' => $id] + $op;
        if ($on !== null) { $set[] = Featured::COL . ' = :on'; $p['on'] = $on ? 1 : 0; }
        if ($order !== null) { $set[] = Featured::ORDER . ' = :ord'; $p['ord'] = $order === '' ? null : (int) $order; }
        if ($set) {
            $db->query("UPDATE {$table['table']} SET " . implode(', ', $set) . ", updated_at = :now WHERE id = :id$own", $p + ['now' => now()]);
            self::changed($table);
        }
        return self::find($table, $id);
    }

    /**
     * Datumsfeld, das „Online ab“ bestimmt (Tabellen-Einstellung „Erscheint am“, z. B. das Datum einer Nachricht) – null ohne
     * Einstellung, ohne Entwurf/Online (workflow) oder wenn das Feld kein Datum mehr ist.
     */
    public static function publishField(array $table): ?string
    {
        $n = (string) ($table['settings']['publish_field'] ?? '');
        if ($n === '' || empty($table['settings']['workflow']) || Tables::isInbox($table)) return null;
        $f = Tables::field($table, $n);
        return $f && in_array($f['type'], ['date', 'datetime'], true) ? $n : null;
    }

    /** Erscheinungszeitpunkt aus dem Datumsfeld als „Y-m-d H:i:00“ (Datum ohne Uhrzeit = 00:00 Uhr), null ohne Einstellung/Wert */
    public static function publishAt(array $table, array $row): ?string
    {
        $pf = self::publishField($table);
        if ($pf === null) return null;
        $v = trim(str_replace('T', ' ', (string) ($row[$pf] ?? '')));
        if (strlen($v) === 10) $v .= ' 00:00';
        return \Core\Schedule::norm($v);
    }

    /** Gewollter Status: geplante Einträge („Online ab“ in der Zukunft) sind als „Online“ gemeint, auch wenn sie bis dahin Entwurf sind */
    public static function intended(array $e): string
    {
        return \Core\Schedule::pending($e) ? 'published' : (($e['status'] ?? 'draft') === 'published' ? 'published' : 'draft');
    }

    /**
     * „Erscheint am“ auf den Bestand anwenden (nach dem Einschalten/Ändern der Einstellung): Online-Einträge mit Datum in der
     * Zukunft werden geplant, geplante folgen dem Datum (erreicht → online). Entwürfe ohne Zeitplan bleiben unberührt.
     * @return int Anzahl geänderter Einträge
     */
    public static function applyPublishField(array $table): int
    {
        if (self::publishField($table) === null || !\Core\Schedule::ensure($table)) return 0;
        $db = Tables::db($table);
        [$own, $op] = Tables::isShared($table) ? [' AND origin_site = ?', [site()->key]] : ['', []];
        $n = 0;
        $now = now();
        foreach ($db->fetchAll("SELECT * FROM {$table['table']} WHERE (status = 'published' OR (online_from IS NOT NULL AND online_from <> ''))$own", $op) as $e) {
            $at = self::publishAt($table, $e);
            $from = $at !== null && $at > $now ? $at : null;
            $status = $from !== null ? 'draft' : 'published';
            if ((string) ($e['online_from'] ?? '') === (string) $from && $e['status'] === $status) continue;
            $db->update($table['table'], ['online_from' => $from, 'status' => $status], 'id = :id', ['id' => (int) $e['id']]);
            if ($status === 'published') $db->query("UPDATE {$table['table']} SET published_at = ? WHERE id = ? AND published_at IS NULL", [$now, (int) $e['id']]);
            $n++;
        }
        if ($n) {
            self::changed($table);
            \Core\Schedule::refresh();
        }
        return $n;
    }

    public static function setStatus(array $table, array $ids, string $status): void
    {
        self::guard($table);
        $db = Tables::db($table);
        // Geteilt: nur eigene Einträge
        [$own, $op] = Tables::isShared($table) ? [' AND origin_site = :origin', ['origin' => site()->key]] : ['', []];
        $new = $status === 'draft' ? 'draft' : 'published';
        $ev = 'entry.' . ($new === 'published' ? 'published' : 'unpublished');
        $before = [];
        if (\Core\Extensions::listens($ev)) {
            foreach (array_map('intval', $ids) as $id) $before[$id] = $db->fetchValue("SELECT status FROM {$table['table']} WHERE id = ?", [$id]);
        }
        // Push: Einträge, die jetzt zum ersten Mal veröffentlicht werden (published_at noch leer)
        $first = $new === 'published' && \Core\Push\Push::on() && !empty($table['settings']['push']['enabled']) && $ids
            ? array_map('intval', array_column($db->fetchAll("SELECT id FROM {$table['table']} WHERE published_at IS NULL AND id IN (" . implode(',', array_map('intval', $ids)) . ')' . ($own ? ' AND origin_site = :origin' : ''), $op), 'id')) : [];
        // „Erscheint am“ (publish_field): Online mit Datum in der Zukunft → geplant statt sofort; Offline → Zeitplan weg
        if ($ids && self::publishField($table) !== null && \Core\Schedule::ensure($table)) {
            foreach ($db->fetchAll("SELECT * FROM {$table['table']} WHERE id IN (" . implode(',', array_map('intval', $ids)) . ')' . ($own ? ' AND origin_site = :origin' : ''), $op) as $e) {
                $at = $new === 'published' ? self::publishAt($table, $e) : null;
                $db->update($table['table'], ['online_from' => $at !== null && $at > now() ? $at : null], 'id = :id', ['id' => (int) $e['id']]);
            }
            \Core\Schedule::refresh();
        }
        // „Online ab“ in der Zukunft (Core\Schedule): bleibt offline bis zum geplanten Zeitpunkt
        if ($new === 'published' && $ids && \Core\Schedule::ensure($table)) {
            $wait = array_map('intval', array_column($db->fetchAll("SELECT id FROM {$table['table']} WHERE online_from > ? AND id IN (" . implode(',', array_map('intval', $ids)) . ')', [now()]), 'id'));
            $ids = array_values(array_diff(array_map('intval', $ids), $wait));
            $first = array_values(array_diff($first, $wait));
        }
        foreach (array_map('intval', $ids) as $id) {
            $upd = ['status' => $status === 'draft' ? 'draft' : 'published', 'updated_at' => now()];
            $db->update($table['table'], $upd, 'id = :id' . $own, ['id' => $id] + $op);
            if ($upd['status'] === 'published') {
                $db->query("UPDATE {$table['table']} SET published_at = ? WHERE id = ? AND published_at IS NULL" . ($own ? ' AND origin_site = ?' : ''), array_merge([now(), $id], array_values($op)));
            }
        }
        self::changed($table);
        foreach ($first as $id) \Core\Push\Topics::published($table, $id, null);
        // Ereignisse nur für Einträge, deren Status sich wirklich geändert hat (Erweiterungen, Extension::on)
        foreach ($before as $id => $was) {
            if ($was !== null && $was !== $new && ($e = self::find($table, $id)) && $e['status'] === $new) \Core\Extensions::emit($new === 'published' ? new \Core\Events\EntryPublished($table, $e) : new \Core\Events\EntryUnpublished($table, $e));
        }
    }

    /** Manuelle Reihenfolge speichern */
    public static function reorder(array $table, array $ids): void
    {
        self::guard($table);
        $db = Tables::db($table);
        [$own, $op] = Tables::isShared($table) ? [' AND origin_site = :origin', ['origin' => site()->key]] : ['', []];
        foreach (array_values(array_map('intval', $ids)) as $i => $id) {
            $db->update($table['table'], ['sort' => ($i + 1) * 10], 'id = :id' . $own, ['id' => $id] + $op);
        }
        self::changed($table);
    }

    // ================================================================= Ausgabe

    public static function title(array $table, array $e): string
    {
        $f = $table['settings']['title_field'];
        $t = $f !== '' ? trim(strip_tags((string) ($e[$f] ?? ''))) : '';
        return $t !== '' ? $t : ($table['singular'] . ' #' . $e['id']);
    }

    /**
     * Link für Listen, Kalender und Verknüpfungen: wie url(); fremde Einträge geteilter Tabellen auf Wunsch der Website
     * („Direkt auf die Ursprungs-Website verlinken“) mit der Adresse auf ihrer Ursprungs-Website.
     */
    public static function href(array $table, array $e): ?string
    {
        if (Tables::isShared($table) && Shared::isForeign($table, $e) && Shared::localConfig($table['shared']['key'])['link_origin']
            && ($o = Shared::originUrl($table, $e))) {
            return $o;
        }
        return self::url($table, $e);
    }

    /**
     * Absolute Adresse (für Canonical, JSON-LD, Feeds): fremde Einträge → Ursprungs-Website, falls sie Detailseiten hat – außer die
     * Website hat für die geteilte Tabelle „Canonical: eigene Adresse“ eingestellt (Shared::localConfig canonical = self)
     */
    public static function absUrl(array $table, array $e): ?string
    {
        if (Tables::isShared($table) && Shared::localConfig($table['shared']['key'])['canonical'] !== 'self' && ($o = Shared::originUrl($table, $e))) return $o;
        $u = self::url($table, $e);
        return $u !== null ? site_url() . $u : null;
    }

    /** URL der Detailseite (nur wenn eine URL-Basis und eine Detailvorlage existieren) */
    public static function url(array $table, array $e): ?string
    {
        if ($table['settings']['route'] === '' || empty($table['settings']['detail_page_id']) || empty($e['slug'])) {
            return null;
        }
        return url(\Core\Lang::prefix($e['lang'] ?? null) . '/' . $table['settings']['route'] . '/' . $e['slug']);
    }

    /** Rohwert als Text (für Platzhalter {{feld}} in normalen Textfeldern) */
    public static function text(array $table, array $e, string $name): string
    {
        return trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</li>'], ["\n", "\n", "\n"], self::html($table, $e, $name))), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * Feld als sicheres HTML ausgeben.
     * $o: ratio (Bildformat), sizes, link (bool: Verknüpfungen verlinken), date_style (short|long, sprachabhängig) oder date_format (fest)
     */
    public static function html(array $table, array $e, string $name, array $o = []): string
    {
        if ($name === '_title') return e(self::title($table, $e));
        if ($name === '_url') return e(self::href($table, $e) ?? '');
        if ($name === '_origin') {
            // Geteilte Tabellen: Name der Website, von der der Eintrag stammt
            return Tables::isShared($table) && !empty($e['origin_site']) ? e(Shared::siteInfo((string) $e['origin_site'], $table['shared']['key'])['name']) : '';
        }
        if ($name === '_when') {
            // Kalender: Zeitraum des Termins + Wiederholung, z. B. „Mo., 05.10.2026, 09:00–11:00 Uhr · Wöchentlich am Montag“
            if (!Calendar::enabled($table) || !($span = Calendar::span($table, $e))) return '';
            // Detailseite einer Serie mit ?vorkommen=…: Datum dieses Vorkommens (Core\Data\EventActions::current)
            if (($occ = EventActions::current($table, $e))) $span = ['start' => $occ['start'], 'end' => $occ['end'], 'all_day' => $occ['all_day'], 'has_end' => $occ['has_end']];
            $rec = Calendar::recurrence($table, $e);
            return e(Calendar::when($span + ['recurring' => false], $o['date_style'] ?? 'short') . ($rec['rrule'] !== '' ? ' · ' . Calendar::describe($rec) : ''));
        }
        if (in_array($name, ['created_at', 'updated_at', 'published_at'], true)) {
            return !empty($e[$name]) ? e(date_local((string) $e[$name], $o['date_style'] ?? 'short')) : '';
        }
        $f = Tables::field($table, $name) ?? Network::siteField($table, $name);   // auch Zusatzfelder dieser Website (Netzwerk)
        if (!$f) return '';
        $v = $e[$name] ?? null;
        if ($v === null || $v === '' || $v === []) return '';
        // Auswahl als Link (optionHtml): ausdrücklich ($o['link'] = true) oder auf der Detailseite dieses Eintrags – nie in Karten/Listen (Links in Links)
        $ctx = in_array($f['type'], ['select', 'multiselect'], true) ? app()->entry : null;
        $o['_opt_link'] = ($o['link'] ?? null) === true || (($o['link'] ?? null) !== false && $ctx && ($ctx['table']['handle'] ?? '') === $table['handle'] && (int) ($ctx['entry']['id'] ?? 0) === (int) ($e['id'] ?? -1));
        return match ($f['type']) {
            'richtext' => empty($o['plain']) ? \Core\RichText::enhance(emphasis_rich(Sanitizer::block((string) $v))) : Sanitizer::block((string) $v),   // *Wort* → <em class="hl"> (nur Besucher)
            'textarea' => nl2br(e((string) $v), false),
            'bool' => $v ? lt('Ja') : lt('Nein'),
            'number' => e(Units::format($f, $v)),   // mit Einheit (Core\Data\Units), sonst wie bisher
            'date' => ($ts = strtotime((string) $v)) ? e(isset($o['date_format']) ? date($o['date_format'], $ts) : date_local($ts, $o['date_style'] ?? 'short')) : e((string) $v),
            'time' => e(ltrim((string) $v, '0') ?: (string) $v),
            'datetime' => ($ts = strtotime((string) $v)) ? e((isset($o['date_format']) ? date($o['date_format'], $ts) : date_local($ts, $o['date_style'] ?? 'short')) . ', ' . lt('{time} Uhr', ['time' => date('H:i', $ts)])) : e((string) $v),
            'recurrence' => e(Calendar::describe((string) $v)),
            EventRef::TYPE => EventRef::html($f, $v, $o),
            // Schlagworte und Kategorien aus einer Liste: auf der Website als Links (Seite je Schlagwort, Detailseite des Listen-Eintrags)
            'select' => self::optionHtml($f, (string) $v, $o),
            'multiselect' => implode(', ', array_map(fn($k) => self::optionHtml($f, (string) $k, $o), (array) $v)),
            'media' => Media::visual((int) $v, $o['sizes'] ?? '(min-width: 1080px) 800px, 100vw', array_filter(['ratio' => $o['ratio'] ?? null])),
            // Video/Audio: Player mit Untertiteln und Transkript (Core\MediaTracks), sonst Download-Link
            'file' => ($m = Media::find((int) $v)) && empty($o['plain']) && \Core\MediaTracks::supports($m) ? \Core\MediaTracks::player($m, ['class' => 'dt-media'])
                : (($m = Media::find((int) $v)) ? '<a href="' . e(Media::viewerUrl($m) ?? Media::url($m)) . '"' . (Media::viewerUrl($m) ? '' : ' download') . '>' . e(Media::displayName($m)) . ' (' . e(Media::typeLabel($m['mime'])) . ', ' . e(Media::humanSize((int) $m['size'])) . ')</a>' : ''),
            'link' => '<a href="' . e(link_href((string) $v)) . '"' . ext_attrs(link_href((string) $v)) . '>' . e(preg_replace('~^https?://(www\.)?~', '', (string) $v)) . '</a>',
            'url' => '<a href="' . e((string) $v) . '" rel="noopener" target="_blank">' . e(preg_replace('~^https?://(www\.)?~', '', (string) $v)) . '</a>',
            'email' => '<a href="mailto:' . e((string) $v) . '">' . e((string) $v) . '</a>',
            'tel' => '<a href="tel:' . e(preg_replace('~[^\d+]~', '', (string) $v)) . '">' . e((string) $v) . '</a>',
            'color' => '<span class="dt-swatch" data-color="' . e((string) $v) . '"></span>' . e((string) $v),
            // IBAN: Vierergruppen; maskiert, solange das Feld „In Listen maskieren“ hat (Ausnahme: $o['unmask'])
            'iban' => e(($f['mask'] ?? true) && empty($o['unmask']) ? \Core\Iban::mask((string) $v) : \Core\Iban::format((string) $v)),
            'geo' => ($o['plain'] ?? false) ? e((string) $v) : \Core\Maps::render(['point' => $v, 'label' => self::title($table, $e), 'height' => 's']),
            'relation', 'relations' => self::relationHtml($f, is_array($v) ? $v : [(int) $v], $o),
            'group' => self::groupHtml($f, $v),
            // Interaktives Bild: Bild aus dem Bildfeld des Eintrags mit den Markierungen (Kurzfassung: Titel der Markierungen)
            \Core\Hotspots::TYPE => !\Core\Hotspots::normalize($v)['items'] ? '' : (!empty($o['plain']) ? e(implode(', ', array_filter(array_column(\Core\Hotspots::normalize($v)['items'], 'title'))))
                : \Core\Hotspots::render(($img = \Core\Hotspots::imageField($table, $f)) ? (int) ($e[$img] ?? 0) : null, $v, ['label' => self::title($table, $e)])),
            EntryBlocks::TYPE => !empty($o['plain']) ? e(EntryBlocks::summary($v)) : EntryBlocks::render(EntryBlocks::items($v), $table, $e),
            'person', 'faq', 'address', 'downloads', 'phones', 'emails', 'addresses', 'urls' => !empty($o['plain']) ? e(\Core\Combo::summary($f, $v)) : \Core\Combo::html($f, $v),
            // Funktionen je Person (Core\Data\Roles): aktuelle Funktionen mit Gremium und Verknüpfung
            Roles::TYPE => !empty($o['plain']) ? e(Roles::summary($v)) : Roles::html($table, $v, $o),
            'mediatext' => !empty($o['plain']) ? implode("\n", array_map(fn($s) => ($s['title'] !== '' ? '<p>' . e($s['title']) . '</p>' : '') . $s['text'], \Core\Fields::mediaTextSections($v)))
                : \Core\MediaText::sections(\Core\Fields::mediaTextSections($v, !empty($f['sections'])), ['label' => self::title($table, $e)]),
            default => e((string) $v),
        };
    }

    /** Gruppe als Liste: je Zeile der erste Wert, dann „Beschriftung: Wert“ der übrigen Unterfelder */
    private static function groupHtml(array $f, mixed $v): string
    {
        $out = [];
        foreach (self::groupRows($f, $v) as $row) {
            $parts = [];
            foreach ((array) ($f['fields'] ?? []) as $i => $sf) {
                $cell = self::groupCell($sf, $row[$sf['name']] ?? null);
                if ($cell === '') continue;
                $parts[] = $i === 0 ? e($cell) : '<span class="dt-group__k">' . e(Tables::label($sf)) . ':</span> ' . e($cell);
            }
            if ($parts) $out[] = '<li>' . implode(' · ', $parts) . '</li>';
        }
        return $out ? '<ul class="dt-group">' . implode('', $out) . '</ul>' : '';
    }

    private static function relationHtml(array $f, array $ids, array $o): string
    {
        $target = Tables::findContent($f['target'] ?? '');
        if (!$target || !$ids) return '';
        $out = [];
        $rows = array_column(self::query($target, ['ids' => $ids, 'source' => 'all']), null, 'id');
        foreach ($ids as $id) {
            if (!isset($rows[(int) $id])) continue;
            $r = $rows[(int) $id];
            $url = ($o['link'] ?? true) ? self::href($target, $r) : null;
            $out[] = $url ? '<a class="dl-chip" href="' . e($url) . '">' . e(self::title($target, $r)) . '</a>' : '<span class="dl-chip">' . e(self::title($target, $r)) . '</span>';
        }
        return $out ? '<span class="dl-chips">' . implode(' ', $out) . '</span>' : '';
    }

    /**
     * Welche Datensatz-Felder passen zu einem Blockfeld-Typ? [quelle => Bezeichnung]
     * Sonderquellen: _title (Titel), _url (Adresse der Detailseite), published_at.
     */
    public static function bindable(array $table, string $targetType): array
    {
        $allow = match ($targetType) {
            'media' => ['media'],
            'file' => ['file', 'media'],
            'text', 'textarea', 'tel', 'email' => ['_title', 'text', 'textarea', 'select', 'date', 'datetime', 'time', 'recurrence', 'number', 'email', 'tel', 'url', 'relation', 'relations', 'multiselect', 'iban', 'published_at'],
            'richtext', 'inline' => ['_title', 'richtext', 'textarea', 'text', 'select', 'date', 'datetime', 'recurrence', 'relation', 'relations', 'multiselect', 'published_at'],
            'link', 'url' => ['_url', 'url', 'link'],
            'date' => ['date', 'datetime', 'published_at'],
            'datetime' => ['datetime', 'date'],
            'time' => ['time', 'datetime'],
            'number' => ['number'],
            'bool' => ['bool'],
            'color' => ['color'],
            'geo' => ['geo'],
            default => [],
        };
        if (!$allow) return [];
        $out = [];
        if (in_array('_title', $allow, true)) $out['_title'] = 'Titel (' . (Tables::field($table, $table['settings']['title_field'])['label'] ?? 'automatisch') . ')';
        if (in_array('_url', $allow, true) && $table['settings']['route'] !== '') $out['_url'] = 'Adresse dieser Detailseite';
        if (in_array('_url', $allow, true) && Calendar::enabled($table) && Calendar::config($table)['feed']) $out['_ics'] = 'Termin als iCal-Datei (.ics)';
        foreach ($table['fields'] as $f) {
            if (in_array($f['type'], $allow, true) && $f['name'] !== $table['settings']['title_field']) $out[$f['name']] = $f['label'];
        }
        if (in_array('published_at', $allow, true)) $out['published_at'] = 'Veröffentlicht am';
        return $out;
    }

    /** Wert eines Datensatz-Feldes passend zum Typ des Blockfeldes liefern */
    public static function bindValue(array $table, array $e, string $source, string $targetType): mixed
    {
        if ($source === '_url') return self::href($table, $e) ?? '';
        if ($source === '_ics') return empty($e['slug']) ? '' : url('/kalender/' . $table['handle'] . '/' . $e['slug'] . '.ics')
            . (($e['lang'] ?? null) && $e['lang'] !== \Core\Lang::default() ? '?lang=' . $e['lang'] : '');
        $srcType = $source === '_title' ? 'text' : ($source === 'published_at' ? 'date' : (Tables::field($table, $source)['type'] ?? 'text'));
        $raw = $source === '_title' ? self::title($table, $e) : ($e[$source] ?? null);
        return match ($targetType) {
            'media', 'file', 'number', 'bool', 'color', 'geo' => $raw,
            'time' => $srcType === 'datetime' ? substr((string) $raw, 11, 5) : $raw,
            'date' => $source === 'published_at' || $srcType === 'datetime' ? substr((string) $raw, 0, 10) : $raw,
            'datetime' => (string) $raw,
            'link', 'url' => (string) $raw,
            'richtext' => $srcType === 'richtext' ? self::html($table, $e, $source) : ($srcType === 'textarea' ? '<p>' . self::html($table, $e, $source) . '</p>' : '<p>' . e($source === '_title' ? (string) $raw : self::text($table, $e, $source)) . '</p>'),
            'inline' => $srcType === 'richtext' ? strip_tags(self::html($table, $e, $source), '<b><strong><i><em><a><br>') : e($source === '_title' ? (string) $raw : self::text($table, $e, $source)),
            default => $source === '_title' ? (string) $raw : self::text($table, $e, $source),
        };
    }

    /** Platzhalter {{feld}} in einem Text durch Werte des aktuellen Eintrags ersetzen */
    public static function replaceTokens(string $s, bool $html = false): string
    {
        $ctx = app()->entry;
        if (!$ctx || !str_contains($s, '{{')) return $s;
        return (string) preg_replace_callback('~\{\{\s*([a-z_][a-z0-9_]*)\s*\}\}~', function ($m) use ($ctx, $html) {
            [$t, $e] = [$ctx['table'], $ctx['entry']];
            if ($m[1] === 'titel' && !Tables::field($t, 'titel')) $m[1] = '_title';
            return $html ? self::html($t, $e, $m[1]) : ($m[1] === '_title' ? self::title($t, $e) : self::text($t, $e, $m[1]));
        }, $s);
    }
}
