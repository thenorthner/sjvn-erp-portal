<?php
if (!defined('DMS')) { http_response_code(404); exit; }

/*
 * Repository layer. Pages and the API get folders and documents ONLY through these functions; each one checks
 * object-level permission before returning anything. A missing object and a forbidden object both end in
 * dms_not_found() (404), and the refusal is written to the audit log.
 */

function dms_deny(string $action, string $type, string $id, ?string $wsId = null): void
{
    $u = dms_current_user();
    dms_audit($action, $type, $id, $wsId, 'denied');
    if ($u) dms_denied_watch($u['id']);
    dms_not_found();
}

function dms_fetch_folder(string $id): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_folders WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

function dms_fetch_doc(string $id): ?array
{
    global $conn;
    if (!dms_is_uuid($id)) return null;
    $st = $conn->prepare('SELECT * FROM dms_documents WHERE id = ?');
    $st->bind_param('s', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** True when the folder or any ancestor is in the recycle bin. */
function dms_folder_in_bin(array $folder): bool
{
    global $conn;
    $ids = array_values(array_filter(explode('/', $folder['path'])));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT 1 FROM dms_folders WHERE id IN ($in) AND deleted_at IS NOT NULL LIMIT 1");
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    return (bool) $st->get_result()->fetch_row();
}

/** Folder the user may act on with $need bits; 404 otherwise. */
function dms_folder_for(array $u, $id, int $need = DMS_P_VIEW, bool $allowDeleted = false): array
{
    $f = is_string($id) ? dms_fetch_folder($id) : null;
    if (!$f) dms_deny('access_folder', 'folder', is_string($id) ? mb_substr($id, 0, 64) : '?');
    if (!$allowDeleted && dms_folder_in_bin($f)) dms_not_found();
    $bits = dms_folder_perms($u, $f);
    if (($bits & $need) !== $need) dms_deny('access_folder', 'folder', $f['id'], $f['workspace_id']);
    $f['perms'] = $bits;
    return $f;
}

/** Document (and its folder) the user may act on with $need bits; 404 otherwise. */
function dms_doc_for(array $u, $id, int $need = DMS_P_VIEW, bool $allowDeleted = false): array
{
    $d = is_string($id) ? dms_fetch_doc($id) : null;
    if (!$d) dms_deny('access_document', 'document', is_string($id) ? mb_substr($id, 0, 64) : '?');
    $f = dms_fetch_folder($d['folder_id']);
    if (!$f || $f['workspace_id'] !== $d['workspace_id']) dms_not_found();
    if (!$allowDeleted && ($d['deleted_at'] !== null || dms_folder_in_bin($f))) dms_not_found();
    $bits = dms_doc_perms($u, $d, $f);
    if (($bits & $need) !== $need) dms_deny('access_document', 'document', $d['id'], $d['workspace_id']);
    $d['perms'] = $bits;
    $d['folder'] = $f;
    return $d;
}

function dms_ws_root(string $wsId): ?array
{
    global $conn;
    $st = $conn->prepare('SELECT * FROM dms_folders WHERE workspace_id = ? AND parent_id IS NULL LIMIT 1');
    $st->bind_param('s', $wsId);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** Breadcrumb from root to this folder: [[id, name], …]. The root shows as the workspace name. */
function dms_breadcrumb(array $folder): array
{
    global $conn;
    $ids = array_values(array_filter(explode('/', $folder['path'])));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT id, name FROM dms_folders WHERE workspace_id = ? AND id IN ($in) ORDER BY depth");
    $st->bind_param('s' . str_repeat('s', count($ids)), $folder['workspace_id'], ...$ids);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Folder listing: subfolders the user can VIEW (each checked; inheritance can be broken lower down) and documents.
 * Paginated; sorted by name, date or size.
 */
function dms_list_folder(array $u, array $folder, int $page = 1, string $sort = 'name', string $dir = 'asc', string $filter = ''): array
{
    global $conn, $DMS_CFG;
    $order = ['name' => 'name_lc', 'date' => 'updated_at', 'size' => 'size_bytes'][$sort] ?? 'name_lc';
    $dir = $dir === 'desc' ? 'DESC' : 'ASC';
    $lim = (int) $DMS_CFG['page_size'];
    $off = max(0, ($page - 1) * $lim);
    $like = '%' . addcslashes(mb_strtolower($filter), '%_\\') . '%';

    $st = $conn->prepare("SELECT id, name, created_at, inherit_perms, path, workspace_id, depth FROM dms_folders
                          WHERE workspace_id = ? AND parent_id = ? AND deleted_at IS NULL AND name_lc LIKE ? ORDER BY name_lc $dir");
    $st->bind_param('sss', $folder['workspace_id'], $folder['id'], $like);
    $st->execute();
    $folders = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $bits = dms_folder_perms($u, $c);
        if ($bits & DMS_P_VIEW) {
            $folders[] = ['id' => $c['id'], 'name' => $c['name'], 'created_at' => $c['created_at'],
                          'inherit_perms' => (int) $c['inherit_perms'], 'perms' => dms_perm_names($bits)];
        }
    }

    // R8: total and pages count only what this user may view. Pass 1 takes the few columns the permission check
    // needs for every match, in display order; pass 2 loads full rows for this page's ids only.
    $st = $conn->prepare("SELECT d.id, d.classification, d.status, d.owner_id, d.locked_by, d.workspace_id, d.folder_id
                          FROM dms_documents d WHERE d.workspace_id = ? AND d.folder_id = ? AND d.deleted_at IS NULL AND d.name_lc LIKE ?
                          ORDER BY d.$order $dir, d.id $dir");
    $st->bind_param('sss', $folder['workspace_id'], $folder['id'], $like);
    $st->execute();
    $visible = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        if (dms_doc_perms($u, $d, $folder) & DMS_P_VIEW) $visible[] = $d['id'];
    }
    $total = count($visible);
    $pageIds = array_slice($visible, $off, $lim);
    $rows = [];
    if ($pageIds) {
        $xcol = dms_doc_types_available() ? 'd.expires_on' : 'NULL AS expires_on';
        $marks = implode(',', array_fill(0, count($pageIds), '?'));
        $st = $conn->prepare("SELECT d.id, d.name, d.title, d.doc_number, d.doc_type, d.doc_date, d.tags, d.classification, d.status, $xcol,
                                     d.size_bytes, d.updated_at, d.owner_id, d.locked_by, d.workspace_id, d.folder_id, d.deleted_at,
                                     u.name AS owner_name, (SELECT MAX(version_no) FROM dms_versions v WHERE v.document_id = d.id) AS version_no
                              FROM dms_documents d LEFT JOIN users u ON u.id = d.owner_id
                              WHERE d.id IN ($marks) AND d.deleted_at IS NULL");
        $st->bind_param(str_repeat('s', count($pageIds)), ...$pageIds);
        $st->execute();
        $byId = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), null, 'id');
        foreach ($pageIds as $id) if (isset($byId[$id])) $rows[] = $byId[$id];
    }
    $docs = [];
    foreach ($rows as $d) {
        $bits = dms_doc_perms($u, $d, $folder);
        if (!($bits & DMS_P_VIEW)) continue;
        $d['perms'] = dms_perm_names($bits);
        $d['size'] = dms_bytes((int) $d['size_bytes']);
        $d['locked'] = $d['locked_by'] !== null;
        $d['locked_by_me'] = (int) $d['locked_by'] === $u['id'];
        $d['previewable'] = dms_previewable_ext(pathinfo($d['name'], PATHINFO_EXTENSION)) && in_array('PREVIEW', $d['perms'], true);
        $d['days_left'] = dms_days_left($d['expires_on']);
        unset($d['owner_id'], $d['locked_by'], $d['workspace_id'], $d['deleted_at']);
        $docs[] = $d;
    }
    return ['folders' => $folders, 'documents' => $docs, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $lim))];
}

/**
 * Search: name + metadata, ALWAYS permission-filtered per result. Only workspaces the user can read are queried,
 * so names from other workspaces never leave the database.
 */
const DMS_SEARCH_SCAN = 3000;
const DMS_SEARCH_RANK_MAX = 1000;   // files whose text matches, at most, for the words inside files to be ranked by relevance   // matching rows checked at most per search part, looking for 100 the person may see

function dms_search(array $u, string $q, ?string $wsId = null, array $filters = []): array
{
    global $conn;
    $q = trim($q);
    $type = $filters['type'] ?? null;            // a code from dms_doc_types()
    $exp  = $filters['expiring'] ?? null;        // '30', '90' (days from today) or 'expired'
    $year = $filters['year'] ?? null;            // the year of the document date (or of the upload, without one)
    $field = $filters['field'] ?? null;          // [key, words]: a field of the chosen type contains these words
    $filtered = $type !== null || $exp !== null || $year !== null || $field !== null;
    if (mb_strlen($q) < 2 && !$filtered) return [];
    $wsIds = array_column(dms_content_workspaces($u), 'id');
    if ($wsId !== null) $wsIds = in_array($wsId, $wsIds, true) ? [$wsId] : [];
    if (!$wsIds) return [];
    $in = implode(',', array_fill(0, count($wsIds), '?'));
    // type and expiry filters: applied in SQL, and on their own when no words were typed
    $fSql = '';
    $fArgs = [];
    if ($type !== null) { $fSql .= ' AND d.doc_type = ?'; $fArgs[] = dms_doc_types()[$type]['label']; }
    if ($exp !== null) {
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if ($exp === 'expired') { $fSql .= ' AND d.expires_on < ?'; $fArgs[] = $today; }
        else { $fSql .= ' AND d.expires_on >= ? AND d.expires_on <= ?'; $fArgs[] = $today; $fArgs[] = (new DateTimeImmutable($today))->modify('+' . (int) $exp . ' days')->format('Y-m-d'); }
    }
    if ($year !== null) {   // as ranges, not YEAR(…), so the date index (sql/029) can be used
        $fSql .= ' AND ((d.doc_date >= ? AND d.doc_date < ?) OR (d.doc_date IS NULL AND d.created_at >= ? AND d.created_at < ?))';
        array_push($fArgs, "$year-01-01", ($year + 1) . '-01-01', "$year-01-01 00:00:00", ($year + 1) . '-01-01 00:00:00');
    }
    if ($field !== null) {   // the key is checked against the type's fields by the caller: safe in a JSON path
        $fSql .= " AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(d.type_fields, ?))) LIKE ?";
        $fArgs[] = '$.' . $field[0];
        $fArgs[] = '%' . addcslashes(mb_strtolower($field[1]), '%_\\') . '%';
    }
    /* The permission check runs in PHP on each row (dms_doc_perms), so a page of matches can hold no file this
       person may see: someone with a few folders of a big department would get "nothing found" while their files
       sit further down. Matches are therefore read in batches until 100 visible results are found, the matches
       run out, or DMS_SEARCH_SCAN rows have been checked. */
    $out = [];
    $seen = [];
    $inBin = [];
    $want = 100;
    $emit = static function (array $d) use ($u, $q, &$out, &$seen, &$inBin, $want): bool {
        if (isset($seen[$d['id']])) return count($out) < $want;
        $seen[$d['id']] = true;
        $folder = ['id' => $d['folder_id'], 'workspace_id' => $d['workspace_id'], 'path' => $d['path'], 'inherit_perms' => $d['inherit_perms']];
        $inBin[$d['folder_id']] ??= dms_folder_in_bin($folder);
        if ($inBin[$d['folder_id']]) return true;
        $bits = dms_doc_perms($u, $d, $folder);
        if (!($bits & DMS_P_VIEW)) return true;
        $snippet = null;
        $page = null;
        if (!empty($d['_content'])) {
            if (!($bits & (DMS_P_PREVIEW | DMS_P_DOWNLOAD))) return true;   // no peeking at words of a file you cannot open
            [$snippet, $page] = dms_text_hit($d['id'], (string) $d['current_version_id'], $q);
        }
        $ws = dms_workspace($d['workspace_id']);
        $out[] = ['id' => $d['id'], 'workspace_id' => $d['workspace_id'], 'name' => $d['name'], 'title' => $d['title'], 'doc_number' => $d['doc_number'],
                  'classification' => $d['classification'], 'status' => $d['status'], 'size' => dms_bytes((int) $d['size_bytes']),
                  'updated_at' => $d['updated_at'], 'folder_id' => $d['folder_id'], 'folder_name' => $d['folder_name'],
                  'workspace' => $ws['project_code'] . ' / ' . $ws['department'], 'perms' => dms_perm_names($bits),
                  'match' => $snippet !== null ? 'content' : 'details', 'snippet' => $snippet,
                  'doc_type' => $d['doc_type'], 'expires_on' => $d['expires_on'] ?? null, 'days_left' => dms_days_left($d['expires_on'] ?? null),
                  'page' => $page, 'fields' => dms_search_fields_shown($d)];
        return count($out) < $want;
    };
    // runs $sql (ending in LIMIT ? OFFSET ?) batch by batch through $emit; returns how many rows matched in SQL
    $scan = static function (string $sql, array $args, int $batch, bool $content = false, int $max = DMS_SEARCH_SCAN) use ($conn, $emit): int {
        $rows = 0;
        for ($off = 0; $off < $max; $off += $batch) {
            $st = $conn->prepare($sql);
            $st->bind_param(str_repeat('s', count($args)) . 'ii', ...array_merge($args, [$batch, $off]));
            $st->execute();
            $got = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $rows += count($got);
            foreach ($got as $r) {
                if ($content) $r['_content'] = true;
                if (!$emit($r)) return $rows;
            }
            if (count($got) < $batch) break;
        }
        return $rows;
    };
    if (mb_strlen($q) < 2) {
        $scan("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id
               FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
               WHERE d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL $fSql
               ORDER BY " . ($exp !== null ? 'd.expires_on ASC' : 'd.updated_at DESC') . ", d.id LIMIT ? OFFSET ?",
              array_merge($wsIds, $fArgs), 300);
        return $out;
    }
    // 1. the full-text index (dms_bulk.sql): every word must match, as a word or the start of one ("turb" → turbine)
    $ft = dms_ft_query($q);
    $matched = 0;
    if ($ft !== null && dms_ft_available()) {
        $matched = $scan("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id,
                                 MATCH(" . dms_ft_columns() . ") AGAINST (? IN BOOLEAN MODE) AS score
                          FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
                          WHERE d.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                            AND MATCH(" . dms_ft_columns() . ") AGAINST (? IN BOOLEAN MODE) $fSql
                          ORDER BY score DESC, d.updated_at DESC, d.id LIMIT ? OFFSET ?",
                         array_merge([$ft], $wsIds, [$ft], $fArgs), 300);
    }
    /* The next parts look at every document of the person's departments. For someone in a third of all departments or
       more, reading the table once is about three times quicker than fetching each row through the department index,
       which the database would choose: COALESCE keeps it from doing so. */
    $all = (int) $conn->query('SELECT COUNT(*) FROM dms_workspaces')->fetch_row()[0];
    $inAll = (count($wsIds) * 3 >= $all ? "COALESCE(d.workspace_id, '')" : 'd.workspace_id') . " IN ($in)";
    // 1b. names with underscores: the index takes "2026_tender_notice" as one word, so "tender" does not find it there.
    //     Every word must start after something that is not a letter or digit, so "ring" does not bring "engineering".
    $words = dms_ft_words($q);
    if ($words && count($out) < $want && ($matched || count($words) > 1)) {   // else part 2 finds the one word anywhere
        $text = "CONCAT_WS(' ', d.name, d.title, d.doc_number, d.tags, d.doc_type" . (dms_fields_text_available() ? ', d.fields_text' : '') . (dms_description_available() ? ', d.description' : '') . ')';
        // the index misses a file only when one of the words comes right after an underscore: this quick test leaves few rows
        $wSql = ' AND (' . implode(' OR ', array_fill(0, count($words), "$text LIKE ?")) . ')';
        $wArgs = array_map(static fn($w) => "%\\_$w%", $words);
        if (count($words) > 1) foreach ($words as $w) { $wSql .= " AND $text REGEXP ?"; $wArgs[] = '(^|[^\\p{L}\\p{M}\\p{N}])' . $w; }
        $scan("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id
               FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
               WHERE $inAll AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                 $wSql $fSql
               ORDER BY d.updated_at DESC, d.id LIMIT ? OFFSET ?",
              array_merge($wsIds, $wArgs, $fArgs), 1000);
    }
    // 2. nothing there (short words, part of a word, a document number with symbols): the substring search
    $substring = static function (int $max) use ($scan, $q, $inAll, $fSql, $wsIds, $fArgs): void {
        $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
        $more = (dms_fields_text_available() ? ' OR LOWER(d.fields_text) LIKE ?' : '') . (dms_description_available() ? " OR LOWER(COALESCE(d.description,'')) LIKE ?" : '');
        $scan("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id
               FROM dms_documents d JOIN dms_folders f ON f.id = d.folder_id
               WHERE $inAll AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                 AND (d.name_lc LIKE ? OR LOWER(COALESCE(d.title,'')) LIKE ? OR LOWER(COALESCE(d.doc_number,'')) LIKE ?
                      OR LOWER(COALESCE(d.tags,'')) LIKE ? OR LOWER(COALESCE(d.doc_type,'')) LIKE ?$more) $fSql
               ORDER BY d.updated_at DESC, d.id LIMIT ? OFFSET ?",
              array_merge($wsIds, array_fill(0, 5 + substr_count($more, '?'), $like), $fArgs), $max > 300 ? 1000 : 300, false, $max);   // each batch reads the table again: few, large ones
    };
    if (!$matched) $substring(DMS_SEARCH_SCAN);
    // 3. words inside the file (dms_doc_text, Public and Internal files only): shown only to people who may open it.
    //    The text itself is not fetched here (a scanned file keeps up to DMS_INDEX_TEXT_MAX characters): only the few
    //    words around the hit, for the results shown (dms_text_hit)
    //    Ranking by relevance scores every matching text, which costs about half a second per 20,000 matches: a word
    //    found in most files ("turbine" at a hydro plant) is read unranked instead, which stops after the rows it needs.
    if (count($out) < $want && $ft !== null && dms_text_index_available()) {
        // counted over all texts, not this person's departments: on the full-text index alone the count stops at the
        // limit (tens of ms); a department condition would make it look at every match
        $st = $conn->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM dms_doc_text WHERE MATCH(body) AGAINST (? IN BOOLEAN MODE) LIMIT ' . (DMS_SEARCH_RANK_MAX + 1) . ') x');
        $st->bind_param('s', $ft);
        $st->execute();
        $rank = (int) $st->get_result()->fetch_row()[0] <= DMS_SEARCH_RANK_MAX;
        $scan("SELECT d.*, f.path, f.name AS folder_name, f.inherit_perms, f.depth, f.parent_id"
              . ($rank ? ', MATCH(t.body) AGAINST (? IN BOOLEAN MODE) AS score' : '') . "
               FROM dms_doc_text t JOIN dms_documents d ON d.id = t.document_id JOIN dms_folders f ON f.id = d.folder_id
               WHERE t.workspace_id IN ($in) AND d.deleted_at IS NULL AND f.deleted_at IS NULL
                 AND d.classification IN ('public','internal') AND t.version_id = d.current_version_id
                 AND MATCH(t.body) AGAINST (? IN BOOLEAN MODE) $fSql
               " . ($rank ? 'ORDER BY score DESC, d.id ' : '') . 'LIMIT ? OFFSET ?',
              array_merge($rank ? [$ft] : [], $wsIds, [$ft], $fArgs), 200, true);
    }
    // 4. the index found something, so part 2 was skipped: a number inside a longer one ("77881" in AB77881Z) is still
    //    missing, and so is everything when the files it found are closed to this person. Last, so that it never takes
    //    the place of a whole word. Hindi words too, for compounds ("निविदा" in "ईनिविदा"). Not for plain
    //    words, where it would only add noise ("ring" in "engineering").
    if ($matched && count($out) < $want && (!$out || preg_match('/[\p{N}\p{M}]/u', $q))) $substring($out ? 300 : DMS_SEARCH_SCAN);
    return $out;
}

/** Boolean-mode full-text query for $q: each word required, matched as a prefix. Null when no word can use the
    index (all shorter than innodb_ft_min_token_size or stopwords); the caller then uses the substring search.
    \p{M} keeps Hindi words whole: vowel signs and the halant are marks, not letters, and the index does not split there. */
function dms_ft_query(string $q): ?string
{
    $words = dms_ft_words($q);
    return $words ? implode(' ', array_map(static fn($w) => "+$w*", $words)) : null;
}

/** The words of $q the index can use: lower case, letters, marks and digits only, three characters or more, no stopword. */
function dms_ft_words(string $q): array
{
    static $stop = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it',
                    'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];
    $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY);
    $use = [];
    foreach (array_slice($words, 0, 12) as $w) {
        if (mb_strlen($w) < 3 || in_array($w, $stop, true)) continue;
        $use[] = $w;
    }
    return array_values(array_unique($use));
}

/** True when the document text table from dms_text.sql exists. */
function dms_text_index_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dms_doc_text' LIMIT 1")->fetch_row();
    return $ok;
}

/**
 * About 160 characters of a document's searchable text around the first word of $q found in it, and the page
 * (1-based) that word is on when the text keeps its page breaks (form feeds, dms/lib/textract.php for PDFs).
 * Found in the database: only the 170 characters come back, never the whole text (it can hold a million characters
 * of OCR). The text column's collation makes LOCATE ignore case. @return array{0:string,1:?int} [snippet, page]
 */
function dms_text_hit(string $docId, string $verId, string $q): array
{
    global $conn;
    $words = [];
    foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY) as $w) if (mb_strlen($w) >= 3) $words[] = $w;
    $words = array_slice(array_values(array_unique($words)), 0, 6);
    $pos = $words ? 'COALESCE(' . implode(', ', array_fill(0, count($words), 'NULLIF(LOCATE(?, body), 0)')) . ', 0)' : '0';
    $st = $conn->prepare("SELECT SUBSTRING(body, GREATEST(1, p - 60), 170) AS win, CHAR_LENGTH(body) AS len, p,
                                 IF(p > 0 AND LOCATE(?, body) > 0, 1 + CHAR_LENGTH(LEFT(body, p - 1)) - CHAR_LENGTH(REPLACE(LEFT(body, p - 1), ?, '')), NULL) AS page
                          FROM (SELECT body, $pos AS p FROM dms_doc_text WHERE document_id = ? AND version_id = ?) x");
    $ff = "\f";
    $args = array_merge([$ff, $ff], $words, [$docId, $verId]);
    $st->bind_param(str_repeat('s', count($args)), ...$args);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    if (!$r) return ['', null];
    $start = max(0, (int) $r['p'] - 61);   // 0-based, as many characters before the word as the snippet shows
    $s = trim(preg_replace('/\s+/u', ' ', (string) $r['win']));
    return [($start > 0 ? '…' : '') . $s . ((int) $r['len'] > $start + 170 ? '…' : ''), $r['page'] !== null ? (int) $r['page'] : null];
}

/** The filled fields of a document's type, as [label, value] pairs, for a search result (dates and money as typed). */
function dms_search_fields_shown(array $d): array
{
    $vals = json_decode((string) ($d['type_fields'] ?? ''), true);
    if (!is_array($vals) || !$vals || !function_exists('dms_doc_type_for_label')) return [];
    $t = dms_doc_type_for_label((string) $d['doc_type']);
    $out = [];
    foreach (($t['fields'] ?? []) as $f) {
        $v = $vals[$f['key']] ?? null;
        if ($v === null || $v === '' || !is_scalar($v)) continue;
        $out[] = [$f['label'], (string) $v];
        if (count($out) >= 4) break;
    }
    return $out;
}

/** The columns of the full-text index on documents: with the type field values (sql/028) and the description (sql/031)
    once those are applied. */
function dms_ft_columns(): string
{
    return 'd.name, d.title, d.doc_number, d.doc_type, d.tags' . (dms_ft_has('fields_text') ? ', d.fields_text' : '')
           . (dms_ft_has('description') ? ', d.description' : '');
}

/** True when $col is part of the full-text index ft_doc_meta. */
function dms_ft_has(string $col): bool
{
    global $conn;
    static $cols = null;
    $cols ??= array_column($conn->query("SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'dms_documents' AND index_name = 'ft_doc_meta'")->fetch_all(), 0);
    return in_array($col, $cols, true);
}

/** A posted description: plain text of at most 1,000 characters that keeps its line breaks; null when empty. */
function dms_description_clean($v): ?string
{
    if (!is_string($v)) return null;
    // control characters go, and those that turn the text around ("\u{202E}"), as in file names
    $v = (string) preg_replace('/[^\P{Cc}\n\t]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', str_replace(["\r\n", "\r"], "\n", $v));
    return trim(mb_substr(trim($v), 0, 1000)) ?: null;
}

/** True once sql/031 has given documents their description. */
function dms_description_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_documents' AND column_name = 'description' LIMIT 1")->fetch_row();
    return $ok;
}

function dms_fields_text_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_documents' AND column_name = 'fields_text' LIMIT 1")->fetch_row();
    return $ok;
}

/** True when the full-text index from dms_bulk.sql exists (checked once per request). */
function dms_ft_available(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) {
        $r = $conn->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'dms_documents' AND index_name = 'ft_doc_meta' LIMIT 1");
        $ok = (bool) $r->fetch_row();
    }
    return $ok;
}

/**
 * One change to the shape of a workspace's folder tree at a time (a move, a new folder). Each folder keeps its whole path,
 * worked out from the parent as it was read: without this, A moved into B while B moves into A left a loop nobody could
 * open, and a folder made inside one being moved kept the old path. Held until dms_tree_unlock() or the end of the
 * request; read the folders again after taking it. False when it could not be had within 15 seconds.
 */
function dms_tree_lock(string $wsId): bool
{
    global $conn;
    return (int) $conn->query("SELECT GET_LOCK('dms_tree_" . $conn->real_escape_string($wsId) . "', 15)")->fetch_row()[0] === 1;
}
function dms_tree_unlock(string $wsId): void
{
    global $conn;
    $conn->query("SELECT RELEASE_LOCK('dms_tree_" . $conn->real_escape_string($wsId) . "')");
}

/**
 * Makes a folder inside $parent (read again under the tree lock) and returns its id.
 * @throws DomainException 'gone' (the parent was deleted for good), 'depth' (too deep), 'busy'; mysqli_sql_exception 1062 when the name is taken
 */
function dms_folder_insert(array $parent, string $name, ?int $by): string
{
    global $conn, $DMS_CFG;
    if (!dms_tree_lock($parent['workspace_id'])) throw new DomainException('busy');
    try {
        $p = dms_fetch_folder($parent['id']);
        if (!$p) throw new DomainException('gone');
        $depth = (int) $p['depth'] + 1;
        if ($depth > (int) $DMS_CFG['max_folder_depth']) throw new DomainException('depth');
        $id = dms_uuid4();
        $path = $p['path'] . $id . '/';
        $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,?,?)');
        $st->bind_param('sssssii', $id, $p['workspace_id'], $p['id'], $name, $path, $depth, $by);
        $st->execute();
        return $id;
    } finally {
        dms_tree_unlock($parent['workspace_id']);
    }
}

/** Creates a workspace with its root folder and the department folder template. */
function dms_create_workspace(array $u, string $projectId, string $department, int $quota): string
{
    global $conn, $DMS_CFG;
    $wsId = dms_uuid4();
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('INSERT INTO dms_workspaces (id, project_id, department, quota_bytes) VALUES (?,?,?,?)');
        $st->bind_param('sssi', $wsId, $projectId, $department, $quota);
        $st->execute();
        $rootId = dms_uuid4();
        $path = '/' . $rootId . '/';
        $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,NULL,?,?,0,?)');
        $st->bind_param('ssssi', $rootId, $wsId, $department, $path, $u['id']);
        $st->execute();
        // the project's folder template (sql/028): folders, each with its checklist of document types
        $tpl = dms_folder_template_of($projectId);
        $types = function_exists('dms_doc_types') ? dms_doc_types() : [];
        $reqOk = function_exists('dms_findability_table') && dms_findability_table('dms_folder_requirements');
        foreach ($tpl as $name => $codes) {
            $fid = dms_uuid4();
            $fpath = $path . $fid . '/';
            $st = $conn->prepare('INSERT INTO dms_folders (id, workspace_id, parent_id, name, path, depth, created_by) VALUES (?,?,?,?,?,1,?)');
            $st->bind_param('sssssi', $fid, $wsId, $rootId, $name, $fpath, $u['id']);
            $st->execute();
            if (!$reqOk) continue;
            foreach ($codes as $c) {
                if (!isset($types[$c])) continue;   // a type turned off or not set up yet: no checklist entry
                $st = $conn->prepare('INSERT IGNORE INTO dms_folder_requirements (folder_id, type_code, created_by) VALUES (?,?,?)');
                $st->bind_param('ssi', $fid, $c, $u['id']);
                $st->execute();
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $wsId;
}

/** True once sql/028 has given projects their folder template column. */
function dms_folder_template_column(): bool
{
    global $conn;
    static $ok = null;
    if ($ok === null) $ok = (bool) $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_projects' AND column_name = 'folder_template' LIMIT 1")->fetch_row();
    return $ok;
}

/** The folders (name => checklist type codes) a new department of project $projectId starts with. */
function dms_folder_template_of(string $projectId): array
{
    global $conn, $DMS_CFG;
    $all = $DMS_CFG['folder_templates'] ?? [];
    $key = 'standard';
    $has = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'dms_projects' AND column_name = 'folder_template' LIMIT 1")->fetch_row();
    if ($has) {
        $st = $conn->prepare('SELECT folder_template FROM dms_projects WHERE id = ?');
        $st->bind_param('s', $projectId);
        $st->execute();
        $key = (string) ($st->get_result()->fetch_row()[0] ?? 'standard');
    }
    if (isset($all[$key]['folders'])) return $all[$key]['folders'];
    return array_fill_keys($DMS_CFG['folder_template'], []);
}

/** The folder templates for the admin screen: key => label. */
function dms_folder_template_labels(): array
{
    global $DMS_CFG;
    $out = [];
    foreach ($DMS_CFG['folder_templates'] ?? [] as $k => $t) $out[$k] = ['label' => $t['label'], 'folders' => array_keys($t['folders'])];
    return $out;
}

/** Folder ids in the subtree (including itself). */
function dms_subtree_ids(array $folder): array
{
    global $conn;
    $like = addcslashes($folder['path'], '%_\\') . '%';
    $st = $conn->prepare('SELECT id FROM dms_folders WHERE workspace_id = ? AND path LIKE ?');
    $st->bind_param('ss', $folder['workspace_id'], $like);
    $st->execute();
    return array_column($st->get_result()->fetch_all(), 0);
}

/* ── purge (recycle bin → gone for good) ──────────────────────────────────────────────────────────────────────
 * Every purge decides under row locks, inside the transaction that deletes, whether the object is STILL in the
 * recycle bin. A restore that commits first wins (the purge changes nothing); a restore that comes later blocks on
 * the lock and then finds the rows gone. Blobs are shredded only after the commit.
 */

/** Counters of the last dms_purge_document / dms_purge_folder call in this process (for audit details). */
function dms_purge_last_stats(?array $set = null): array
{
    static $last = ['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []];
    if ($set !== null) $last = $set;
    return $last;
}

/**
 * Inside an open transaction: locks and removes one document if the rule for $mode still holds.
 *   'self'   : the document itself is in the bin (and deleted before $olderThan when given)
 *   'folder' : its folder or an ancestor is in the bin
 *   'either' : one of the two
 * Returns null (nothing changed) or ['freed' => bytes, 'keys' => storage keys to shred after commit].
 */
function dms_purge_document_locked(mysqli $conn, string $docId, string $mode, ?string $olderThan = null): ?array
{
    // Only locking reads here: MariaDB's snapshot isolation refuses a locking read of a row changed after an earlier
    // plain read in the same transaction, and a plain read would also let us decide on stale data.
    $st = $conn->prepare('SELECT workspace_id, folder_id, legal_hold, (deleted_at IS NOT NULL AND (? IS NULL OR deleted_at < ?)) AS expired
                          FROM dms_documents WHERE id = ? FOR UPDATE');
    $st->bind_param('sss', $olderThan, $olderThan, $docId);
    $st->execute();
    $d = $st->get_result()->fetch_assoc();
    if (!$d || (int) $d['legal_hold'] === 1) return null;   // a held file is never purged

    $chainDeleted = false;
    if ($mode !== 'self') {
        // the folder and every ancestor, locked so a folder restore waits for this transaction
        $st = $conn->prepare('SELECT path FROM dms_folders WHERE id = ? FOR UPDATE');
        $st->bind_param('s', $d['folder_id']);
        $st->execute();
        $fr = $st->get_result()->fetch_row();
        if (!$fr) return null;
        $ids = array_values(array_filter(explode('/', (string) $fr[0])));
        if (!$ids) return null;
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $conn->prepare("SELECT id, deleted_at FROM dms_folders WHERE id IN ($in) FOR UPDATE");
        $st->bind_param(str_repeat('s', count($ids)), ...$ids);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $row) if ($row['deleted_at'] !== null) $chainDeleted = true;
    }
    $selfDeleted = (int) $d['expired'] === 1;
    $ok = match ($mode) { 'self' => $selfDeleted, 'folder' => $chainDeleted, default => $selfDeleted || $chainDeleted };
    if (!$ok) return null;

    $st = $conn->prepare('SELECT storage_key, size_bytes FROM dms_versions WHERE document_id = ? FOR UPDATE');
    $st->bind_param('s', $docId);
    $st->execute();
    $vers = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $freed = array_sum(array_map('intval', array_column($vers, 'size_bytes')));
    $rendKeys = function_exists('dms_rendition_keys') ? dms_rendition_keys($conn, $docId) : [];   // preview PDFs go with the versions
    $st = $conn->prepare('DELETE FROM dms_documents WHERE id = ?');   // versions cascade
    $st->bind_param('s', $docId);
    $st->execute();
    if ($st->affected_rows !== 1) throw new RuntimeException('document row not deleted');
    $st = $conn->prepare('UPDATE dms_workspaces SET used_bytes = IF(used_bytes >= ?, used_bytes - ?, 0) WHERE id = ?');
    $st->bind_param('iis', $freed, $freed, $d['workspace_id']);
    $st->execute();
    return ['freed' => $freed, 'keys' => array_merge(array_column($vers, 'storage_key'), $rendKeys)];
}

/**
 * Purges a document for good: blobs shredded, rows removed, space freed.
 * Re-checks under FOR UPDATE that the document is still in the recycle bin (or, with $viaFolder, that its folder
 * chain still is; with $olderThan, that it was deleted before that time). Otherwise returns 0 and changes nothing.
 * On success returns the bytes freed (at least 1, so 0 always means "not purged").
 * Legacy call form dms_purge_document(array $doc) is still accepted: purged if the document or its folder chain
 * is in the bin.
 */
function dms_purge_document(mysqli|array $conn, ?string $docId = null, bool $viaFolder = false, ?string $olderThan = null): int
{
    $mode = $viaFolder ? 'folder' : 'self';
    if (is_array($conn)) {
        $docId = (string) ($conn['id'] ?? '');
        $conn = $GLOBALS['conn'];
        $mode = 'either';
    }
    dms_purge_last_stats(['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []]);
    if ($docId === null || !dms_is_uuid($docId)) return 0;
    $conn->begin_transaction();
    try {
        $r = dms_purge_document_locked($conn, $docId, $mode, $olderThan);
        if ($r === null) { $conn->rollback(); return 0; }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    foreach ($r['keys'] as $k) dms_delete_blob($k);   // crypto-shred after the rows are gone
    dms_purge_last_stats(['documents' => 1, 'folders' => 0, 'freed' => $r['freed'], 'folder_ids' => []]);
    return max(1, $r['freed']);
}

/**
 * Purges a folder in the recycle bin with its whole subtree (every document, then the folders deepest first),
 * in one transaction with the top folder locked.
 * Returns -1 and changes nothing when the folder is no longer in the bin (restored), or was deleted at or after
 * $olderThanUtc (same clock as deleted_at). Returns 0 when the folder does not exist (already purged).
 * Otherwise returns the number of documents purged; dms_purge_last_stats() has folders and bytes freed.
 */
function dms_purge_folder(mysqli $conn, string $folderId, ?string $olderThanUtc = null): int
{
    dms_purge_last_stats(['documents' => 0, 'folders' => 0, 'freed' => 0, 'folder_ids' => []]);
    if (!dms_is_uuid($folderId)) return 0;
    $keys = [];
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('SELECT workspace_id, path, deleted_at, (deleted_at IS NOT NULL AND (? IS NULL OR deleted_at < ?)) AS expired
                              FROM dms_folders WHERE id = ? FOR UPDATE');
        $st->bind_param('sss', $olderThanUtc, $olderThanUtc, $folderId);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f) { $conn->rollback(); return 0; }
        if ((int) $f['expired'] !== 1) { $conn->rollback(); return -1; }

        $like = addcslashes($f['path'], '%_\\') . '%';
        $st = $conn->prepare('SELECT id FROM dms_folders WHERE workspace_id = ? AND path LIKE ? ORDER BY depth DESC, id FOR UPDATE');
        $st->bind_param('ss', $f['workspace_id'], $like);
        $st->execute();
        $order = array_column($st->get_result()->fetch_all(), 0);

        $in = implode(',', array_fill(0, count($order), '?'));
        $st = $conn->prepare("SELECT id FROM dms_documents WHERE folder_id IN ($in) ORDER BY id FOR UPDATE");
        $st->bind_param(str_repeat('s', count($order)), ...$order);
        $st->execute();
        $docIds = array_column($st->get_result()->fetch_all(), 0);

        $freed = 0;
        foreach ($docIds as $did) {
            $r = dms_purge_document_locked($conn, $did, 'folder');
            if ($r === null) throw new RuntimeException("document $did in the folder could not be purged");
            $freed += $r['freed'];
            array_push($keys, ...$r['keys']);
        }
        $del = $conn->prepare('DELETE FROM dms_folders WHERE id = ? AND workspace_id = ?');   // ACL rows cascade
        foreach ($order as $fid) { $del->bind_param('ss', $fid, $f['workspace_id']); $del->execute(); }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    foreach ($keys as $k) dms_delete_blob($k);
    dms_purge_last_stats(['documents' => count($docIds), 'folders' => count($order), 'freed' => $freed, 'folder_ids' => $order]);
    return count($docIds);
}

/* ── retention and legal hold ─────────────────────────────────────────────────────────────────────────────────
 * Legal hold: set on a live document by its Dept Admin with a reason; blocks delete, purge and new versions.
 * Retention: one org-wide rule per document type (keep N years from doc_date, else from created_at). A document
 * still inside its retention period cannot go to the recycle bin. Nothing is ever deleted automatically. */

/** The date (Y-m-d) until which the document must be kept, or null if no rule applies. */
function dms_retention_until(array $d): ?string
{
    global $conn;
    static $rules = null;
    if ($rules === null) {
        $rules = [];
        foreach ($conn->query('SELECT LOWER(doc_type), keep_years FROM dms_retention_rules')->fetch_all() as [$t, $y]) $rules[$t] = (int) $y;
    }
    $type = mb_strtolower(trim((string) ($d['doc_type'] ?? '')));
    if ($type === '' || !isset($rules[$type])) return null;
    $from = $d['doc_date'] ?: substr((string) $d['created_at'], 0, 10);
    return (new DateTimeImmutable($from))->modify('+' . $rules[$type] . ' years')->format('Y-m-d');
}

/** Why this document may not be deleted now, or null. */
function dms_delete_block(array $d): ?string
{
    if ((int) ($d['legal_hold'] ?? 0) === 1) return 'This file is under legal hold' . (($d['legal_hold_reason'] ?? '') !== '' ? ' (' . $d['legal_hold_reason'] . ')' : '') . '. The Dept Admin must lift the hold first.';
    $until = dms_retention_until($d);
    if ($until !== null && $until > date('Y-m-d')) return 'Files of type "' . $d['doc_type'] . '" must be kept until ' . date('j M Y', strtotime($until)) . ' (retention rule).';
    return null;
}

/** Why the folder subtree may not be deleted now (first blocking document), or null. */
function dms_folder_delete_block(array $folderIds): ?string
{
    global $conn;
    if (!$folderIds) return null;
    $in = implode(',', array_fill(0, count($folderIds), '?'));
    $st = $conn->prepare("SELECT name, doc_type, doc_date, created_at, legal_hold, legal_hold_reason FROM dms_documents
                          WHERE folder_id IN ($in) AND deleted_at IS NULL AND (legal_hold = 1 OR doc_type IS NOT NULL)");
    $st->bind_param(str_repeat('s', count($folderIds)), ...$folderIds);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $why = dms_delete_block($d);
        if ($why !== null) return '"' . $d['name'] . '": ' . $why;
    }
    return null;
}
