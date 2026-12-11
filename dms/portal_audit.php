<?php
/* Lets the legacy portal pages (login, logout, save_user, update, delete) write to the DMS hash-chained audit
   log without loading the whole DMS bootstrap (which would apply the DMS idle timeout to portal pages). */
if (!defined('DMS')) define('DMS', true);
if (!isset($DMS_CFG)) $DMS_CFG = require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/audit.php';

function portal_audit(string $action, ?int $actorId, ?string $targetUserId, string $result = 'success', ?string $detail = null): void
{
    try {
        dms_audit($action, "user", $targetUserId, null, $result, $detail, $actorId ?: null);
    } catch (Throwable $e) {
        error_log('[portal_audit] ' . $e->getMessage());
    }
}
