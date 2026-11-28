<?php
/**
 * Zitat / Stimmen im Kit „NativeCSS“: „Groß“ als hervorgehobene Kundenstimme (.ncss-testimonial--featured), „Raster“ als Raster
 * gleich hoher Karten mit bündiger Personenzeile (.ncss-testimonial-grid) – figure/blockquote/figcaption, der Name als Text
 * (nicht <cite>). „Aufdecken beim Scrollen“: ein großer Satz, Wort für Wort sichtbar (components/text-reveal.css + js/text-reveal.js,
 * nur der erste Eintrag; beim Bearbeiten ohne Effekt). „Wischbares Band“ und „Laufband“ kommen aus dem Kit fluid.
 * @var \Core\Block $b  @var array $d
 */
$v = $b->variant() ?: 'single';
if ($v === 'reveal') {
    $edit = is_editing();
    $it = array_values(array_filter((array) ($d['items'] ?? []), fn($i) => trim((string) ($i['text'] ?? '')) !== '' || $edit))[0] ?? null;
    if ($it === null) return;
    if (!$edit) native_mark('quote:@reveal');
    $by = implode(', ', array_filter([trim((string) ($it['name'] ?? '')), trim((string) ($it['role'] ?? ''))]));
    echo '<div class="wrap nv-statement">' . fluid_head($b, 'sec-head--center')
        . '<blockquote class="nv-statement__quote"><p class="nv-statement__text' . ($edit ? '' : ' ncss-text-reveal') . '"' . ($edit ? $b->edit('items.0.text') : ' data-ncss-text-reveal') . '>'
        . nl2br(e((string) ($it['text'] ?? '')), false) . '</p></blockquote>'
        . ($by !== '' ? '<p class="nv-statement__by">' . e($by) . '</p>' : '') . '</div>';
    return;
}
if (!in_array($v, ['single', 'grid'], true)) {
    require native_parent_view('quote');
    return;
}
native_mark('quote:@testimonial');
$items = array_values(array_filter((array) ($d['items'] ?? []), fn($i) => trim((string) ($i['text'] ?? '')) !== ''));
if ($v === 'single' && count($items) > 1 && !is_editing()) $items = [$items[0]];
$fig = function (array $it, int $i, string $mod) use ($b): string {
    $pic = !empty($it['image']) ? img((int) $it['image'], '48px', ['ratio' => '1:1', 'alt' => '', 'class' => 'nv-quote__avatar']) : '';
    $by = trim(($it['name'] ?? '') . ($it['role'] ?? '')) !== ''
        ? '<figcaption class="ncss-testimonial-author">' . $pic . '<span class="ncss-testimonial-person">'
            . '<span class="ncss-testimonial-name"' . $b->edit("items.$i.name") . '>' . e((string) ($it['name'] ?? '')) . '</span>'
            . (($it['role'] ?? '') !== '' ? '<span class="ncss-testimonial-role"' . $b->edit("items.$i.role") . '>' . e((string) $it['role']) . '</span>' : '')
            . '</span></figcaption>'
        : '';
    return '<figure class="ncss-testimonial' . $mod . '"><blockquote class="ncss-testimonial-quote"><p' . $b->edit("items.$i.text") . '>'
        . nl2br(e((string) $it['text']), false) . '</p></blockquote>' . $by . '</figure>';
};
?>
<div class="wrap nv-quotes">
  <?= fluid_head($b, $v === 'single' ? 'sec-head--center' : '') ?>
  <?php if ($items && $v === 'single'): ?>
  <?= $fig($items[0], 0, ' ncss-testimonial--featured') ?>
  <?php elseif ($items): ?>
  <ul class="ncss-testimonial-grid" role="list">
    <?php foreach ($items as $i => $it): ?><li data-reveal><?= $fig($it, $i, '') ?></li><?php endforeach; ?>
  </ul>
  <?php elseif (is_editing()): ?><p class="empty-hint">Noch kein Zitat – in der Seitenleiste hinzufügen.</p><?php endif; ?>
</div>
