<?php require_once __DIR__ . '/partials/session.php';
/* type: software
   deal: hero (the library itself: h1, live search over every manual, the module grid), close type, footer dark,
         buttons pill, palette white-link-blue, type instrument, ground sky
   moments: none dealt for this page
   screens: library 1 (grows while a long module list or search result is open) · help 1 · closing 1 */
require_once __DIR__ . '/partials/i18n.php';   /* t() for the title: Hindi in lang/hi.php, as the page is lang="hi" then */
$pageTitle    = t('manuals.page_title', 'User Manuals | SJVN ERP Portal | SJVN Limited');
$pageDesc     = 'Search every SAP user manual written for SJVN Limited staff, from asset creation to leave encashment, and open it in the browser.';
$pageKeywords = 'SAP user manuals, SJVN ERP, SAP Finance, human resource, plant maintenance, material management, ESS, PDF manuals, SJVN Limited';
$pageUpdated  = '2026-12-10';
$pageKey      = 'manuals';

/* the file behind each manual (keys and paths as the library has always used them) */
$pdfs = [
    /* MAIN */
    'exemployees' => 'pdf/RETIREE MANUAL',
    'ess' => 'https://portal.sjvn.co.in:44300/irj/portal',
    'finance_manual' => 'pdfs/finance_manual.pdf',
    'tcode' => 'pdf/List of Tcodes (Finance) (2)',
    'township' => 'pdf/ISU Township',
    'flcm' => 'pdf/FLCM',
    'sd' => 'pdf/USER MANUAL VERSION 4',
    'legal' => 'pdf/TCS Tech Proposal_Odisha GRIDCO MBC (2)',
    'mdcc' => 'pdf/TCS Tech Proposal_Odisha GRIDCO MBC (2)',
    'primavera' => 'pdf/FS_TS template',
    'csi' => 'pdf/customer satisfaction index',

    /* HR */
    'loan' => 'pdfs/loan.pdf',
    'balance' => 'pdfs/balance.pdf',
    'lease' => 'pdfs/lease.pdf',

    /* FINANCE SUB MANUALS */
    'f1' => 'pdf/Asset create',
    'f2' => 'pdf/Asset delete',
    'f3' => 'pdf/Asset Master',
    'f4' => 'pdf/Asset Retirement',
    'f5' => 'pdf/Asset Scrapping',
    'f6' => 'pdf/Asset under Construction',
    'f7' => 'pdf/Bank Guarantee With Approval Strategy',
    'f9' => 'pdf/Cost Center Master Data',
    'f10' => 'pdf/Customer invoice parking and posting',
    'f11' => 'pdf/CWIP To Fixed Asset Transfer',
    'f12' => 'pdf/EMD Release Process',
    'f13' => 'pdf/EMD Without Approval Strategy',
    'f14' => 'pdf/FTD Manual - CC 2200',
    'f15' => 'pdf/General Ledger Master data',
    'f16' => 'pdf/JV Entry',
    'f17' => 'pdf/Initial Security Receipt.pdf',
    'f18' => 'pdf/Lease Accounting(V1)',
    'f19' => 'pdf/Manual TDS',
    'f20' => 'pdf/Nepal TDS',
    'f21' => 'pdf/Termination & Asset Deactivation Process of RE-FX Module',
    'f22' => 'pdf/Vendor Invoice Processing',

    /* HR SUB MANUALS */
    'h1' => 'pdf/Advance_Loan_Utilization_UM',
    'h2' => 'pdf/Amneities to Sr.Executives SAPDC',
    'h3' => 'pdf/BSC',
    'h4' => 'pdf/UM_child_hi_edu',
    'h5' => 'pdf/Communication Expense',
    'h6' => 'pdf/Conveyance Reimbursement',
    'h7' => 'pdf/manualTelephone',
    'h8' => 'pdf/Disciplinary Action application',
    'h9' => 'pdf/FTA PMS_Executive',
    'h10' => 'pdf/FTA PMSNonExecutive',
    'h11' => 'pdf/UM_Lease_process_06_2021',
    'h12' => 'pdf/Medical Slip',
    'h13' => 'pdf/NOC',
    'h14' => 'pdf/Personal Information',
    'h15' => 'pdf/REPORTS in HCM',
    'h16' => 'pdf/SJVN Bulk Transfer',
    'h17' => 'pdf/Manpower_Report_Manual',
    'h18' => 'pdf/manual_Briefcase_Mobile_Reimbursement',
    'h19' => 'pdf/manual_conveyance',
    'h20' => 'pdf/SJVN Blueprint HCM - Appraisal v2',
    'h21' => 'pdf/manual_laptop',
    'h22' => 'pdf/Manual_Lease_process',
    'h23' => 'pdf/SJVN ESS Leave User Manual',
    'h24' => 'pdf/manual_LeaveEncashment',
    'h25' => 'pdf/manual_medical_related',
    'h26' => 'pdf/manualMedical_Bill_Claim',
    'h27' => 'pdf/Official_Duty_manual',

    /* MM */
    'm1' => 'pdf/MM',
    'm2' => 'pdf/TCS Tech Proposal_Odisha GRIDCO MBC',
    'm3' => 'pdf/store related process in capex projects',

    /* OPM */
    'o1' => 'pdf/annual planned maintenance',
    'o2' => 'pdf/breakdown maintenance',
    'o3' => 'pdf/condition based maintenance',
    'o4' => 'pdf/general maintenance',
    'o5' => 'pdf/operations',
    'o6' => 'pdf/preventive maintenance',
    'o7' => 'pdf/Bank Guarantee with Approval Strategy',
    'o8' => 'pdf/Cost Center Master Data',
    'o9' => 'pdf/Customer invoice parking and posting',
    'o10' => 'pdf/CWIP To Fixed Asset Transfer',
    'o11' => 'pdf/EMD Release Process',
    'o12' => 'pdf/EMD Without Approval Strategy',
    'o13' => 'pdf/FTD Manual - CC 2200',
    'o14' => 'pdf/General Ledger Master data',
    'o15' => 'pdf/JV Entry',
    'o16' => '',
    'o17' => 'pdf/Lease Accounting(V1)',
    'o18' => 'pdf/Manual TDS',
    'o19' => 'pdf/Nepal TDS',
    'o20' => 'pdf/Termination & Asset Deactivation Process of RE-FX Module',
    'o21' => 'pdf/Vendor Invoice Processing',

    /* REHAB */
    'r1' => 'pdf/R&R Data Entry',
    'r2' => 'pdf/TCS Tech Proposal_Odisha GRIDCO MBC',

    /* PROJECT */
    'p1' => 'pdf/UserManual_PS',
    'p2' => 'pdf/SJVNUserManual_HindranceRegister',

    /* CLIP */
    'c1' => 'pdf/ContractorRegistration',
    'c2' => 'pdf/ProjectSite',
    'c3' => 'pdf/Wage',

    /* COMMERCIAL BILLING */
    'b1' => 'pdf/hydro power',
    'b2' => 'pdf/solar power billing',
    'b3' => 'pdf/BBP Version 4 (2)',
    'b4' => 'pdf/BBP Version 4 (3)',
    'b5' => 'pdf/BBP Version 4 (4)',

    /* SRM */
    's1' => 'pdf/bidder manual',
    's2' => 'pdf/purchasermanual',

    /* VITS */
    'v1' => 'pdf/VITMS Version 1.0',
    'v2' => 'pdf/VITMS Version 2.0',

    /* EDMS */
    'e1' => 'pdf/Admin_sub_adminmanua',
    'e2' => 'pdf/Consultantmanual',
    'e3' => 'pdf/Usermanual_officia',
    'e4' => 'pdf/usermanual_vendor',
    'e5' => 'pdf/projsampleCSVfile.csv',
];

/* which mapped files are really on this server: an empty path or a missing file is listed, not opened */
$fileOk = [];
foreach ($pdfs as $k => $p) {
    if ($p === '') { $fileOk[$k] = false; continue; }
    if (preg_match('#^https?://#i', $p)) { $fileOk[$k] = true; continue; }
    $fileOk[$k] = is_file(__DIR__ . '/' . $p);
}
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

/* ===== the library's modules and lists =====
   Moved word for word from the page script into PHP so the server can draw the same view without
   JavaScript (GIGW 5.1.16, progressive enhancement); the script reads them back through json_encode.
   module: [key, title, colour (legacy), type 'pdf' | 'sub'];  list: title + items [key, name, 'pdf' | 'inner'] */
$libModules = json_decode(<<<'JSON'
[
  ["exemployees", "User manual for ex-employees", "c1", "pdf"],
  ["ess", "Employee self service", "c2", "pdf"],
  ["finance", "Finance", "c3", "sub"],
  ["hr", "Human resource", "c4", "sub"],
  ["mm", "Material management", "c5", "sub"],
  ["opm", "Operation and plant maintenance", "c6", "sub"],
  ["rehab", "Resettlement and rehabilitation", "c1", "sub"],
  ["project", "Project system", "c2", "sub"],
  ["township", "Township billing", "c3", "pdf"],
  ["flcm", "File life cycle management", "c4", "pdf"],
  ["clip", "CLIP portal", "c5", "sub"],
  ["billing", "Commercial billing", "c6", "sub"],
  ["sd", "Sales and distribution", "c1", "pdf"],
  ["srm", "SRM", "c2", "sub"],
  ["vits", "Vendor invoice tracking system", "c3", "sub"],
  ["legal", "Litigation management", "c4", "pdf"],
  ["mdcc", "Material dispatch clearance", "c5", "pdf"],
  ["primavera", "Primavera", "c6", "pdf"],
  ["csi", "Customer satisfaction index", "c1", "pdf"],
  ["edms", "Engineering drawing system", "c2", "sub"]
]
JSON, true);
$libData = json_decode(<<<'JSON'
{
  "finance": {
    "title": "SAP Finance",
    "items": [
      ["finance_manual", "Finance manuals", "inner"],
      ["tcode", "List of T-codes", "pdf"]
    ]
  },
  "finance_manual": {
    "title": "Finance user manuals",
    "items": [
      ["f1", "Asset Create", "pdf"],
      ["f2", "Asset Delete", "pdf"],
      ["f3", "Asset Master", "pdf"],
      ["f4", "Asset Retirement", "pdf"],
      ["f5", "Asset Scrapping", "pdf"],
      ["f6", "Asset under Construction", "pdf"],
      ["f7", "Bank Guarantee with Approval Strategy", "pdf"],
      ["f9", "Earnest Money Deposit", "pdf"],
      ["f10", "Customer invoice parking and posting", "pdf"],
      ["f11", "CWIP to fixed Asset transfer", "pdf"],
      ["f12", "EMD release process", "pdf"],
      ["f13", "EMD without approval strategy", "pdf"],
      ["f14", "Fixed Term Deposit", "pdf"],
      ["f15", "General Ledger Master data", "pdf"],
      ["f16", "Journal Ledger Entry", "pdf"],
      ["f17", "Initial Security Receipt", "pdf"],
      ["f18", "Lease Accounting", "pdf"],
      ["f19", "Manual TDS Entry", "pdf"],
      ["f20", "Manual TDS Nepal", "pdf"],
      ["f21", "Termination and Asset Deactivation process of RE-FX Module", "pdf"],
      ["f22", "Vendor Invoice Processing", "pdf"]
    ]
  },
  "hr": {
    "title": "HR User Manuals",
    "items": [
      ["h1", "Advance or Loan utilization Application", "pdf"],
      ["h2", "Amenities for Senior Executives of SAPDC", "pdf"],
      ["h3", "Balance Score Card Application", "pdf"],
      ["h4", "Child Higher Education Loan Application and Reimbursement", "pdf"],
      ["h5", "Communication Expense in ESS Portal", "pdf"],
      ["h6", "Conveyance Reimbursement Process in ESS Portal", "pdf"],
      ["h7", "Telephone Registration, Reimbursement and Cancellation", "pdf"],
      ["h8", "Disciplinary Action Application", "pdf"],
      ["h9", "FTA PMS Application (Executives)", "pdf"],
      ["h10", "FTA PMS Application (Non-Executives)", "pdf"],
      ["h11", "Lease Process", "pdf"],
      ["h12", "Download Medical Slip in ESS Portal", "pdf"],
      ["h13", "NOC Request", "pdf"],
      ["h14", "Personal Information Process", "pdf"],
      ["h15", "Reports in HCM Payroll", "pdf"],
      ["h16", "Bulk Transfer Process", "pdf"],
      ["h17", "Manpower Contract Report", "pdf"],
      ["h18", "Briefcase and Mobile Handset Reimbursement", "pdf"],
      ["h19", "Conveyance Registration, Reimbursement and Cancellation", "pdf"],
      ["h20", "Conveyance Advance Application", "pdf"],
      ["h21", "Laptop Application (Laptop/Tablet, Battery)", "pdf"],
      ["h22", "Lease Process", "pdf"],
      ["h23", "Leaves", "pdf"],
      ["h24", "Leave Encashment", "pdf"],
      ["h25", "Medical Related Entitlement", "pdf"],
      ["h26", "Medical Application", "pdf"],
      ["h27", "Official Duty Application", "pdf"]
    ]
  },
  "mm": {
    "title": "SAP Material Management",
    "items": [
      ["m1", "Procurement and Inventory", "pdf"],
      ["m2", "MSME Enhancement & MM Report", "pdf"],
      ["m3", "Store Related Process in CAPEX Projects", "pdf"]
    ]
  },
  "opm": {
    "title": "Operation & Plant Maintenance User Manuals",
    "items": [
      ["o1", "Annual Planned Maintenance", "pdf"],
      ["o2", "Breakdown Maintenance", "pdf"],
      ["o3", "Condition Based Maintenance", "pdf"],
      ["o4", "General Maintenance", "pdf"],
      ["o5", "Operations", "pdf"],
      ["o6", "Preventive Maintenance", "pdf"],
      ["o7", "Bank Guarantee with Approval Strategy", "pdf"],
      ["o8", "Earnest Money Deposit", "pdf"],
      ["o9", "Customer invoice parking and posting", "pdf"],
      ["o10", "CWIP to fixed Asset transfer", "pdf"],
      ["o11", "EMD release process", "pdf"],
      ["o12", "EMD without approval strategy", "pdf"],
      ["o13", "Fixed Term Deposit", "pdf"],
      ["o14", "General Ledger Master data", "pdf"],
      ["o15", "Journal Ledger Entry", "pdf"],
      ["o16", "Initial Security Receipt", "pdf"],
      ["o17", "Lease Accounting", "pdf"],
      ["o18", "Manual TDS Entry", "pdf"],
      ["o19", "Manual TDS Nepal", "pdf"],
      ["o20", "Termination and Asset Deactivation process of RE-FX Module", "pdf"],
      ["o21", "Vendor Invoice Processing", "pdf"]
    ]
  },
  "rehab": {
    "title": "Resettlement & Rehabilitation User Manuals",
    "items": [
      ["r1", "R&R Data Entry", "pdf"],
      ["r2", "R&R Module-11.04.2024", "pdf"]
    ]
  },
  "project": {
    "title": "Project System User Manual",
    "items": [
      ["p1", "Project System Manual", "pdf"],
      ["p2", "Hindrance Register", "pdf"]
    ]
  },
  "clip": {
    "title": "CLIP User Manuals",
    "items": [
      ["c1", "Contractor Registration", "pdf"],
      ["c2", "Project Site", "pdf"],
      ["c3", "Wage", "pdf"]
    ]
  },
  "billing": {
    "title": "Commercial Billing User Manuals",
    "items": [
      ["b1", "Hydro Power Billing for NJHPS & RHPS", "pdf"],
      ["b2", "Solar Power Billing for Charanka Gujarat", "pdf"],
      ["b3", "Commercial Billing for Parasan Solar Power Plant", "pdf"],
      ["b4", "Wind Power 1 Billing Khirvire Project Maharashtra", "pdf"],
      ["b5", "Wind Power 2 Billing Sadla Gujarat", "pdf"]
    ]
  },
  "srm": {
    "title": "SRM User Manuals",
    "items": [
      ["s1", "Bidder Manual", "pdf"],
      ["s2", "Purchaser Manual", "pdf"]
    ]
  },
  "vits": {
    "title": "VITMS User Manuals",
    "items": [
      ["v1", "VITMS Ver 1.0", "pdf"],
      ["v2", "VITMS Ver 2.0", "pdf"]
    ]
  },
  "edms": {
    "title": "Engineering Drawing Management System User Manuals",
    "items": [
      ["e1", "Admin & Sub-Admin manual", "pdf"],
      ["e2", "Consultant Manual", "pdf"],
      ["e3", "Official Manual", "pdf"],
      ["e4", "Vendor Manual", "pdf"],
      ["e5", "Upload Project sample Csv file", "pdf"]
    ]
  }
}
JSON, true);

/* presentation only: the size of each manual on this server, shown as "(PDF, 2.3 MB)" (GIGW 5.1.6) */
$libSize = [];
foreach ($pdfs as $k => $p) {
    if (!empty($fileOk[$k]) && !preg_match('#^https?://#i', $p)) { $libSize[$k] = (int) filesize(__DIR__ . '/' . $p); }
}
function lib_clean(string $s): string { return trim((string) preg_replace('/\s+/u', ' ', $s)); }   /* invalid UTF-8 gives '' */
function lib_is_url($p): bool { return (bool) preg_match('#^https?://#i', (string) $p); }
function lib_file_url(string $p): string { return lib_is_url($p) ? $p : implode('/', array_map('rawurlencode', explode('/', $p))); }
function lib_ext($p): string { return preg_match('/\.([a-z0-9]{2,4})$/i', (string) $p, $m) ? strtolower($m[1]) : 'pdf'; }
function lib_norm(string $s): string { return trim(preg_replace('/[^a-z0-9.]+/', ' ', str_replace('&', ' and ', strtolower($s)))); }
function lib_size(int $b): string { return $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB'; }
function lib_plural(int $n, string $one, string $many): string { return $n . ' ' . ($n === 1 ? $one : $many); }

$libModBy = [];
foreach ($libModules as $m) { $libModBy[$m[0]] = $m; }
$libParent = [];
foreach ($libData as $k => $d) { foreach ($d['items'] as $i) { if ($i[2] === 'inner') { $libParent[$i[0]] = $k; } } }
$libTitle = fn($k) => isset($libModBy[$k]) ? lib_clean($libModBy[$k][1]) : (isset($libData[$k]) ? lib_clean($libData[$k]['title']) : $k);
$libLeaf = function ($k) use (&$libLeaf, $libData): int {
    $n = 0;
    foreach (($libData[$k]['items'] ?? []) as $i) { $n += $i[2] === 'inner' ? $libLeaf($i[0]) : 1; }
    return $n;
};
$libAll = [];
$libWalk = function ($listKey, array $path, $mod) use (&$libWalk, &$libAll, $libData, $libTitle) {
    foreach (($libData[$listKey]['items'] ?? []) as $i) {
        if ($i[2] === 'inner') { $libWalk($i[0], array_merge($path, [$listKey]), $mod); continue; }
        $libAll[] = ['key' => $i[0], 'mod' => $mod, 'name' => lib_clean($i[1]), 'where' => implode(' · ', array_map($libTitle, array_merge($path, [$listKey])))];
    }
};
foreach ($libModules as $m) {
    if ($m[3] === 'pdf') { $libAll[] = ['key' => $m[0], 'mod' => $m[0], 'name' => lib_clean($m[1]), 'where' => 'Module manual']; }
    else { $libWalk($m[0], [], $m[0]); }
}
foreach ($libAll as $i => $d) {
    $libAll[$i]['path'] = $pdfs[$d['key']] ?? '';
    $libAll[$i]['hay']  = ' ' . lib_norm($d['name'] . ' ' . $d['where'] . ' ' . $d['mod']) . ' ';
}
$libManuals = count(array_filter($libAll, fn($d) => !lib_is_url($d['path'])));
$libDocOf = function ($k) use ($libAll) { foreach ($libAll as $d) { if ($d['key'] === $k) { return $d; } } return null; };

include 'partials/head.php';
include 'partials/icons.php';
include 'partials/format.php';

$glyphs = [];
foreach (['landmark', 'users', 'package', 'wrench', 'house', 'folder-kanban', 'building-2', 'files', 'hard-hat', 'receipt',
          'truck', 'handshake', 'file-check', 'scale', 'clipboard-check', 'chart-line', 'smile', 'drafting-compass',
          'id-card', 'user-round', 'folder-open', 'arrow-up-right', 'download', 'triangle-alert', 'file-text'] as $g) {
    $glyphs[$g] = icon($g);
}

/* ===== the first view, drawn on the server: ?m= a module, ?q= a search, else every module.
   The page script draws the same markup again on load and from then on, so without JavaScript the
   library still lists, searches (the search box submits as ?q=) and opens every manual. ===== */
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$libSizeText = fn(array $d) => isset($libSize[$d['key']]) ? '<span class="lib-row__size"> · ' . strtoupper(lib_ext($d['path'])) . ', ' . lib_size($libSize[$d['key']]) . '</span>' : '';
$libDocRow = function (array $d) use ($h, $glyphs, $fileOk, $libSizeText): string {
    $txt = '<span><span class="lib-row__name">' . $h($d['name']) . '</span><span class="lib-row__mod">' . $h($d['where']) . $libSizeText($d) . '</span></span>';
    if (lib_is_url($d['path'])) {
        return '<a class="lib-row" href="' . $h($d['path']) . '" target="_blank" rel="noopener"><span class="lib-row__fold">' . $glyphs['user-round'] . '</span>' . $txt
             . '<span class="lib-row__go">Open portal ' . $glyphs['arrow-up-right'] . '<span class="sr-only"> (opens in a new window)</span></span></a>';
    }
    $x = lib_ext($d['path']);
    $file = '<span class="d-file' . ($x === 'csv' ? ' is-csv' : '') . '" aria-hidden="true">' . $h(strtoupper($x)) . '</span>';
    if ($d['path'] === '' || empty($fileOk[$d['key']])) {
        return '<div class="lib-row is-missing">' . $file . $txt . '<span class="lib-row__flag">File missing</span></div>';
    }
    if ($x !== 'pdf') {
        return '<a class="lib-row" href="' . $h(lib_file_url($d['path'])) . '" download>' . $file . $txt . '<span class="lib-row__go">Download ' . $h(strtoupper($x)) . ' ' . $glyphs['download'] . '</span></a>';
    }
    return '<a class="lib-row" href="' . $h(lib_file_url($d['path'])) . '" data-doc="' . $h($d['key']) . '">' . $file . $txt . '<span class="lib-row__go">Open</span></a>';
};
$libListRow = fn($k) => '<a class="lib-row" href="pdf.php?m=' . rawurlencode($k) . '" data-list="' . $h($k) . '"><span class="lib-row__fold">' . $glyphs['folder-open'] . '</span>'
    . '<span><span class="lib-row__name">' . $h($libTitle($k)) . '</span><span class="lib-row__mod">' . lib_plural($libLeaf($k), 'manual', 'manuals') . '</span></span><span class="lib-row__go">Open list</span></a>';
$libModCard = function (array $m) use ($h, $glyphs, $pdfs, $fileOk, $libLeaf): string {
    static $modIcon = ['exemployees' => 'id-card', 'ess' => 'user-round', 'finance' => 'landmark', 'hr' => 'users', 'mm' => 'package', 'opm' => 'wrench',
        'rehab' => 'house', 'project' => 'folder-kanban', 'township' => 'building-2', 'flcm' => 'files', 'clip' => 'hard-hat', 'billing' => 'receipt',
        'sd' => 'truck', 'srm' => 'handshake', 'vits' => 'file-check', 'legal' => 'scale', 'mdcc' => 'clipboard-check', 'primavera' => 'chart-line',
        'csi' => 'smile', 'edms' => 'drafting-compass'];
    [$key, $name, , $type] = $m;
    $ic = $glyphs[$modIcon[$key] ?? ''] ?? $glyphs['file-text'];
    $inner = fn($meta, $cls = '') => '<span class="ic-tile">' . $ic . '</span><span class="mod__name">' . $h(lib_clean($name)) . '</span><span class="mod__meta' . $cls . '">' . $meta . '</span>';
    if ($type === 'pdf') {
        $p = $pdfs[$key] ?? '';
        if (lib_is_url($p)) { return '<a class="mod" href="' . $h($p) . '" target="_blank" rel="noopener">' . $inner('Portal<span class="mod__more">, opens in a new window</span>') . '</a>'; }
        if ($p === '' || empty($fileOk[$key])) { return '<a class="mod" href="pdf.php?m=' . $h($key) . '" data-list="' . $h($key) . '">' . $inner('1 manual · file missing', ' is-missing') . '</a>'; }
        return '<a class="mod" href="' . $h(lib_file_url($p)) . '" data-doc="' . $h($key) . '">' . $inner('1 manual<span class="mod__more">, opens here</span>') . '</a>';
    }
    $n = $libLeaf($key);
    return '<a class="mod" href="pdf.php?m=' . $h($key) . '" data-list="' . $h($key) . '">' . $inner($n ? lib_plural($n, 'manual', 'manuals') : 'Manuals being added') . '</a>';
};

$libQ = lib_clean(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$libM = is_string($_GET['m'] ?? null) ? $_GET['m'] : '';
if (!isset($libData[$libM]) && !isset($libModBy[$libM])) { $libM = ''; }
$libTokens = array_values(array_filter(explode(' ', lib_norm($libQ)), 'strlen'));
$libCrumbs = '';
if ($libTokens) {
    $hit = fn($hay, $t) => strlen($t) <= 3 ? str_contains($hay, ' ' . $t) : str_contains($hay, $t);
    $phrase = ' ' . implode(' ', $libTokens);
    $hits = [];
    foreach ($libAll as $i => $d) {
        foreach ($libTokens as $t) { if (!$hit($d['hay'], $t)) { continue 2; } }
        $n = ' ' . lib_norm($d['name']) . ' ';
        $allIn = true;
        foreach ($libTokens as $t) { if (!$hit($n, $t)) { $allIn = false; break; } }
        $score = ($d['key'] === $d['mod'] && implode(' ', $libTokens) === $d['mod']) ? -1
            : (str_contains($n, $phrase) ? 0 : (str_contains($d['hay'], $phrase) ? 1 : (str_starts_with($n, ' ' . $libTokens[0]) ? 2 : ($allIn ? 3 : 4))));
        $hits[] = [$d, $score, $i];
    }
    usort($hits, fn($a, $b) => ($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]));
    $libCrumbs  = '<a href="pdf.php' . ($libM ? '?m=' . rawurlencode($libM) : '') . '" data-clear>' . ($libM ? 'Back to ' . $h($libTitle($libM)) : 'All modules') . '</a>';
    $libHeading = 'Results for “' . $libQ . '”';
    $libStatus  = $hits ? lib_plural(count($hits), 'manual matches', 'manuals match') : 'No manual matches';
    $libBody    = $hits
        ? '<div class="lib-rows' . (count($hits) > 6 ? ' lib-rows--two' : '') . '">' . implode('', array_map(fn($x) => $libDocRow($x[0]), $hits)) . '</div>'
        : '<div class="lib-empty"><p>No manual has “' . $h($libQ) . '” in its name or module. Try a shorter word, such as “asset” or “leave”, or browse the modules.</p><a class="btn btn--secondary" href="pdf.php' . ($libM ? '?m=' . rawurlencode($libM) : '') . '" data-clear>Clear search</a></div>';
} elseif ($libM !== '') {
    $trail = []; for ($c = $libM; $c !== null && $c !== ''; $c = $libParent[$c] ?? null) { array_unshift($trail, $c); }
    $libCrumbs = implode('<span class="sep" aria-hidden="true">/</span>', array_merge(['<a href="pdf.php" data-list="">All modules</a>'],
        array_map(fn($c) => '<a href="pdf.php?m=' . rawurlencode($c) . '" data-list="' . $h($c) . '">' . $h($libTitle($c)) . '</a>', array_slice($trail, 0, -1))));
    $libHeading = isset($libData[$libM]) ? lib_clean($libData[$libM]['title']) : $libTitle($libM);
    $items = isset($libData[$libM]) ? $libData[$libM]['items'] : (($libModBy[$libM][3] ?? '') === 'pdf' ? [[$libM, $libModBy[$libM][1], 'pdf']] : []);
    if (!$items) {
        $libStatus = '';
        $libBody   = '<div class="lib-empty"><p>Manuals for this module are being added.</p><a class="btn btn--secondary" href="pdf.php" data-list="">See all modules</a></div>';
    } else {
        $libStatus = lib_plural(isset($libData[$libM]) ? $libLeaf($libM) : 1, 'manual', 'manuals');
        $rows = array_map(fn($i) => $i[2] === 'inner' ? $libListRow($i[0])
            : $libDocRow($libDocOf($i[0]) ?? ['key' => $i[0], 'mod' => $libM, 'name' => lib_clean($i[1]), 'where' => $libTitle($libM), 'path' => $pdfs[$i[0]] ?? '']), $items);
        $libBody = '<div class="lib-rows' . (count($items) > 6 ? ' lib-rows--two' : '') . '">' . implode('', $rows) . '</div>';
    }
} else {
    $libHeading = 'All modules';
    $libStatus  = lib_plural(count($libModules), 'module', 'modules') . ' · ' . lib_plural($libManuals, 'manual', 'manuals');
    $libBody    = '<div class="lib-grid">' . implode('', array_map($libModCard, $libModules)) . '</div>';
}
?>
</head>
<body class="page-manuals">
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <?php $crumbs = [['User Manuals']]; include 'partials/breadcrumb.php'; ?>
  <section class="hero lib-hero" id="library" data-enter aria-labelledby="hero-h">
    <div class="wrap"><div class="hero-text">
      <h1 id="hero-h">User manuals for <?= with_abbr('SAP') ?> at SJVN</h1>
      <div class="grid lib-top">
        <p class="hero__lead span-6" id="lib-lead">Step-by-step guides for <?= count($libModules) ?> SAP modules, from asset creation to leave encashment: <?= $libManuals ?> manuals in all. Each one opens here in the browser.</p>
        <form class="lib-find span-5 start-8" role="search" action="pdf.php" method="get">
          <label for="lib-q">Search every manual by name or module</label>
          <div class="lib-search<?= $libQ !== '' ? ' has-q' : '' ?>" id="lib-search">
            <?= icon('search') ?>
            <input id="lib-q" type="search" name="q" value="<?= $h($libQ) ?>" autocomplete="off" spellcheck="false" placeholder="Asset create, leave, TDS" aria-describedby="lib-status">
            <kbd class="lib-key" aria-hidden="true">/</kbd>
          </div>
          <?php if ($libM !== ''): ?><input type="hidden" name="m" value="<?= $h($libM) ?>"><?php endif; ?>
        </form>
      </div>

      <div class="lib-view" id="lib-view">
        <div class="lib-bar">
          <nav class="lib-crumbs" id="lib-crumbs" aria-label="Manual library path"<?= $libCrumbs === '' ? ' hidden' : '' ?>><?= $libCrumbs ?></nav>
          <h2 id="lib-title" tabindex="-1"><?= $h($libHeading) ?></h2>
          <p class="lib-count" id="lib-status" role="status" aria-live="polite"><?= $h($libStatus) ?></p>
        </div>
        <div id="lib-body"><?= $libBody ?></div>
        <p class="lib-note">Manuals are Portable Document Format (PDF) files and open in the browser. <a href="help.php#pdf">How to open PDF files</a><?php abbr_seen('PDF'); ?></p>
      </div>
    </div></div>
  </section>

  <section class="section ground-surface" id="help" aria-labelledby="help-h">
    <div class="wrap grid grid--top">
      <div class="span-7">
        <h2 id="help-h">Can’t find a manual? Ask the <?= with_abbr('ERP') ?> team.</h2>
        <p class="t-lead help-lead"><?= with_abbr('If a manual is marked “File missing”, or the task you need is not listed, ask the ERP & IT Applications Division for the guide or for help with the transaction.') ?></p>
        <div class="portal-rows">
          <a class="portal-row" href="contact.php">
            <span class="portal-row__ic"><?= icon('mail') ?></span>
            <span class="portal-row__txt"><b>Contact Us</b><small>Phone numbers and email addresses of the ERP &amp; IT Applications Division</small></span>
            <span class="portal-row__host">Contact page <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="help.php#pdf">
            <span class="portal-row__ic"><?= icon('file-text') ?></span>
            <span class="portal-row__txt"><b>How to open PDF files</b><small>The free PDF readers and browser settings that open the manuals</small></span>
            <span class="portal-row__host">Help page <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="tel:+911772660002">
            <span class="portal-row__ic"><?= icon('phone') ?></span>
            <span class="portal-row__txt"><b>Call the ERP team</b><small>For a missing manual or a transaction that will not post</small></span>
            <span class="portal-row__host">+91 177-2660002 <?= icon('arrow-right') ?></span>
          </a>
          <a class="portal-row" href="https://portal.sjvn.co.in:44300/irj/portal" target="_blank" rel="noopener">
            <span class="portal-row__ic"><?= logo_img('sap', '', 32) ?></span>
            <span class="portal-row__txt"><b>Employee Self Service (ESS)<span class="sr-only"> (opens in a new window)</span></b><small>Leave, claims, medical slips and payslips are done in ESS; the HR manuals show each step</small></span>
            <span class="portal-row__host">portal.sjvn.co.in <?= icon('arrow-up-right') ?></span>
          </a>
          <a class="portal-row" href="portal.php">
            <span class="portal-row__ic"><?= icon('layout-dashboard') ?></span>
            <span class="portal-row__txt"><b>Web Portals</b><small><?= with_abbr('Gate pass, the SAC and BI dashboards and the ex-employee app') ?></small></span>
            <span class="portal-row__host">Portals page <?= icon('arrow-right') ?></span>
          </a>
        </div>
      </div>
      <div class="span-5 photo photo--tall">
        <img src="assets/img/karcham-800.jpg" srcset="assets/img/karcham-800.jpg 800w, assets/img/karcham-1600.jpg 1600w" sizes="(max-width: 1023px) 100vw, 520px" width="1600" height="1064" alt="The Satluj river running through the Karcham gorge in Kinnaur" loading="lazy" data-source="stand-in" data-subject="Satluj at Karcham, Kinnaur">
      </div>
    </div>
  </section>
</main>

<div class="viewer" id="viewer" role="dialog" aria-modal="true" aria-labelledby="viewer-title" hidden>
  <div class="viewer__bar">
    <div class="viewer__head">
      <span class="d-file" aria-hidden="true">PDF</span>
      <div><h2 class="viewer__title" id="viewer-title"></h2><span class="viewer__mod" id="viewer-mod"></span></div>
    </div>
    <div class="btn-row">
      <a class="btn btn--secondary btn--sm viewer__new" id="viewer-new" href="#" target="_blank" rel="noopener"><span class="lbl-long">Open in a new window</span><span class="lbl-short">New window</span> <?= icon('arrow-up-right') ?></a>
      <button class="btn btn--secondary btn--sm" id="viewer-close" type="button"><?= icon('x') ?> Close</button>
    </div>
  </div>
  <iframe id="viewer-frame" title="Manual"></iframe>
</div>

<script>
/* ===== MODULES: key, title, colour (legacy), type; and SUB MODULE DATA (both from PHP, unchanged) ===== */
const modules = <?= json_encode($libModules, $jsonFlags) ?>;
const data = <?= json_encode($libData, $jsonFlags) ?>;

/* ===== PDF MAP (from PHP, unchanged) and which files exist on this server ===== */
const pdfs = <?= json_encode($pdfs, $jsonFlags) ?>;
const fileOk = <?= json_encode($fileOk, $jsonFlags) ?>;
const glyph = <?= json_encode($glyphs, $jsonFlags) ?>;
/* presentation only: each file's size in bytes, shown as "PDF, 2.3 MB" beside the manual (GIGW 5.1.6) */
const fileSize = <?= json_encode((object) $libSize, $jsonFlags) ?>;

/* presentation only: an icon for each module */
const modIcon = { exemployees:"id-card", ess:"user-round", finance:"landmark", hr:"users", mm:"package", opm:"wrench",
  rehab:"house", project:"folder-kanban", township:"building-2", flcm:"files", clip:"hard-hat", billing:"receipt",
  sd:"truck", srm:"handshake", vits:"file-check", legal:"scale", mdcc:"clipboard-check", primavera:"chart-line",
  csi:"smile", edms:"drafting-compass" };

(() => {
  const $ = (id) => document.getElementById(id);
  const qInput = $("lib-q"), searchBox = $("lib-search"), body = $("lib-body"), title = $("lib-title"),
        status = $("lib-status"), crumbs = $("lib-crumbs"), lead = $("lib-lead");
  const viewer = $("viewer"), vTitle = $("viewer-title"), vMod = $("viewer-mod"),
        vNew = $("viewer-new"), vClose = $("viewer-close"), vFile = viewer.querySelector(".d-file");

  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&":"&amp;", "<":"&lt;", ">":"&gt;", '"':"&quot;", "'":"&#39;" }[c]));
  const clean = (s) => String(s).replace(/\s+/g, " ").trim();
  const isUrl = (p) => /^https?:\/\//i.test(p || "");
  const fileUrl = (p) => isUrl(p) ? p : p.split("/").map(encodeURIComponent).join("/");
  const ext = (p) => (/\.([a-z0-9]{2,4})$/i.exec(p || "") || [, "pdf"])[1].toLowerCase();
  const plural = (n, one, many) => n + " " + (n === 1 ? one : many);
  const sizeOf = (k) => { const b = fileSize[k]; return b ? (b >= 1048576 ? (b / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(b / 1024)) + " KB") : ""; };
  const sizeNote = (d) => sizeOf(d.key) ? " · " + ext(d.path).toUpperCase() + ", " + sizeOf(d.key) : "";
  const modByKey = Object.fromEntries(modules.map((m) => [m[0], m]));

  /* where a list sits: its parent list, for the breadcrumb */
  const parentOf = {};
  Object.entries(data).forEach(([k, d]) => d.items.forEach((i) => { if (i[2] === "inner") parentOf[i[0]] = k; }));
  const listTitle = (k) => modByKey[k] ? clean(modByKey[k][1]) : (data[k] ? clean(data[k].title) : k);
  const trail = (k) => { const t = []; let c = k; while (c) { t.unshift(c); c = parentOf[c]; } return t; };

  /* every manual of every module, flattened once for search and counts */
  const all = [];
  /* the module's short key (ess, hr, mm, opm, sd, csi, flcm ...) is searchable too: staff use the acronyms */
  const walk = (listKey, path, mod) => {
    (data[listKey] ? data[listKey].items : []).forEach((i) => {
      if (i[2] === "inner") walk(i[0], path.concat(listKey), mod);
      else all.push({ key: i[0], mod, name: clean(i[1]), where: path.concat(listKey).map(listTitle).join(" · ") });
    });
  };
  modules.forEach((m) => {
    if (m[3] === "pdf") all.push({ key: m[0], mod: m[0], name: clean(m[1]), where: "Module manual" });
    else walk(m[0], [], m[0]);
  });
  all.forEach((d) => { d.path = pdfs[d.key] || ""; d.hay = " " + norm(d.name + " " + d.where + " " + d.mod) + " "; });
  const manuals = all.filter((d) => !isUrl(d.path));
  const leafCount = (k) => { let n = 0; (data[k] ? data[k].items : []).forEach((i) => { n += i[2] === "inner" ? leafCount(i[0]) : 1; }); return n; };

  function norm(s) { return String(s).toLowerCase().replace(/&/g, " and ").normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9.]+/g, " ").trim(); }

  lead.textContent = "Step-by-step guides for " + modules.length + " SAP modules, from asset creation to leave encashment: "
    + manuals.length + " manuals in all. Each one opens here in the browser.";

  /* ===== rows and cards ===== */
  function highlight(text, tokens) {
    const low = text.toLowerCase(), marks = [];
    /* as in the search: a short word is marked only where it starts a word */
    const starts = (i) => i === 0 || !/[a-z0-9]/.test(low[i - 1]);
    tokens.forEach((t) => { let i = low.indexOf(t); while (t && i > -1) { if (t.length > 3 || starts(i)) marks.push([i, i + t.length]); i = low.indexOf(t, i + t.length); } });
    if (!marks.length) return esc(text);
    marks.sort((a, b) => a[0] - b[0]);
    const merged = [marks[0]];
    marks.slice(1).forEach((m) => { const l = merged[merged.length - 1]; if (m[0] <= l[1]) l[1] = Math.max(l[1], m[1]); else merged.push(m); });
    let out = "", at = 0;
    merged.forEach(([a, b]) => { out += esc(text.slice(at, a)) + "<mark>" + esc(text.slice(a, b)) + "</mark>"; at = b; });
    return out + esc(text.slice(at));
  }

  function docRow(d, tokens) {
    const name = tokens ? highlight(d.name, tokens) : esc(d.name);
    const where = tokens ? highlight(d.where, tokens) : esc(d.where);
    const size = sizeNote(d) ? `<span class="lib-row__size">${esc(sizeNote(d))}</span>` : "";
    const txt = `<span><span class="lib-row__name">${name}</span><span class="lib-row__mod">${where}${size}</span></span>`;
    if (isUrl(d.path)) {
      return `<a class="lib-row" href="${esc(d.path)}" target="_blank" rel="noopener"><span class="lib-row__fold">${glyph["user-round"]}</span>${txt}<span class="lib-row__go">Open portal ${glyph["arrow-up-right"]}<span class="sr-only"> (opens in a new window)</span></span></a>`;
    }
    const x = ext(d.path), file = `<span class="d-file${x === "csv" ? " is-csv" : ""}" aria-hidden="true">${esc(x.toUpperCase())}</span>`;
    if (!d.path || !fileOk[d.key]) {
      return `<div class="lib-row is-missing">${file}${txt}<span class="lib-row__flag">File missing</span></div>`;
    }
    if (x !== "pdf") {
      return `<a class="lib-row" href="${esc(fileUrl(d.path))}" download>${file}${txt}<span class="lib-row__go">Download ${esc(x.toUpperCase())} ${glyph.download}</span></a>`;
    }
    return `<a class="lib-row" href="${esc(fileUrl(d.path))}" data-doc="${esc(d.key)}">${file}${txt}<span class="lib-row__go">Open</span></a>`;
  }

  function listRow(k) {
    const n = leafCount(k);
    return `<a class="lib-row" href="pdf.php?m=${encodeURIComponent(k)}" data-list="${esc(k)}"><span class="lib-row__fold">${glyph["folder-open"]}</span>`
      + `<span><span class="lib-row__name">${esc(listTitle(k))}</span><span class="lib-row__mod">${plural(n, "manual", "manuals")}</span></span><span class="lib-row__go">Open list</span></a>`;
  }

  function modCard(m) {
    const [key, name, , type] = m, ic = glyph[modIcon[key]] || glyph["file-text"];
    const inner = (meta, cls) => `<span class="ic-tile">${ic}</span><span class="mod__name">${esc(clean(name))}</span><span class="mod__meta${cls || ""}">${meta}</span>`;
    if (type === "pdf") {
      const p = pdfs[key] || "";
      if (isUrl(p)) return `<a class="mod" href="${esc(p)}" target="_blank" rel="noopener">${inner('Portal<span class="mod__more">, opens in a new window</span>')}</a>`;
      if (!p || !fileOk[key]) return `<a class="mod" href="pdf.php?m=${key}" data-list="${key}">${inner("1 manual · file missing", " is-missing")}</a>`;
      return `<a class="mod" href="${esc(fileUrl(p))}" data-doc="${key}">${inner('1 manual<span class="mod__more">, opens here</span>')}</a>`;
    }
    const n = leafCount(key);
    return `<a class="mod" href="pdf.php?m=${key}" data-list="${key}">${inner(n ? plural(n, "manual", "manuals") : "Manuals being added")}</a>`;
  }

  /* ===== views: all modules, one list, search results ===== */
  const docOf = (k) => all.find((d) => d.key === k);
  let state = { m: "", q: "" };

  function setCrumbs(k) {
    if (!k) { crumbs.hidden = true; crumbs.innerHTML = ""; return; }
    const t = trail(k).slice(0, -1);
    crumbs.innerHTML = [`<a href="pdf.php" data-list="">All modules</a>`]
      .concat(t.map((c) => `<a href="pdf.php?m=${encodeURIComponent(c)}" data-list="${esc(c)}">${esc(listTitle(c))}</a>`))
      .join('<span class="sep" aria-hidden="true">/</span>');
    crumbs.hidden = false;
  }

  function render() {
    const q = clean(state.q), tokens = norm(q).split(" ").filter(Boolean);
    searchBox.classList.toggle("has-q", !!q);
    if (tokens.length) {
      const rawTokens = q.toLowerCase().split(/\s+/).filter(Boolean);
      /* a word of three letters or fewer (tds, ess, r, and) must start a word; a longer one may sit inside one */
      const hit = (hay, t) => t.length <= 3 ? hay.includes(" " + t) : hay.includes(t);
      const phrase = " " + tokens.join(" ");
      const hits = all.map((d, i) => {
        if (!tokens.every((t) => hit(d.hay, t))) return null;
        const n = " " + norm(d.name) + " ";
        const score = (d.key === d.mod && tokens.join(" ") === d.mod) ? -1 : n.includes(phrase) ? 0 : d.hay.includes(phrase) ? 1 : n.startsWith(" " + tokens[0]) ? 2 : tokens.every((t) => hit(n, t)) ? 3 : 4;
        return { d, score, i };
      }).filter(Boolean).sort((a, b) => a.score - b.score || a.i - b.i);
      crumbs.hidden = false;
      crumbs.innerHTML = `<a href="pdf.php${state.m ? "?m=" + encodeURIComponent(state.m) : ""}" data-clear>${state.m ? "Back to " + esc(listTitle(state.m)) : "All modules"}</a>`;
      title.textContent = "Results for “" + q + "”";
      status.textContent = hits.length ? plural(hits.length, "manual matches", "manuals match") : "No manual matches";
      body.innerHTML = hits.length
        ? `<div class="lib-rows${hits.length > 6 ? " lib-rows--two" : ""}">${hits.map((h) => docRow(h.d, rawTokens)).join("")}</div>`
        : `<div class="lib-empty"><p>No manual has “${esc(q)}” in its name or module. Try a shorter word, such as “asset” or “leave”, or browse the modules.</p><button class="btn btn--secondary" type="button" data-clear>Clear search</button></div>`;
      return;
    }
    const k = state.m;
    if (k && (data[k] || modByKey[k])) {
      setCrumbs(k);
      title.textContent = data[k] ? clean(data[k].title) : listTitle(k);
      let items = [];
      if (data[k]) items = data[k].items;
      else if (modByKey[k][3] === "pdf") items = [[k, modByKey[k][1], "pdf"]];
      if (!items.length) {
        status.textContent = "";
        body.innerHTML = `<div class="lib-empty"><p>Manuals for this module are being added.</p><a class="btn btn--secondary" href="pdf.php" data-list="">See all modules</a></div>`;
        return;
      }
      const n = data[k] ? leafCount(k) : 1;
      status.textContent = plural(n, "manual", "manuals");
      const rows = items.map((i) => i[2] === "inner" ? listRow(i[0]) : docRow(docOf(i[0]) || { key: i[0], name: clean(i[1]), where: listTitle(k), path: pdfs[i[0]] || "" }));
      body.innerHTML = `<div class="lib-rows${items.length > 6 ? " lib-rows--two" : ""}">${rows.join("")}</div>`;
      return;
    }
    setCrumbs("");
    title.textContent = "All modules";
    status.textContent = plural(modules.length, "module", "modules") + " · " + plural(manuals.length, "manual", "manuals");
    body.innerHTML = `<div class="lib-grid">${modules.map(modCard).join("")}</div>`;
  }

  /* ===== history: ?m=<key> opens a module, ?q= keeps a search, ?doc= an open manual ===== */
  function urlFor(s) {
    const p = new URLSearchParams();
    if (s.m) p.set("m", s.m);
    if (s.q) p.set("q", s.q);
    if (s.doc) p.set("doc", s.doc);
    const qs = p.toString();
    return "pdf.php" + (qs ? "?" + qs : "");
  }
  function readUrl() {
    const p = new URLSearchParams(location.search);
    const m = p.get("m") || "";
    return { m: (data[m] || modByKey[m]) ? m : "", q: p.get("q") || "", doc: p.get("doc") || "" };
  }
  function focusView() {
    title.focus({ preventScroll: true });
    const top = $("lib-view").getBoundingClientRect().top;
    if (top < 80 || top > innerHeight * 0.6) $("lib-view").scrollIntoView({ block: "start", behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
  }
  function go(m) {
    state = { m, q: "" };
    qInput.value = "";
    history.pushState({ m, q: "" }, "", urlFor(state));
    render();
    focusView();
  }

  /* ===== the viewer ===== */
  let trigger = null, pushedDoc = false, vFrame = $("viewer-frame");
  /* a fresh <iframe> each time: changing an existing frame's src would add entries to the tab's history */
  function setFrame(src, name) {
    const f = document.createElement("iframe");
    f.id = "viewer-frame";
    f.title = name;
    if (src) f.src = src;
    vFrame.replaceWith(f);
    vFrame = f;
  }
  const others = () => [...document.body.children].filter((el) => el !== viewer && el.tagName !== "SCRIPT");
  function showDoc(key) {
    const d = docOf(key), p = pdfs[key];
    if (!d || !p || isUrl(p) || !fileOk[key]) return false;
    vTitle.textContent = d.name;
    vMod.textContent = d.where + sizeNote(d);
    vFile.textContent = ext(p).toUpperCase();
    vNew.href = fileUrl(p);
    setFrame(fileUrl(p), d.name + " (manual)");
    viewer.hidden = false;
    others().forEach((el) => el.inert = true);
    document.documentElement.style.overflow = "hidden";
    vClose.focus();
    return true;
  }
  function hideDoc() {
    if (viewer.hidden) return;
    viewer.hidden = true;
    setFrame("", "Manual");
    others().forEach((el) => el.inert = false);
    document.documentElement.style.overflow = "";
    const back = trigger && document.contains(trigger) ? trigger : qInput;
    back.focus({ preventScroll: true });
    trigger = null;
  }
  function openDoc(key, from) {
    trigger = from || document.activeElement;
    if (!showDoc(key)) return;
    history.pushState({ m: state.m, q: state.q, doc: key }, "", urlFor({ ...state, doc: key }));
    pushedDoc = true;
  }
  function closeDoc() {
    if (pushedDoc && history.state && history.state.doc) { history.back(); return; }
    history.replaceState({ m: state.m, q: state.q }, "", urlFor(state));
    hideDoc();
  }
  vClose.addEventListener("click", closeDoc);
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && !viewer.hidden) { e.preventDefault(); closeDoc(); return; }
    if (e.key === "/" && viewer.hidden && !e.metaKey && !e.ctrlKey && !e.altKey && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) {
      e.preventDefault(); qInput.focus();
    }
  });

  /* ===== clicks: plain left clicks stay in the page; modified clicks open the real link ===== */
  document.getElementById("library").addEventListener("click", (e) => {
    const a = e.target.closest("[data-doc], [data-list], [data-clear]");
    if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    if (a.hasAttribute("data-clear")) {
      e.preventDefault();
      state.q = ""; qInput.value = "";
      history.replaceState({ m: state.m, q: "" }, "", urlFor(state));
      render(); focusView();
      return;
    }
    if (a.hasAttribute("data-doc")) { e.preventDefault(); openDoc(a.getAttribute("data-doc"), a); return; }
    e.preventDefault();
    go(a.getAttribute("data-list"));
  });

  /* ===== live search across every module ===== */
  let t;
  qInput.addEventListener("input", () => {
    state.q = qInput.value;
    render();
    clearTimeout(t);
    t = setTimeout(() => history.replaceState({ m: state.m, q: clean(state.q) }, "", urlFor({ m: state.m, q: clean(state.q) })), 250);
  });
  qInput.addEventListener("keydown", (e) => {
    if (e.key === "Enter") { e.preventDefault(); const first = body.querySelector("a.lib-row"); if (first && clean(qInput.value)) first.focus(); }
  });

  window.addEventListener("popstate", (e) => {
    const s = e.state || readUrl();
    const nextM = s.m || "", nextQ = s.q || "";
    const changed = nextM !== state.m || nextQ !== clean(state.q);
    state = { m: nextM, q: nextQ };
    qInput.value = nextQ;
    if (s.doc) { if (viewer.hidden) showDoc(s.doc); }
    else { hideDoc(); pushedDoc = false; }
    if (changed) { render(); if (!s.doc) focusView(); }
  });

  /* ===== first paint: a deep link opens its module, search or manual ===== */
  const first = readUrl();
  state = { m: first.m, q: first.q };
  qInput.value = first.q;
  history.replaceState({ m: first.m, q: first.q }, "", urlFor(state));
  render();
  if (first.doc && showDoc(first.doc)) { trigger = null; history.replaceState({ m: first.m, q: first.q, doc: first.doc }, "", urlFor({ ...state, doc: first.doc })); }
})();
</script>

<?php include 'footer.php'; ?>
</body>
</html>
