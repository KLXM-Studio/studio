<?php
/** Eigene Texte je Sprache (Einstellung texts): leer = mitgelieferter Text (als Platzhalter sichtbar). @var array $rows */
$labels = ['title' => __('Überschrift'), 'intro' => __('Text der ersten Ebene'), 'accept_all' => __('Knopf „Alle akzeptieren“'), 'reject_all' => __('Knopf „Alle ablehnen“'),
    'settings' => __('Knopf „Einstellungen“'), 'save' => __('Knopf „Auswahl speichern“'), 'settings_title' => __('Überschrift der Einstellungen'),
    'settings_intro' => __('Text der Einstellungen'), 'trigger' => __('Schwebende Schaltfläche und Fußlink'), 'withdraw' => __('Knopf „Widerrufen“'),
    'withdraw_note' => __('Hinweis zum Widerruf'), 'embed_title' => __('Platzhalter: Überschrift ({name} = Dienst)'), 'embed_text' => __('Platzhalter: Text'),
    'embed_once' => __('Platzhalter: Knopf „einmal laden“'), 'embed_always' => __('Platzhalter: Knopf „immer erlauben“')];
$long = ['intro', 'settings_intro', 'withdraw_note', 'embed_text'];
$multi = count($rows) > 1;
?>
<form method="post" action="<?= e(url('/admin/consent/texts')) ?>">
  <?= csrf_field() ?>
  <section class="adm-card">
    <p class="adm-muted"><?= e(__('Leer lassen = mitgelieferter Text (grau als Platzhalter). Eigene Texte gelten nur für diese Website und erscheinen im Nachweis jedes Stands.')) ?></p>
  </section>
  <?php foreach ($rows as $lang => $fields): ?>
  <details class="adm-card ck-texts"<?= array_key_first($rows) === $lang ? ' open' : '' ?>>
    <summary><h2><?= e($multi ? __('Texte ({lang})', ['lang' => strtoupper($lang)]) : __('Texte')) ?></h2></summary>
    <div class="adm-fields">
    <?php foreach ($fields as $k => $f):
        $id = 'ck-t-' . $lang . '-' . $k;
        $label = $labels[$k] ?? (str_ends_with($k, '_text') ? __('Gruppe „{name}“: Beschreibung', ['name' => $fields[substr($k, 0, -5)]['default'] ?? $k]) : __('Gruppe: Name ({default})', ['default' => $f['default']]));
        $isLong = in_array($k, $long, true) || str_ends_with($k, '_text'); ?>
      <div class="f<?= $isLong ? '' : ' f--half' ?>"><label for="<?= e($id) ?>"><?= e($label) ?></label>
        <?php if ($isLong): ?><textarea id="<?= e($id) ?>" name="t[<?= e($lang) ?>][<?= e($k) ?>]" rows="3" maxlength="1000" placeholder="<?= e($f['default']) ?>"><?= e($f['value']) ?></textarea>
        <?php else: ?><input id="<?= e($id) ?>" type="text" name="t[<?= e($lang) ?>][<?= e($k) ?>]" maxlength="200" value="<?= e($f['value']) ?>" placeholder="<?= e($f['default']) ?>"><?php endif; ?></div>
    <?php endforeach; ?>
    </div>
  </details>
  <?php endforeach; ?>
  <div class="adm-savebar"><button class="adm-btn adm-btn--primary"><?= e(__('Speichern')) ?></button></div>
</form>
