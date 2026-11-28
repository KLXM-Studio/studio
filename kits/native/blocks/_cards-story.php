<?php
/**
 * Karten als Erzählung beim Scrollen im Kit „NativeCSS“ – nur für Besucher (beim Bearbeiten zeigt blocks/cards.php ein Raster):
 *   stack   „Gestapelt“: eine Bühne bleibt stehen, die Karten gleiten übereinander (components/scroll-stack.css; ohne
 *           Scroll-Zeitleisten das Skript js/scroll-stack-fallback.js, bei „Bewegung reduzieren“ einfach untereinander)
 *   scroll  „Querlauf“: die Reihe läuft beim Scrollen seitwärts (components/scroll-horizontal.css + js; ohne Unterstützung
 *           oder bei „Bewegung reduzieren“ eine wischbare Reihe)
 * Anzahl und Position je Karte als Klassen (.nv-sc-{n}, .nv-si-{i} in css/ncss-scroll-stack.css) – die CSP erlaubt keine style-Attribute.
 * @var \Core\Block $b  @var array $d
 */
$v = $b->variant();
$items = array_values(array_filter((array) ($d['items'] ?? []), fn($i) => trim((string) ($i['title'] ?? '')) !== ''));
if (!$items) return;
$tag = fluid_htag($d);
$ratio = (string) ($d['ratio'] ?? '') ?: '3:2';
$card = function (array $it, string $class, string $sizes) use ($tag, $ratio): string {
    $link = trim((string) ($it['link'] ?? ''));
    $label = trim((string) ($it['link_label'] ?? ''));
    $pic = fluid_image(!empty($it['image']) ? (int) $it['image'] : null, $sizes, $ratio);
    $h = '<article class="' . e($class) . '">';
    if ($pic !== '') $h .= '<div class="nv-story-card__media">' . $pic . '</div>';
    $h .= '<div class="nv-story-card__body">';
    if (trim((string) ($it['eyebrow'] ?? '')) !== '') $h .= '<p class="nv-card__eyebrow">' . fluid_title((string) $it['eyebrow']) . '</p>';
    $h .= '<' . $tag . ' class="nv-story-card__title">' . fluid_title((string) $it['title']) . '</' . $tag . '>';
    if (trim((string) ($it['text'] ?? '')) !== '') $h .= '<p class="nv-story-card__text">' . nl2br(fluid_title((string) $it['text']), false) . '</p>';
    if ($link !== '') $h .= '<p class="nv-story-card__more"><a class="btn btn--secondary" ' . fluid_link_attrs($link) . '>' . e($label !== '' ? $label : lt('Mehr erfahren')) . '</a></p>';
    return $h . '</div></article>';
};
?>
<div class="wrap"><?= fluid_head($b) ?></div>
<?php if ($v === 'stack'):
    native_mark('cards:@stack');
    $items = array_slice($items, 0, 12); ?>
<div class="ncss-stack-section nv-stack nv-sc-<?= count($items) ?>">
  <div class="ncss-stack-stage">
    <?php foreach ($items as $i => $it): ?>
    <?= $card($it, 'ncss-stack-card nv-story-card nv-si-' . $i, '(min-width: 1080px) 520px, 90vw') ?>
    <?php endforeach; ?>
  </div>
</div>
<?php else:
    native_mark('cards:@scroll'); ?>
<section class="ncss-scroll-horizontal nv-hscroll" data-ncss-scroll-horizontal aria-label="<?= e(trim((string) ($d['title'] ?? '')) ?: lt('Karten')) ?>">
  <div class="ncss-scroll-horizontal-viewport">
    <div class="ncss-scroll-horizontal-track" role="list">
      <?php foreach ($items as $it): ?>
      <div role="listitem"><?= $card($it, 'nv-story-card nv-story-card--h', '(min-width: 1080px) 420px, 80vw') ?></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>
<?php if (trim((string) ($d['more_label'] ?? '')) !== '' && trim((string) ($d['more_link'] ?? '')) !== ''): ?>
<div class="wrap"><p class="more-row"><a class="btn btn--secondary" <?= fluid_link_attrs($d['more_link']) ?>><?= e($d['more_label']) ?></a></p></div>
<?php endif; ?>
