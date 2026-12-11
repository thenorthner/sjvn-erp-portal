<?php
/* The sign-in page's layout (wind-farm photo, short intro, glass card) for the account recovery pages.
   auth_shell_open() prints from <body> to the start of the card; auth_shell_close() closes it. */
if (!function_exists('auth_shell_open')) {
    function auth_shell_open(string $crumb, string $intro): void
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        echo '<body class="page-login">';
        include __DIR__ . '/../header.php';
        echo '<main id="main-content" tabindex="-1" class="auth">'
           . '<div class="auth__photo"><img src="assets/img/sjvn-wind-800.jpg" srcset="assets/img/sjvn-wind-800.jpg 800w, assets/img/sjvn-wind-1800.webp 1800w" sizes="100vw" width="1800" height="1197" alt="" data-source="sjvn.nic.in"></div>'
           . '<div class="auth__intro"><p class="auth__eyebrow">' . $h(t('login.intro.eyebrow', 'SJVN Limited')) . '</p>'
           . '<p class="auth__display">' . $h($intro) . '</p></div>'
           . '<section class="auth__panel" aria-labelledby="auth-h"><div class="auth__box">';
        $crumbs = [[t('login.crumb', 'Sign in'), 'login.php'], [$crumb]];
        $crumbsClass = 'crumbs--inline';
        include __DIR__ . '/breadcrumb.php';
    }

    function auth_shell_close(): void
    {
        echo '</div></section></main><script src="assets/login-ui.js" defer></script></body></html>';
    }
}
