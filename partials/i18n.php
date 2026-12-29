<?php
/* Bilingual support, English and Hindi (DBIM v3 7.5; GIGW 3.0 5.4.10, 5.4.6, 5.2.38, 5.2.39; checklist 2.4, 5a, 6.1).
   Loaded by partials/head.php (guarded include). A page may also require_once it earlier, before setting
   $pageTitle, so that its title and description can be translated.

   - $lang (global): 'en' or 'hi'. Taken from ?lang= when present (and then remembered), else from the cookie
     sjvn_lang, else 'en'. The cookie is essential (it only stores the language choice, DBIM 7.6.3.1): 180 days,
     path /, SameSite=Lax, HttpOnly, Secure under HTTPS.
   - t($key, $fallback): the text for $key in the current language from lang/<code>.php, else from lang/en.php,
     else $fallback. Returns plain text: escape it at output.
   - lang_url($code): the current page with lang=<code> in its query string and every other parameter kept
     (?m=, ?q=, ?doc= in the manuals library), so switching language keeps the user on the same page.
   - t_en($html): wraps already-safe HTML in <span lang="en"> when the page is in Hindi (English names, hosts,
     email addresses and manual titles inside Hindi text, GIGW 5.2.39).
   - Pages that are not yet translated (i18n_is_translated() false) keep their English content when Hindi is
     chosen: <main> is marked lang="en" and a visible Hindi notice "इस पृष्ठ का हिंदी अनुवाद प्रगति पर है।" is put
     at its top (GIGW 5.4.6, translation pending), by an output filter that touches only the <main> tag. */

if (!function_exists('t')) {

    /** The pages whose content has a Hindi version. Every other page shows the translation-pending notice. */
    function i18n_translated_pages(): array
    {
        return array_merge(['index.php', 'login.php', 'help.php', 'sitemap.php', 'website-policies.php', 'feedback.php'], i18n_filtered_pages());
    }

    /** Pages whose Hindi comes from the output filter in partials/i18n_html.php and lang/hi_pages.php. */
    function i18n_filtered_pages(): array
    {
        return ['about.php', 'portal.php', 'calender.php', 'contact.php', 'notices.php', 'search.php', 'pdf.php', 'related-links.php',
                'archives.php', '404.php', 'cookie-settings.php', 'forgot_password.php', 'reset_password.php', 'user_dashboard.php',
                'profile.php', 'security.php', 'directory.php', 'dms.php', 'dms_admin.php', 'dms_audit.php', 'admin_dashboard.php',
                'notices_admin.php', 'users_import.php', 'manuals_feedback.php', 'feedback_admin.php', 'dms_review_record.php'];
    }

    function i18n_detect(): string
    {
        $allowed = ['en', 'hi'];
        $asked = $_GET['lang'] ?? null;
        if (is_string($asked) && in_array($asked, $allowed, true)) {
            if (!headers_sent() && (($_COOKIE['sjvn_lang'] ?? '') !== $asked)) {
                setcookie('sjvn_lang', $asked, [
                    'expires'  => time() + 180 * 24 * 60 * 60,
                    'path'     => '/',
                    'samesite' => 'Lax',
                    'httponly' => true,
                    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                ]);
            }
            return $asked;
        }
        $saved = $_COOKIE['sjvn_lang'] ?? null;
        if (is_string($saved) && in_array($saved, $allowed, true)) {
            return $saved;
        }
        return 'en';
    }

    /** The current language code ('en' or 'hi'). */
    function i18n_lang(): string
    {
        return (($GLOBALS['lang'] ?? 'en') === 'hi') ? 'hi' : 'en';
    }

    function i18n_table(string $code): array
    {
        static $tables = [];
        if (!isset($tables[$code])) {
            $file = dirname(__DIR__) . '/lang/' . $code . '.php';
            $data = is_file($file) ? include $file : [];
            $tables[$code] = is_array($data) ? $data : [];
        }
        return $tables[$code];
    }

    function t(string $key, string $fallback = ''): string
    {
        $code = i18n_lang();
        $own = i18n_table($code);
        if (isset($own[$key]) && is_string($own[$key])) {
            return $own[$key];
        }
        if ($code !== 'en') {
            $en = i18n_table('en');
            if ($fallback === '' && isset($en[$key]) && is_string($en[$key])) {
                return $en[$key];
            }
        }
        if ($fallback !== '') {
            return $fallback;
        }
        $en = i18n_table('en');
        return (isset($en[$key]) && is_string($en[$key])) ? $en[$key] : $key;
    }

    function lang_url(string $code): string
    {
        $code = ($code === 'hi') ? 'hi' : 'en';
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === '' || substr($script, -4) !== '.php') {
            $script = 'index.php';
        }
        $q = is_array($_GET) ? $_GET : [];
        $q['lang'] = $code;
        return $script . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    function t_en(string $html): string
    {
        return i18n_lang() === 'hi' ? '<span lang="en">' . $html . '</span>' : $html;
    }

    function i18n_is_translated(): bool
    {
        return in_array(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), i18n_translated_pages(), true);
    }

    /** The visible "translation in progress" notice for a page without a Hindi version. */
    function i18n_pending_notice(): string
    {
        return '<p class="i18n-pending" lang="hi" role="note" style="margin:0;padding:.75rem 1rem;'
             . 'background:#D2DFFF;color:#150202;border-left:4px solid #162F6A;font-weight:600;'
             . 'font-family:\'Noto Sans Devanagari\',\'Noto Sans\',system-ui,sans-serif;line-height:1.5">'
             . htmlspecialchars(t('i18n.pending', 'इस पृष्ठ का हिंदी अनुवाद प्रगति पर है।'), ENT_QUOTES, 'UTF-8')
             . ' <span lang="en" style="font-weight:400">(' . htmlspecialchars(t('i18n.pending_en', 'The content of this page is shown in English.'), ENT_QUOTES, 'UTF-8') . ')</span></p>';
    }

    /** Output filter for untranslated pages in Hindi: lang="en" on <main>, and the notice at the top of it.
        In the app layouts (main.app: dashboards and documents; main.auth) the notice goes just before <main>,
        so the two-column grid of those pages is not disturbed. */
    function i18n_mark_main(string $html): string
    {
        return (string) preg_replace_callback('/<main\b([^>]*)>/i', static function (array $m): string {
            $attrs = $m[1];
            if (!preg_match('/\slang\s*=/i', $attrs)) {
                $attrs .= ' lang="en"';
            }
            $notice = i18n_pending_notice();
            $isGrid = (bool) preg_match('/\sclass\s*=\s*"[^"]*\b(app|auth)\b/i', $attrs);
            $wrapped = '<div class="wrap" style="padding-block:.75rem">' . $notice . '</div>';
            return $isGrid ? $wrapped . '<main' . $attrs . '>' : '<main' . $attrs . '>' . $wrapped;
        }, $html, 1);
    }

    $GLOBALS['lang'] = i18n_detect();
    $lang = $GLOBALS['lang'];
    if (!headers_sent()) {
        header('Content-Language: ' . $lang);
    }
    if ($lang === 'hi' && !i18n_is_translated() && PHP_SAPI !== 'cli') {
        ob_start('i18n_mark_main');
    } elseif ($lang === 'hi' && PHP_SAPI !== 'cli'
              && in_array(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), i18n_filtered_pages(), true)) {
        require_once __DIR__ . '/i18n_html.php';
        ob_start('i18n_html_filter');
    }
}
