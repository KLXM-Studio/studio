<?php
/**
 * Anfrage zum Eintrag (Kern-Block, vom Kit überschreibbar) – für Detailseiten-Vorlagen beliebiger Tabellen (Produkte, Kurse, Räume …).
 * Eingang = settings.inquiry.form der Tabelle (Core\Data\Inquiries). Darstellung „form“: Formular direkt hier, Feld „Anfrage zu“
 * vorbelegt und gesperrt; „overlay“: Knopf öffnet dasselbe Formular als Overlay (Popover-API des Browsers, ohne Skript – Esc bzw.
 * Klick daneben schließt); „button“: Knopf zur Formularseite /formular/{eingang}?zu={tabelle}:{id} (gleiches Feld, gleicher Versand).
 * Den Text im Feld setzt immer der Server (Inquiries::applyPost). Aussehen wie „Formular (Datentabelle)“ (dff-*), dazu css/inquiry.css.
 * @var \Core\Block $b  @var array $d
 */
use Core\Data\DataForms;
use Core\Data\Entries;
use Core\Data\Inquiries;
use Core\Data\Tables;

$wrap = app()->theme->def['container_class'] ?? 'wrap';
$ctx = app()->entry ?? null;
$t = is_array($ctx) && isset($ctx['table']) ? $ctx['table'] : null;
$e = $t ? $ctx['entry'] : null;
// Bearbeiten der Vorlage: Tabelle der Vorlage, erster Eintrag als Vorschau
if (!$t && is_editing() && ($for = (string) (app()->currentPage['template_for'] ?? '')) !== '' && ($t = Tables::findContent($for))) {
    $e = Entries::query($t, ['status' => 'all', 'limit' => 1])[0] ?? null;
}
$form = $t ? Inquiries::formTable($t) : null;
if (!$t || !$e || !$form || Inquiries::config($t)['form'] !== $form['handle']) {
    if (is_editing()) echo '<div class="' . e($wrap) . '"><p class="dl-empty">' . e(!$t || !$e
        ? __('Dieser Block gehört auf die Detailseite einer Tabelle (Vorlage „… – Detailseite“). Die Vorschau erscheint, sobald es einen Eintrag gibt.')
        : __('Noch kein Anfrageformular: Daten → {table} → Felder & Einstellungen → „Anfragen“ → „Anfrageformular anlegen“.', ['table' => $t['name']])) . '</p></div>';
    return;
}
if (($e['status'] ?? '') !== 'published' && !is_editing()) return;
$mode = in_array($d['mode'] ?? '', ['button', 'overlay'], true) ? $d['mode'] : 'form';
$width = in_array($d['form_width'] ?? '', ['text', 'normal', 'full'], true) ? $d['form_width'] : 'text';
$align = ($d['form_align'] ?? '') === 'center' ? 'center' : 'left';
$btn = app()->theme->def['button_class'] ?? 'btn btn--primary';
$state = DataForms::$state[$form['handle']] ?? [];
?>
<div class="<?= e($wrap) ?> dff-wrap dff-wrap--w-<?= $width ?> dff-wrap--a-<?= $align ?> inq inq--<?= $mode ?>" data-width="<?= $width ?>" data-align="<?= $align ?>">
  <?php if (!empty($d['eyebrow']) || !empty($d['title']) || !empty($d['intro'])): ?>
  <header class="dff-head<?= $align === 'center' ? ' sec-head--center' : '' ?>">
    <?php if (!empty($d['eyebrow'])): ?><p class="eyebrow eyebrow--accent"<?= $b->edit('eyebrow') ?>><?= emphasis((string) $d['eyebrow']) ?></p><?php endif; ?>
    <?php if (!empty($d['title'])): ?><h2 id="<?= e($b->titleId()) ?>" class="h2 h2--m dff-title"><span<?= $b->edit('title') ?>><?= emphasis((string) $d['title']) ?></span></h2><?php endif; ?>
    <?php if (!empty($d['intro'])): ?><p class="muted dff-intro"<?= $b->edit('intro') ?>><?= emphasis((string) $d['intro']) ?></p><?php endif; ?>
  </header>
  <?php endif; ?>
  <?php if ($mode === 'button'): ?>
  <p class="inq-actions"><a class="<?= e($btn) ?>" href="<?= e(Inquiries::formUrl($form, $t, $e)) ?>" rel="nofollow"><?= e(trim((string) ($d['button_label'] ?? '')) ?: lt('Jetzt anfragen')) ?></a></p>
  <?php elseif ($mode === 'overlay'): $pop = $b->domId() . '-pop'; ?>
  <p class="inq-actions"><button type="button" class="<?= e($btn) ?>" popovertarget="<?= e($pop) ?>"><?= e(trim((string) ($d['button_label'] ?? '')) ?: lt('Jetzt anfragen')) ?></button></p>
  <div class="inq-pop" id="<?= e($pop) ?>" popover role="dialog" aria-label="<?= e(trim((string) ($d['title'] ?? '')) ?: lt('Jetzt anfragen')) ?>">
    <button type="button" class="inq-pop__close" popovertarget="<?= e($pop) ?>" popovertargetaction="hide" aria-label="<?= e(lt('Schließen')) ?>">×</button>
    <?php if (!empty($d['title'])): ?><p class="h2 h2--m inq-pop__title"><?= emphasis((string) $d['title']) ?></p><?php endif; ?>
    <?= DataForms::render($form, [
        'uid' => $b->domId() . '-f', 'submit' => $d['submit_label'] ?? '', 'success' => $d['success_text'] ?? '',
        'values' => $state['values'] ?? [], 'errors' => $state['errors'] ?? [], 'message' => $state['message'] ?? null,
        'sent' => $state['sent'] ?? false, 'challenge' => $state['challenge'] ?? null,
    ] + Inquiries::formOptions($form, $t, $e)) ?>
  </div>
  <?php else: ?>
  <?= DataForms::render($form, [
      'uid' => $b->domId() . '-f', 'submit' => $d['submit_label'] ?? '', 'success' => $d['success_text'] ?? '',
      'values' => $state['values'] ?? [], 'errors' => $state['errors'] ?? [], 'message' => $state['message'] ?? null,
      'sent' => $state['sent'] ?? false, 'challenge' => $state['challenge'] ?? null,
  ] + Inquiries::formOptions($form, $t, $e)) ?>
  <?php endif; ?>
</div>
