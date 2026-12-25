<?php
/**
 * User & Extension Service
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../sip_helper.php';

class UserService {
    /**
     * Readable temporary password shown to the admin once (no confusable
     * 0/O, 1/l/I): xxxx-xxxx-xxxx, ~68 bits.
     */
    public static function generateReadablePassword(): string {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $groups = [];
        for ($g = 0; $g < 3; $g++) {
            $chunk = '';
            for ($i = 0; $i < 4; $i++) {
                $chunk .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $groups[] = $chunk;
        }
        return implode('-', $groups);
    }

    /** Replaces a user's extra roles; unknown roles and the main role itself are left out. */
    public static function saveExtraRoles(int $userId, string $mainRole, array $roles): void
    {
        $db = getDB();
        $known = $db->query('SELECT role_key FROM sys_roles')->fetchAll(PDO::FETCH_COLUMN);
        $roles = array_values(array_unique(array_filter(array_map('strval', $roles),
            fn($r) => $r !== $mainRole && in_array($r, $known, true))));
        $db->prepare('DELETE FROM sys_user_roles WHERE user_id = ?')->execute([$userId]);
        $ins = $db->prepare('INSERT INTO sys_user_roles (user_id, role_key) VALUES (?, ?)');
        foreach ($roles as $r) {
            $ins->execute([$userId, $r]);
        }
        writeAuditLog(null, 'user_account', $userId, 'Extra roles: ' . ($roles !== [] ? implode(', ', $roles) : '-'), 'update', $_SESSION['user_id'] ?? null);
    }

    public static function saveUser($data) {
        $generated_password = '';
        $res = PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data, &$generated_password) {
            $user_id = intval($data['user_id'] ?? 0);
            $username = trim($data['username'] ?? '');
            $password = trim($data['password'] ?? '');
            $sip_password = trim($data['sip_password'] ?? '');
            // The admin and API path too: only the self-service paths had the rule.
            if ($password !== '' && passwordTooShort($password)) {
                throw new \Exception(t('security.password_min_length'));
            }
            $full_name = trim($data['full_name'] ?? '');
            $email = trim($data['email'] ?? '');
            $role = trim($data['role'] ?? 'user');
            $extension = trim($data['extension'] ?? '');
            $cid_internal = trim($data['cid_internal'] ?? '');
            $cid_external = trim($data['cid_external'] ?? '');
            $pickup_group = preg_replace('/[^A-Za-z0-9_-]/', '', trim($data['pickup_group'] ?? '')) ?? '';
            $can_listen = PBXHelper::boolFlag($data, 'can_listen_recordings', 0);
            $can_view_cdrs = PBXHelper::boolFlag($data, 'can_view_all_cdrs', 0);
            $can_view_queue_monitor = PBXHelper::boolFlag($data, 'can_view_queue_monitor', 0);
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);

            if ($username === '') {
                throw new \Exception(t('srv_user.err_username_required'));
            }
            if (preg_match('/^[A-Za-z0-9._@-]{2,64}$/D', $username) !== 1) {
                throw new \Exception(t('api.err_param'));
            }
            // No extension is fine: such a user has the portal, but no phone and no chat.
            if ($full_name === '') {
                $full_name = $username;
            }
            if ($extension !== '' && !preg_match('/^\d{3,6}$/', $extension)) {
                throw new \Exception(t('srv_ext.err_number'));
            }
            if ($extension !== '') {
                if ($cid_internal === '') {
                    $cid_internal = $extension;
                }
            }

            if (isset($data['allowed_phone_modes']) && is_array($data['allowed_phone_modes'])) {
                $allowed_phone_mode = formatPhoneModes($data['allowed_phone_modes']);
            } elseif (isset($data['phone_modes']) && is_array($data['phone_modes'])) {
                $allowed_phone_mode = formatPhoneModes($data['phone_modes']);
            } else {
                $raw = trim($data['allowed_phone_mode'] ?? 'both');
                $allowed_phone_mode = formatPhoneModes(parsePhoneModes($raw));
            }

            // The username is UNIQUE in the DB (the error would be a raw PDO
            // error); the extension number was NOT checked at all — two users
            // could get the same extension (two accounts wrote the same PJSIP
            // endpoint).
            if (DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE username = ? AND id != ?', [$username, $user_id]) > 0) {
                throw new \Exception(sprintf(t('srv_user.err_username_taken'), $username));
            }
            if ($email !== '') {
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new \Exception(t('srv_user.err_email_invalid'));
                }
                if (DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE LOWER(TRIM(email)) = ? AND id != ?', [mb_strtolower($email), $user_id]) > 0) {
                    throw new \Exception(sprintf(t('srv_user.err_email_taken'), $email));
                }
            }
            if ($extension !== '' && DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE extension = ? AND id != ?', [$extension, $user_id]) > 0) {
                throw new \Exception(sprintf(t('srv_user.err_ext_taken'), $extension));
            }
            // It must not collide with a queue, IVR, conference, ring group, feature code etc. either.
            if ($extension !== '') {
                require_once dirname(__DIR__) . '/internal_numbers.php';
                internalNumberValidate($extension, 'user', $user_id);
            }

            $valid_roles = array_column(DBHelper::fetchAll('SELECT role_key FROM sys_roles'), 'role_key');
            if (!in_array($role, $valid_roles, true)) {
                throw new \Exception(sprintf(t('srv_user.err_role'), $role));
            }

            $old_extension = $user_id > 0 ? DBHelper::fetchColumn('SELECT extension FROM sys_users WHERE id = ?', [$user_id]) : null;
            if ($old_extension && $old_extension !== $extension) {
                SIPHelper::deleteSettings($old_extension);
            }

            // roles.php/system_users.php are open only to users with
            // role==='admin' + is_active (auth.php circuit breaker) — if this
            // edit changes the role of the LAST active admin in the system or
            // deactivates them, nobody can reach these two pages anymore (see
            // the equivalent protection in UserService::deleteUser() and
            // PBXHelper::toggleStatus()).
            if ($user_id > 0) {
                $oldRow = DBHelper::fetchOne('SELECT role, is_active FROM sys_users WHERE id = ?', [$user_id]);
                $old_role = (string) ($oldRow['role'] ?? '');
                $old_active = (int) ($oldRow['is_active'] ?? 1);
                $hadAdminExtra = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin'", [$user_id]) > 0;
                $wasAdmin = ($old_role === 'admin' || $hadAdminExtra);
                $newExtraRoles = !empty($data['extra_roles_sent'])
                    ? array_map('strval', (array) ($data['extra_roles'] ?? []))
                    : ($hadAdminExtra ? ['admin'] : []);
                $willRemainActiveAdmin = ($is_active == 1) && ($role === 'admin' || in_array('admin', $newExtraRoles, true));
                if ($wasAdmin && !$willRemainActiveAdmin) {
                    $other_admins = function_exists('countOtherActiveAdmins')
                        ? countOtherActiveAdmins($user_id)
                        : (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_users WHERE role = 'admin' AND is_active = 1 AND id != ?", [$user_id]);
                    if ($other_admins < 1) {
                        throw new \Exception(t('srv_user.err_last_admin_role'));
                    }
                }
            }

            if ($user_id > 0) {
                $save_data = [
                    'id' => $user_id,
                    'username' => $username,
                    'full_name' => $full_name,
                    'email' => $email,
                    'role' => $role,
                    'extension' => $extension ?: null,
                    'cid_internal' => $cid_internal,
                    'cid_external' => $cid_external,
                    'pickup_group' => $pickup_group ?: null,
                    'can_listen_recordings' => $can_listen,
                    'can_view_all_cdrs' => $can_view_cdrs,
                    'can_view_queue_monitor' => $can_view_queue_monitor,
                    'allowed_phone_mode' => $allowed_phone_mode,
                    'is_active' => $is_active
                ];
                if (!empty($password)) {
                    $save_data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                }
                if (!empty($sip_password)) {
                    $save_data['sip_password'] = $sip_password;
                }
                DBHelper::save('sys_users', $save_data);
                if (!empty($password) || ($old_active === 1 && $is_active == 0)) {
                    if (function_exists('bumpUserTokenEpoch')) {
                        bumpUserTokenEpoch((int) $user_id);
                    } else {
                        getDB()->prepare('UPDATE sys_users SET token_epoch = token_epoch + 1 WHERE id = ?')->execute([$user_id]);
                    }
                    if (!empty($password) && $is_active == 1) {
                        refreshOwnSessionEpoch((int) $user_id);
                    }
                }
                if ((int) $user_id === (int) ($_SESSION['user_id'] ?? 0)) {
                    // Renaming yourself shows at once, not after the next sign-in.
                    $_SESSION['username'] = $username;
                    $_SESSION['full_name'] = $full_name;
                }
                $msg = sprintf(t('srv_user.updated'), $username);
                writeAuditLog(null, 'user_account', $user_id, "User: {$username} ({$full_name}, role: {$role})", 'update', $_SESSION['user_id'] ?? null);
            } else {
                if (empty($password)) {
                    if (!empty($email)) {
                        // Shown to nobody: the user sets their web password
                        // through the link in the invitation email; mobile
                        // sign-in needs no password at all.
                        $effective_password = bin2hex(random_bytes(16));
                    } else {
                        // No email: shown to the admin once, and must be changed
                        // at the first web sign-in.
                        $generated_password = self::generateReadablePassword();
                        $effective_password = $generated_password;
                    }
                } else {
                    $effective_password = $password;
                }
                $effective_sip_pass = !empty($sip_password) ? $sip_password : SIPHelper::generateStrongSIPPassword();
                DBHelper::insert('sys_users', [
                    'username' => $username,
                    'password_hash' => password_hash($effective_password, PASSWORD_DEFAULT),
                    'sip_password' => $effective_sip_pass,
                    'full_name' => $full_name,
                    'email' => $email,
                    'role' => $role,
                    'extension' => $extension ?: null,
                    'cid_internal' => $cid_internal,
                    'cid_external' => $cid_external,
                    'pickup_group' => $pickup_group ?: null,
                    'can_listen_recordings' => $can_listen,
                    'can_view_all_cdrs' => $can_view_cdrs,
                    'can_view_queue_monitor' => $can_view_queue_monitor,
                    'allowed_phone_mode' => $allowed_phone_mode,
                    'is_active' => $is_active,
                    'must_reset_password' => $generated_password !== '' ? 1 : 0
                ]);
                $user_id = (int) getDB()->lastInsertId();
                $msg = sprintf(t('srv_user.created'), $username);
                writeAuditLog(null, 'user_account', $user_id, "User: {$username} ({$full_name}, role: {$role})", 'create', $_SESSION['user_id'] ?? null);

                // With an email set, send the automatic activation and password-setup mail
                // (the admin can turn invitations off on CSV import: skip_invitation).
                if (!empty($email) && empty($data['skip_invitation'])) {
                    require_once __DIR__ . '/UserInvitationService.php';
                    $inviteRes = UserInvitationService::sendInvitationEmail($user_id, true);
                    if ($inviteRes['success']) {
                        $msg .= ' ' . sprintf(t('srv_user.invite_sent'), $email);
                    } else {
                        $msg .= ' (' . sprintf(t('srv_user.invite_failed'), ($inviteRes['error'] ?? '')) . ')';
                    }
                }
            }

            // Extra roles add their permissions to the main one (sys_user_roles); only when the form
            // sends the list, so the API and imports leave a user's extra roles alone.
            if (!empty($data['extra_roles_sent'])) {
                self::saveExtraRoles((int) $user_id, $role, (array) ($data['extra_roles'] ?? []));
            }

            $uid = $_SESSION['user_id'] ?? null;
            if (!empty($extension)) {
                $db = getDB();
                $cur_pass = DBHelper::fetchColumn("SELECT sip_password FROM sys_users WHERE extension = ?", [$extension]);
                $effective_sip_pass = !empty($sip_password) ? $sip_password : (!empty($cur_pass) ? $cur_pass : SIPHelper::generateStrongSIPPassword());
                if (empty($cur_pass) && !empty($effective_sip_pass)) {
                    $updPass = $db->prepare("UPDATE sys_users SET sip_password = ? WHERE id = ?");
                    $updPass->execute([$effective_sip_pass, $user_id]);
                }
                SIPHelper::syncExtensionToSIP($extension, $full_name, $effective_sip_pass);
                markPendingSync('extensions', 'extension', $extension, "Extension: {$extension} ({$full_name})", 'update', $uid);
                markPendingSync('general_dialplan', 'extension', $extension, "Extension dialplan: {$extension}", 'update', $uid);
                markPendingSync('voicemail', 'extension', $extension, "Voicemail: {$extension} ({$full_name})", 'update', $uid);
                markPendingSync('ivrs', 'extension', $extension, "IVR direct extension dialing ({$extension})", 'update', $uid);
                $msg .= ' ' . t('common.apply_hint');
            } elseif (!empty($old_extension)) {
                // The extension number was removed: regenerate so the old PJSIP endpoint drops out of the conf
                markPendingSync('extensions', 'extension', $old_extension, "Extension: {$old_extension} (removed)", 'delete', $uid);
                markPendingSync('general_dialplan', 'extension', $old_extension, "Extension dialplan: {$old_extension} (removed)", 'delete', $uid);
                markPendingSync('voicemail', 'extension', $old_extension, "Voicemail: {$old_extension} (removed)", 'delete', $uid);
                markPendingSync('ivrs', 'extension', $old_extension, "IVR direct extension dialing ({$old_extension} removed)", 'delete', $uid);
                $msg .= ' ' . t('common.apply_hint');
            }
            if (!empty($extension) || !empty($old_extension)) {
                try {
                    if (is_file(__DIR__ . '/PhoneProvisionService.php')) {
                        require_once __DIR__ . '/PhoneProvisionService.php';
                        PhoneProvisionService::exportTftpQuietly();
                    }
                } catch (\Throwable $e) {
                }
            }
            return $msg;
        });
        if (!empty($res['success']) && $generated_password !== '') {
            $res['generated_password'] = $generated_password;
        }
        return $res;
    }

    public static function deleteUser($user_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($user_id) {
            $user_id = intval($user_id);
            if ($user_id <= 0) throw new \Exception(t('srv_invite.err_invalid_id'));
            // The installer's "admin" can go like any other administrator, but nobody deletes the
            // account they are signed in with.
            if ($user_id === (int) ($_SESSION['user_id'] ?? 0)) {
                throw new \Exception(t('srv_user.err_delete_self'));
            }

            // roles.php/system_users.php are open only to users with
            // role==='admin' (auth.php circuit breaker) — if the LAST active
            // admin account in the system is deleted, nobody can reach these
            // two pages anymore and the system is locked for good. This check
            // used to exist only in the interface, not on the server at all.
            $target_role = (string) DBHelper::fetchColumn("SELECT role FROM sys_users WHERE id = ?", [$user_id]);
            $hasAdminExtra = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin'", [$user_id]) > 0;
            if ($target_role === 'admin' || $hasAdminExtra) {
                $other_admins = function_exists('countOtherActiveAdmins')
                    ? countOtherActiveAdmins($user_id)
                    : (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_users WHERE role = 'admin' AND is_active = 1 AND id != ?", [$user_id]);
                if ($other_admins < 1) {
                    throw new \Exception(t('srv_user.err_last_admin_delete'));
                }
            }

            $target_user = DBHelper::fetchOne("SELECT username, full_name, extension FROM sys_users WHERE id = ?", [$user_id]);
            $ext = $target_user['extension'] ?? null;
            $db = getDB();
            foreach ([
                'UPDATE pbx_phones SET user_id = NULL WHERE user_id = ?',
                'DELETE FROM pbx_phone_keys WHERE user_id = ?',
                // Fax unit links, unit owner pointer, and personal cover templates (no FKs).
                'DELETE FROM pbx_fax_number_users WHERE user_id = ?',
                'UPDATE sys_did_mappings SET assigned_user_id = NULL WHERE assigned_user_id = ?',
                'DELETE FROM pbx_fax_cover_templates WHERE user_id = ?',
            ] as $cleanupSql) {
                try {
                    $db->prepare($cleanupSql)->execute([$user_id]);
                } catch (\Throwable $e) {
                }
            }
            DBHelper::delete('sys_users', 'id', $user_id);
            try {
                if (is_file(__DIR__ . '/PhoneProvisionService.php')) {
                    require_once __DIR__ . '/PhoneProvisionService.php';
                    PhoneProvisionService::exportTftpQuietly();
                }
            } catch (\Throwable $e) {
            }
            writeAuditLog(null, 'user_account', $user_id, "User: " . ($target_user['username'] ?? $user_id) . " (" . ($target_user['full_name'] ?? '') . ", deleted)", 'delete', $_SESSION['user_id'] ?? null);

            if (!empty($ext)) {
                SIPHelper::deleteSettings($ext);
                // Sanitize pbx_queues members_json and supervisors_json
                $db = getDB();
                $queues = $db->query("SELECT id, queue_name, members_json, static_members_json, supervisors_json, supervisor_extension FROM pbx_queues")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($queues as $q) {
                    $m_list = json_decode($q['members_json'] ?? '[]', true) ?: [];
                    $s_list = json_decode($q['supervisors_json'] ?? '[]', true) ?: [];
                    
                    $m_new = array_values(array_diff(array_map('strval', $m_list), [(string)$ext]));
                    $s_new = array_values(array_diff(array_map('strval', $s_list), [(string)$ext]));
                    
                    $st_list = array_map('strval', json_decode($q['static_members_json'] ?? '[]', true) ?: []);
                    $st_new = array_values(array_diff($st_list, [(string)$ext]));

                    $update_data = [
                        'members_json' => json_encode($m_new),
                        'static_members_json' => json_encode($st_new),
                        'supervisors_json' => json_encode($s_new)
                    ];
                    // A static member is a "member =>" line in queues_pbx.conf; the config must be regenerated.
                    if (count($st_new) !== count($st_list)) {
                        markPendingSync('queues', 'queue', $q['queue_name'], "Queue: {$q['queue_name']} (static agent {$ext} removed)", 'update', $_SESSION['user_id'] ?? null);
                    }
                    if ((string)$q['supervisor_extension'] === (string)$ext) {
                        $update_data['supervisor_extension'] = !empty($s_new) ? $s_new[0] : null;
                    }
                    
                    DBHelper::update('pbx_queues', $update_data, 'id', $q['id']);
                }

                // Remove from all live Asterisk queues
                require_once __DIR__ . '/../queue_helper.php';
                $db_q = getDB();
                $stmt_all_q = $db_q->query("SELECT queue_name FROM pbx_queues WHERE is_active = 1");
                if ($stmt_all_q) {
                    foreach ($stmt_all_q->fetchAll(PDO::FETCH_COLUMN) as $qn) {
                        QueueHelper::setMembership($ext, $qn, false);
                    }
                }
                $uid = $_SESSION['user_id'] ?? null;
                markPendingSync('extensions', 'extension', $ext, "Extension: {$ext} (user deleted)", 'delete', $uid);
                markPendingSync('general_dialplan', 'general_dialplan', 'dialplan', "Extension dialplan ({$ext} deleted)", 'update', $uid);
                markPendingSync('ivrs', 'ivrs', 'all', "IVR direct extension dialing ({$ext} deleted)", 'update', $uid);
                markPendingSync('voicemail', 'voicemail', 'all', "Voicemail ({$ext} deleted)", 'update', $uid);
                markPendingSync('permissions', 'permissions', 'all', "Permission groups ({$ext} deleted)", 'update', $uid);
                return t('srv_user.deleted_apply');
            }
            return t('srv_user.deleted');
        });
    }

    public static function resetPassword($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $user_id = intval($data['user_id'] ?? 0);
            $new_password = trim($data['new_password'] ?? '');
            $new_sip_password = trim($data['new_sip_password'] ?? '');

            if ($user_id <= 0 || (empty($new_password) && empty($new_sip_password))) {
                throw new \Exception(t('srv_user.err_no_password'));
            }

            if (!empty($new_password) && passwordTooShort($new_password)) {
                throw new \Exception(t('security.password_min_length'));
            }

            // Same floor as the Extensions page: with digest auth on, a SIP
            // secret shorter than 6 characters must not be set anywhere.
            if (!empty($new_sip_password)) {
                $digest = (int) (DBHelper::fetchColumn('SELECT sip_auth_digest FROM sys_users WHERE id = ?', [$user_id]) ?? 1);
                if ($digest === 1 && strlen($new_sip_password) < 6) {
                    throw new \Exception(t('srv_ext.err_password'));
                }
            }

            $up_fields = [];
            if (!empty($new_password)) {
                $up_fields['password_hash'] = password_hash($new_password, PASSWORD_DEFAULT);
            }
            if (!empty($new_sip_password)) {
                $up_fields['sip_password'] = $new_sip_password;
            }
            DBHelper::update('sys_users', $up_fields, 'id', $user_id);
            if (!empty($new_password)) {
                // When an administrator resets the password, the sessions on the phones and pending QR tokens drop too.
                if (function_exists('bumpUserTokenEpoch')) {
                    bumpUserTokenEpoch($user_id);
                } else {
                    getDB()->prepare('UPDATE sys_users SET token_epoch = token_epoch + 1 WHERE id = ?')->execute([$user_id]);
                }
                refreshOwnSessionEpoch($user_id);
            }

            // The passwords THEMSELVES are never logged — only "which kind of
            // password changed" (web sign-in / SIP / both).
            $changed_kinds = [];
            if (!empty($new_password)) $changed_kinds[] = 'web login';
            if (!empty($new_sip_password)) $changed_kinds[] = 'SIP';
            $u_username = DBHelper::fetchColumn("SELECT username FROM sys_users WHERE id = ?", [$user_id]);
            writeAuditLog(null, 'user_account', $user_id, "User: " . ($u_username ?: $user_id) . " (password changed: " . implode('+', $changed_kinds) . ")", 'update', $_SESSION['user_id'] ?? null);

            $u_ext = DBHelper::fetchColumn("SELECT extension FROM sys_users WHERE id = ?", [$user_id]);
            if (!empty($u_ext) && !empty($new_sip_password)) {
                // SyncExtensions prefers sip.secret over sys_users.sip_password:
                // without this the reset never reaches the PJSIP endpoint and
                // the old secret stays valid despite the rotation.
                SIPHelper::setSettings($u_ext, ['secret' => $new_sip_password]);
                markPendingSync('extensions', 'extension', $u_ext, "Extension: {$u_ext} (SIP password changed)", 'update', $_SESSION['user_id'] ?? null);
                try {
                    if (is_file(__DIR__ . '/PhoneProvisionService.php')) {
                        require_once __DIR__ . '/PhoneProvisionService.php';
                        PhoneProvisionService::exportTftpQuietly();
                    }
                } catch (\Throwable $e) {
                }
                return t('srv_user.pw_updated_apply');
            }
            return t('srv_user.pw_updated');
        });
    }
}
