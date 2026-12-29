<?php
/* SJVN's holiday lists by year, shared by the home page, calender.php, the user dashboard, search and holidays_ics.php.
   Each day: [name, for whom]. For whom is as on SJVN's printed calendar: 'common' (all offices), 'corporate' (Corporate
   Office only), 'projects' (projects only); null where the list does not say (2026).
   A new year: add its block here when SJVN issues the list, and any new name to lang/en.php, lang/hi.php ('holiday.…')
   and the 'terms' of lang/hi_pages.php.
   The pages show the year of the next holiday, so once this year's last one has passed they move on to the next list.
   A page may set $holidayYear before including this file to show another listed year. */
$HOLIDAYS_BY_YEAR = [
    2026 => [
        '2026-01-26' => ['Republic Day', null],
        '2026-03-04' => ['Holi', null],
        '2026-05-01' => ['Buddha Purnima', null],
        '2026-05-27' => ['Bakrid', null],
        '2026-08-15' => ['Independence Day', null],
        '2026-10-02' => ['Gandhi Jayanti', null],
        '2026-10-20' => ['Dussehra', null],
        '2026-11-24' => ['Guru Nanak Jayanti', null],
        '2026-12-25' => ['Christmas', null],
    ],
    2027 => [   // SJVN's 2027 calendar; 15 August is a Sunday and not on it
        '2027-01-26' => ['Republic Day', 'common'],
        '2027-03-23' => ['Holi', 'common'],
        '2027-03-26' => ['Good Friday', 'corporate'],
        '2027-04-15' => ['Ram Navmi', 'projects'],
        '2027-04-19' => ['Mahavir Jayanti', 'corporate'],
        '2027-05-17' => ['Bakrid', 'common'],
        '2027-05-20' => ['Buddha Purnima', 'common'],
        '2027-08-25' => ['Janmashtami', 'corporate'],
        '2027-10-02' => ['Gandhi Jayanti', 'projects'],
        '2027-10-29' => ['Diwali', 'common'],
        '2027-12-25' => ['Christmas', 'projects'],
    ],
];
const HOLIDAY_SCOPES = ['common' => 'All offices', 'corporate' => 'Corporate Office', 'projects' => 'Projects'];

$HOLIDAY_YEAR = array_key_last($HOLIDAYS_BY_YEAR);
$holToday = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
foreach ($HOLIDAYS_BY_YEAR as $y => $list) {
    if (array_key_last($list) >= $holToday) { $HOLIDAY_YEAR = $y; break; }
}
if (isset($holidayYear) && isset($HOLIDAYS_BY_YEAR[$holidayYear])) $HOLIDAY_YEAR = $holidayYear;

$HOLIDAYS      = array_map(static fn(array $x): string => $x[0], $HOLIDAYS_BY_YEAR[$HOLIDAY_YEAR]);    // date => name
$HOLIDAY_SCOPE = array_filter(array_map(static fn(array $x): ?string => $x[1], $HOLIDAYS_BY_YEAR[$HOLIDAY_YEAR]));   // date => common | corporate | projects
/** For whom that day is a holiday when it is not for everyone: "Corporate Office", "Projects" or ''. */
$holOnly = static fn(string $date): string => ($HOLIDAY_SCOPE[$date] ?? 'common') === 'common' ? '' : HOLIDAY_SCOPES[$HOLIDAY_SCOPE[$date]];
