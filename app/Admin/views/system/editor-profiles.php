<?php
/**
 * System → Editor-Profile (EditorProfilesController, Core\EditorProfiles): Liste, Bearbeiten mit Live-Vorschau (admin.js
 * initEditorProfile), Import/Export.
 * @var array $profiles  @var ?array $edit
 */
use Core\EditorProfiles;

$base = '/admin/system/editor-profile';
$origin = fn(array $p): string => match (true) {
    $p['origin'] === 'core' => $p['overridden'] ? __('Kern, angepasst') : __('Kern'),
    $p['origin'] === 'kit' => $p['overridden'] ? __('Kit, angepasst') : __('Kit'),
    $p['origin'] === 'extension' => $p['overridden'] ? __('Erweiterung, angepasst') : __('Erweiterung'),
    default => __('Eigenes Profil'),
};
?>
<header class="adm-head">
  <div><p class="adm-eyebrow"><?= \Core\Network\Area::crumb() ?></p><h1><?= e(__('Editor-Profile')) ?></h1>
    <p class="adm-muted"><?= e(__('Ein Profil legt fest, welche Werkzeuge ein Feld mit formatiertem Text zeigt – und was es speichert: Formate, die das Profil nicht kennt, entfernt Studio beim Speichern (der Text bleibt). Felder ohne eigenes Profil nutzen „Standard“.')) ?></p></div>
</header>

<div class="adm-tabs-form--side us-shell" data-secnav>
<?php $current = 'editor-profile'; include __DIR__ . '/_sidenav.php'; ?>
  <div class="us-main">
<?php if ($edit === null): ?>
  <section class="set-group" aria-labelledby="ep-h">
    <h2 id="ep-h" class="set-group__title"><?= e(__('Profile')) ?></h2>
    <div class="adm-card">
      <table class="adm-table ep-table">
        <thead><tr><th scope="col"><?= e(__('Profil')) ?></th><th scope="col"><?= e(__('Name im Code')) ?></th><th scope="col"><?= e(__('Herkunft')) ?></th><th scope="col"><?= e(__('Werkzeuge')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($profiles as $name => $p): ?>
          <tr>
            <td><a href="<?= e(url($base . '/' . rawurlencode($name))) ?>"><strong><?= e($p['label']) ?></strong></a><?php if ($p['description'] !== ''): ?><br><small class="adm-muted"><?= e($p['description']) ?></small><?php endif; ?></td>
            <td><code><?= e($name) ?></code></td>
            <td><?= e($origin($p)) ?></td>
            <td><?= count(EditorProfiles::items($p)) ?><?php if (array_intersect($p['tools'], ['table', 'image', 'video'])): ?> <span class="adm-badge"><?= e(__('mit Tabellen/Medien')) ?></span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="set-actions"><a class="adm-btn adm-btn--primary" href="<?= e(url($base . '/neu')) ?>"><?= icon('plus') ?> <?= e(__('Neues Profil')) ?></a></p>
  </section>

  <section class="set-group" aria-labelledby="ep-use">
    <h2 id="ep-use" class="set-group__title"><?= e(__('Verwenden')) ?></h2>
    <div class="adm-card adm-fields">
      <p><?= e(__('Im Kit, in Blöcken oder Erweiterungen wählt ein Feld sein Profil über „profile“:')) ?></p>
      <pre class="ep-code"><code>['name' => 'text', 'label' => 'Text', 'type' => 'richtext', 'profile' => 'einfach']</code></pre>
      <p class="f-help"><?= e(__('Kits liefern eigene Profile in theme.php unter „editor_profiles“ mit, Erweiterungen über EditorProfiles::register(). Hier angepasste Profile gelten nur für diese Website und lassen sich zurücksetzen.')) ?></p>
    </div>
  </section>

  <section class="set-group" aria-labelledby="ep-io">
    <h2 id="ep-io" class="set-group__title"><?= e(__('Import und Export')) ?></h2>
    <div class="adm-card adm-fields">
      <p><a class="adm-btn adm-btn--small" href="<?= e(url($base . '/export')) ?>"><?= icon('download-simple') ?> <?= e(__('Eigene und angepasste Profile exportieren')) ?></a></p>
      <form method="post" action="<?= e(url($base . '/import')) ?>" enctype="multipart/form-data" class="ep-import">
        <?= csrf_field() ?>
        <div class="f"><label for="ep-file"><?= e(__('JSON-Datei')) ?></label><input id="ep-file" type="file" name="file" accept=".json,application/json"></div>
        <div class="f"><label for="ep-json"><?= e(__('… oder JSON einfügen')) ?></label><textarea id="ep-json" name="json" rows="4" spellcheck="false"></textarea>
          <p class="f-help"><?= e(__('Gleichnamige Profile werden überschrieben. Unbekannte Werkzeuge fallen weg.')) ?></p></div>
        <p><button class="adm-btn" type="submit"><?= e(__('Importieren')) ?></button></p>
      </form>
    </div>
  </section>
<?php else:
    $isNew = $edit['origin'] === 'new';
    $stored = isset(EditorProfiles::stored()[$edit['name']]);
    $action = url($base . '/' . ($isNew ? 'neu' : rawurlencode($edit['name'])));
?>
  <p><a href="<?= e(url($base)) ?>"><?= icon('arrow-left') ?> <?= e(__('Alle Profile')) ?></a></p>
  <form class="set-page ep-form" method="post" action="<?= e($action) ?>" data-ep-form novalidate>
    <?= csrf_field() ?>
    <section class="set-group" aria-labelledby="ep-g1">
      <h2 id="ep-g1" class="set-group__title"><?= e($isNew ? __('Neues Profil') : $edit['label']) ?></h2>
      <div class="adm-card adm-fields">
        <?php if ($isNew): ?>
        <div class="f"><label for="ep-name"><?= e(__('Name im Code')) ?></label>
          <input id="ep-name" name="name" required maxlength="60" pattern="[a-z0-9._-]+" placeholder="news" aria-describedby="ep-name-h">
          <p class="f-help" id="ep-name-h"><?= e(__('Kleinbuchstaben, Ziffern, Punkt und Minus – so wählen Felder das Profil („profile“).')) ?></p></div>
        <?php else: ?>
        <p class="adm-muted"><?= e(__('Name im Code:')) ?> <code><?= e($edit['name']) ?></code> · <?= e($origin($edit)) ?></p>
        <?php endif; ?>
        <div class="f"><label for="ep-label"><?= e(__('Bezeichnung')) ?></label><input id="ep-label" name="label" maxlength="80" value="<?= e($isNew ? '' : $edit['label']) ?>" required></div>
        <div class="f"><label for="ep-desc"><?= e(__('Beschreibung (optional)')) ?></label><input id="ep-desc" name="description" maxlength="300" value="<?= e($edit['description']) ?>"></div>
      </div>
    </section>

    <section class="set-group" aria-labelledby="ep-g2">
      <h2 id="ep-g2" class="set-group__title"><?= e(__('Werkzeugleiste')) ?></h2>
      <div class="adm-card epb" data-epb>
        <?php // Baukasten (resources/js/admin-epbuilder.mjs): Gruppen der Leiste, Ablage „⋯“, Werkzeuge; ohne JavaScript bleibt die Leiste wie gespeichert ?>
        <input type="hidden" name="layout" value="<?= e(json_encode(['toolbar' => $edit['toolbar'], 'more' => $edit['more']], JSON_UNESCAPED_UNICODE)) ?>" data-epb-value>
        <script type="application/json" id="epb-data"><?= json_encode(['catalog' => EditorProfiles::catalog(), 'templates' => EditorProfiles::templates()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <div class="epb-head">
          <p class="epb-hint" id="epb-hint"><?= e(__('So sieht die Leiste im Editor aus. Werkzeuge an ihren Platz ziehen; auf einen Trenner oder ans Ende ziehen beginnt eine neue Gruppe; zurück in die Liste ziehen entfernt. Tastatur: Pfeile wählen, Alt + Pfeil verschiebt, Alt + Enter neue Gruppe, Entf entfernt.')) ?></p>
          <p class="epb-tpl" role="group" aria-label="<?= e(__('Vorlage')) ?>"><span><?= e(__('Vorlage:')) ?></span>
            <button type="button" class="adm-btn adm-btn--small" data-epb-tpl="minimal"><?= e(__('Minimal')) ?></button>
            <button type="button" class="adm-btn adm-btn--small" data-epb-tpl="standard"><?= e(__('Standard')) ?></button>
            <button type="button" class="adm-btn adm-btn--small" data-epb-tpl="alles"><?= e(__('Alles')) ?></button></p>
        </div>
        <div class="epb-bar" data-epb-bar aria-describedby="epb-hint"></div>
        <h3 class="epb-sub"><?= e(__('Werkzeuge')) ?></h3>
        <p class="f-help"><?= e(__('In die Leiste ziehen – oder anklicken: dann kommt es an die zuletzt angeklickte Gruppe (bzw. ins Menü „⋯“). „Trenner“ zwischen zwei Knöpfe ziehen teilt eine Gruppe. Tabellen und Bild/Video nur bewusst einschalten.')) ?></p>
        <div class="epb-palette" data-epb-palette></div>
      </div>
    </section>

    <section class="set-group" aria-labelledby="ep-g2b">
      <h2 id="ep-g2b" class="set-group__title"><?= e(__('Einstellungen')) ?></h2>
      <div class="adm-card adm-fields ep-settings">
        <fieldset class="ep-set"><legend><?= e(__('Menü „Absatzstil“')) ?></legend>
          <span class="ep-heads" role="group" aria-label="<?= e(__('Überschriften')) ?>"><span><?= e(__('Überschriften:')) ?></span>
            <?php foreach ([2, 3, 4] as $l): ?><label class="f-check"><input type="checkbox" name="headings[]" value="<?= $l ?>"<?= in_array($l, $edit['headings'], true) ? ' checked' : '' ?> data-ep-tool> <span>H<?= $l ?></span></label><?php endforeach; ?>
          </span>
          <input type="hidden" name="styles" value="0"><label class="f-check"><input type="checkbox" name="styles" value="1"<?= $edit['styles'] ? ' checked' : '' ?> data-ep-tool> <span><?= e(__('Absatz- und Überschriftenstile des Kits (Hervorgehoben, Kästen …)')) ?></span></label>
        </fieldset>
        <fieldset class="ep-set"><legend><?= e(__('Formate des Kits')) ?></legend>
          <input type="hidden" name="listformats" value="0"><label class="f-check"><input type="checkbox" name="listformats" value="1"<?= $edit['listformats'] ? ' checked' : '' ?> data-ep-tool> <span><?= e(__('Listenformate (mit Listen)')) ?></span></label>
          <input type="hidden" name="linkformats" value="0"><label class="f-check"><input type="checkbox" name="linkformats" value="1"<?= $edit['linkformats'] ? ' checked' : '' ?> data-ep-tool> <span><?= e(__('Linkformate, z. B. Button (mit Link)')) ?></span></label>
        </fieldset>
        <fieldset class="ep-set"><legend><?= e(__('Barrierefreiheit')) ?></legend>
          <input type="hidden" name="hints" value="0"><label class="f-check"><input type="checkbox" name="hints" value="1"<?= ($edit['hints'] ?? true) ? ' checked' : '' ?>> <span><?= e(__('Schreibhinweise unter dem Editor (vage Linktexte, übersprungene Überschriften, Tabellen ohne Kopfzeile)')) ?></span></label>
        </fieldset>
        <fieldset class="ep-set"><legend><?= e(__('Werkzeug „Bild / Video“')) ?></legend>
          <label class="f-check"><input type="checkbox" name="media[]" value="image"<?= in_array('image', $edit['media'], true) ? ' checked' : '' ?> data-ep-tool> <span><?= e(__('Bilder aus der Mediathek')) ?></span></label>
          <label class="f-check"><input type="checkbox" name="media[]" value="video"<?= in_array('video', $edit['media'], true) ? ' checked' : '' ?> data-ep-tool> <span><?= e(__('Videos aus der Mediathek')) ?></span></label>
        </fieldset>
      </div>
    </section>

    <section class="set-group" aria-labelledby="ep-g3">
      <h2 id="ep-g3" class="set-group__title"><?= e(__('Vorschau')) ?></h2>
      <div class="adm-card adm-fields">
        <div class="ep-preview" data-ep-preview>
          <div class="rte" data-mode="richtext" data-profile="__preview"><div class="rte-bar" role="toolbar" aria-label="<?= e(__('Formatierung')) ?>"></div><div class="rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= e(__('Vorschau')) ?>"><h2><?= e(__('Überschrift')) ?></h2><p><?= e(__('Probieren Sie die Werkzeuge hier aus – die Vorschau wird nicht gespeichert.')) ?> <b><?= e(__('Fett')) ?></b>, <i><?= e(__('kursiv')) ?></i>, <a href="https://example.org">Link</a>.</p><ul><li><?= e(__('Listenpunkt')) ?></li></ul></div><input type="hidden" value=""></div>
        </div>
        <p class="f-help"><?= e(__('Die Vorschau zeigt die Leiste; was ein Profil nicht erlaubt, verschwindet beim Speichern eines echten Felds.')) ?></p>
        <details class="epb-code"><summary><?= e(__('Gespeicherter Wert und Code für theme.php')) ?></summary>
          <p class="f-help"><?= e(__('Vorschau-Inhalt, wie er gespeichert würde:')) ?></p><pre data-epb-stored><code></code></pre>
          <p class="f-help"><?= e(__('Dieses Profil im Kit mitliefern (theme.php → editor_profiles):')) ?></p><pre data-epb-php><code></code></pre>
        </details>
      </div>
    </section>

    <div class="adm-savebar">
      <button class="adm-btn adm-btn--primary" type="submit"><?= e(__('Speichern')) ?></button>
      <?php if (!$isNew): ?><a class="adm-btn" href="<?= e(url($base . '/neu?von=' . rawurlencode($edit['name']))) ?>"><?= e(__('Als Kopie anlegen')) ?></a><?php endif; ?>
      <?php if ($stored): ?><button class="adm-btn" type="submit" form="ep-remove"><?= e($edit['origin'] === 'custom' ? __('Löschen') : __('Zurücksetzen')) ?></button><?php endif; ?>
    </div>
  </form>
  <?php if ($stored): ?>
  <form id="ep-remove" method="post" action="<?= e(url($base . '/' . rawurlencode($edit['name']) . '/entfernen')) ?>" data-confirm="<?= e($edit['origin'] === 'custom'
      ? __('Profil „{name}“ löschen? Felder, die es nutzen, verwenden danach „Standard“.', ['name' => $edit['label']])
      : __('Profil „{name}“ auf die Vorgabe zurücksetzen?', ['name' => $edit['label']])) ?>"><?= csrf_field() ?></form>
  <?php endif; ?>
<?php endif; ?>
  </div>
</div>
