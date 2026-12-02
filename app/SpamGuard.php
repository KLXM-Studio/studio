<?php
declare(strict_types=1);

namespace Core;

/**
 * Mehrstufiger Spamschutz ohne Cookies und ohne externe Dienste:
 *  1. Honeypot-Feld
 *  2. Signiertes Zeit-Token (Mindest-Ausfüllzeit, Ablauf, Einmalverwendung)
 *  3. Proof-of-Work (SHA-256, Schwierigkeit einstellbar) – ersetzt ein Captcha
 *  4. Rate-Limit je (gehashter) IP und global
 *  5. Inhaltsprüfung (Links, Sperrbegriffe)
 */
final class SpamGuard
{
    // Honeypot: neutraler Name, den Browser und Passwort-Manager nicht automatisch ausfüllen (früher „website_url“ – Autofill
    // konnte es füllen, dann wurde eine echte Einsendung als Bot verworfen)
    public const HONEYPOT = 'kx_leer';

    public static function token(string $form): string
    {
        $ts = time();
        $nonce = bin2hex(random_bytes(8));
        return "$ts.$nonce." . self::sign("$form|$ts|$nonce");
    }

    private static function sign(string $data): string
    {
        return b64u_encode(hash_hmac('sha256', $data, app()->key(), true));
    }

    public static function difficulty(): int
    {
        return app()->settings->get('sys.spam_pow') ? (int) app()->settings->get('sys.spam_pow_difficulty', 16) : 0;
    }

    /** Konfiguration für das Frontend-Script */
    public static function challenge(string $form): array
    {
        return [
            'token' => self::token($form),
            'difficulty' => self::difficulty(),
            'minSeconds' => (int) app()->settings->get('sys.spam_min_seconds', 4),
        ];
    }

    /**
     *   renew  = Token nicht (mehr) verwendbar → das Formular holt ein neues; retry = und sendet einmal selbst erneut
     * Still (vorgetäuschter Erfolg) nur bei eindeutigen Bots. Echte Besucher mit JavaScript treffen diese Fälle nicht: dataform.js
     * leert das Lockfeld vor dem Senden und wartet die Mindestzeit ab – so geht keine Einsendung eines Menschen still verloren.
     * @return array{ok: bool, silent?: bool, error?: string, field?: string, renew?: bool, retry?: bool}
     *   silent = true → Bot erkannt; Antwort täuscht Erfolg vor, nichts wird gespeichert.
     *   field  = Feld, das die Sperre ausgelöst hat (Links) – das Formular zeigt den Fehler dort, das Token bleibt gültig
     * @param list<string> $linkFields Felder, in denen Webadressen erwartet werden (Typ URL, E-Mail) – vom Linkfilter ausgenommen
     */
    public static function check(string $form, array $post, string $ip, array $linkFields = []): array
    {
        $s = app()->settings;
        $db = app()->db;
        $limiter = new RateLimiter($db);

        // 1. Honeypot
        if ($s->get('sys.spam_honeypot', true) && trim((string) ($post[self::HONEYPOT] ?? '')) !== '') {
            return self::log('honeypot', ['ok' => false, 'silent' => true], $form);
        }

        // 2. Token
        $token = (string) ($post['_token'] ?? '');
        $parts = explode('.', $token);
        if (count($parts) !== 3 || !hash_equals(self::sign("$form|{$parts[0]}|{$parts[1]}"), $parts[2])) {
            return self::log('token', ['ok' => false, 'renew' => true, 'retry' => true, 'error' => lt('Das Formular ist abgelaufen. Bitte laden Sie die Seite neu.')], $form);
        }
        [$ts, $nonce] = [(int) $parts[0], $parts[1]];
        $age = time() - $ts;
        if ($age < (int) $s->get('sys.spam_min_seconds', 4)) {
            return self::log('too-fast', ['ok' => false, 'silent' => true], $form);
        }
        $maxAge = max(1, (int) $s->get('sys.spam_max_hours', 3)) * 3600;
        if ($age > $maxAge) {
            return self::log('expired', ['ok' => false, 'renew' => true, 'retry' => true, 'error' => lt('Das Formular ist abgelaufen. Bitte laden Sie die Seite neu.')], $form);
        }
        if ($limiter->count('nonce:' . $nonce, $maxAge) > 0) {
            return self::log('replay', ['ok' => false, 'silent' => true], $form);
        }

        // 3. Proof-of-Work
        $d = self::difficulty();
        if ($d > 0) {
            $sol = (string) ($post['_pow'] ?? '');
            if (!ctype_digit($sol) || !self::leadingZeroBits(hash('sha256', $token . ':' . $sol, true), $d)) {
                return self::log('pow', ['ok' => false, 'renew' => true, 'retry' => true, 'error' => lt('Die Sicherheitsprüfung ist fehlgeschlagen. Bitte JavaScript aktivieren und erneut senden.')], $form);
            }
        }

        // 4. Rate-Limits (IP nur als HMAC-Hash)
        $ipKey = 'form-ip:' . hash_hmac('sha256', $ip, app()->key());
        if ($limiter->tooMany($ipKey, max(1, (int) $s->get('sys.spam_rate_ip', 5)), 3600)) {
            return self::log('rate-ip', ['ok' => false, 'error' => lt('Sie haben in kurzer Zeit mehrere Anfragen gesendet. Bitte versuchen Sie es später erneut oder rufen Sie uns an.')], $form);
        }
        if ($limiter->tooMany('form-global', max(1, (int) $s->get('sys.spam_rate_global', 60)), 3600)) {
            return self::log('rate-global', ['ok' => false, 'error' => lt('Das Online-Formular ist gerade stark ausgelastet. Bitte rufen Sie uns an.')], $form);
        }

        // 5. Inhalt
        $userInput = array_filter($post, fn($k) => !str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
        $text = mb_strtolower(implode(' ', array_map(fn($v) => is_scalar($v) ? (string) $v : '', $userInput)));
        if ($s->get('sys.spam_block_links', true)) {
            foreach ($userInput as $k => $v) {
                if (!is_scalar($v) || in_array((string) $k, $linkFields, true) || !preg_match('~(https?://|www\.|\[url|<a\s)~i', (string) $v)) continue;
                return self::log('links', ['ok' => false, 'field' => (string) $k, 'error' => lt('Bitte geben Sie keine Links oder Webadressen ein.')], $form, (string) $k);
            }
        }
        // Sperrbegriffe: sichtbarer Fehler am Feld statt stiller Scheinbestätigung – sonst verlöre ein Mensch mit einem
        // harmlosen Treffer seine Angaben, ohne es zu merken
        foreach (preg_split('~\R~', (string) $s->get('sys.spam_blocklist', '')) as $word) {
            $word = mb_strtolower(trim($word));
            if ($word === '' || !str_contains($text, $word)) continue;
            $field = (string) (array_key_first(array_filter($userInput, fn($v) => is_scalar($v) && str_contains(mb_strtolower((string) $v), $word))) ?? '');
            return self::log('blocklist', ['ok' => false, 'field' => $field, 'error' => lt('Ihre Angaben enthalten einen Begriff, den wir nicht annehmen. Bitte formulieren Sie um.')], $form, $field);
        }

        $limiter->hit('nonce:' . $nonce);
        $limiter->hit($ipKey);
        $limiter->hit('form-global');
        return ['ok' => true];
    }

    /**
     * Abgefangene Einsendungen eines Formulars in den letzten $days Tagen (aus spam.log) – für den Hinweis in der Verwaltung.
     * @return array{silent: int, shown: int} silent = still verworfen (Bots), shown = mit Meldung an die Besucher abgelehnt
     */
    public static function stats(string $form, int $days = 30): array
    {
        $f = site()->storage('logs/spam.log');
        $out = ['silent' => 0, 'shown' => 0];
        if (!is_file($f)) return $out;
        $size = (int) filesize($f);
        $h = @fopen($f, 'r');
        if (!$h) return $out;
        if ($size > 262144) fseek($h, $size - 262144);   // nur das Ende lesen
        $since = time() - $days * 86400;
        $needle = ' form=' . preg_replace('~[^a-z0-9_.:-]~i', '', $form);
        while (($line = fgets($h)) !== false) {
            if (!str_contains($line, $needle . ' ') && !str_contains($line, $needle . "\n")) continue;
            $ts = strtotime(substr($line, 0, 25));
            if ($ts === false || $ts < $since) continue;
            str_contains($line, '(silent)') ? $out['silent']++ : $out['shown']++;
        }
        fclose($h);
        return $out;
    }

    public static function leadingZeroBits(string $bin, int $bits): bool
    {
        $full = intdiv($bits, 8);
        for ($i = 0; $i < $full; $i++) {
            if (ord($bin[$i]) !== 0) {
                return false;
            }
        }
        $rest = $bits % 8;
        return $rest === 0 || (ord($bin[$full]) >> (8 - $rest)) === 0;
    }

    /** Protokoll storage/…/logs/spam.log: Grund, Formular und ggf. Feld – keine Inhalte, keine IP */
    private static function log(string $reason, array $result, string $form = '', string $field = ''): array
    {
        $f = site()->storage('logs/spam.log');
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0770, true);
        $clean = fn(string $v) => preg_replace('~[^a-z0-9_.:-]~i', '', $v);
        @file_put_contents($f, date('c') . " blocked: $reason" . ($form !== '' ? ' form=' . $clean($form) : '') . ($field !== '' ? ' field=' . $clean($field) : '')
            . (!empty($result['silent']) ? ' (silent)' : '') . "\n", FILE_APPEND | LOCK_EX);
        return $result;
    }
}
