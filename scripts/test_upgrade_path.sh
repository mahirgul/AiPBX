#!/usr/bin/env bash
# Populated-database upgrade-path test for AiPBX.
#
# Starts an isolated ephemeral MariaDB instance, migrates to the baseline
# schema (20260822043221), inserts realistic production-like rows (roles,
# users, settings, trunks, queues, DIDs, CDRs), then runs every subsequent
# Phinx migration up to HEAD and verifies data preservation + key page renders.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORKDIR="$(mktemp -d)"
chmod 700 "$WORKDIR"
DBDIR="$WORKDIR/db"
PHPINI="$WORKDIR/php-ini"
PHPSESS="$WORKDIR/php-sess"
PORT=13307
ENVFILE="$ROOT/web/tests/.env.test"
ENVBAK=""

if [ -f "$ENVFILE" ]; then
    ENVBAK="$WORKDIR/env.bak"
    cp "$ENVFILE" "$ENVBAK"
fi

DBPID=""
cleanup() {
    if [ -n "$DBPID" ]; then
        kill "$DBPID" 2>/dev/null || true
        wait "$DBPID" 2>/dev/null || true
    fi
    if [ -n "$ENVBAK" ] && [ -f "$ENVBAK" ]; then
        mv "$ENVBAK" "$ENVFILE"
    else
        rm -f "$ENVFILE"
    fi
    rm -rf "$WORKDIR"
}
trap cleanup EXIT

mkdir -p "$DBDIR/data" "$DBDIR/run" "$PHPINI" "$PHPSESS"
printf 'session.save_path = "%s"\n' "$PHPSESS" > "$PHPINI/99-test-session.ini"

echo "==> 1. Starting isolated ephemeral MariaDB on 127.0.0.1:$PORT"
mariadb-install-db --user="$(whoami)" --datadir="$DBDIR/data" --auth-root-authentication-method=normal >/dev/null 2>&1
mariadbd --user="$(whoami)" --datadir="$DBDIR/data" --socket="$DBDIR/run/mysql.sock" \
    --pid-file="$DBDIR/run/mariadb.pid" --port="$PORT" --bind-address=127.0.0.1 \
    --skip-networking=0 >"$DBDIR/mariadb.log" 2>&1 &
DBPID=$!

for _ in $(seq 1 30); do
    if mariadb-admin -u root --socket="$DBDIR/run/mysql.sock" ping >/dev/null 2>&1; then
        break
    fi
    sleep 0.5
done

mariadb -u root --socket="$DBDIR/run/mysql.sock" -e \
    "CREATE DATABASE asterisk_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE USER 'aipbx_test'@'127.0.0.1' IDENTIFIED BY 'aipbx_test';
     GRANT ALL PRIVILEGES ON asterisk_test.* TO 'aipbx_test'@'127.0.0.1';
     FLUSH PRIVILEGES;"

cat > "$ENVFILE" <<EOF
DB_HOST=127.0.0.1
DB_PORT=$PORT
DB_NAME=asterisk_test
DB_USER=aipbx_test
DB_PASS=aipbx_test
EOF

export DB_HOST=127.0.0.1 DB_PORT="$PORT" DB_NAME=asterisk_test DB_USER=aipbx_test DB_PASS=aipbx_test
PHP_SYS_SCAN_DIR="$(php --ini 2>/dev/null | sed -n 's/^Scan for additional \.ini files in: *//p' | head -n 1)"
PHP_SYS_SCAN_DIR="${PHP_SYS_SCAN_DIR#\"}"
PHP_SYS_SCAN_DIR="${PHP_SYS_SCAN_DIR%\"}"
if [ -n "$PHP_SYS_SCAN_DIR" ] && [ "$PHP_SYS_SCAN_DIR" != "(none)" ] && [ -d "$PHP_SYS_SCAN_DIR" ]; then
    export PHP_INI_SCAN_DIR="${PHP_SYS_SCAN_DIR}:${PHPINI}"
else
    export PHP_INI_SCAN_DIR=":${PHPINI}"
fi

cd "$ROOT/web"

echo "==> 2. Migrating to baseline schema (20260822043221)"
php vendor/bin/phinx migrate -e testing -t 20260822043221 >/dev/null

echo "==> 3. Seeding realistic legacy production data into baseline tables"
mariadb -u root --socket="$DBDIR/run/mysql.sock" asterisk_test <<'SQL'
INSERT INTO sys_roles (role_key, role_name, description, is_system) VALUES
  ('admin', 'Administrator', 'Full access', 1),
  ('read_only_admin', 'Viewer', 'Viewer', 1),
  ('cc_agent', 'Agent', 'Agent', 1),
  ('fax_user', 'Fax', 'Fax', 1),
  ('cc_manager', 'Queue manager', 'Queue manager', 1),
  ('user', 'User', 'User', 1);

INSERT INTO sys_users (id, username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active) VALUES
  (1, 'admin', '$2y$10$aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'Legacy Admin', 'admin@example.com', 'admin', '1000', 'sip', 'LegacySipPass1!', 1),
  (2, 'agent1', '$2y$10$bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'Legacy Agent', 'agent1@example.com', 'cc_agent', '1001', 'sip', 'LegacySipPass2!', 1),
  (3, 'user1', '$2y$10$ccccccccccccccccccccccccccccccccccccccccccccccccccccc', 'Legacy User', 'user1@example.com', 'user', '1002', 'sip', 'LegacySipPass3!', 1);

INSERT INTO sys_settings (setting_key, setting_value) VALUES
  ('pjsip_codecs', 'opus,alaw,ulaw'),
  ('rtp_start', '10000'),
  ('rtp_end', '12999'),
  ('system_default_language', 'tr');

INSERT INTO pbx_trunks (trunk_name, title, ip_address, port, transport, codecs, is_active) VALUES
  ('legacy_sip_trunk', 'Legacy Provider', '198.51.100.10', 5060, 'udp', 'alaw,ulaw', 1);

INSERT INTO pbx_queues (queue_name, title, strategy, timeout, members_json, is_active) VALUES
  ('support_q', 'Legacy Support Queue', 'rrmemory', 20, '["1001","1002"]', 1);

INSERT INTO pbx_dids (did_number, title, dest_type, dest_id, is_active) VALUES
  ('08505550100', 'Main Legacy DID', 'queue', 'support_q', 1);

INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, lastapp, duration, billsec, disposition, uniqueid, linkedid) VALUES
  ('2026-08-20 10:15:00', '"Caller" <05551112233>', '05551112233', '1001', 'from-external', 'PJSIP/legacy-0001', 'Dial', 45, 38, 'ANSWERED', '1724148900.1', '1724148900.1'),
  ('2026-08-21 14:30:00', '"Agent" <1001>', '1001', '1002', 'from-internal', 'PJSIP/1001-0002', 'Dial', 12, 0, 'NO ANSWER', '1724250600.2', '1724250600.2');
SQL

echo "==> 4. Upgrading populated DB through ALL remaining Phinx migrations to HEAD"
php vendor/bin/phinx migrate -e testing

echo "==> 5. Verifying seeded data survived intact"
CHECK_SQL="SELECT
  (SELECT COUNT(*) FROM sys_users WHERE username IN ('admin','agent1','user1')) AS users_ok,
  (SELECT COUNT(*) FROM pbx_trunks WHERE trunk_name = 'legacy_sip_trunk') AS trunks_ok,
  (SELECT COUNT(*) FROM pbx_queues WHERE queue_name = 'support_q') AS queues_ok,
  (SELECT COUNT(*) FROM pbx_dids WHERE did_number = '08505550100') AS dids_ok,
  (SELECT COUNT(*) FROM asteriskcdr WHERE uniqueid IN ('1724148900.1','1724250600.2')) AS cdrs_ok,
  (SELECT COUNT(*) FROM phinx_migrations) AS migrations_applied;"

ROW="$(mariadb -u root --socket="$DBDIR/run/mysql.sock" -N -B asterisk_test -e "$CHECK_SQL")"
read -r USERS_OK TRUNKS_OK QUEUES_OK DIDS_OK CDRS_OK MIG_COUNT <<< "$ROW"
echo "  Seeded counts: users=$USERS_OK/3 trunks=$TRUNKS_OK/1 queues=$QUEUES_OK/1 dids=$DIDS_OK/1 cdrs=$CDRS_OK/2 | total migrations=$MIG_COUNT"

if [ "$USERS_OK" -ne 3 ] || [ "$TRUNKS_OK" -ne 1 ] || [ "$QUEUES_OK" -ne 1 ] || [ "$DIDS_OK" -ne 1 ] || [ "$CDRS_OK" -ne 2 ]; then
    echo "ERROR: Seeded legacy rows were lost or altered during migration!" >&2
    exit 1
fi

echo "==> 6. Smoke-rendering critical routes on upgraded populated DB"
for r in / /system-users /asterisk-settings /fail2ban /backup /system-update /certificates; do
    php bin/smoke.php --only=routes --route="$r" >/dev/null
    echo "  [OK] route $r"
done

PLUGINS_UPGRADE_TEST="$(cd "$ROOT/.." && pwd)/AiPBX-plugins/scripts/tests/plugin-upgrade-paths.php"
if [ -f "$PLUGINS_UPGRADE_TEST" ]; then
    echo "==> 7. Running live plugin schema & upgrade-path tests (AiPBX-plugins)"
    AIPBX_CORE_DIR="$ROOT" php "$PLUGINS_UPGRADE_TEST"
fi

echo ""
echo "UPGRADE-PATH TEST PASSED ($MIG_COUNT migrations on populated DB)"
