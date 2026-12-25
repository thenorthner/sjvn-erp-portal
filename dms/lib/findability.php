<?php
if (!defined('DMS')) { http_response_code(404); exit; }
/*
 * Findability for plant files (docs/dms-design.md 6.4b; tables in sql/028_dms_findability.sql):
 *   saved searches, the folder checklist (document types a folder should hold), related files suggested by a shared
 *   reference, and fields filled from a file's searchable text.
 * Every function answers only from what the person may already see.
 */
const DMS_SAVED_MAX = 30;   // saved searches per person

function dms_findability_table(string $t): bool
{
    global $conn;
    static $ok = [];
    if (!isset($ok[$t])) $ok[$t] = (bool) $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . $conn->real_escape_string($t) . "' LIMIT 1")->fetch_row();
    return $ok[$t];
}

/* ── saved searches ─────────────────────────────────────────────── */

/** The search parameters kept for a saved search: known keys only, short strings. */
function dms_saved_params(array $in): array
{
    $p = [];
    foreach (['q' => 100, 'type' => 8, 'expiring' => 8, 'year' => 4, 'field' => 40, 'value' => 100, 'scope' => 8] as $k => $max) {
        $v = is_string($in[$k] ?? null) ? trim(mb_substr($in[$k], 0, $max)) : '';
        if ($v !== '') $p[$k] = $v;
    }
    return $p;
}

function dms_saved_list(array $u): array
{
    global $conn;
    if (!dms_findability_table('dms_saved_searches')) return [];
    $st = $conn->prepare('SELECT id, name, params FROM dms_saved_searches WHERE user_id = ? ORDER BY name');
    $st->bind_param('i', $u['id']);
    $st->execute();
    return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'params' => json_decode($r['params'], true) ?: []],
                     $st->get_result()->fetch_all(MYSQLI_ASSOC));
}

/** @return string|null an error for the person, or null when saved */
function dms_saved_add(array $u, string $name, array $params): ?string
{
    global $conn;
    if (!dms_findability_table('dms_saved_searches')) return 'Saved searches are not set up yet (sql/028_dms_findability.sql).';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');   // null: not valid UTF-8
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) return 'Give the search a name of 2 to 80 characters.';
    $p = dms_saved_params($params);
    if (!$p) return 'There is nothing to save: search for something first.';
    // the limit counts new names only: saving again under a name already kept replaces that search
    $st = $conn->prepare('SELECT COUNT(*), SUM(name = ?) FROM dms_saved_searches WHERE user_id = ?');
    $st->bind_param('si', $name, $u['id']);
    $st->execute();
    [$have, $same] = $st->get_result()->fetch_row();
    if (!(int) $same && (int) $have >= DMS_SAVED_MAX) return 'You can keep up to ' . DMS_SAVED_MAX . ' saved searches. Remove one first.';
    $json = json_encode($p, JSON_UNESCAPED_UNICODE);
    $st = $conn->prepare('INSERT INTO dms_saved_searches (user_id, name, params) VALUES (?,?,?) ON DUPLICATE KEY UPDATE params = VALUES(params)');
    $st->bind_param('iss', $u['id'], $name, $json);
    $st->execute();
    return null;
}

function dms_saved_remove(array $u, int $id): bool
{
    global $conn;
    if (!dms_findability_table('dms_saved_searches')) return false;
    $st = $conn->prepare('DELETE FROM dms_saved_searches WHERE id = ? AND user_id = ?');
    $st->bind_param('ii', $id, $u['id']);
    $st->execute();
    return $st->affected_rows === 1;
}

/* ── fields filled from the file's searchable text ──────────────── */

/* words that come before a field's value on a scanned letter or certificate, by field key; a field without an entry
   here is looked for by its own label */
const DMS_FIELD_CUES = [
    'mdcc_no'      => ['MDCC No', 'MDCC Number', 'MDCC Ref', 'Dispatch Clearance No', 'Clearance Certificate No', 'MDCC'],
    'supplier'     => ['Supplier', 'Vendor', 'Manufacturer', 'Contractor', 'M/s'],
    'po_ref'       => ['P.O. No', 'PO No', 'Purchase Order No', 'Purchase Order', 'Order No', 'Contract No', 'LoA No', 'LOA No'],
    'material'     => ['Material', 'Equipment', 'Item', 'Description of Material', 'Description'],
    'issued_on'    => ['Date of Issue', 'Issue Date', 'Dated', 'Date'],
    'letter_no'    => ['Letter No', 'Ref No', 'Reference No', 'Our Ref', 'No.'],
    'issued_to'    => ['To', 'M/s', 'Contractor', 'Vendor'],
    'contract_ref' => ['Contract No', 'Contract Ref', 'LoA No', 'LOA No', 'Letter of Award', 'P.O. No', 'PO No'],
    'accepted_on'  => ['Date of Acceptance', 'Accepted on', 'Dated', 'Date'],
    'vendor'       => ['Vendor', 'Contractor', 'Supplier', 'M/s'],
    'bg_no'        => ['BG No', 'Guarantee No', 'Bank Guarantee No'],
    'reference_no' => ['Ref No', 'Reference No', 'Your Ref', 'Letter No'],
];

/** Reads a date written as 12.03.2026, 12/03/2026, 12-03-2026, 2026-03-12 or 12 March 2026; Y-m-d or null. */
function dms_parse_date(string $s): ?string
{
    if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $s, $m)) [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    elseif (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4}|\d{2})\b/', $s, $m)) [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    elseif (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?[\s.,-]+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*[\s.,-]+(\d{4})\b/i', $s, $m)) {
        $d = (int) $m[1]; $mo = 1 + (int) array_search(strtolower($m[2]), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true); $y = (int) $m[3];
    } else return null;
    if ($y < 100) $y += 2000;
    return checkdate($mo, $d, $y) && $y >= 1950 && $y <= 2100 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

/**
 * Values for the fields of type $code found in $text: the words after a cue ("MDCC No: 4521/2026") on the same line.
 * Suggestions only: the person checks them before saving. @return array<string,string> key => value
 */
function dms_fields_from_text(string $text, array $type): array
{
    $text = str_replace("\f", "\n", $text);
    $lines = preg_split('/\R/u', mb_substr($text, 0, 200000)) ?: [];
    $out = [];
    foreach ($type['fields'] as $f) {
        $cues = DMS_FIELD_CUES[$f['key']] ?? [];
        $cues[] = $f['label'];
        $val = null;
        foreach ($cues as $cue) {
            // a reference may follow its cue directly ("P.O. No. 4500012345"); anything else needs a colon or a dash
            $isRef = (bool) preg_match('/_(no|ref)$/', $f['key']);
            $sep = $isRef ? '\s*(?:number|no\.?)?\s*[:.\-–]?\s*' : '\s*[:\-–]\s*';
            // a short cue ("No.", "To") counts only at the start of a line: "PO No. 4500…" is not a letter number
            $rx = '/' . (mb_strlen($cue) <= 3 ? '^' : '(?:^|[^\p{L}\p{M}])') . preg_quote($cue, '/') . $sep . '(.+)$/iu';
            foreach ($lines as $li => $line) {
                $rest = null;
                if (preg_match($rx, trim($line), $m)) $rest = trim($m[1], " \t:.-–,;");
                elseif (!$isRef && $f['kind'] === 'text' && preg_match('/^' . preg_quote($cue, '/') . '\s*[:,]?$/iu', trim($line))) {
                    // the cue alone on its line ("To"): the value is the next line with words on it
                    for ($k = $li + 1; $k < min(count($lines), $li + 3); $k++) if (trim($lines[$k]) !== '') { $rest = trim($lines[$k], " \t:.-–,;"); break; }
                }
                if ($rest === null) continue;
                if ($rest === '') continue;
                if ($f['kind'] === 'date') { $val = dms_parse_date($rest); }
                elseif ($f['kind'] === 'number' || $f['kind'] === 'money') { $val = preg_match('/[\d,]+(?:\.\d+)?/', $rest, $n) ? str_replace(',', '', $n[0]) : null; }
                elseif ($f['kind'] === 'select') {
                    foreach ($f['options'] ?? [] as $o) if (stripos($rest, $o) !== false) { $val = $o; break; }
                } elseif ($isRef) {
                    // a reference: the first word after the cue, and only if it has a digit ("MDCC for the transformer" has none)
                    $tok = rtrim((string) strtok($rest, " \t,;"), '.');
                    $val = preg_match('/^[A-Z0-9][A-Z0-9\/\-.]{1,60}$/i', $tok) && preg_match('/\d/', $tok) ? $tok : null;
                } else {
                    $val = mb_substr(preg_replace('/\s{2,}.*$/u', '', preg_replace('/^M\/s\.?\s*/i', '', $rest)), 0, 120);   // a name: up to a wide gap
                }
                if ($val !== null && $val !== '') break 2;
                $val = null;
            }
        }
        if ($val !== null) $out[$f['key']] = $val;
    }
    return $out;
}

/** Suggestions for document $d (its current version's searchable text) and type $code; [] when there is no text. */
function dms_type_suggest(array $d, string $code): array
{
    global $conn;
    $t = dms_doc_types()[$code] ?? null;
    if (!$t || !in_array($d['classification'], ['public', 'internal'], true)) return [];
    $st = $conn->prepare('SELECT body FROM dms_doc_text WHERE document_id = ? AND version_id = ?');
    $st->bind_param('ss', $d['id'], $d['current_version_id']);
    $st->execute();
    $row = $st->get_result()->fetch_row();
    return $row ? dms_fields_from_text((string) $row[0], $t) : [];
}

/* ── the folder checklist: document types a folder (and the folders inside it) should hold ── */

/** The checklist of $folder for $u: each required type with how many files of it are here, counting only files $u
    may see. Inherited lists are not used: each folder has its own. */
function dms_checklist(array $u, array $folder): array
{
    global $conn;
    if (!dms_findability_table('dms_folder_requirements')) return ['items' => [], 'can_edit' => false];
    $st = $conn->prepare('SELECT r.type_code, t.label FROM dms_folder_requirements r JOIN dms_doc_types t ON t.code = r.type_code WHERE r.folder_id = ? ORDER BY t.sort, t.label');
    $st->bind_param('s', $folder['id']);
    $st->execute();
    $req = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $items = [];
    if ($req) {
        $count = array_fill_keys(array_column($req, 'label'), 0);
        // files of those types in this folder and the ones below, each checked for VIEW like a listing
        $in = implode(',', array_fill(0, count($req), '?'));
        $like = addcslashes((string) $folder['path'], '%_\\') . '%';
        $st = $conn->prepare("SELECT d.*, f.path, f.inherit_perms FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                              WHERE d.workspace_id = ? AND f.path LIKE ? AND d.deleted_at IS NULL AND f.deleted_at IS NULL AND d.doc_type IN ($in)");
        $args = array_merge([$folder['workspace_id'], $like], array_column($req, 'label'));
        $st->bind_param(str_repeat('s', count($args)), ...$args);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
            $fo = ['id' => $d['folder_id'], 'workspace_id' => $d['workspace_id'], 'path' => $d['path'], 'inherit_perms' => $d['inherit_perms']];
            if (dms_folder_in_bin($fo) || !(dms_doc_perms($u, $d, $fo) & DMS_P_VIEW)) continue;
            $count[$d['doc_type']]++;
        }
        foreach ($req as $r) $items[] = ['code' => $r['type_code'], 'label' => $r['label'], 'count' => $count[$r['label']]];
    }
    return ['items' => $items, 'can_edit' => dms_ws_role($u, $folder['workspace_id']) === 'dept_admin'];
}

/** Sets the checklist of $folder (Dept Admin only, checked by the caller). @return string[] the codes kept */
function dms_checklist_set(array $u, array $folder, array $codes): array
{
    global $conn;
    $types = dms_doc_types();
    $codes = array_values(array_unique(array_filter(array_map('strval', array_filter($codes, 'is_scalar')), static fn($c) => isset($types[$c]))));
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('DELETE FROM dms_folder_requirements WHERE folder_id = ?');
        $st->bind_param('s', $folder['id']);
        $st->execute();
        $st = $conn->prepare('INSERT INTO dms_folder_requirements (folder_id, type_code, created_by) VALUES (?,?,?)');
        foreach ($codes as $c) { $st->bind_param('ssi', $folder['id'], $c, $u['id']); $st->execute(); }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    dms_audit('checklist_set', 'folder', $folder['id'], $folder['workspace_id'], 'success', $codes ? implode(', ', $codes) : '(none)');
    return $codes;
}

/** Every folder of workspace $wsId with a checklist and what it still lacks (Dept Admin only, checked by the caller). */
function dms_checklist_gaps(array $u, string $wsId): array
{
    global $conn;
    if (!dms_findability_table('dms_folder_requirements')) return [];
    $st = $conn->prepare('SELECT DISTINCT f.* FROM dms_folder_requirements r JOIN dms_folders f ON f.id = r.folder_id
                          WHERE f.workspace_id = ? AND f.deleted_at IS NULL ORDER BY f.path');
    $st->bind_param('s', $wsId);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        if (dms_folder_in_bin($f)) continue;
        $c = dms_checklist($u, $f);
        $missing = array_values(array_map(static fn($i) => $i['label'], array_filter($c['items'], static fn($i) => $i['count'] === 0)));
        $out[] = ['folder_id' => $f['id'], 'name' => $f['name'], 'required' => count($c['items']), 'missing' => $missing];
    }
    return $out;
}

/* ── related files suggested by a shared reference (a PO, a contract, an MDCC number) ── */

/** The reference values of $d worth looking for elsewhere: [label, value] pairs, the longest first. */
function dms_doc_refs(array $d): array
{
    $vals = json_decode((string) ($d['type_fields'] ?? ''), true);
    $t = function_exists('dms_doc_type_for_label') ? dms_doc_type_for_label((string) ($d['doc_type'] ?? '')) : null;
    $refs = [];
    foreach (($t['fields'] ?? []) as $f) {
        $v = is_array($vals) ? trim((string) ($vals[$f['key']] ?? '')) : '';
        if ($f['kind'] === 'text' && preg_match('/(_ref|_no|reference)/', $f['key']) && mb_strlen($v) >= 4 && preg_match('/\d/', $v)) $refs[$v] = [$f['label'], $v];
    }
    $num = trim((string) ($d['doc_number'] ?? ''));
    if (mb_strlen($num) >= 4 && !isset($refs[$num])) $refs[$num] = ['Document number', $num];
    return array_slice(array_values($refs), 0, 4);
}

/** All the type field values of document $id as one string (the search result shows only the first few). */
function dms_doc_field_values(string $id): string
{
    global $conn;
    $st = $conn->prepare('SELECT type_fields FROM dms_documents WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    $v = json_decode((string) ($st->get_result()->fetch_row()[0] ?? ''), true);
    return is_array($v) ? implode(' ', array_filter($v, 'is_scalar')) : '';
}

/**
 * Files $u may see that carry one of $d's references (in their number, fields, name, title or words) and are not
 * linked to $d yet. @return list<array{doc: array, because: string}>
 */
function dms_link_suggest(array $u, array $d): array
{
    $linked = [$d['id'] => true];
    if (function_exists('dms_links_available') && dms_links_available()) {
        foreach (dms_link_list($u, $d) as $l) $linked[$l['doc']['id'] ?? ''] = true;
    }
    $out = [];
    foreach (dms_doc_refs($d) as [$label, $value]) {
        $needle = mb_strtolower($value);
        foreach (dms_search($u, $value) as $r) {
            if (isset($linked[$r['id']]) || isset($out[$r['id']])) continue;
            $hay = mb_strtolower(implode(' ', [$r['name'], $r['title'] ?? '', $r['doc_number'] ?? '', $r['snippet'] ?? '', dms_doc_field_values($r['id'])]));
            if (!str_contains($hay, $needle)) continue;
            $out[$r['id']] = ['doc' => ['id' => $r['id'], 'name' => $r['name'], 'title' => $r['title'] ?? null, 'doc_number' => $r['doc_number'] ?? null,
                                        'doc_type' => $r['doc_type'] ?? null, 'workspace' => $r['workspace'], 'workspace_id' => $r['workspace_id'], 'folder_id' => $r['folder_id'],
                                        'classification' => $r['classification']],
                              'because' => $label . ': ' . $value];
            if (count($out) >= 8) break 2;
        }
    }
    return array_values($out);
}
