<?php
/**
 * Scanner: lädt eine Seite dieser Website unsichtbar und vergleicht die Namen (nie Werte) von Cookies und Speichereinträgen sowie
 * fremde Hosts mit den Diensten, Vorlagen und der Open Cookie Database (Klxm\ConsentKitBase\Scanner).
 * @var array $meta  @var array $labels  @var int $count  @var bool $own
 */
?>
<section class="adm-card">
  <h2><?= e(__('Seite prüfen')) ?></h2>
  <p class="adm-muted"><?= e(__('Lädt die Seite in einem unsichtbaren Fenster – mit Ihrer bisherigen Auswahl im Cookie. Für einen vollständigen Blick vorher auf der Website „Alle akzeptieren“ wählen. Gesammelt werden nur Namen, keine Inhalte.')) ?></p>
  <div data-consent-scan="<?= e(url('/admin/consent/scan')) ?>" data-labels="<?= e(json_encode($labels, JSON_UNESCAPED_UNICODE)) ?>" data-token="<?= e(\Core\Csrf::token()) ?>" class="ck-scan">
    <div class="f"><label for="ck-scan-url"><?= e(__('Adresse auf dieser Website')) ?></label><input id="ck-scan-url" type="text" value="/" data-consent-scan-url></div>
    <p><button type="button" class="adm-btn adm-btn--primary" data-consent-scan-start><?= e(__('Prüfen')) ?></button></p>
    <div data-consent-scan-result aria-live="polite"></div>
  </div>
</section>
<section class="adm-card">
  <h2><?= e(__('Open Cookie Database')) ?></h2>
  <p class="adm-muted"><?= e(__('Verzeichnis bekannter Cookies (Anbieter, Zweck, Laufzeit) für Scanner und Vorschläge. Mitgeliefert ist ein geprüfter Stand; „Laden“ holt den aktuellen Stand vom Projekt (GitHub) für diese Website – nie automatisch.')) ?></p>
  <p><?= e(__('{n} Einträge', ['n' => $count])) ?> · <?= e($own ? __('Stand dieser Website') : __('Mitgelieferter Stand')) ?><?= !empty($meta['date']) || !empty($meta['loaded_at']) ? ' · ' . e((string) ($meta['loaded_at'] ?? $meta['date'])) : '' ?> · <a href="<?= e(\Klxm\ConsentKitBase\Catalog::REPOSITORY) ?>" target="_blank" rel="noopener">Open Cookie Database</a> (<?= e(\Klxm\ConsentKitBase\Catalog::LICENSE) ?>)</p>
  <form method="post" action="<?= e(url('/admin/consent/catalog')) ?>"><?= csrf_field() ?><button class="adm-btn"><?= e(__('Open Cookie Database laden')) ?></button></form>
</section>
<script type="module" src="<?= e(\Klxm\ConsentKitBase\Consent::asset('js/consent-scan.mjs')) ?>"></script>
