<?php
/* "Add to my calendar": SJVN's holiday list as an iCalendar (.ics) file (RFC 5545) that Outlook, Google Calendar and
   phone calendars import. ?d=YYYY-MM-DD gives one holiday, ?year=YYYY one year's list, otherwise the current list. All-day events, marked free
   (TRANSP:TRANSPARENT) so they do not block meetings. Each holiday keeps the same UID, so importing again updates it
   instead of adding a copy. Public data: no session needed. */
require_once __DIR__ . '/partials/security_headers.php';
$one = is_string($_GET['d'] ?? null) ? $_GET['d'] : null;
$holidayYear = $one !== null ? (int) substr($one, 0, 4) : (is_string($_GET['year'] ?? null) ? (int) $_GET['year'] : null);
require __DIR__ . '/partials/holidays.php';

if ($one !== null && !isset($HOLIDAYS[$one])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    exit('No SJVN holiday on that date.');
}
$list = $one !== null ? [$one => $HOLIDAYS[$one]] : $HOLIDAYS;

$esc = static fn(string $s): string => str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $s);
/* lines longer than 75 octets are folded: CRLF + one space, never splitting a UTF-8 character */
$fold = static function (string $line): string {
    $out = ''; $cur = '';
    foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        if (strlen($cur) + strlen($ch) > ($out === '' ? 75 : 74)) { $out .= ($out === '' ? '' : "\r\n ") . $cur; $cur = ''; }
        $cur .= $ch;
    }
    return $out === '' ? $cur : $out . "\r\n " . $cur;
};
$stamp = gmdate('Ymd\THis\Z');
$lines = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//SJVN Limited//ERP Portal holiday calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
    'X-WR-CALNAME:' . $esc("SJVN holidays $HOLIDAY_YEAR"), 'X-WR-TIMEZONE:Asia/Kolkata',
];
foreach ($list as $date => $name) {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    array_push($lines,
        'BEGIN:VEVENT',
        'UID:sjvn-holiday-' . $d->format('Ymd') . '@erp.sjvn.nic.in',
        'DTSTAMP:' . $stamp,
        'DTSTART;VALUE=DATE:' . $d->format('Ymd'),
        'DTEND;VALUE=DATE:' . $d->modify('+1 day')->format('Ymd'),
        'SUMMARY:' . $esc($name . ' (SJVN holiday' . (($only = $holOnly($date)) ? ', ' . $only : '') . ')'),
        'DESCRIPTION:' . $esc("$name, a holiday on SJVN Limited's $HOLIDAY_YEAR list" . ($only ? ' for ' . ($only === 'Projects' ? 'projects' : 'the ' . $only) . ' only' : '') . ". Plan your leave in Employee Self Service (ESS)."),
        'CATEGORIES:Holiday',
        'TRANSP:TRANSPARENT',
        'CLASS:PUBLIC',
        'END:VEVENT');
}
$lines[] = 'END:VCALENDAR';
$body = implode("\r\n", array_map($fold, $lines)) . "\r\n";

$file = $one !== null ? 'sjvn-holiday-' . $one . '.ics' : 'sjvn-holidays-' . $HOLIDAY_YEAR . '.ics';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');
header('Content-Length: ' . strlen($body));
echo $body;
