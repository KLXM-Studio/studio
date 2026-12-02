<?php
// SPDX-License-Identifier: MIT
// Portions ported from FriendsOfREDAXO/consent_kit lib/Api/Save.php (MIT, © KLXM Crossmedia GmbH)
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Public endpoints without a session, independent of the host's request/response classes. The host routes
 *   POST /consent/save                → Http::save()
 *   GET  /consent/js/{service}.{part}.js → Http::code()
 *   GET  /consent/style.css           → Http::style()
 *   POST /consent/scan (admin only)   → Http::scan()
 * and sends the returned [status, headers, body]. Rate limiting and the Content Security Policy stay with the host.
 *
 * @phpstan-type Reply array{0: int, 1: array<string, string>, 2: string}
 */
final class Http
{
    /**
     * Request from a page of this website? Fetch Metadata, older browsers: Origin must match the host (with port).
     *
     * @param array<string, mixed> $server $_SERVER-like array
     */
    public static function sameOrigin(array $server, string $host): bool
    {
        $site = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
        if ('' !== $site) {
            return 'same-origin' === $site;
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ('' === $origin) {
            return false;
        }
        $port = parse_url($origin, PHP_URL_PORT);

        return strtolower((string) parse_url($origin, PHP_URL_HOST) . ($port ? ':' . $port : '')) === strtolower($host);
    }

    /**
     * POST /consent/save – {"id":"uuid","action":"custom","accepted":["matomo"],"gpc":false,"lang":"de"}.
     * Takes only keys active and optional on this domain, writes the log (no IP/user agent), sets the cookie via
     * Set-Cookie (Safari cuts pure JavaScript cookies to 7 days) and answers with the state.
     *
     * @param array<string, mixed> $post   decoded JSON body or form fields
     * @param array<string, mixed> $server $_SERVER-like array (HTTP_SEC_FETCH_SITE, HTTP_ORIGIN, HTTP_SEC_GPC)
     * @param string $host   host of the request (with port)
     * @param string $path   cookie path (base path of the website, '/' by default)
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function save(array $post, array $server, string $host, bool $secure, string $path = '/'): array
    {
        if (!Consent::enabled()) {
            return self::json(404, ['ok' => false, 'error' => 'disabled']);
        }
        if (!self::sameOrigin($server, $host)) {
            return self::json(403, ['ok' => false, 'error' => 'forbidden']);
        }
        $action = (string) ($post['action'] ?? '');
        if (!isset(Log::ACTIONS[$action])) {
            return self::json(400, ['ok' => false, 'error' => 'action']);
        }
        // ID in the cookie only when configured (DSK OH Digitale Dienste Rn. 84); otherwise each log entry gets its own,
        // unlinkable ID and the cookie carries none
        $withId = (bool) Consent::settings()['consent_id'];
        $id = (string) ($post['id'] ?? '');
        if (!$withId || !preg_match('~^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~', $id)) {
            $id = self::uuid();
        }
        $lang = self::lang(is_string($post['lang'] ?? null) ? $post['lang'] : null);
        $gpc = !empty($post['gpc']) || '1' === (string) ($server['HTTP_SEC_GPC'] ?? '');

        $b = Compiler::build(null, $lang);
        $optional = array_filter($b['services'], static fn (array $c): bool => 'necessary' !== $c['grp']);
        $want = array_map('strval', (array) ($post['accepted'] ?? []));
        // „Load once“ at a placeholder: only the log, no decision, no cookie
        if ('embed_once' === $action) {
            $keys = array_values(array_intersect($want, array_keys($optional)));
            if ([] === $keys) {
                return self::json(400, ['ok' => false, 'error' => 'service']);
            }
            Log::add($id, $action, $keys, [], Compiler::revision($b), $b['domain'], $gpc, $lang);

            return self::json(200, ['ok' => true, 'state' => null]);
        }
        $a = $rj = [];
        foreach ($optional as $k => $c) {
            if ('withdraw' !== $action && in_array($k, $want, true)) {
                $a[$k] = $c['h'];
            } else {
                $rj[$k] = $c['h'];
            }
        }
        $rev = Compiler::revision($b);
        Log::add($id, $action, array_keys($a), array_keys($rj), $rev, $b['domain'], $gpc, $lang);

        $days = [] === $a ? Consent::rejectDays() : max(1, min(400, (int) Consent::settings()['days']));
        $state = ['id' => $withId ? $id : '', 'e' => Consent::epoch(), 'rev' => $rev, 'ts' => time(), 'a' => (object) $a, 'r' => (object) $rj];
        $withdraw = 'withdraw' === $action;
        $cookie = Consent::cookieName() . '=' . ($withdraw ? '' : rawurlencode((string) json_encode($state, JSON_UNESCAPED_SLASHES)))
            . '; Max-Age=' . ($withdraw ? 0 : $days * 86400) . '; Path=' . ('' !== $path ? $path : '/') . '; SameSite=Lax' . ($secure ? '; Secure' : '');
        $reply = self::json(200, ['ok' => true, 'state' => $withdraw ? null : $state]);
        // a decision sent again from the queue (replay) is only logged – the cookie of the browser is newer
        if (empty($post['replay'])) {
            $reply[1]['Set-Cookie'] = $cookie;
        }

        return $reply;
    }

    /**
     * GET /consent/js/{service}.{part}.js?l=de&v=… – code of a service as a file of the own domain (CSP script-src 'self'):
     * part n = n-th inline code of „HTML in head/body“, a = „JavaScript on consent“ + events, r = „on withdrawal“,
     * „_.d.js“ = „JavaScript before any decision“ of all services. Only active, complete services of this domain.
     *
     * @param array<string, mixed> $query
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function code(string $file, array $query): array
    {
        if (!Consent::enabled() || !preg_match('~^([a-z0-9_]{1,64})\.(d|a|r|\d{1,2})\.js$~', $file, $m)) {
            return self::notFound();
        }
        $b = Compiler::build(null, self::lang(is_string($query['l'] ?? null) ? $query['l'] : null));
        if ('_' === $m[1] && 'd' === $m[2]) {
            $js = $b['default'];
        } else {
            $c = $b['services'][$m[1]] ?? null;
            if (!$c) {
                return self::notFound();
            }
            $js = match ($m[2]) {
                'a' => $c['_accept'],
                'r' => $c['_revoke'],
                'd' => $c['default'],
                default => $c['_chunks'][(int) $m[2]] ?? null,
            };
        }
        if (null === $js) {
            return self::notFound();
        }
        $versioned = is_string($query['v'] ?? null) && '' !== $query['v'];

        $body = $js . "\n";

        return [200, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => $versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'ETag' => self::etag($body),
            'X-Robots-Tag' => 'noindex',
        ], $body];
    }

    /**
     * GET /consent/style.css?v=… – base CSS of the component + variables of this website (loaded in the shadow DOM)
     *
     * @param array<string, mixed> $query
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function style(array $query): array
    {
        if (!Consent::enabled()) {
            return self::notFound();
        }
        $versioned = ($query['v'] ?? '') === Design::version();

        $css = Design::css();

        return [200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => $versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'ETag' => self::etag($css),
            'X-Robots-Tag' => 'noindex',
        ], $css];
    }

    /**
     * POST /consent/scan (admin only) – names found by assets/js/consent-scan.mjs on a page of the own website:
     * {"page":"/kontakt","entries":[{"name":"_ga","type":"cookie","days":730}],"hosts":[{"host":"www.googletagmanager.com","kind":"script"}]}.
     * Same origin and Context::canManage() (the host routes it inside its admin session). Never values, only names.
     * Answer: {@see Scanner::report()} with ok and page.
     *
     * @param array<string, mixed> $post   decoded JSON body
     * @param array<string, mixed> $server $_SERVER-like array
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function scan(array $post, array $server, string $host): array
    {
        if (!self::sameOrigin($server, $host)) {
            return self::json(403, ['ok' => false, 'error' => 'forbidden']);
        }
        if (!Ports::context()->canManage()) {
            return self::json(403, ['ok' => false, 'error' => 'permission']);
        }
        $entries = is_array($post['entries'] ?? null) ? array_slice(array_values($post['entries']), 0, Scanner::MAX_ENTRIES) : [];
        $hosts = is_array($post['hosts'] ?? null) ? array_slice(array_values($post['hosts']), 0, Scanner::MAX_HOSTS) : [];
        $entries = array_values(array_filter($entries, static fn (mixed $e): bool => is_string($e) || is_array($e)));
        $hosts = array_values(array_filter($hosts, static fn (mixed $h): bool => is_string($h) || is_array($h)));
        $page = is_string($post['page'] ?? null) ? substr($post['page'], 0, 500) : '';

        return self::json(200, ['ok' => true, 'page' => $page] + Scanner::report($entries, $hosts));
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function etag(string $body): string
    {
        return '"' . substr(sha1($body), 0, 16) . '"';
    }

    private static function lang(?string $l): string
    {
        $t = Ports::texts();

        return (null !== $l ? $t->normalize($l) : null) ?? $t->defaultLanguage();
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function json(int $status, array $data): array
    {
        return [$status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function notFound(): array
    {
        return [404, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex'], 'Not found'];
    }

    /**
     * GET of the host's thumbnail endpoint (?v=youtube:ID&s=signature): the still as image, fetched once and then
     * served from the folder of the Thumbnails port. Signed addresses only (Thumbnail::url()).
     *
     * @param array<string, mixed> $get
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function thumbnail(array $get): array
    {
        $key = (string) ($get['v'] ?? '');
        $parts = explode(':', $key, 2);
        $file = 2 === count($parts) && Thumbnail::verify($key, (string) ($get['s'] ?? '')) ? Thumbnail::fetch($parts[0], $parts[1]) : null;
        if (null === $file) {
            return [404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'], 'Not found'];
        }

        return [200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=604800', 'X-Content-Type-Options' => 'nosniff'], (string) file_get_contents($file)];
    }
}
