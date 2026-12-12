<?php
/* The SAP user manual library: every manual's file, module and list, and the flat list $libAll used to search it.
   Shared by pdf.php (the library) and search.php (site search). Moved here unchanged from pdf.php.
   Sets $pdfs, $fileOk, $jsonFlags, $libModules, $libData, $libSize, $libDate, $libModBy, $libParent, $libTitle, $libLeaf, $libAll,
   $libManuals, $libDocOf in the including file's scope. */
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
    'mdcc' => '',   /* no MDCC manual yet: this used to point at the Litigation (legal) PDF; shows "File missing" until the real one is added */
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
    $fileOk[$k] = is_file(dirname(__DIR__) . '/' . $p);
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
    if (!empty($fileOk[$k]) && !preg_match('#^https?://#i', $p)) { $libSize[$k] = (int) filesize(dirname(__DIR__) . '/' . $p); }
}
/* presentation only: when each manual was last revised, read from the PDF's own metadata (the Info dictionary's
   ModDate, else its XMP date, else its CreationDate). The files' own dates on this server are only the date they were
   copied, so they are not used. Read once per file version and kept in a small cache in the system temp folder. */
function lib_pdf_date(string $abs): ?string
{
    $b = @file_get_contents($abs);
    if ($b === false || strncmp($b, '%PDF', 4) !== 0) return null;
    foreach (['#/ModDate\s*\(D:(\d{4})(\d{2})(\d{2})#', '#<xmp:ModifyDate>(\d{4})-(\d{2})-(\d{2})#', '#/CreationDate\s*\(D:(\d{4})(\d{2})(\d{2})#', '#<xmp:CreateDate>(\d{4})-(\d{2})-(\d{2})#'] as $re) {
        if (preg_match_all($re, $b, $m, PREG_SET_ORDER)) {
            $x = end($m);
            if (checkdate((int) $x[2], (int) $x[3], (int) $x[1]) && (int) $x[1] >= 1995) return "$x[1]-$x[2]-$x[3]";
        }
    }
    return null;
}
$libDate = [];
(function () use ($pdfs, $fileOk, &$libDate) {
    $cacheFile = sys_get_temp_dir() . '/sjvn_manual_dates.json';
    $cache = is_file($cacheFile) ? (json_decode((string) @file_get_contents($cacheFile), true) ?: []) : [];
    $dirty = false;
    foreach ($pdfs as $k => $p) {
        if (empty($fileOk[$k]) || preg_match('#^https?://#i', $p)) continue;
        $abs = dirname(__DIR__) . '/' . $p;
        $sig = $p . '|' . @filesize($abs) . '|' . @filemtime($abs);
        if (!array_key_exists($sig, $cache)) { $cache[$sig] = lib_pdf_date($abs); $dirty = true; }
        if ($cache[$sig]) $libDate[$k] = $cache[$sig];
    }
    if ($dirty) {
        $tmp = @tempnam(sys_get_temp_dir(), 'sjvnmd');
        if ($tmp && @file_put_contents($tmp, json_encode($cache)) !== false) @rename($tmp, $cacheFile);
    }
})();
/** "Jul 2019": the month is as precise as a revision date needs to be */
function lib_month(?string $ymd): string { return $ymd ? date('M Y', strtotime($ymd . ' 12:00:00')) : ''; }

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
