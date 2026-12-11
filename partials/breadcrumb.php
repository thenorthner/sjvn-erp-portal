<?php
/* Breadcrumb for inner pages (GIGW 5.1.18: a Home link and a link to the parent section; gap report 2.5d).
   Set before including:
     $crumbs = [['User Manuals', 'pdf.php'], ['SAP Finance']];   // the trail after Home; the last item is this page
     $crumbsClass = 'crumbs--inline';                            // optional: inside a layout (sign-in, dashboards)
   Home is always first. The last item carries aria-current="page" and is not a link.
   Labels follow the header's: Home, About Us, User Manuals, Web Portals, Holiday Calendar, Contact Us. */
$crumbs      = $crumbs ?? [];
$crumbsClass = $crumbsClass ?? '';
/* Home and the nav's name follow the page language (मुखपृष्ठ, पथ-सूचक) on the translated pages only: on a page
   still in English its <main> is lang="en" (partials/i18n.php), so the trail stays in English with it */
$crumbI18n   = function_exists('t') && (!function_exists('i18n_is_translated') || i18n_is_translated());
$crumbHome   = $crumbI18n ? (string) t('nav.home', 'Home') : 'Home';
$crumbLabel  = $crumbI18n ? (string) t('crumbs.label', 'Breadcrumb') : 'Breadcrumb';
$crumbTrail  = array_merge([[$crumbHome, 'index.php']], $crumbs);
$crumbLast   = count($crumbTrail) - 1;
?>
<nav class="crumbs<?= $crumbsClass !== '' ? ' ' . htmlspecialchars($crumbsClass) : '' ?>" aria-label="<?= htmlspecialchars($crumbLabel, ENT_QUOTES, 'UTF-8') ?>">
  <?php if ($crumbsClass === ''): ?><div class="wrap"><?php endif; ?>
  <ol class="crumbs__list">
    <?php foreach ($crumbTrail as $i => $crumb):
      $label = (string) ($crumb[0] ?? '');
      $href  = $crumb[1] ?? '';
    ?>
    <li class="crumbs__item"><?php if ($i === $crumbLast): ?><span aria-current="page"><?= htmlspecialchars($label) ?></span><?php elseif ($href === ''): ?><span><?= htmlspecialchars($label) ?></span><?php else: ?><a class="crumbs__link" href="<?= htmlspecialchars($href) ?>"><?= htmlspecialchars($label) ?></a><?php endif; ?></li>
    <?php endforeach; ?>
  </ol>
  <?php if ($crumbsClass === ''): ?></div><?php endif; ?>
</nav>
