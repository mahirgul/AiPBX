<?php
/**
 * Conference rooms service
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/asterisk_helper.php';
require_once dirname(__DIR__) . '/internal_numbers.php';
require_once dirname(__DIR__) . '/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

/**
 * PBX → Conference rooms: save/delete rooms (marks conferences and internal_numbers
 * for Apply) and the live room view: members, kick and mute through the Asterisk CLI
 * (confbridge list/kick/mute).
 */
class ConferenceService {
    public static function getConferences() {
        $db = getDB();
        $stmt = $db->query("SELECT * FROM pbx_conferences ORDER BY id ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getConference($id) {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM pbx_conferences WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public static function saveConference($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $id = intval($data['id'] ?? 0);
            $room_number = internalNumberSanitize($data['room_number'] ?? '');
            $title = trim($data['title'] ?? '');
            $user_pin = preg_replace('/[^0-9]/', '', trim($data['user_pin'] ?? ''));
            $admin_pin = preg_replace('/[^0-9]/', '', trim($data['admin_pin'] ?? ''));
            $wait_marked = isset($data['wait_marked']) ? intval($data['wait_marked']) : 0;
            $end_marked = isset($data['end_marked']) ? intval($data['end_marked']) : 0;
            $max_members = max(2, min(500, intval($data['max_members'] ?? 50)));
            $announce_join_leave = isset($data['announce_join_leave']) ? intval($data['announce_join_leave']) : 1;
            $announce_user_count = isset($data['announce_user_count']) ? intval($data['announce_user_count']) : 1;
            $record_conference = isset($data['record_conference']) ? intval($data['record_conference']) : 0;
            $mute_on_join = isset($data['mute_on_join']) ? intval($data['mute_on_join']) : 0;
            $video_mode = in_array($data['video_mode'] ?? 'none', ['none', 'sfu', 'follow_talker'], true) ? (string)($data['video_mode'] ?? 'none') : 'none';
            $max_video_streams = max(1, min(20, (int)($data['max_video_streams'] ?? 10)));
            $music_on_hold = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['music_on_hold'] ?? 'default')) ?: 'default';
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;

            if (empty($room_number) || empty($title)) {
                throw new \Exception(t('srv_conf.err_required'));
            }

            // Conflict check
            internalNumberValidate($room_number, 'conference', $id);

            $db = getDB();
            $isUpdate = ($id > 0);
            $oldRoomNumber = null;
            if ($isUpdate) {
                $existing = self::getConference($id);
                $oldRoomNumber = $existing['room_number'] ?? null;
                $stmt = $db->prepare("UPDATE pbx_conferences SET room_number = ?, internal_number = ?, title = ?, user_pin = ?, admin_pin = ?, wait_marked = ?, end_marked = ?, max_members = ?, announce_join_leave = ?, announce_user_count = ?, record_conference = ?, mute_on_join = ?, video_mode = ?, max_video_streams = ?, music_on_hold = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$room_number, $room_number, $title, $user_pin, $admin_pin, $wait_marked, $end_marked, $max_members, $announce_join_leave, $announce_user_count, $record_conference, $mute_on_join, $video_mode, $max_video_streams, $music_on_hold, $is_active, $id]);
                if ($oldRoomNumber !== null && $oldRoomNumber !== '' && $oldRoomNumber !== $room_number) {
                    $db->prepare("UPDATE pbx_meetings SET room_number = ? WHERE BINARY room_number = BINARY ?")
                       ->execute([$room_number, $oldRoomNumber]);
                }
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_conferences (room_number, internal_number, title, user_pin, admin_pin, wait_marked, end_marked, max_members, announce_join_leave, announce_user_count, record_conference, mute_on_join, video_mode, max_video_streams, music_on_hold, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$room_number, $room_number, $title, $user_pin, $admin_pin, $wait_marked, $end_marked, $max_members, $announce_join_leave, $announce_user_count, $record_conference, $mute_on_join, $video_mode, $max_video_streams, $music_on_hold, $is_active]);
                $id = (int)$db->lastInsertId();
            }

            $actionType = $isUpdate ? 'update' : 'create';
            markPendingSync('conferences', 'conference', $id, "{$title} ({$room_number})", $actionType, $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'conference', $id, "{$title} ({$room_number})", $actionType, $_SESSION['user_id'] ?? null);
            return t('srv_conf.saved');
        });
    }

    public static function isReferencedByRouting(int $id): bool {
        $db = getDB();
        $dids = $db->prepare("SELECT COUNT(*) FROM pbx_dids WHERE dest_type = 'conference' AND dest_id = ?");
        $dids->execute([$id]);
        if ((int)$dids->fetchColumn() > 0) {
            return true;
        }
        $sid = (string)$id;
        $count = \PBX\Destinations\DestinationRegistry::usageCount('conference', $sid, ['pbx_dids' => null]);
        return $count > 0;
    }

    public static function deleteConference($id, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($id) {
            $id = intval($id);
            $db = getDB();
            $cf = self::getConference($id);

            // Reference check
            $refs = [];
            $dids = $db->prepare("SELECT did_number FROM pbx_dids WHERE dest_type = 'conference' AND dest_id = ?");
            $dids->execute([$id]);
            if ($d = $dids->fetchAll(PDO::FETCH_COLUMN)) {
                $refs[] = "Inbound routes (" . implode(', ', $d) . ")";
            }
            $sid = (string)$id;
            $count = \PBX\Destinations\DestinationRegistry::usageCount('conference', $sid, ['pbx_dids' => null]);
            if ($count > 0) {
                $refs[] = "IVR / time condition / announcement / fallback destinations ({$count})";
            }
            if ($cf && !empty($cf['room_number'])) {
                $mStmt = $db->prepare("SELECT COUNT(*) FROM pbx_meetings WHERE BINARY room_number = BINARY ? AND status != 'cancelled'");
                $mStmt->execute([$cf['room_number']]);
                $mCount = (int)$mStmt->fetchColumn();
                if ($mCount > 0) {
                    $refs[] = "Video meetings ({$mCount})";
                }
            }

            if (!empty($refs)) {
                throw new \Exception(sprintf(t('srv_conf.err_in_use'), implode(', ', $refs)));
            }

            $label = $cf ? "{$cf['title']} ({$cf['room_number']})" : "Room #{$id}";

            $del = $db->prepare("DELETE FROM pbx_conferences WHERE id = ?");
            $del->execute([$id]);

            markPendingSync('conferences', 'conference', $id, $label, 'delete', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'conference', $id, $label, 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_conf.deleted');
        });
    }

    public static function toggleConference($id, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($id) {
            $id = intval($id);
            $cf = self::getConference($id);
            if (!$cf) {
                throw new \Exception(t('common.not_found', 'Not found'));
            }
            $newState = ((int)($cf['is_active'] ?? 1) === 1) ? 0 : 1;
            $db = getDB();
            $db->prepare("UPDATE pbx_conferences SET is_active = ? WHERE id = ?")->execute([$newState, $id]);

            $label = "{$cf['title']} ({$cf['room_number']})";
            markPendingSync('conferences', 'conference', $id, $label, 'update', $_SESSION['user_id'] ?? null);
            markPendingSync('internal_numbers', 'conference', $id, $label, 'update', $_SESSION['user_id'] ?? null);
            return t('common.status_updated', 'Status updated.');
        });
    }

    public static function getLiveMembers($roomNumber) {
        $room = preg_replace('/[^0-9]/', '', (string)$roomNumber);
        if ($room === '') return [];

        $res = AsteriskHelper::execCLI("confbridge list {$room}", true);
        if (empty($res['success'])) {
            return [];
        }
        return self::parseLiveMembers((string)($res['output'] ?? ''));
    }

    /**
     * Parses `confbridge list <room>` fixed-width table output using header column
     * offsets so blank Flags/Menu columns never drop participants or shift fields.
     *
     * @return list<array{channel: string, flags: string, is_admin: bool, is_muted: bool, callerid: string}>
     */
    public static function parseLiveMembers(string $output): array {
        $lines = preg_split('/\r?\n/', $output) ?: [];
        $cols = null;
        $members = [];

        foreach ($lines as $rawLine) {
            $line = (string)preg_replace('/\x1b\[[0-9;]*[a-zA-Z]/', '', $rawLine);

            if ($cols === null) {
                if (preg_match('/^Channel\s+Flags\s+User Profile\s+Bridge Profile\s+Menu\s+CallerID/i', $line)) {
                    $posFlags  = stripos($line, 'Flags');
                    $posUser   = stripos($line, 'User Profile');
                    $posBridge = stripos($line, 'Bridge Profile');
                    $posMenu   = stripos($line, 'Menu');
                    $posCid    = stripos($line, 'CallerID');
                    $posMuted  = stripos($line, 'Muted');
                    if ($posFlags !== false && $posUser !== false && $posBridge !== false && $posMenu !== false && $posCid !== false) {
                        $cols = [
                            'flags'    => $posFlags,
                            'user'     => $posUser,
                            'bridge'   => $posBridge,
                            'menu'     => $posMenu,
                            'callerid' => $posCid,
                            'muted'    => ($posMuted !== false && $posMuted > $posCid) ? $posMuted : null,
                        ];
                    }
                }
                continue;
            }

            if (!preg_match('/^((?:PJSIP|Local)\/\S+)/i', $line, $cm)) {
                continue;
            }
            $channel = $cm[1];
            // A channel name longer than the header width pushes the remaining columns right by the overflow.
            $shift = max(0, strlen($channel) - ($cols['flags'] - 1));

            $slice = static function (string $row, int $start, ?int $end): string {
                if ($start >= strlen($row)) {
                    return '';
                }
                return trim($end === null ? substr($row, $start) : substr($row, $start, max(0, $end - $start)));
            };

            $flags = $slice($line, $cols['flags'] + $shift, $cols['user'] + $shift);
            $callerid = $slice(
                $line,
                $cols['callerid'] + $shift,
                $cols['muted'] !== null ? ($cols['muted'] + $shift) : null
            );
            $mutedCol = $cols['muted'] !== null ? $slice($line, $cols['muted'] + $shift, null) : '';

            // Case-sensitive flag checks: 'A' = Admin, 'm' = muted ('M' = marked user, not muted).
            $isAdmin = strpos($flags, 'A') !== false;
            $isMuted = strpos($flags, 'm') !== false || strcasecmp($mutedCol, 'yes') === 0;

            $members[] = [
                'channel'  => $channel,
                'flags'    => $flags,
                'is_admin' => $isAdmin,
                'is_muted' => $isMuted,
                'callerid' => $callerid,
            ];
        }
        return $members;
    }

    public static function kickMember($roomNumber, $channel, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($roomNumber, $channel) {
            $room = preg_replace('/[^0-9]/', '', (string)$roomNumber);
            $chan = preg_replace('/[^a-zA-Z0-9\/@_;.-]/', '', (string)$channel);
            if ($room && $chan) {
                $res = AsteriskHelper::execCLI("confbridge kick {$room} {$chan}");
                if (empty($res['success'])) {
                    throw new \Exception(trim((string)($res['output'] ?? '')) ?: t('srv_conf.err_invalid'));
                }
                return t('srv_conf.kicked');
            }
            throw new \Exception(t('srv_conf.err_invalid'));
        });
    }

    public static function muteMember($roomNumber, $channel, $mute = true, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($roomNumber, $channel, $mute) {
            $room = preg_replace('/[^0-9]/', '', (string)$roomNumber);
            $chan = preg_replace('/[^a-zA-Z0-9\/@_;.-]/', '', (string)$channel);
            if ($room && $chan) {
                $cmd = $mute ? "confbridge mute {$room} {$chan}" : "confbridge unmute {$room} {$chan}";
                $res = AsteriskHelper::execCLI($cmd);
                if (empty($res['success'])) {
                    throw new \Exception(trim((string)($res['output'] ?? '')) ?: t('srv_conf.err_invalid'));
                }
                return $mute ? t('srv_conf.muted') : t('srv_conf.unmuted');
            }
            throw new \Exception(t('srv_conf.err_invalid'));
        });
    }
}
