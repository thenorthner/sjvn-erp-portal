<?php
/* Portal settings for e-mail and links, and the one place the portal sends mail.
   PORTAL_BASE_URL (environment) is the portal's public address, e.g. https://erp.sjvn.nic.in. Links in mail are
   built only from it, never from the request's Host header (a forged Host would send reset links to another site).
   PORTAL_MAIL_FROM (environment) is the sender address.
   On the local php -S dev server mail is not sent: each message is written to ../sjvn_dev_mail/ (outside the web root). */
if (!function_exists('portal_base_url')) {
    function portal_base_url(): string
    {
        $env = trim((string) getenv('PORTAL_BASE_URL'));
        if ($env !== '') return rtrim($env, '/');
        if (PHP_SAPI === 'cli-server') return 'http://localhost:' . (int) ($_SERVER['SERVER_PORT'] ?? 80);
        return '';   // not set: links cannot be made (the caller logs it)
    }

    function portal_send_mail(string $to, string $subject, string $body): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to . $subject)) return false;
        $from = trim((string) getenv('PORTAL_MAIL_FROM')) ?: 'erp-noreply@sjvn.nic.in';
        if (PHP_SAPI === 'cli-server') {
            $dir = dirname(__DIR__, 2) . '/sjvn_dev_mail';
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $file = $dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.txt';
            return @file_put_contents($file, "From: $from\nTo: $to\nSubject: $subject\n\n$body") !== false;
        }
        $headers = "From: SJVN ERP Portal <$from>\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Auto-Response-Suppress: All";
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
        if (!$ok) error_log('[mail] could not send "' . $subject . '"');
        return $ok;
    }

    /** Rules for a password a person chooses. Returns an error message, or null when it is acceptable. */
    function portal_password_problem(string $pw, string $email = ''): ?string
    {
        if (strlen($pw) < 10) return 'Use at least 10 characters.';
        if (strlen($pw) > 72) return 'Use at most 72 characters.';
        $low = strtolower($pw);
        $local = strtolower(strtok($email, '@') ?: '');
        if ($local !== '' && strlen($local) >= 3 && str_contains($low, $local)) return 'Do not use your email name in the password.';
        foreach (['password', 'sjvn', '12345', 'qwerty', 'admin', 'welcome', 'india'] as $w) {
            if (str_contains($low, $w)) return 'The password is too easy to guess. Avoid common words and number runs.';
        }
        if (count(array_unique(str_split($pw))) < 5) return 'Use a mix of different characters.';
        return null;
    }
}
