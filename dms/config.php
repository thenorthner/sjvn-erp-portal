<?php
/* DMS configuration. Every value can be set by an environment variable; nothing secret lives in this file.
   Optional overrides for one machine go in dms/config.local.php (returns an array, merged over these). */
if (!defined('DMS')) { http_response_code(404); exit; }

$env = static function (string $k, $default) {
    $v = getenv($k);
    return ($v === false || $v === '') ? $default : $v;
};

$cfg = [
    // Encrypted file blobs and the key file live OUTSIDE the web root.
    'storage_dir'      => $env('DMS_STORAGE_DIR', dirname(__DIR__, 2) . '/sjvn_dms_storage'),
    // Key-encryption key: base64 of 32 random bytes in DMS_MASTER_KEY, or a file holding it (DMS_KEY_FILE).
    // In production this comes from the KMS/HSM; see docs/dms-design.md.
    'master_key_b64'   => $env('DMS_MASTER_KEY', ''),
    'key_file'         => $env('DMS_KEY_FILE', dirname(__DIR__, 2) . '/sjvn_dms_keys/master.key'),   // NOT inside storage_dir: back them up separately
    // Key management (dms/lib/keys.php, docs/dms-design.md 6.14). key_active: the key that wraps new file keys
    // (k1, k2, … local; v:<name> a HashiCorp Vault Transit key, which may sit on an HSM). Empty = keyring.json, then k1.
    // Where verify_audit.php writes the audit head after each run (6.16). Put it on another machine or a
    // write-once share; ship it to the SIEM. Empty = no anchors.
    'audit_anchor_file' => $env('DMS_AUDIT_ANCHOR_FILE', dirname(__DIR__, 2) . '/sjvn_dms_anchors/audit-heads.log'),
    // Two-person approval (6.18): a Super Admin's Project Admin / Auditor grant, and turning on Project Admin reading,
    // wait for a second Super Admin. Switch off only while the organisation has a single Super Admin (11.1).
    'two_person'       => filter_var($env('DMS_TWO_PERSON', 'true'), FILTER_VALIDATE_BOOLEAN),
    'key_active'       => $env('DMS_KEY_ACTIVE', ''),
    // PEM bundle of the roots (and intermediates) a PDF signer's certificate must chain to: the CCA India roots and the
    // licensed CAs (6.20). Empty: signatures are still checked, but the signer is shown as not confirmed.
    'dsc_ca_file'      => $env('DMS_DSC_CA_FILE', ''),
    'dsc_max_mb'       => max(1, (int) $env('DMS_DSC_MAX_MB', '50')),
    'signing_key'      => $env('DMS_SIGNING_KEY', ''),   // local key that signs the audit chain, anchors and seals (6.19); else keyring.json, else k1
    'master_key_wrapped_file' => $env('DMS_MASTER_KEY_WRAPPED_FILE', ''),   // k1 kept wrapped by Vault instead of in the key file
    'vault_addr'       => $env('DMS_VAULT_ADDR', ''),                      // https://vault.sjvn.local:8200
    'vault_token'      => $env('DMS_VAULT_TOKEN', ''),
    'vault_token_file' => $env('DMS_VAULT_TOKEN_FILE', ''),                // preferred: a file only the PHP user can read
    'vault_mount'      => $env('DMS_VAULT_MOUNT', 'transit'),
    'vault_namespace'  => $env('DMS_VAULT_NAMESPACE', ''),
    'vault_ca_file'    => $env('DMS_VAULT_CA_FILE', ''),

    'max_upload_bytes' => (int) $env('DMS_MAX_UPLOAD_MB', 500) * 1024 * 1024,   // the browser sends anything larger than one chunk in chunks
    'max_folder_depth' => (int) $env('DMS_MAX_FOLDER_DEPTH', 8),
    'recycle_days'     => (int) $env('DMS_RECYCLE_DAYS', 30),
    'idle_timeout_s'   => (int) $env('DMS_IDLE_TIMEOUT_MIN', 15) * 60,
    'page_size'        => max(10, min(500, (int) $env('DMS_PAGE_SIZE', '100'))),
    'zip_uncompressed_cap' => 1024 * 1024 * 1024,  // zip-bomb guard for Office files

    // Antivirus: 'clamd' (clamdscan), 'clamscan', or 'none'. With av_required=true a file that could not be
    // scanned stays "scanning" and can never be opened. Only switch av_required off on a developer machine.
    'av_engine'        => $env('DMS_AV_ENGINE', 'clamd'),
    'av_required'      => filter_var($env('DMS_AV_REQUIRED', 'true'), FILTER_VALIDATE_BOOLEAN),

    // Rate limit and anomaly alert: more downloads than this in the window → blocked and logged.
    'dl_limit'         => (int) $env('DMS_DOWNLOAD_LIMIT', 60),
    'dl_window_s'      => (int) $env('DMS_DOWNLOAD_WINDOW_S', 600),
    // Restricted files: people with view rights (not the Dept Admin) see server-rendered page images with a
    // watermark naming them, never the file itself. Font: any TTF; the first one found is used.
    'restricted_view'  => $env('DMS_RESTRICTED_VIEW', 'true') !== 'false',
    'view_page_limit'  => (int) $env('DMS_VIEW_PAGE_LIMIT', 150),   // page images per user per dl_window_s
    'watermark_fonts'  => array_values(array_filter([$env('DMS_WATERMARK_FONT', ''), '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                                                     '/usr/share/fonts/dejavu/DejaVuSans.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf'])),
    'denied_alert'     => 10,                       // this many denied attempts in the window → alert row

    'break_glass_hours'=> 2,

    // Email and scanner intake (dms/lib/intake.php, dms/cli/intake.php). Empty intake_dir = <storage_dir>/intake.
    // The mail server delivers mail for intake_address ({token} = the channel's token) into <intake_dir>/mail/new (Maildir).
    // intake_authserv_id: the authserv-id our own receiving mail server writes in Authentication-Results. Empty = every
    // email is refused, because the sender cannot be confirmed.
    'intake_dir'       => $env('DMS_INTAKE_DIR', ''),
    'intake_address'   => $env('DMS_INTAKE_ADDRESS', 'dms+{token}@sjvn.nic.in'),
    'intake_authserv_id' => $env('DMS_INTAKE_AUTHSERV', ''),
    'intake_mail_max_mb' => (int) $env('DMS_INTAKE_MAIL_MAX_MB', 25),
    'intake_settle_s'  => (int) $env('DMS_INTAKE_SETTLE_S', 30),   // a scanned file untouched this long is complete
    // Scale (docs/dms-operations.md): text index workers that may read files at once (one per CPU core given to OCR),
    // per-person limits on heavy actions (per minute; 0 = no limit), and the health check's alert levels
    'text_workers'     => (int) $env('DMS_TEXT_WORKERS', 1),
    'rate_limits'      => [
        'search'       => (int) $env('DMS_RATE_SEARCH', 60),        // searches
        'type_suggest' => (int) $env('DMS_RATE_SUGGEST', 30),       // "Fill from the file's text"
        'upload_start' => (int) $env('DMS_RATE_UPLOAD', 120),       // files started
        'link_suggest' => (int) $env('DMS_RATE_RELATED', 60),       // "Maybe related" (searches for each reference)
        // single downloads, previews and ZIPs already have their own limit (dl_limit files per dl_window_s), and a
        // person gets one ZIP at a time (dms_api.php download_zip)
    ],
    'health_disk_pct'  => (int) $env('DMS_HEALTH_DISK_PCT', 80),    // storage disk use that raises an alert
    'health_backlog'   => (int) $env('DMS_HEALTH_BACKLOG', 500),    // files waiting for their text that raises an alert
    'folder_template'  => ['Contracts', 'Drawings', 'Approvals', 'Correspondence', 'MoMs'],
    // Folders a new department starts with, by kind of project (dms_projects.folder_template), each with the
    // document types its checklist asks for (dms_folder_requirements). 'standard' is the list above.
    'folder_templates' => [
        'standard' => ['label' => 'Standard office', 'folders' => [
            'Contracts' => ['CON'], 'Drawings' => ['DRG'], 'Approvals' => [], 'Correspondence' => ['LTR'], 'MoMs' => ['MOM'],
        ]],
        'hydro' => ['label' => 'Hydro power plant', 'folders' => [
            'Contracts and LoAs' => ['CON'], 'MDCC' => ['MDCC'], 'Acceptance letters' => ['ACPT'], 'Drawings' => ['DRG'],
            'Bank guarantees' => ['BG'], 'Inspection and test reports' => ['RPT'], 'Statutory clearances' => ['CERT'],
            'Correspondence' => ['LTR'], 'MoMs' => ['MOM'],
        ]],
        'solar' => ['label' => 'Solar project', 'folders' => [
            'Contracts and LoAs' => ['CON'], 'MDCC' => ['MDCC'], 'Acceptance letters' => ['ACPT'], 'Drawings and layouts' => ['DRG'],
            'Bank guarantees' => ['BG'], 'Commissioning and test reports' => ['RPT'], 'Land and statutory clearances' => ['CERT'],
            'Correspondence' => ['LTR'], 'MoMs' => ['MOM'],
        ]],
        'wind' => ['label' => 'Wind project', 'folders' => [
            'Contracts and LoAs' => ['CON'], 'MDCC' => ['MDCC'], 'Acceptance letters' => ['ACPT'], 'Drawings' => ['DRG'],
            'Bank guarantees' => ['BG'], 'Commissioning and test reports' => ['RPT'], 'Correspondence' => ['LTR'], 'MoMs' => ['MOM'],
        ]],
        'transmission' => ['label' => 'Transmission line', 'folders' => [
            'Contracts and LoAs' => ['CON'], 'MDCC' => ['MDCC'], 'Acceptance letters' => ['ACPT'], 'Route and tower drawings' => ['DRG'],
            'Bank guarantees' => ['BG'], 'Forest and statutory clearances' => ['CERT'], 'Correspondence' => ['LTR'], 'MoMs' => ['MOM'],
        ]],
    ],

    // Allowlist: extension => acceptable sniffed MIME types.
    'allowed_types'    => [
        'pdf'  => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'dwg'  => ['image/vnd.dwg', 'application/acad', 'application/octet-stream', 'image/x-dwg'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/plain', 'text/csv', 'application/csv'],
    ],
    'previewable'      => ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'],
    // Office and text previews (dms/lib/rendition.php): LibreOffice converts DOCX, XLSX, PPTX, TXT and CSV to an
    // encrypted PDF copy on first preview. Empty = find it in the usual places; 'none' = switch the feature off.
    'soffice'          => $env('DMS_SOFFICE', ''),
    'convert_max_bytes'=> (int) $env('DMS_CONVERT_MAX_MB', 50) * 1024 * 1024,
    'convert_timeout_s'=> (int) $env('DMS_CONVERT_TIMEOUT_S', 120),
    // Several files as one ZIP (dms/lib/bulk.php): at most this many bytes in one ZIP
    'zip_max_bytes'    => (int) $env('DMS_ZIP_MAX_MB', 200) * 1024 * 1024,
];

if (is_file(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
    if (is_array($local)) { $cfg = array_replace($cfg, $local); }
}
return $cfg;
