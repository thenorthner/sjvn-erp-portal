<?php
/* Date formatting for every page (DBIM A.5.6(viii): day before month; checklist 6.2, gap report 6.2a).
   One separator everywhere: DD.MM.YYYY, as in the DBIM figures ("14.07.2018").
     fmt_date('2026-12-25')                -> 25.12.2026
     fmt_date($dateTimeObject)             -> 25.12.2026
     fmt_date('2026-12-25', 'l, d.m.Y')    -> Friday, 25.12.2026   (any date() format, still day first)
   An empty or unreadable value gives ''. */
if (!function_exists('fmt_date')) {
    function fmt_date($date, string $format = 'd.m.Y'): string {
        if ($date instanceof DateTimeInterface) {
            return $date->format($format);
        }
        if ($date === null || $date === '' || $date === false) {
            return '';
        }
        if (is_int($date)) {
            return date($format, $date);
        }
        try {
            return (new DateTimeImmutable((string) $date))->format($format);
        } catch (Exception $e) {
            return '';
        }
    }
}

/* Abbreviations expanded at first use on each page (DBIM 7.1.3.3(iii); gap report 6.1b).
   with_abbr('Assets, EMD, ledger, TDS') escapes the text and wraps the FIRST use on this page of each known
   abbreviation in <abbr title="...">; later uses stay plain. abbr_seen('ERP', 'ESS') marks abbreviations the
   page has already spelled out in its own words ("Enterprise Resource Planning (ERP)"). Only expansions that
   are certain are listed; an abbreviation that is not listed is left as it is. */
if (!function_exists('with_abbr')) {
    function abbr_list(): array {
        return [
            'ERP'   => 'Enterprise Resource Planning',
            'SAP'   => 'Systems, Applications and Products in Data Processing',
            'ESS'   => 'Employee Self Service',
            'TDS'   => 'Tax Deducted at Source',
            'EMD'   => 'Earnest Money Deposit',
            'BI'    => 'Business Intelligence',
            'SAC'   => 'SAP Analytics Cloud',
            'R&R'   => 'Resettlement and Rehabilitation',
            'PMS'   => 'Performance Management System',
            'FLM'   => 'File Lifecycle Management',
            '2FA'   => 'Two-Factor Authentication',
            'CPSE'  => 'Central Public Sector Enterprise',
            'HR'    => 'Human Resource',
            'CAPEX' => 'Capital Expenditure',
            'CWIP'  => 'Capital Work in Progress',
            'MSME'  => 'Micro, Small and Medium Enterprises',
            'HCM'   => 'Human Capital Management',
            'IT'    => 'Information Technology',
            'PDF'   => 'Portable Document Format',
            'QR'    => 'Quick Response',
            'PM'    => 'Plant Maintenance',
        ];
    }
    function &abbr_used(): array { static $used = []; return $used; }
    function abbr_seen(string ...$keys): void { $u = &abbr_used(); foreach ($keys as $k) { $u[$k] = true; } }
    function with_abbr(string $plain): string {
        $html = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
        static $re = null, $byEsc = [];
        if ($re === null) {
            $alts = [];
            foreach (abbr_list() as $k => $title) {
                $esc = htmlspecialchars($k, ENT_QUOTES, 'UTF-8');
                $byEsc[$esc] = $k;
                $alts[] = preg_quote($esc, '/');
            }
            usort($alts, fn($a, $b) => strlen($b) <=> strlen($a));
            $re = '/(?<![\w&;\/-])(' . implode('|', $alts) . ')(?![\w\/-])/u';
        }
        return preg_replace_callback($re, function ($m) use ($byEsc) {
            $key = $byEsc[$m[1]] ?? null;
            $u = &abbr_used();
            if ($key === null || !empty($u[$key])) { return $m[1]; }
            $u[$key] = true;
            return '<abbr title="' . htmlspecialchars(abbr_list()[$key], ENT_QUOTES, 'UTF-8') . '">' . $m[1] . '</abbr>';
        }, $html);
    }
}
