<?php
/**
 * Block „Cookie-Übersicht (Datenschutzerklärung)“ (Erweiterung consent_kit): alle aktiven Dienste der Website mit Anbieter,
 * Zweck, Drittland, Datenschutzerklärung und Einträgen – Klxm\ConsentKitBase\Consent::overview(), immer aktuell.
 * @var \Core\Block $b  @var array $d
 */
$wrap = app()->theme->def['container_class'] ?? 'wrap';
$html = class_exists(\Klxm\ConsentKitBase\Consent::class) ? \Klxm\ConsentKitBase\Consent::overview() : '';
?>
<div class="<?= e($wrap) ?> consent-overview-block">
  <?php if (trim((string) ($d['title'] ?? '')) !== '' || is_editing()): ?><h2<?= $b->edit('title') ?>><?= e((string) ($d['title'] ?? '')) ?></h2><?php endif; ?>
  <?php if (trim((string) ($d['intro'] ?? '')) !== '' || is_editing()): ?><p<?= $b->edit('intro') ?>><?= e((string) ($d['intro'] ?? '')) ?></p><?php endif; ?>
  <?php if ($html !== ''): ?><?= $html ?>
  <?php elseif (is_editing()): ?><p><?= e('Noch keine aktiven Dienste – die Übersicht füllt sich, sobald unter Verwaltung → Cookie-Einwilligung Dienste aktiv sind.') ?></p><?php endif; ?>
</div>
