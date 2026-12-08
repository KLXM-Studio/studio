<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core\Support;

use Core\Push\Push;

/**
 * Push-Mitteilungen zu Support-Meldungen (Schalter unter Konto → Benachrichtigungen):
 *  - support.reply: Antwort oder neuer Status des Teams → meldende Person
 *  - support.team:  neue Meldung bzw. Rückmeldung der meldenden Person → Support-Team (zugewiesene Person, sonst alle)
 * Abos gelten je Website. Empfänger dieser Website erhalten die Mitteilung sofort; für Personen anderer Websites des Netzwerks
 * landet sie in push_relay der zentralen Support-Datenbank und wird beim nächsten push:send der Ziel-Website zugestellt (Inhalt
 * dort in der Sprache der Person erzeugt). Wirft nie.
 */
final class PushNotify
{
    public const REPLY = 'support.reply';
    public const TEAM = 'support.team';

    /**
     * @param list<string> $keys Personen „Website:ID“ (die handelnde Person wird übergangen)
     * @param array{id:int,kind:string,title:string,status?:?string,body?:string} $data kind: new | feedback | reply | status
     */
    public static function send(array $keys, string $event, array $data): void
    {
        try {
            $me = isset(app()->auth) && app()->auth->user() ? Support::me() : '';
            $by = [];
            foreach (array_unique($keys) as $k) {
                if ($k === $me || !preg_match('~^([a-z0-9_-]+):(\d+)$~', (string) $k, $m)) continue;
                $by[$m[1]][] = (int) $m[2];
            }
            $data['body'] = Markdown::plain((string) ($data['body'] ?? ''), 140);
            foreach ($by as $site => $ids) {
                if ($site === site()->key) {
                    self::deliver($ids, $event, $data);
                    continue;
                }
                foreach ($ids as $id) {
                    Support::db()->insert('push_relay', ['site' => $site, 'user_id' => $id, 'event' => $event,
                        'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'created_at' => now()]);
                }
            }
        } catch (\Throwable $e) {
            error_log('[support] push: ' . $e->getMessage());
        }
    }

    /** Mitteilung an Personen dieser Website (Schalter je Person prüft Push::notifyUsers) → Anzahl Zustellungen */
    public static function deliver(array $ids, string $event, array $data): int
    {
        if (!$ids || !Push::on()) return 0;
        $id = (int) $data['id'];
        return Push::notifyUsers(array_values(array_map('intval', $ids)), fn() => self::payload($data), $event,
            ['ttl' => 2 * 86400, 'urgency' => 'high', 'collapse' => 'sup-' . $id]);
    }

    /** Vorgemerkte Mitteilungen anderer Websites für diese Website zustellen (push:send) – ältere als 2 Tage verfallen */
    public static function relay(): int
    {
        try {
            $db = Support::db();
            $db->query('DELETE FROM push_relay WHERE created_at < ?', [date('Y-m-d H:i:s', time() - 2 * 86400)]);
            $rows = $db->fetchAll('SELECT * FROM push_relay WHERE site = ? ORDER BY id', [site()->key]);
            if (!$rows) return 0;
            $db->query('DELETE FROM push_relay WHERE id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')');
            $groups = [];
            foreach ($rows as $r) $groups[$r['event'] . '|' . $r['data_json']][] = (int) $r['user_id'];
            $n = 0;
            foreach ($groups as $k => $ids) {
                [$event, $json] = explode('|', $k, 2);
                $n += self::deliver($ids, $event, (array) json_decode($json, true));
            }
            return $n;
        } catch (\Throwable $e) {
            error_log('[support] push relay: ' . $e->getMessage());
            return 0;
        }
    }

    /** Inhalt (in der Sprache der Empfänger erzeugt): Art + Nummer als Titel, Betreff und Textanfang als Text */
    public static function payload(array $d): array
    {
        $id = (int) $d['id'];
        $title = match ($d['kind'] ?? '') {
            'new' => __('Neue Support-Meldung #{id}', ['id' => $id]),
            'feedback' => __('Rückmeldung zu Support-Meldung #{id}', ['id' => $id]),
            'status' => __('Support-Meldung #{id}: {status}', ['id' => $id, 'status' => Support::statusLabel((string) ($d['status'] ?? ''))]),
            default => __('Antwort vom Support zu Ihrer Meldung #{id}', ['id' => $id]),
        };
        $body = trim((string) ($d['title'] ?? ''));
        if (($d['body'] ?? '') !== '') $body .= ($body !== '' ? ' – ' : '') . $d['body'];
        return ['title' => $title, 'body' => $body, 'url' => '/admin/support/meldung/' . $id, 'tag' => 'sup-' . $id];
    }
}
