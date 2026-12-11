<?php
/* Sign out is a POST with the session's CSRF token (logout.php refuses anything else), so another site cannot
   sign a user out with a link or a redirect. Every "Sign out" control on the portal and the DMS is printed here.
   The <form> uses display:contents (assets/sjvn.css .signout-form), so the button sits in the layout exactly
   where the old link did and keeps the same classes. */
require_once __DIR__ . '/session.php';

if (!function_exists('portal_signout_button')) {
    /**
     * @param string $class     classes for the <button> (e.g. "app-nav app-nav--end")
     * @param string $innerHtml trusted HTML for the button content (icon + label), already escaped by the caller
     * @param string $confirm   optional plain-text question asked before signing out
     */
    function portal_signout_button(string $class, string $innerHtml, string $confirm = ''): string
    {
        $token = htmlspecialchars(portal_csrf_token(), ENT_QUOTES, 'UTF-8');
        $onSubmit = '';
        if ($confirm !== '') {
            $onSubmit = ' data-confirm="' . htmlspecialchars($confirm, ENT_QUOTES, 'UTF-8') . '"';   // assets/portal-actions.js asks
        }
        return '<form class="signout-form" method="post" action="logout.php"' . $onSubmit . '>'
             . '<input type="hidden" name="_csrf" value="' . $token . '">'
             . '<button type="submit" data-signout class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">' . $innerHtml . '</button>'
             . '</form>';
    }
}
