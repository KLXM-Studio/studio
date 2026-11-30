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
$groups = [];
foreach (EditorProfiles::TOOLS as $k => [$label, $group, $richOnly, $avail]) $groups[$group][$k] = [$label, $richOnly, $avail];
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
            <td><?= count($p['tools']) ?><?php if (array_intersect($p['tools'], EditorProfiles::OPT_IN)): ?> <span class="adm-badge"><?= e(__('mit Tabellen/Medien')) ?></span><?php endif; ?></td>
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
      <p class="f-help"><?= e(__('Kits liefern eigene Profile in theme.php unter „editor_profiles“ mit, Erweiterungen über Core\EditorProfiles::register(). Hier angepasste Profile gelten nur für diese Website und lassen sich zurücksetzen.')) ?></p>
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
      <h2 id="ep-g2" class="set-group__title"><?= e(__('Werkzeuge')) ?></h2>
      <div class="adm-card ep-tools">
        <?php foreach ($groups as $group => $tools): ?>
        <fieldset class="ep-set">
          <legend><?= e(__($group)) ?></legend>
          <?php foreach ($tools as $k => [$label, $richOnly, $avail]): $optIn = in_array($k, EditorProfiles::OPT_IN, true); ?>
          <label class="f-check"><input type="checkbox" name="tools[]" value="<?= e($k) ?>"<?= in_array($k, $edit['tools'], true) ? ' checked' : '' ?><?= $avail ? '' : ' disabled' ?> data-ep-tool>
            <span><?= e(__($label)) ?><?php if (!$avail): ?> <small class="adm-muted">(<?= e(__('folgt')) ?>)</small><?php elseif ($optIn): ?> <small class="adm-muted">(<?= e(__('nur bewusst einschalten')) ?>)</small><?php endif; ?><?php if ($richOnly): ?> <small class="adm-muted" title="<?= e(__('Nicht in einzeiligen Feldern')) ?>">¶</small><?php endif; ?></span></label>
          <?php if ($k === 'heading'): ?>
          <span class="ep-heads" role="group" aria-label="<?= e(__('Erlaubte Ebenen')) ?>">
            <?php foreach ([2, 3, 4] as $l): ?><label class="f-check"><input type="checkbox" name="headings[]" value="<?= $l ?>"<?= in_array($l, $edit['headings'], true) ? ' checked' : '' ?> data-ep-tool> <span>H<?= $l ?></span></label><?php endforeach; ?>
          </span>
          <?php endif; ?>
          <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>
        <p class="f-help"><?= e(__('Absatzstile, Farben, Listen- und Linkformate kommen aus dem Kit – das Profil schaltet sie nur ein oder aus. ¶ = nur in mehrzeiligen Feldern.')) ?></p>
      </div>
    </section>

    <section class="set-group" aria-labelledby="ep-g3">
      <h2 id="ep-g3" class="set-group__title"><?= e(__('Vorschau')) ?></h2>
      <div class="adm-card adm-fields">
        <div class="ep-preview" data-ep-preview>
          <div class="rte" data-mode="richtext" data-profile="__preview"><div class="rte-bar" role="toolbar" aria-label="<?= e(__('Formatierung')) ?>"></div><div class="rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= e(__('Vorschau')) ?>"><h2><?= e(__('Überschrift')) ?></h2><p><?= e(__('Probieren Sie die Werkzeuge hier aus – die Vorschau wird nicht gespeichert.')) ?> <b><?= e(__('Fett')) ?></b>, <i><?= e(__('kursiv')) ?></i>, <a href="https://example.org">Link</a>.</p><ul><li><?= e(__('Listenpunkt')) ?></li></ul></div><input type="hidden" value=""></div>
        </div>
        <p class="f-help"><?= e(__('Die Vorschau zeigt die Leiste; was ein Profil nicht erlaubt, verschwindet beim Speichern eines echten Felds.')) ?></p>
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
