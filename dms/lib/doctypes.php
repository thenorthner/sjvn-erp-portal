<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Document types, automatic document numbers and type-specific fields (tables: sql/015_dms_doc_types.sql).
 *
 *   - A type (Drawing, Contract, Bank guarantee, ...) has a short code and its own fields (dms_doc_types.fields).
 *   - When a document is given a type for the first time it gets the next number of its series:
 *       SJVN/<project code>/<department code>/<type code>/<year, IST>/<running number, 4 digits>
 *     The running number comes from dms_doc_counters with one atomic statement, so two people saving at the same
 *     moment never get the same number; a unique key on dms_documents.auto_number is the second guard.
 *   - A number, once given, never changes. Only the Dept Admin may later correct the type of a numbered document.
 *   - A date field marked "expiry" is copied into dms_documents.expires_on (the Expiring filter and
 *     dms/cli/expiry_reminders.php).
 * Everything here is validated on the server; the browser form is a convenience.
 */

const DMS_NUMBER_PREFIX = 'SJVN';
const DMS_FIELD_KINDS = ['text', 'number', 'money', 'date', 'select'];

/** True once sql/015_dms_doc_types.sql has been applied. */
function dms_doc_types_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $r = $conn->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_documents' AND column_name = 'numbered_at'");
        $ok = (int) $r->fetch_row()[0] === 1;
    }
    return $ok;
}

/** Active types keyed by code, in display order, with their fields decoded. */
function dms_doc_types(): array
{
    global $conn;
    static $types = null;
    if ($types !== null) return $types;
    $types = [];
    if (!dms_doc_types_available()) return $types;
    foreach ($conn->query('SELECT code, label, fields FROM dms_doc_types WHERE active = 1 ORDER BY sort, label')->fetch_all(MYSQLI_ASSOC) as $t) {
        $fields = json_decode((string) $t['fields'], true);
        $clean = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            if (!is_array($f) || !isset($f['key'], $f['label']) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) $f['key'])) continue;
            $kind = in_array($f['kind'] ?? 'text', DMS_FIELD_KINDS, true) ? $f['kind'] : 'text';
            $clean[] = ['key' => $f['key'], 'label' => (string) $f['label'], 'kind' => $kind,
                        'options' => $kind === 'select' ? array_values(array_map('strval', (array) ($f['options'] ?? []))) : null,
                        'required' => !empty($f['required']), 'expiry' => $kind === 'date' && !empty($f['expiry'])];
        }
        $types[$t['code']] = ['code' => $t['code'], 'label' => $t['label'], 'fields' => $clean];
    }
    return $types;
}

/** The type whose label is $label (dms_documents.doc_type), or null for no type / a free-text type. */
function dms_doc_type_for_label(?string $label): ?array
{
    if ($label === null || $label === '') return null;
    foreach (dms_doc_types() as $t) if (mb_strtolower($t['label']) === mb_strtolower($label)) return $t;
    return null;
}

/**
 * The department code of a workspace for document numbers. Stored in dms_workspaces.dept_code; when empty one is
 * made from the department name (initials of a multi-word name, else its first three letters) and saved.
 */
function dms_dept_code(array $ws): string
{
    global $conn;
    $code = strtoupper(trim((string) ($ws['dept_code'] ?? '')));
    if ($code !== '') return $code;
    $words = preg_split('/[^A-Za-z0-9]+/', (string) $ws['department'], -1, PREG_SPLIT_NO_EMPTY);
    $words = array_values(array_filter($words, static fn($w) => !in_array(strtolower($w), ['and', 'of', 'the', 'for'], true)));
    if (!$words) $code = 'GEN';
    elseif (count($words) === 1) $code = strtoupper(substr($words[0], 0, 3));
    else $code = strtoupper(implode('', array_map(static fn($w) => $w[0], array_slice($words, 0, 4))));
    $st = $conn->prepare('UPDATE dms_workspaces SET dept_code = ? WHERE id = ? AND dept_code IS NULL');
    $st->bind_param('ss', $code, $ws['id']);
    $st->execute();
    return $code;
}

/** The current year in India (numbers are given by the Indian calendar year). */
function dms_number_year(): int
{
    return (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y');
}

/** What the next number of a series would look like, with #### for the running number (shown in the form). */
function dms_number_pattern(array $ws, string $typeCode): string
{
    $proj = strtoupper(preg_replace('/[^A-Za-z0-9&-]/', '', (string) $ws['project_code']));
    return DMS_NUMBER_PREFIX . '/' . $proj . '/' . dms_dept_code($ws) . '/' . $typeCode . '/' . dms_number_year() . '/####';
}

/**
 * Takes the next running number of the series and returns the full document number. Call inside the transaction
 * that also writes it to the document, so a failed save gives the number back (InnoDB rolls the counter back too).
 */
function dms_next_number(array $ws, string $typeCode): string
{
    global $conn;
    $year = dms_number_year();
    $dept = dms_dept_code($ws);
    // insert 1, or add 1 to the stored value; LAST_INSERT_ID(expr) hands the new value back on this connection only
    $st = $conn->prepare('INSERT INTO dms_doc_counters (project_id, dept_code, type_code, year, last_no) VALUES (?, ?, ?, ?, LAST_INSERT_ID(1))
                          ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)');
    $st->bind_param('sssi', $ws['project_id'], $dept, $typeCode, $year);
    $st->execute();
    $n = (int) $conn->query('SELECT LAST_INSERT_ID()')->fetch_row()[0];
    return str_replace('####', str_pad((string) $n, 4, '0', STR_PAD_LEFT), dms_number_pattern($ws, $typeCode));
}

/**
 * Checks the posted values of a type's fields. Unknown keys are dropped. Returns [values, expires_on, errors]:
 * values is the object to store (only non-empty fields), errors maps a field key to a message.
 */
function dms_type_fields_clean(array $type, array $in): array
{
    $out = [];
    $errors = [];
    $expires = null;
    foreach ($type['fields'] as $f) {
        $raw = $in[$f['key']] ?? '';
        if ($raw !== null && !is_scalar($raw)) { $errors[$f['key']] = $f['label'] . ' is not valid.'; continue; }   // a list is not "empty"
        $v = trim((string) $raw);
        if ($v === '') {
            if ($f['required']) $errors[$f['key']] = $f['label'] . ' is required for a ' . mb_strtolower($type['label']) . '.';
            continue;
        }
        switch ($f['kind']) {
            case 'date':
                $ok = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
                      && $v >= '1950-01-01' && $v <= '2100-12-31';
                if (!$ok) { $errors[$f['key']] = $f['label'] . ' is not a valid date.'; continue 2; }
                break;
            case 'money':
            case 'number':
                $n = str_replace([',', ' ', '₹'], '', $v);
                if (!preg_match($f['kind'] === 'money' ? '/^\d{1,15}(\.\d{1,2})?$/' : '/^-?\d{1,15}(\.\d{1,4})?$/', $n)) {
                    $errors[$f['key']] = $f['label'] . ($f['kind'] === 'money' ? ' must be an amount in rupees, for example 1250000.50.' : ' must be a number.');
                    continue 2;
                }
                $v = $n;
                break;
            case 'select':
                if (!in_array($v, $f['options'] ?? [], true)) { $errors[$f['key']] = 'Choose one of the listed values for ' . $f['label'] . '.'; continue 2; }
                break;
            default:
                if (mb_strlen($v) > 200) { $errors[$f['key']] = $f['label'] . ' can be at most 200 characters.'; continue 2; }
                if (preg_match('/[\x00-\x1F\x7F]/u', $v)) { $errors[$f['key']] = $f['label'] . ' contains characters that are not allowed.'; continue 2; }
        }
        $out[$f['key']] = $v;
        if ($f['expiry']) $expires = $v;
    }
    // a contract that ends before it starts, and the like
    if (isset($out['start_date'], $out['end_date']) && $out['end_date'] < $out['start_date']) $errors['end_date'] = 'The end date is before the start date.';
    if (isset($out['valid_until'], $out['claim_until']) && $out['claim_until'] < $out['valid_until']) $errors['claim_until'] = 'The claim period cannot end before the guarantee does.';
    return [$out, $expires, $errors];
}

/** The stored field values of a document, decoded (an empty array when there are none). */
function dms_type_fields_of(array $d): array
{
    $v = json_decode((string) ($d['type_fields'] ?? ''), true);
    return is_array($v) ? $v : [];
}

/** Days from today (IST) to $date: negative when it has passed. Null without a date. */
function dms_days_left(?string $date): ?int
{
    if ($date === null || $date === '') return null;
    $tz = new DateTimeZone('Asia/Kolkata');
    $today = new DateTimeImmutable('today', $tz);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    if (!$d) return null;
    return (int) $today->diff($d)->format('%r%a');
}
