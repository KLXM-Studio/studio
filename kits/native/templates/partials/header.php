<?php
/**
 * Kopfleiste „NativeCSS“ (.ncss-topbar): Marke, Hauptmenü (.ncss-nav) und Werkzeuge in EINER Zeile. Passt das Menü nicht
 * hinein, öffnet die Menü-Schaltfläche (NativeCSS: Container Query mit der Schwelle aus native_nav_fit() – schon ohne Skript –,
 * js/nav.js misst nach)
 * dasselbe Markup als Off-Canvas-<dialog> (command="show-modal" – ohne Skript in aktuellen Browsern, js/native.js ergänzt den
 * Ersatz, „Klick daneben schließt“ und das Schließen nach einem Link); Untermenüs als <details> mit „Übersicht“ als erstem
 * Eintrag (Muster von NativeCSS) – gemeinsamer name="ncss-nav": nur eines ist offen; Klick daneben und Escape schließen es (js/native.js).
 * Escape schließt den Dialog, der Fokus kehrt zur Schaltfläche zurück (Browser).
 * Werkzeuge: Kopfbereich-Aktionen (Suche, Handlungsaufruf …, Core\HeaderActions), Sprachen (ab drei als Aufklappmenü – Kern),
 * Hell/Dunkel-Schalter (Design), Darstellungs-Knopf für Besucher (Design, Standard aus).
 * Design → Kopf & Fuß: Variante (Klassen hdr-* am <html>, CSS in _native.css) – Leiste, Zentriert (Menü in eigener Zeile), Geteilt,
 * Schwebend, Minimal (immer die Menü-Schaltfläche), Seitenleiste (ab 64rem links, feste Schwelle statt Messen); „Beim Runterscrollen
 * ausblenden“ (.ncss-hide-on-scroll von NativeCSS); Infoleiste über dem Kopf (topbar).
 * @var bool $prefs
 */
$menu = \Core\HeaderActions::menu(fluid_menu());   // Stil „Menüpunkt“: Ziel des Handlungsaufrufs nicht doppelt im Menü
$langs = language_links();
$actions = header_actions('bar', ['compact' => true]);
$prefs = !empty($prefs);
$brandHref = !empty(app()->currentPage['is_home']) ? '#main' : url(\Core\Lang::prefix(\Core\Lang::current()) . '/');
$cur = static fn(array $m): string => fluid_is_current($m) ? ' aria-current="page"' : '';
// Menüpunkt: Link oder Untermenü (details) mit „Übersicht: …“ als erstem Eintrag; dritte Ebene eingerückt im Untermenü.
// Design „Übersichtslink im Aufklappmenü“ (von fluid, fluid_nav_overview_label()): gewählte Beschriftung und Trennlinie
// (.nv-ovw); Menüpunkte ohne eigene Seite (reine Gruppe ohne Adresse) bekommen keinen Übersichtseintrag.
$sub = static function (array $items, int $depth) use (&$sub, $cur): string {
    $h = '';
    foreach ($items as $c) {
        $h .= '<li' . ($depth > 2 ? ' class="nv-sub--deep"' : '') . '><a href="' . e($c['href']) . '"' . $cur($c) . '>' . e($c['label']) . '</a></li>';
        if ($c['children']) $h .= $sub($c['children'], $depth + 1);
    }
    return $h;
};
$ovw = static function (array $m) use ($cur): string {
    $href = trim((string) $m['href']);
    if ($href === '' || $href === '#') return '';
    $label = fluid_nav_overview_label($m);
    return '<li' . ($label !== null ? ' class="nv-ovw"' : '') . '><a href="' . e($m['href']) . '"' . $cur($m) . '>'
        . e($label ?? lt('Übersicht: {name}', ['name' => $m['label']])) . '</a></li>';
};
$item = static function (array $m) use ($cur, $sub, $ovw): string {
    if (!$m['children']) {
        return '<li class="ncss-nav-item"><a href="' . e($m['href']) . '"' . $cur($m) . ($m['active'] ? ' data-active' : '') . '>' . e($m['label']) . '</a></li>';
    }
    return '<li class="ncss-nav-item"><details class="ncss-nav-dropdown" name="ncss-nav"' . ($m['active'] ? ' data-active' : '') . '><summary>' . e($m['label']) . '</summary>'
        . '<ul class="ncss-nav-submenu">' . $ovw($m) . $sub($m['children'], 2) . '</ul></details></li>';
};
$hdr = (string) design('header');
$hideOnScroll = native_hide_on_scroll();   // CSS: css/ncss-hide-on-scroll.css über option_css, Ersatzskript: templates/layout.php
// Infoleiste (Design → „Infoleiste über dem Kopfbereich“): kurzer Text, Telefon, E-Mail, Social Media – scrollt weg, der Kopf bleibt
if (($meta = (string) design('topbar')) !== '' && $meta !== 'off'):
    $mText = trim((string) setting('topbar_text')); $mPhone = fluid_phone(); $mTel = fluid_phone_href(); $mMail = fluid_email(); $mSocial = fluid_social(); ?>
<div class="nv-meta" role="region" aria-label="<?= e(lt('Kontakt')) ?>"><div class="nv-meta__in">
  <?php if ($mText !== ''): ?><p class="nv-meta__text"><?= fluid_title($mText) ?></p><?php endif; ?>
  <ul class="nv-meta__list" role="list">
    <?php if ($mPhone !== '' && $mTel): ?><li><a href="<?= e($mTel) ?>"><?= icon('phone') ?><span><?= e($mPhone) ?></span></a></li><?php endif; ?>
    <?php if ($mMail !== ''): ?><li class="nv-meta__mail"><a href="mailto:<?= e($mMail) ?>"><?= icon('envelope-simple') ?><span><?= e($mMail) ?></span></a></li><?php endif; ?>
    <?php foreach ($mSocial as $so): ?><li class="nv-meta__social"><a href="<?= e($so['url']) ?>" target="_blank" rel="noopener me"><?= e($so['label']) ?><span class="sr-only"> <?= e(lt('(öffnet in neuem Tab)')) ?></span></a></li><?php endforeach; ?>
  </ul>
</div></div>
<?php endif; ?>
<header class="ncss-topbar nv-topbar<?= $hideOnScroll ? ' ncss-hide-on-scroll' : '' ?>" data-header>
  <div class="ncss-topbar-inner">
    <?= app()->theme->partial('brand', ['href' => $brandHref, 'class' => 'ncss-topbar-brand nv-brand']) ?>
    <?= header_actions('center') ?>
    <?php if ($menu): ?>
    <?php
    // Zentriert: Menü in eigener Zeile; Seitenleiste: senkrecht ab 64rem (feste Schwelle); Minimal: immer die Schaltfläche
    $fit = in_array($hdr, ['centered', 'rail', 'minimal'], true) ? null : native_nav_fit($menu, $langs, $prefs);
    // zwei Zeilen bzw. eine Spalte hielte js/nav.js für „passt nicht“ – dort nicht messen
    $navAttr = (in_array($hdr, ['rail', 'centered'], true) ? ' data-ncss-nav-auto="off"' : '') . ($fit ? ' data-ncss-nav-fit="' . $fit . '"' : '');
    ?>
    <nav class="ncss-nav nv-nav<?= $fit === 0 || $hdr === 'minimal' ? ' ncss-nav--compact' : '' ?>" aria-label="<?= e(lt('Hauptnavigation')) ?>"<?= $navAttr ?>>
      <button type="button" class="ncss-nav-toggle nv-nav__toggle" command="show-modal" commandfor="nv-menu" aria-haspopup="dialog"><?= icon('list') ?><span class="sr-only"><?= e(lt('Menü')) ?></span></button>
      <dialog id="nv-menu" class="ncss-nav-panel ncss-offcanvas ncss-offcanvas--start" aria-label="<?= e(lt('Menü')) ?>">
        <button type="button" class="ncss-dialog-close nv-nav__close" command="close" commandfor="nv-menu"><?= icon('x') ?><span class="sr-only"><?= e(lt('Menü schließen')) ?></span></button>
        <ul class="ncss-nav-list" role="list"><?= implode('', array_map($item, $menu)) ?></ul>
        <?php if ($langs): ?><?= header_actions_lang($langs, 'nv-nav__langs') ?><?php endif; ?>
        <?php if ($cta = fluid_header_cta()): // Handlungsaufruf: in der Leiste nur breit, im Menü wie bei fluid (mnav__cta) ?><a class="btn btn--primary nv-nav__cta" <?= fluid_link_attrs($cta['link']) ?>><?= e($cta['label']) ?></a><?php endif; ?>
        <?php if (($quick = fluid_quick_contact('nv-nav__quick')) !== ''): ?><?= $quick ?><?php endif; ?>
        <?= $prefs ? native_prefs_element('nv-nav__prefs') : '' ?>
      </dialog>
    </nav>
    <?php endif; ?>
    <div class="ncss-topbar-actions nv-tools">
      <?= $actions ?>
      <?php if ($langs): ?><?= header_actions_lang($langs, 'nv-langs') ?><?php endif; ?>
      <?= $prefs ? native_prefs_element($menu ? 'nv-prefs' : 'nv-prefs nv-prefs--always') : '' ?>
      <?php if (fluid_scheme_toggle()): ?><button type="button" class="scheme-btn" data-scheme-toggle aria-pressed="false" data-label-dark="<?= e(lt('Dunkle Darstellung')) ?>" data-label-light="<?= e(lt('Helle Darstellung')) ?>" aria-label="<?= e(lt('Dunkle Darstellung')) ?>"><?= icon('moon', ['class' => 'scheme-btn__moon']) ?><?= icon('sun', ['class' => 'scheme-btn__sun']) ?></button><?php endif; ?>
    </div>
  </div>
  <?= header_actions('below', ['wrap' => 'hdr__below']) ?>
</header>
