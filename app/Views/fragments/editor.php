<?php
/**
 * Kern-Fragment „editor“ (nur Kern – Kits können es nicht ersetzen, Core\Fragments::CORE_ONLY):
 * Editor-Mount für Inline-Editing (Editor.js, Seitenleiste „Block“, Konfiguration). Aufruf im Layout des Kits:
 * <?= $theme->partial('editor', $editor) ?> – Aussehen: resources/css/editor.css (Kern).
 * @var array $page  @var array $blocks  @var array $previews  @var ?array $content (Modus „Inhalt“: Inhaltsblöcke eines Eintrags)
 */
$content ??= null;
$config = app()->theme->editorConfig($page);   // Blockauswahl nach Kontext (Detailseiten-Vorlage, 404-Seite)
$config['page'] = ['id' => (int) $page['id'], 'title' => $page['title']];
$config['endpoints'] = [
    'save' => url('/admin/api/pages/' . $page['id'] . '/save'),
    'discard' => url('/admin/api/pages/' . $page['id'] . '/discard'),
    'preview' => url('/admin/api/preview'),
    'form' => url('/admin/api/block-form'),
    'links' => url('/admin/api/links'),
    'media' => url('/admin/api/media'),
    'upload' => url('/admin/media/upload'),
    'settings' => url('/admin/settings'),
    'formfields' => url('/admin/api/formfields/'),
    'picker' => url('/admin/api/block-picker'),
];
// Blockauswahl: persönliche Ansicht, Favoriten, zuletzt verwendet (Core\Blocks\Picker, UiPrefs)
$config['picker'] = \Core\Blocks\Picker::prefs(app()->auth->user());
// „Felder bearbeiten“ bei Formular-Blöcken: nur mit Recht data.schema, geteilte Tabellen nur auf der Eigentümer-Website
$config['formFields'] = can('data.schema')
    ? array_values(array_map(fn($t) => $t['handle'], array_filter(\Core\Data\Tables::all(), [\Core\Data\Shared::class, 'canSchema'])))
    : [];
$config['csrf'] = \Core\Csrf::token();
// Blockauswahl „Vorschau gestalten“: Seite einer Erweiterung im eingebetteten Fenster (Extension::previewEditor, z. B. ein
// Grafik-Editor) – Rechte prüft die Erweiterung; ohne Angabe kein Knopf
$config['previewEditor'] = \Core\Extensions::previewEditor();
$config['settingsTitle'] = app()->theme->settingsTitle();
// Detailseiten-Vorlage: Vorschau mit dem aufgerufenen Eintrag
$config['entry'] = app()->entry ? ['table' => app()->entry['table']['handle'], 'id' => (int) app()->entry['entry']['id']] : null;
// Modus „Inhalt“: Speichern ins Feld des Eintrags, nur die erlaubten Blöcke einfügbar, kein Entwurf/Verwerfen
if ($content) {
    $config['content'] = ['table' => $content['table'], 'id' => $content['id'], 'field' => $content['field'], 'label' => $content['label']];
    $config['endpoints']['save'] = url('/admin/api/entries/' . $content['table'] . '/' . $content['id'] . '/blocks/' . $content['field']);
    unset($config['endpoints']['discard']);
    foreach ($config['blocks'] as $t => &$bd) $bd['insertable'] = !empty($bd['insertable']) && in_array($t, $content['allowed'], true);
    unset($bd);
}
?>
<?php if ($content): /* Modus „Bearbeiten“ einer Detailseite: Seite wie für Besucher (Felder im Text bearbeitbar), Block-Editor an der Stelle der Inhaltsblöcke (editor.js) */ ?><div class="eb-page"><?= $content['page'] ?></div>
<div class="eb-slotwrap" data-cms-content-editor><p class="eb-edit-note" role="note"><span class="eb-edit-note__b"><?= icon('article') ?> <?= e(__('{field} – Blöcke dieses Eintrags', ['field' => $content['label']])) ?></span></p><?php endif; ?>
<div id="cms-editor" class="cms-editor"></div>
<?php if ($content): ?></div><?php endif; ?>
<script type="application/json" id="cms-editor-config"><?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="cms-editor-data"><?= json_encode(['blocks' => $blocks, 'previews' => $previews], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset('vendor/editorjs/editorjs.umd.js')) ?>" defer></script>
<script src="<?= e(asset('vendor/editorjs/drag-drop.js')) ?>" defer></script>
<script src="<?= e(asset('js/admin.js')) ?>" defer<?= app()->config->get('editor') === 'classic' ? ' data-editor="classic"' : '' ?>></script>
<script src="<?= e(asset('js/editor.js')) ?>" defer></script>
<aside class="cms-drawer" id="cms-drawer" aria-labelledby="cms-drawer-title" hidden>
  <div class="cms-drawer__head">
    <h2 id="cms-drawer-title"><?= e(__('Block')) ?></h2>
    <button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-drawer-close><?= e(__('Schließen')) ?></button>
  </div>
  <div class="cms-drawer__vis" data-drawer-vis></div>
  <p class="cms-drawer__central" data-drawer-central hidden></p>
  <?php /* Reiter: Inhalt + Darstellung kommen vom Server (EditorController::form, Core\Fields::drawerSplit), Abschnitt baut editor.js */ ?>
  <div class="cms-dtabs" role="tablist" aria-label="<?= e(__('Einstellungen des Blocks')) ?>" data-drawer-tabs>
    <button type="button" role="tab" class="cms-dtab" id="cms-dt-content" aria-controls="cms-tab-content" aria-selected="true" data-tab="content"><?= icon('text-aa') ?><span><?= e(__('Inhalt')) ?></span></button>
    <button type="button" role="tab" class="cms-dtab" id="cms-dt-design" aria-controls="cms-tab-design" aria-selected="false" tabindex="-1" data-tab="design"><?= icon('palette') ?><span><?= e(__('Darstellung')) ?></span></button>
    <button type="button" role="tab" class="cms-dtab" id="cms-dt-section" aria-controls="cms-tab-section" aria-selected="false" tabindex="-1" data-tab="section" data-tab-section-label="<?= e(__('Abschnitt')) ?>" data-tab-child-label="<?= e(__('In der Spalte')) ?>"><?= icon('layout') ?><span data-tab-text><?= e(__('Abschnitt')) ?></span></button>
  </div>
  <form class="cms-drawer__form adm-fields" data-drawer-form novalidate></form>
  <div class="cms-drawer__section cms-tab" id="cms-tab-section" role="tabpanel" aria-labelledby="cms-dt-section" data-tab-panel="section" hidden>
    <form data-drawer-tunes novalidate></form>
  </div>
</aside>
<input type="hidden" id="adm-csrf" value="<?= e(\Core\Csrf::token()) ?>">
<datalist id="cms-links" data-endpoint="<?= e(url('/admin/api/links')) ?>"<?= \Core\VideoLinks::on() ? ' data-video-lb' : '' /* Linkauswahl: Option „Video ohne Lightbox“ */ ?>></datalist>
