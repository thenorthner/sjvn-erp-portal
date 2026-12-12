<?php
require_once __DIR__ . '/security_headers.php';
/* Shared <head> for every page (DBIM v3 + GIGW 3.0).
   Set before including: $pageTitle, $pageDesc; optional $pageKey (nav highlight), $moments (array of dealt moment ids),
   $pageKeywords (meta keywords), $headExtra (raw HTML printed at the end of <head>, e.g. <meta name="csrf-token">),
   $lang (the page language, 'en' by default; partials/i18n.php may set it).
   Tokens, type and components: assets/dbim.css (DBIM Blue group, Noto Sans, the DBIM type scale). */
require_once __DIR__ . '/session.php';
if (is_file(__DIR__ . '/i18n.php')) { require_once __DIR__ . '/i18n.php'; }
$pageTitle    = $pageTitle ?? 'SJVN ERP: the ERP desk for SJVN employees';
$pageDesc     = $pageDesc  ?? 'User manuals, web portals and the holiday calendar for SAP ERP at SJVN Limited.';
$pageKeywords = $pageKeywords ?? 'SJVN Limited, SJVN ERP, SAP user manuals, employee self service, ESS, gate pass, holiday calendar, Ministry of Power';
$moments      = $moments   ?? [];
$headExtra    = $headExtra ?? '';
$docTitle     = (stripos($pageTitle, 'SJVN') === false) ? $pageTitle . ' | SJVN Limited' : $pageTitle;
?>
<!doctype html>
<html lang="<?= htmlspecialchars($lang ?? 'en') ?>" data-type="software" data-radius="sharp" data-buttons="solid" data-motion>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= htmlspecialchars($docTitle) ?></title>
<script nonce="<?= portal_csp_nonce() ?>">
/* saved accessibility preferences (the header's Accessibility Controls write localStorage "sjvn-a11y"), applied before first paint */
(function () {
  try {
    var raw = localStorage.getItem('sjvn-a11y'); if (!raw) return;
    var p = JSON.parse(raw); if (!p || typeof p !== 'object') return;
    if (p.exp && Date.now() > p.exp) { localStorage.removeItem('sjvn-a11y'); return; }
    var s = (p.prefs && typeof p.prefs === 'object') ? p.prefs : p, d = document.documentElement;
    var map = { dark: 'a11y-dark', invert: 'a11y-invert', sat: 'a11y-sat', links: 'a11y-links', noimg: 'a11y-noimg', cursor: 'a11y-cursor' };
    for (var k in map) { if (s[k]) d.classList.add(map[k]); }
    var f = parseInt(s.font, 10);
    if (f && f !== 100) { d.style.fontSize = Math.min(200, Math.max(100, f)) + '%'; }
  } catch (e) {}
})();
</script>
<meta name="description" content="<?= htmlspecialchars($pageDesc) ?>">
<meta name="keywords" content="<?= htmlspecialchars($pageKeywords) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="SJVN Limited">
<meta property="og:title" content="<?= htmlspecialchars($docTitle) ?>">
<meta property="og:description" content="<?= htmlspecialchars($pageDesc) ?>">
<meta name="twitter:card" content="summary">
<link rel="icon" href="picture/logo.png" type="image/png">
<meta name="theme-color" content="#162F6A">
<!-- <link rel="canonical" href="https://[the portal's own domain]/"> -->
<meta name="site-kind" content="software">
<meta name="page-type" content="software">
<link rel="preload" href="assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="assets/fonts/instrument-serif-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/fonts/fonts.css">
<link rel="stylesheet" href="assets/system.css">
<link rel="stylesheet" href="assets/ui/cards.css">
<link rel="stylesheet" href="assets/motion/motion.css">
<link rel="stylesheet" href="assets/backgrounds/backgrounds.css">
<link rel="stylesheet" href="assets/layout/layout.css">
<link rel="stylesheet" href="assets/icons/icon.css">
<link rel="stylesheet" href="assets/sjvn.css">
<link rel="stylesheet" href="assets/dbim.css">
<link rel="stylesheet" href="assets/gov-header.css">
<link rel="stylesheet" href="assets/gov-footer.css">
<link rel="stylesheet" href="assets/a11y.css">
<link rel="stylesheet" href="assets/pages.css">
<link rel="stylesheet" href="assets/portal-theme.css"><!-- calm portal theme (DMS look); remove this line for the plain DBIM look -->
<script src="assets/portal-actions.js"></script>
<script src="assets/portal-motion.js" defer></script>
<?php if (($lang ?? 'en') === 'hi'): ?><script src="assets/i18n/hi-live.js"></script><script src="assets/i18n-live.js"></script><?php endif; ?>
<link rel="stylesheet" href="assets/print.css" media="print">
<script nonce="<?= portal_csp_nonce() ?>">document.documentElement.classList.add('m-enter');setTimeout(()=>document.documentElement.classList.add('m-enter-done'),700)</script>
<script src="assets/backgrounds/backgrounds.js"></script>
<?php if ($moments): ?>
<script nonce="<?= portal_csp_nonce() ?>">document.documentElement.classList.add('mo-js');setTimeout(()=>document.documentElement.classList.add('mo-safe'),2500)</script>
<link rel="modulepreload" href="assets/moments/moments.js">
<link rel="modulepreload" href="assets/moments/lib.js">
<?php foreach ($moments as $m): ?>
<link rel="modulepreload" href="assets/moments/<?= $m ?>/moment.js">
<?php endforeach; endif; ?>
<?php if ($headExtra !== ''): ?>
<?= $headExtra ?>

<?php endif; ?>
