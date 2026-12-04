<?php
require_once __DIR__ . '/../db_helper.php';
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/CdrRecordingDeletion.php';

/**
 * CDR (Call Detail Record) Report Service
 */

class CdrReportService {
    /** Delete the CDR only after its recordings have been removed or accounted for. */
    public static function deleteCdr($del_id, $csrf_token, bool $canDeleteCdr, bool $canViewAll = true, string $userExt = ''): bool
    {
        if (!$canDeleteCdr) {
            notify(t('srv_cdr.err_no_delete'), 'danger');
            return false;
        }
        if (!verifyCSRFToken($csrf_token)) {
            notify(t('common.invalid_csrf'), 'danger');
            return false;
        }

        $del_id = intval($del_id);
        $cdr = DBHelper::fetchOne("SELECT caller_num, agent_extension, coalesce(nullif(linkedid, ''), call_id) AS linkedid FROM cdrs WHERE id = ?", [$del_id]);
        if (!$cdr) {
            notify(t('srv_cdr.err_no_delete'), 'danger');
            return false;
        }
        if (!$canViewAll) {
            if ($userExt === '' || (($cdr['agent_extension'] ?? '') !== $userExt && ($cdr['caller_num'] ?? '') !== $userExt)) {
                notify(t('srv_cdr.err_no_delete'), 'danger');
                return false;
            }
        }
        $db = getDB();
        try {
            CdrRecordingDeletion::enqueue($db, $del_id, (string) ($cdr['linkedid'] ?? ''), $_SESSION['user_id'] ?? null);
            $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute([CdrRecordingDeletion::STORAGE_LOCK]);
            if ((int) $lock->fetchColumn() === 1) {
                try {
                    if (CdrRecordingDeletion::process($db, $del_id)) {
                        notify(t('srv_cdr.deleted'), 'success');
                        return true;
                    }
                } finally {
                    $db->prepare('DO RELEASE_LOCK(?)')->execute([CdrRecordingDeletion::STORAGE_LOCK]);
                }
            }
        } catch (Throwable $e) {
            error_log('CDR deletion ' . $del_id . ': ' . $e->getMessage());
            notify(t('srv_cdr.delete_failed'), 'danger');
            return false;
        }
        notify(t('srv_cdr.delete_pending'), 'warning');
        return false;
    }
}
