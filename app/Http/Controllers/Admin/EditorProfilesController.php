<?php
// SPDX-License-Identifier: MIT
// KLXM Studio – Copyright (C) 2026 KLXM and contributors (see LICENSE, COPYRIGHT)
declare(strict_types=1);

namespace Core\Http\Controllers\Admin;

use Core\EditorProfiles;
use Core\Http\HttpException;
use Core\Http\Request;
use Core\Http\Response;

/**
 * System → Editor-Profile (Core\EditorProfiles): welche Werkzeuge Felder mit formatiertem Text zeigen und was sie speichern.
 * Eigene Profile anlegen, Kern- und Kit-Profile anpassen (und zurücksetzen), Import/Export als JSON.
 */
final class EditorProfilesController extends AdminController
{
    private const BASE = '/admin/system/editor-profile';

    private function guard(Request $r): void
    {
        $this->auth($r);
        if (!can('system.manage')) throw new HttpException(403, __('Editor-Profile ändert nur die Administration.'));
    }

    public function index(Request $r): Response
    {
        $this->guard($r);
        return $this->view('system/editor-profiles', ['profiles' => EditorProfiles::all(), 'edit' => null]);
    }

    public function edit(Request $r, string $name): Response
    {
        $this->guard($r);
        $all = EditorProfiles::all();
        if ($name === 'neu') {
            $from = $all[EditorProfiles::key($r->str('von'))] ?? null;
            $p = EditorProfiles::normalize($from ? ['label' => __('{name} (Kopie)', ['name' => $from['label']])] + $from : EditorProfiles::templates()['minimal'], '');
            $p['origin'] = 'new';
            $p['overridden'] = false;
        } else {
            $p = $all[EditorProfiles::key($name)] ?? throw new HttpException(404, __('Profil nicht gefunden.'));
        }
        return $this->view('system/editor-profiles', ['profiles' => $all, 'edit' => $p]);
    }

    public function save(Request $r, string $name): Response
    {
        $this->guard($r);
        $isNew = $name === 'neu';
        $key = EditorProfiles::key($isNew ? $r->str('name') : $name);
        if ($key === '' || $key === 'neu') return $this->back(self::BASE . '/neu', 'error', __('Bitte einen gültigen Namen angeben (Buchstaben, Ziffern, Punkt, Minus).'));
        if ($isNew && isset(EditorProfiles::all()[$key])) return $this->back(self::BASE . '/neu', 'error', __('Ein Profil „{name}“ gibt es schon.', ['name' => $key]));
        $layout = json_decode($r->str('layout'), true);
        if (!is_array($layout)) $layout = [];
        EditorProfiles::save($key, [
            'label' => mb_substr(trim(strip_tags($r->str('label'))), 0, 80),
            'description' => mb_substr(trim(strip_tags($r->str('description'))), 0, 300),
            'toolbar' => (array) ($layout['toolbar'] ?? []),
            'more' => (array) ($layout['more'] ?? []),
            'headings' => array_map('intval', (array) ($r->post['headings'] ?? [])),
            'styles' => $r->str('styles') === '1',
            'listformats' => $r->str('listformats') === '1',
            'linkformats' => $r->str('linkformats') === '1',
            'hints' => $r->str('hints') === '1',
            'media' => array_map('strval', (array) ($r->post['media'] ?? [])),
        ]);
        return $this->back(self::BASE . '/' . rawurlencode($key), 'success', __('Profil gespeichert.'));
    }

    /** Eigenes Profil löschen bzw. angepasstes Kern-/Kit-Profil zurücksetzen */
    public function remove(Request $r, string $name): Response
    {
        $this->guard($r);
        $key = EditorProfiles::key($name);
        $p = EditorProfiles::all()[$key] ?? null;
        if (!$p || !isset(EditorProfiles::stored()[$key])) return $this->back(self::BASE, 'error', __('Profil nicht gefunden.'));
        EditorProfiles::remove($key);
        $custom = $p['origin'] === 'custom';
        return $this->back($custom ? self::BASE : self::BASE . '/' . rawurlencode($key), 'success', $custom ? __('Profil gelöscht.') : __('Profil zurückgesetzt.'));
    }

    /** Export: alle eigenen und angepassten Profile als JSON */
    public function export(Request $r): Response
    {
        $this->guard($r);
        $json = json_encode(['format' => 'klxm-studio-editor-profiles', 'version' => 1, 'profiles' => EditorProfiles::stored()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return new Response((string) $json, 200, ['Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => 'attachment; filename="editor-profile.json"']);
    }

    /** Import: JSON (Datei oder eingefügt) – gleichnamige Profile werden überschrieben */
    public function import(Request $r): Response
    {
        $this->guard($r);
        $raw = $r->str('json');
        $f = $r->files['file'] ?? null;
        if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && ($f['size'] ?? 0) < 512000
            && is_uploaded_file((string) ($f['tmp_name'] ?? ''))) $raw = (string) file_get_contents((string) $f['tmp_name']);
        $data = json_decode($raw, true);
        $list = is_array($data) ? ($data['profiles'] ?? $data) : null;
        if (!is_array($list) || !$list) return $this->back(self::BASE, 'error', __('Keine Profile in den Daten gefunden.'));
        $n = 0;
        foreach ($list as $name => $def) {
            if (!is_array($def)) continue;
            $key = EditorProfiles::key((string) ($def['name'] ?? $name));
            if ($key === '' || $key === 'neu') continue;
            EditorProfiles::save($key, $def);
            $n++;
        }
        return $this->back(self::BASE, $n ? 'success' : 'error', $n ? __('{n} Profil(e) übernommen.', ['n' => $n]) : __('Keine gültigen Profile gefunden.'));
    }
}
