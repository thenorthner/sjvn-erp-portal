<?php
require_once __DIR__ . '/partials/session.php';
/* type: software
   deal: hero split (the holiday list as the hero's picture), close type, footer dark, buttons pill
   screens: hero 1 · year (12 months) 2 · closing 1
   moments: none */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('calendar.page_title', 'Holiday Calendar | SJVN ERP Portal | SJVN Limited');
$holidayYear  = is_string($_GET['year'] ?? null) ? (int) $_GET['year'] : null;   // another listed year, such as last year's
include 'partials/holidays.php';
$pageDesc     = 'The ' . count($HOLIDAYS) . ' holidays on SJVN Limited’s ' . $HOLIDAY_YEAR . ' list, from Republic Day to Christmas, as a table with dates and days, and a twelve-month calendar.';
$pageKeywords = 'SJVN holiday calendar, SJVN holidays ' . $HOLIDAY_YEAR . ', holiday list, gazetted holidays, SJVN Limited, leave planning, ESS';
$pageUpdated  = '2026-12-29';
$pageKey      = 'calendar';
include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

date_default_timezone_set('Asia/Kolkata');
$today    = new DateTimeImmutable('today');
$todayKey = $today->format('Y-m-d');
$next     = null;
foreach ($HOLIDAYS as $d => $name) { if ($d >= $todayKey) { $next = [$d, $name]; break; } }
$nextDays = $next ? (int)$today->diff(new DateTimeImmutable($next[0]))->format('%r%a') : null;
$inDays   = fn(int $n) => $n === 0 ? 'Today' : 'In ' . $n . ($n === 1 ? ' day' : ' days');
$words    = [1 => 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];
$count    = count($HOLIDAYS);
$countW   = $words[$count] ?? (string)$count;
$per      = array_count_values($HOLIDAY_SCOPE);   /* how many for all offices, the Corporate Office, projects */
$icsYear  = 'holidays_ics.php?year=' . $HOLIDAY_YEAR;

/* one month's card: weekday heads, the first weekday's offset, Sundays, holidays and today */
function cal_month(int $year, int $m, array $holidays, string $todayKey, array $scope = []): string {
    $first  = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $m));
    $offset = (int)$first->format('w');           /* 0 = Sunday */
    $len    = (int)$first->format('t');
    $mon    = $first->format('F');
    $id     = 'm-' . strtolower($mon);
    $mine   = [];
    foreach ($holidays as $d => $name) { if ((int)substr($d, 5, 2) === $m && (int)substr($d, 0, 4) === $year) { $mine[(int)substr($d, 8, 2)] = $name; } }
    $note = $mine ? implode(' · ', array_map(fn($day, $n) => fmt_date(sprintf('%04d-%02d-%02d', $year, $m, $day), 'd.m') . ' ' . htmlspecialchars($n), array_keys($mine), $mine)) : 'No holiday';

    $h  = '<div class="cal-month' . ($mine ? '' : ' is-empty') . '" role="group" aria-labelledby="' . $id . '">';
    $h .= '<h3 id="' . $id . '" data-edge-free>' . $mon . ' <span>' . $note . '</span></h3>';
    $h .= '<div class="cal-days">';
    foreach (['Sun' => 'Sunday', 'Mon' => 'Monday', 'Tue' => 'Tuesday', 'Wed' => 'Wednesday', 'Thu' => 'Thursday', 'Fri' => 'Friday', 'Sat' => 'Saturday'] as $short => $long) {
        $h .= '<abbr class="wd' . ($short === 'Sun' ? ' sun' : '') . '" title="' . $long . '" data-s="' . $short[0] . '">' . $short . '</abbr>';
    }
    for ($i = 0; $i < $offset; $i++) { $h .= '<span aria-hidden="true"></span>'; }
    for ($d = 1; $d <= $len; $d++) {
        $key  = sprintf('%04d-%02d-%02d', $year, $m, $d);
        $cls  = [];
        $attr = '';
        $sr   = '';
        if (($offset + $d - 1) % 7 === 0) { $cls[] = 'sun'; }
        if (isset($mine[$d])) {
            $cls[] = 'hol';
            $only = $scope[$key] ?? 'common';
            if ($only !== 'common') $cls[] = 'hol--' . $only;
            $attr .= ' title="' . htmlspecialchars($mine[$d] . ($only !== 'common' ? ', ' . HOLIDAY_SCOPES[$only] : '')) . '"';
            $sr   .= ', ' . htmlspecialchars($mine[$d]);
        }
        if ($key === $todayKey) { $cls[] = 'today'; $attr .= ' aria-current="date"'; $sr .= ', today'; }
        $h .= '<span' . ($cls ? ' class="' . implode(' ', $cls) . '"' : '') . $attr . '>' . $d . ($sr ? '<span class="sr-only">' . $sr . '</span>' : '') . '</span>';
    }
    $h .= '</div></div>';
    return $h;
}
?>
</head>
<body class="page-calendar">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['Holiday Calendar']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero hero--split" id="list" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text grid hero__grid">
      <div class="hero__text span-5">
        <h1 id="hero-h">Holidays at SJVN in <?= $HOLIDAY_YEAR ?></h1>
        <p class="hero__lead"><?php if ($per): ?>SJVN’s <?= $HOLIDAY_YEAR ?> list has <?= $count ?> holidays: <?= $per['common'] ?? 0 ?> for all offices, <?= $per['corporate'] ?? 0 ?> for the Corporate Office only and <?= $per['projects'] ?? 0 ?> for projects only.<?php else: ?>The <?= $countW ?> holidays on SJVN’s <?= $HOLIDAY_YEAR ?> list, from Republic Day in January to Christmas in December.<?php endif; ?> Plan your leave around them in Employee Self Service (ESS).<?php abbr_seen('ESS'); ?></p>
        <div class="hol-next">
          <?php if ($next): $nt = new DateTimeImmutable($next[0]); ?>
          <span class="t-label muted">Next holiday</span>
          <span class="hol-next__name"><?= htmlspecialchars($next[1]) ?></span>
          <span class="hol-next__when"><time datetime="<?= $next[0] ?>"><?= fmt_date($nt, 'l, d.m.Y') ?></time> · <b><?= $inDays($nextDays) ?></b></span>
          <?php if (isset($HOLIDAY_SCOPE[$next[0]])): ?><div><span class="hol-for hol-for--<?= $HOLIDAY_SCOPE[$next[0]] ?>"><?= HOLIDAY_SCOPES[$HOLIDAY_SCOPE[$next[0]]] ?></span></div><?php endif; ?>
          <a class="hol-next__add" href="holidays_ics.php?d=<?= $next[0] ?>" download><?= icon('calendar-plus') ?>Add <?= htmlspecialchars($next[1]) ?> to my calendar<span class="sr-only"> (.ics file)</span></a>
          <?php else: ?>
          <span class="t-label muted">Next holiday</span>
          <span class="hol-next__name">All <?= $HOLIDAY_YEAR ?> holidays have passed</span>
          <?php endif; ?>
        </div>
        <div class="btn-row">
          <a class="btn btn--primary" href="https://portal.sjvn.co.in:44300/irj/portal" target="_blank" rel="noopener">Apply for leave in ESS<span class="sr-only"> (opens in a new window)</span><svg class="m-arrow" viewBox="0 0 12 12" aria-hidden="true"><path class="m-arrow__stem" d="M1 6h8"/><path class="m-arrow__head" d="M4.5 2.5 8 6l-3.5 3.5"/></svg></a>
          <a class="btn btn--secondary" href="<?= $icsYear ?>" download><?= icon('calendar-plus') ?>Add all to my calendar<span class="sr-only"> (.ics file for Outlook, Google Calendar or your phone)</span></a>
        </div>
        <div class="photo hol-photo">
          <img src="assets/img/sjvn-thermal-800.jpg" srcset="assets/img/sjvn-thermal-800.jpg 800w, assets/img/sjvn-thermal.webp 1200w" sizes="(max-width: 1023px) 100vw, 520px" width="1200" height="800" alt="A thermal power station lit up at dusk" data-source="sjvn.nic.in" data-subject="SJVN thermal power">
        </div>
      </div>
      <div class="hol-side span-6 start-7">
        <p class="hol-side__head t-label"><span>All <?= $count ?> holidays</span><span>Today, <time datetime="<?= $todayKey ?>"><?= fmt_date($today) ?></time></span></p>
        <table class="hol-table">
          <caption>SJVN holidays in <?= $HOLIDAY_YEAR ?></caption>
          <thead>
            <tr><th scope="col">Date</th><th scope="col">Day</th><th scope="col">Holiday</th><th scope="col"><span class="sr-only">Add to calendar</span></th></tr>
          </thead>
          <tbody>
          <?php foreach ($HOLIDAYS as $d => $name):
            $t      = new DateTimeImmutable($d);
            $past   = $d < $todayKey;
            $isNext = $next && $next[0] === $d;
          ?>
            <tr<?= $past ? ' class="is-past"' : ($isNext ? ' class="is-next"' : '') ?>>
              <td class="hol-table__date"><time datetime="<?= $d ?>"><?= fmt_date($t) ?></time></td>
              <td class="hol-table__day"><?= $t->format('l') ?></td>
              <td class="hol-table__name"><?= htmlspecialchars($name) ?><?php if ($past): ?><span class="sr-only">, passed</span><?php endif; ?><?php if ($isNext): ?> <b class="hol-table__soon"><?= $inDays($nextDays) ?></b><?php endif; ?><?php if ($per): ?><div class="hol-table__for"><span class="hol-for hol-for--<?= $HOLIDAY_SCOPE[$d] ?>"><?= HOLIDAY_SCOPES[$HOLIDAY_SCOPE[$d]] ?></span></div><?php endif; ?></td>
              <td class="hol-table__add"><?php if (!$past): ?><a href="holidays_ics.php?d=<?= $d ?>" download title="Add <?= htmlspecialchars($name) ?> to my calendar"><?= icon('calendar-plus') ?><span class="sr-only">Add <?= htmlspecialchars($name) ?> to my calendar (.ics file)</span></a><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <p class="hol-years"><?php foreach (array_reverse(array_keys($HOLIDAYS_BY_YEAR)) as $y): if ($y === $HOLIDAY_YEAR) continue; ?><a class="link" href="calender.php?year=<?= $y ?>">Holidays in <?= $y ?></a> <?php endforeach; ?></p>
      </div>
    </div></div>
  </section>

  <section class="section g2 g2m" id="year" aria-labelledby="year-h">
    <div class="wrap">
      <div class="group">
        <div class="section-head section-head--split">
          <div><h2 id="year-h">The <?= $HOLIDAY_YEAR ?> calendar, month by month</h2><p class="cal-aid">A visual aid: every holiday and its date is in the table above. <a class="link" href="<?= $icsYear ?>" download>Download the year as a calendar file (.ics)</a> to add it to Outlook, Google Calendar or your phone.</p></div>
          <ul class="cal-legend" aria-hidden="true" data-edge-free>
            <?php if ($per): ?>
            <li><i class="k-hol" aria-hidden="true">26</i>All offices</li>
            <li><i class="k-hol k-hol--corporate" aria-hidden="true">26</i>Corporate Office</li>
            <li><i class="k-hol k-hol--projects" aria-hidden="true">15</i>Projects</li>
            <?php else: ?>
            <li><i class="k-hol" aria-hidden="true">26</i>Holiday</li>
            <?php endif; ?>
            <li><i class="k-sun" aria-hidden="true">4</i>Sunday</li>
            <?php if ((int)$today->format('Y') === $HOLIDAY_YEAR): ?><li><i class="k-today" aria-hidden="true"><?= $today->format('j') ?></i>Today</li><?php endif; ?>
          </ul>
        </div>
        <div class="cal-grid cal-grid--half" aria-hidden="true">
          <?php for ($m = 1; $m <= 6; $m++) { echo cal_month($HOLIDAY_YEAR, $m, $HOLIDAYS, $todayKey, $HOLIDAY_SCOPE); } ?>
        </div>
      </div>
      <div class="group">
        <div class="cal-grid cal-grid--half" aria-hidden="true">
          <?php for ($m = 7; $m <= 12; $m++) { echo cal_month($HOLIDAY_YEAR, $m, $HOLIDAYS, $todayKey, $HOLIDAY_SCOPE); } ?>
        </div>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>
