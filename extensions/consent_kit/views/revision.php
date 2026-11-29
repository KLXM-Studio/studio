<?php
/** Stand (Schnappschuss): was zur Auswahl stand, als Einwilligungen mit diesem Stand erteilt wurden. @var array $rev  @var array $domains */
$snap = $rev['snapshot'];
?>
<p><a class="adm-link" href="<?= e(url('/admin/consent/log')) ?>">← <?= e(__('Protokoll')) ?></a></p>
<section class="adm-card">
  <h2><?= e(__('Stand #{id}', ['id' => (int) $rev['id']])) ?></h2>
  <p class="adm-muted"><?= e(__('Angelegt am {date} für {domain} · Sprache {lang} · Epoche {epoch}', ['date' => \Core\Format::admin()->datetime((string) $rev['created_at']),
      'domain' => $domains[$rev['host']] ?? $rev['host'], 'lang' => (string) ($snap['lang'] ?? ''), 'epoch' => (int) ($snap['epoch'] ?? 0)])) ?></p>
  <?php if (!empty($snap['shown'])): $sh = (array) $snap['shown']; $tx = (array) ($sh['texts'] ?? []); $lay = (array) ($sh['layout'] ?? []); ?>
  <h3><?= e(__('Gezeigt')) ?></h3>
  <dl class="ck-shown">
    <div><dt><?= e(__('Überschrift')) ?></dt><dd><?= e((string) ($tx['title'] ?? '')) ?></dd></div>
    <div><dt><?= e(__('Text der ersten Ebene')) ?></dt><dd><?= e((string) ($tx['intro'] ?? '')) ?></dd></div>
    <?php if (!empty($sh['summary'])): ?><div><dt><?= e(__('Zusammenfassung')) ?></dt><dd><?= e((string) $sh['summary']) ?></dd></div><?php endif; ?>
    <div><dt><?= e(__('Schaltflächen')) ?></dt><dd><?= e(implode(' · ', array_filter([(string) ($tx['reject_all'] ?? ''), (string) ($tx['settings'] ?? ''), (string) ($tx['accept_all'] ?? '')]))) ?></dd></div>
    <?php if ($lay): ?><div><dt><?= e(__('Darstellung')) ?></dt><dd><code><?= e(implode(', ', array_map(fn($k, $v) => $k . ': ' . (is_bool($v) ? ($v ? 'an' : 'aus') : (string) $v), array_keys($lay), $lay))) ?></code></dd></div><?php endif; ?>
  </dl>
  <?php endif; ?>
  <?php foreach ((array) ($snap['groups'] ?? []) as $g): ?>
  <h3><?= e((string) $g['name']) ?><?= !empty($g['required']) ? ' · ' . e(__('immer aktiv')) : '' ?></h3>
  <?php foreach ((array) $g['services'] as $s): ?>
  <div class="ck-snap">
    <p><strong><?= e((string) $s['name']) ?></strong> <code class="adm-muted"><?= e((string) $s['key']) ?></code><?= !empty($s['h']) ? ' · ' . e(__('Fingerabdruck')) . ' <code>' . e((string) $s['h']) . '</code>' : '' ?></p>
    <?php if (!empty($s['provider'])): ?><p class="adm-muted"><?= e((string) $s['provider']) ?></p><?php endif; ?>
    <?php if (!empty($s['items'])): ?>
    <table class="adm-table"><thead><tr><th scope="col"><?= e(__('Name')) ?></th><th scope="col"><?= e(__('Art')) ?></th><th scope="col"><?= e(__('Domain')) ?></th><th scope="col"><?= e(__('Laufzeit')) ?></th><th scope="col"><?= e(__('Zweck')) ?></th></tr></thead><tbody>
      <?php foreach ($s['items'] as $i): ?><tr><td><code><?= e((string) $i['name']) ?></code></td><td><?= e((string) ($i['typeLabel'] ?? $i['type'])) ?></td><td><?= e((string) ($i['host'] ?: __('eigene'))) ?></td><td><?= e((string) $i['duration']) ?></td><td><?= e((string) $i['purpose']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>
  <?php endforeach; endforeach; ?>
</section>
