<?php
declare(strict_types=1);

namespace Core\Http\Controllers;

use Core\Api\ApiError;
use Core\Api\CmsService;
use Core\Api\Tokens;
use Core\Http\Request;
use Core\Http\Response;
use Core\Pages;

/**
 * MCP-Server (Model Context Protocol) über „Streamable HTTP“ – zustandslos, JSON-Antworten.
 * Endpunkt: POST /mcp · Auth: Authorization: Bearer cms_… (gleiche Tokens wie die REST-API)
 *
 * Bietet Tools (lesen/ändern), Resources (zentrale Einstellungen, Seiten) und Prompts (häufige Aufgaben).
 */
final class McpController
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    private const SERVER = ['name' => CMS_SLUG, 'title' => CMS_NAME, 'version' => CMS_VERSION];

    private array $token;
    private CmsService $svc;

    /** Katalog für die Dokumentation (Tools, Prompts, Resources) */
    public static function catalog(): array
    {
        $c = new self();
        $c->token = ['name' => 'doc', 'scope' => 'write', 'user_id' => null];
        $c->svc = new CmsService($c->token);
        return [
            'tools' => array_values(array_map(fn($t) => [
                'name' => $t['name'], 'title' => $t['title'], 'description' => $t['description'], 'write' => $t['write'],
                'destructive' => !empty($t['annotations']['destructiveHint']),
                'params' => array_keys((array) ($t['inputSchema']['properties'] ?? [])),
                'required' => $t['inputSchema']['required'] ?? [],
            ], $c->tools())),
            'prompts' => array_values(array_map(fn($p) => ['name' => $p['name'], 'title' => $p['title'], 'description' => $p['description'],
                'arguments' => array_column($p['arguments'], 'name')], $c->prompts())),
            'resources' => $c->resources(),
            'versions' => self::VERSIONS,
        ];
    }

    public function get(Request $r): Response
    {
        // Kein Server-Sent-Events-Stream: zustandsloser Server
        return (new Response('', 405, ['Allow' => 'POST', 'Content-Type' => 'text/plain']));
    }

    public function handle(Request $r): Response
    {
        // Schutz vor DNS-Rebinding: fremde Browser-Origins ablehnen
        $origin = (string) ($r->server['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . $r->host(), PHP_URL_HOST)) {
            return self::rpcHttpError(403, -32000, 'Origin nicht erlaubt.');
        }
        try {
            $this->token = Tokens::authenticate($r);
        } catch (ApiError $e) {
            return self::rpcHttpError($e->status, -32001, $e->getMessage())
                ->header('WWW-Authenticate', 'Bearer realm="' . CMS_SLUG . '-mcp"');
        }
        // Herkunft für die Prüf-Ebene (Core\Review): MCP + zuletzt gemeldeter Client dieses Tokens (initialize → clientInfo)
        $this->svc = (new CmsService($this->token))->origin('mcp', ($this->token['mcp_client'] ?? null) ?: null);

        $raw = json_decode((string) file_get_contents('php://input'), true);
        if ($raw === null) {
            $raw = $r->post ?: null;
        }
        if (!is_array($raw)) {
            return self::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
        }

        $batch = array_is_list($raw);
        $out = [];
        foreach ($batch ? $raw : [$raw] as $msg) {
            $res = $this->dispatch(is_array($msg) ? $msg : []);
            if ($res !== null) {
                $out[] = $res;
            }
        }
        if (!$out) {
            return new Response('', 202, ['Content-Type' => 'application/json']);
        }
        return self::json($batch ? $out : $out[0]);
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->header('X-Robots-Tag', 'noindex');
    }

    private static function rpcHttpError(int $status, int $code, string $msg): Response
    {
        return self::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $msg]], $status);
    }

    private function dispatch(array $m): ?array
    {
        $id = $m['id'] ?? null;
        $method = (string) ($m['method'] ?? '');
        $params = is_array($m['params'] ?? null) ? $m['params'] : [];
        $isNotification = !array_key_exists('id', $m);

        if (($m['jsonrpc'] ?? '') !== '2.0' || $method === '') {
            return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => 'Invalid Request']];
        }
        if (str_starts_with($method, 'notifications/')) {
            return null;
        }
        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => array_values(array_map(fn($t) => array_diff_key($t, ['run' => 1, 'write' => 1]), $this->tools()))],
                'tools/call' => $this->callTool($params),
                'resources/list' => ['resources' => $this->resources()],
                'resources/templates/list' => ['resourceTemplates' => [[
                    'uriTemplate' => 'cms://pages/{slug}', 'name' => 'page', 'title' => 'Seite', 'mimeType' => 'application/json',
                    'description' => 'Seite mit allen Blöcken (Entwurf)']]],
                'resources/read' => $this->readResource((string) ($params['uri'] ?? '')),
                'prompts/list' => ['prompts' => array_values(array_map(fn($p) => array_diff_key($p, ['text' => 1]), $this->prompts()))],
                'prompts/get' => $this->getPrompt($params),
                'logging/setLevel' => new \stdClass(),
                default => throw new \DomainException("Methode „{$method}“ nicht gefunden", -32601),
            };
            return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\DomainException $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode() ?: -32602, 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            error_log('[MCP] ' . $e);
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'Interner Fehler']];
        }
    }

    private function initialize(array $p): array
    {
        $req = (string) ($p['protocolVersion'] ?? '');
        // Client merken (zustandsloser Server): erscheint in der Prüf-Ebene als Herkunft, z. B. „claude-code 2.1“
        $client = trim(mb_substr(strip_tags((string) ($p['clientInfo']['name'] ?? '') . ' ' . (string) ($p['clientInfo']['version'] ?? '')), 0, 120));
        if ($client !== '' && isset($this->token['id']) && $client !== ($this->token['mcp_client'] ?? '')) {  // nosemgrep: klxm-timing-safe-compare – Name des MCP-Clients (nur gemerkt), kein Geheimnis
            try {
                app()->db->update('api_tokens', ['mcp_client' => $client], 'id = :id', ['id' => (int) $this->token['id']]);
            } catch (\Throwable) {
                // Spalte fehlt noch (vor „migrate“)
            }
            $this->token['mcp_client'] = $client;
            $this->svc->origin('mcp', $client);
        }
        $review = $this->token['scope'] === 'write' && $this->svc->reviewMode();
        return [
            'protocolVersion' => in_array($req, self::VERSIONS, true) ? $req : self::VERSIONS[1],
            'capabilities' => ['tools' => ['listChanged' => false], 'resources' => ['listChanged' => false, 'subscribe' => false], 'prompts' => ['listChanged' => false], 'logging' => new \stdClass()],
            'serverInfo' => self::SERVER + ['websiteUrl' => absolute_url('/')],
            'instructions' => "Du verwaltest die Website „" . site_name() . "“ (" . absolute_url('/') . ").\n"
                . "- Starte mit site_overview. " . app()->theme->settingsTitle() . " (zentrale Angaben wie Kontaktdaten) werden an einer Stelle gepflegt und erscheinen automatisch überall.\n"
                . "- Seiteninhalte bestehen aus Blöcken (list_block_types). Änderungen landen als ENTWURF – erst publish_page (oder publish: true) stellt sie online. Frage vor dem Veröffentlichen nach, wenn unklar.\n"
                . "- Erfinde keine Fakten; Platzhalter in [eckigen Klammern] nur mit echten Angaben ersetzen.\n"
                . "- Online-Anfragen sind verschlüsselt; über MCP sind nur Metadaten sichtbar.\n"
                . (\Core\Lang::multi() ? "- Mehrsprachig (" . implode(', ', array_keys(\Core\Lang::all())) . ", Standard " . \Core\Lang::default() . "): Parameter lang wählt die Sprache. Neue Sprachfassungen mit translate_page/translate_entry anlegen, dann die Texte übersetzen. Einstellungen mit lang ändern nur übersetzbare Felder (siehe get_settings_schema → translatable), Medien-Alt-Texte über update_media → i18n.\n" : '')
                . "- Kartenstandorte (Feldtyp geo) mit geocode_address ermitteln – nie Koordinaten schätzen.\n"
                . "- Bilder/Dateien, die die Person im Chat anhängt, kannst du nicht selbst übertragen: media_upload_link erzeugen, Link weitergeben, mit media_upload_status die Medien-ID holen und einbinden. Nie in Text umwandeln.\n"
                . (project('mcp.instructions') ? '- ' . project('mcp.instructions') . "\n" : '')
                . ($review ? "- Dieses Token reicht Änderungen ZUR FREIGABE ein: Schreib-Tools liefern status \"pending_review\" mit id – nichts ist ausgeführt, bis ein Mensch in der Verwaltung zustimmt. Sage das dem Menschen so; Stand mit get_change_status abfragen. Folgeänderungen bauen nicht auf eingereichten auf.\n" : '')
                . 'Berechtigung dieses Tokens: ' . ($this->token['scope'] === 'write' ? 'lesen und ändern' . ($review ? ' (zur Freigabe)' : '') : 'nur lesen') . '.',
        ];
    }

    // ------------------------------------------------------------------ Tools

    private function tools(): array
    {
        // Werkzeuge: Core\Api\McpTools (gleiche Liste für den KI-Assistenten)
        return \Core\Api\McpTools::build($this->svc, $this->token);
    }

    private function callTool(array $p): array
    {
        $name = (string) ($p['name'] ?? '');
        $tools = $this->tools();
        if (!isset($tools[$name])) {
            throw new \DomainException("Unbekanntes Tool „{$name}“" . ($this->token['scope'] !== 'write' ? ' (Token darf nur lesen)' : ''), -32602);
        }
        $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        foreach ($tools[$name]['inputSchema']['required'] ?? [] as $req) {
            if (($args[$req] ?? null) === null) {
                return self::toolError("Parameter „{$req}“ fehlt.");
            }
        }
        try {
            if (isset($args['lang']) && $name !== 'translate_page' && $name !== 'translate_entry') {
                $this->svc->useLang((string) $args['lang']);
            }
            $data = ($tools[$name]['run'])($args);
        } catch (\Core\Review\Pending $e) {
            // Token im Modus „zur Freigabe“: nichts ausgeführt – Einreichung mit id und Link (Core\Review\Queue)
            return [
                'content' => [['type' => 'text', 'text' => json_encode($e->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
                'structuredContent' => $e->data,
                'isError' => false,
            ];
        } catch (ApiError $e) {
            return self::toolError($e->getMessage() . ($e->details ? "\n" . json_encode($e->details, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : ''));
        } catch (\Core\EditLocked $e) {
            return self::toolError($e->getMessage());   // Bearbeitungssperre (Core\EditLock)
        }
        $structured = is_array($data) && !array_is_list($data) ? $data : ['items' => $data];
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
            'structuredContent' => $structured ?: new \stdClass(),
            'isError' => false,
        ];
    }

    private static function toolError(string $msg): array
    {
        return ['content' => [['type' => 'text', 'text' => 'Fehler: ' . $msg]], 'isError' => true];
    }

    // ------------------------------------------------------------------ Resources

    private function resources(): array
    {
        $r = [
            ['uri' => 'cms://site', 'name' => 'site', 'title' => 'Website-Überblick', 'mimeType' => 'application/json'],
            ['uri' => 'cms://settings', 'name' => 'settings', 'title' => app()->theme->settingsTitle(), 'mimeType' => 'application/json'],
            ['uri' => 'cms://block-types', 'name' => 'block-types', 'title' => 'Blocktypen', 'mimeType' => 'application/json'],
            ['uri' => 'cms://capabilities', 'name' => 'capabilities', 'title' => 'Was ich hier tun kann (Aufgaben, Beispiele, Werkzeuge)', 'mimeType' => 'application/json'],
        ];
        if (CmsService::hasHours()) {
            $r[] = ['uri' => 'cms://hours', 'name' => 'hours', 'title' => (string) project('hours.label', 'Öffnungszeiten'), 'mimeType' => 'application/json'];
        }
        foreach (Pages::all() as $p) {
            $r[] = ['uri' => 'cms://pages/' . $p['slug'], 'name' => 'page-' . $p['slug'], 'title' => 'Seite: ' . $p['title'], 'mimeType' => 'application/json'];
        }
        return $r;
    }

    private function readResource(string $uri): array
    {
        try {
            $data = match (true) {
                $uri === 'cms://site' => $this->svc->siteInfo(),
                $uri === 'cms://settings' => $this->svc->settingsGet(),
                $uri === 'cms://hours' => $this->svc->hoursGet(),
                $uri === 'cms://block-types' => $this->svc->blockTypes(),
                $uri === 'cms://capabilities' => \Core\Api\AgentGuide::forAgent(array_keys($this->tools())),
                str_starts_with($uri, 'cms://pages/') => $this->svc->pageGet(substr($uri, 12)),
                default => throw new \DomainException('Resource nicht gefunden', -32002),
            };
        } catch (ApiError $e) {
            throw new \DomainException($e->getMessage(), -32002);
        }
        return ['contents' => [['uri' => $uri, 'mimeType' => 'application/json',
            'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]]];
    }

    // ------------------------------------------------------------------ Prompts

    private function prompts(): array
    {
        // Allgemeine Vorlagen; branchenspezifische bringt das Theme mit (theme.php → project.mcp.prompts)
        $out = [
            'seite_pruefen' => ['name' => 'seite_pruefen', 'title' => 'Seite auf Platzhalter prüfen',
                'description' => 'Findet offene [Platzhalter] und fehlende Alt-Texte.',
                'arguments' => [['name' => 'seite', 'description' => 'Pfad oder „home“', 'required' => false]],
                'text' => "Prüfe die Seite {seite} (get_page) sowie get_settings und list_media: Liste alle Texte in [eckigen Klammern], leere Pflichtfelder und Bilder ohne Alt-Text als übersichtliche Checkliste auf. Ändere nichts."],
            'was_kannst_du' => ['name' => 'was_kannst_du', 'title' => 'Was kannst du auf dieser Website?',
                'description' => 'Übersicht der Aufgaben, die ein Agent hier erledigen kann – mit Beispielen.',
                'arguments' => [],
                'text' => "Lies die Resource cms://capabilities und site_overview. Erkläre mir in einfachen Worten und nach Aufgaben gruppiert, was du auf dieser Website für mich tun kannst – je Gruppe zwei Beispiel-Aufträge. Keine Werkzeugnamen, außer ich frage danach. Ändere nichts."],
            'beitrag_anlegen' => ['name' => 'beitrag_anlegen', 'title' => 'Eintrag in einer Datentabelle anlegen',
                'description' => 'Legt z. B. einen Beitrag, eine Person oder ein Produkt als Entwurf an.',
                'arguments' => [['name' => 'tabelle', 'description' => 'z. B. aktuelles', 'required' => true], ['name' => 'inhalt', 'description' => 'Stichpunkte oder Text', 'required' => true]],
                'text' => "Lies list_data_tables für die Felder der Tabelle {tabelle}. Lege mit save_entry einen Eintrag als Entwurf (status: draft) an, basierend auf: {inhalt}. Erfinde keine Fakten und zeige mir die Feldwerte vor dem Speichern."],
        ];
        foreach ((array) project('mcp.prompts', []) as $name => $pr) {
            if (str_contains((string) ($pr['text'] ?? ''), 'set_notice') && !CmsService::hasNotice()) continue;
            if (str_contains((string) ($pr['text'] ?? ''), 'opening_hours') && !CmsService::hasHours()) continue;
            $out[$name] = ['name' => $name] + $pr + ['arguments' => [], 'description' => ''];
        }
        return $out;
    }

    private function getPrompt(array $p): array
    {
        $all = $this->prompts();
        $name = (string) ($p['name'] ?? '');
        if (!isset($all[$name])) {
            throw new \DomainException('Prompt nicht gefunden', -32602);
        }
        $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        $text = preg_replace_callback('~\{(\w+)\}~', fn($m) => (string) ($args[$m[1]] ?? ($m[1] === 'seite' ? 'home' : '(offen)')), $all[$name]['text']);
        return ['description' => $all[$name]['description'], 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]]];
    }
}
