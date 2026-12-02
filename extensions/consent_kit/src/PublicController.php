<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\Consent;

use Core\Http\HttpException;
use Core\Http\Request;
use Core\Http\Response;
use Klxm\ConsentKitBase\Consent;
use Klxm\ConsentKitBase\Http;

/**
 * Öffentliche Endpunkte (ohne Sitzung) – Hülle um Klxm\ConsentKitBase\Http: Entscheidung speichern, Code der Dienste,
 * Stylesheet der Komponente. Studio ergänzt die Ratenbegrenzung je IP (nur als HMAC, nicht gespeichert) und eine strenge
 * CSP für die ausgelieferten Skripte; Prüfung, Protokoll und Cookie macht der Kern.
 */
final class PublicController
{
    private function guard(): void
    {
        if (!Consent::enabled()) throw new HttpException(404);
    }

    /** @param array{0: int, 1: array<string, string>, 2: string} $reply */
    private static function respond(array $reply, array $extra = []): Response
    {
        [$status, $headers, $body] = $reply;
        if ($status === 404) throw new HttpException(404);
        $res = new Response($body, $status, $extra + $headers);
        return $res;
    }

    /** POST /consent/save – siehe Http::save() */
    public function save(Request $r): Response
    {
        $this->guard();
        $limiter = new \Core\RateLimiter(app()->db);
        $rk = 'consent:' . substr(hash_hmac('sha256', $r->ip(), app()->key()), 0, 24);
        if ($limiter->tooMany($rk, 60, 600)) return Response::fail('rate', 429);
        $limiter->hit($rk);
        [$status, $headers, $body] = Http::save((array) $r->post, (array) $r->server, $r->host(), $r->isSecure(), base_path() ?: '/');
        $res = new Response($body, $status, array_diff_key($headers, ['Set-Cookie' => 1]));
        return isset($headers['Set-Cookie']) ? $res->header('Set-Cookie', $headers['Set-Cookie']) : $res;
    }

    /** GET /consent/js/{dienst}.{teil}.js – siehe Http::code(); eigene Domain (CSP script-src 'self') */
    public function code(Request $r, string $file): Response
    {
        $this->guard();
        return self::respond(Http::code($file, (array) $r->query), ['Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'"]);
    }

    /** GET /consent/style.css – Basis-CSS der Komponente + Variablen dieser Website (im Shadow DOM geladen) */
    public function style(Request $r): Response
    {
        $this->guard();
        return self::respond(Http::style((array) $r->query));
    }

    /** GET /consent/thumb?v=youtube:ID&s=… – Standbild hinter dem Platzhalter, siehe Http::thumbnail() (nur signiert) */
    public function thumbnail(Request $r): Response
    {
        $this->guard();
        return self::respond(Http::thumbnail((array) $r->query));
    }
}
