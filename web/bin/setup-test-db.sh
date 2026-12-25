#!/usr/bin/env bash
# AI PBX — isolated test database setup.
#
# Usage: bash bin/setup-test-db.sh
#
# The schema is built from the Phinx migrations; NO PRODUCTION DATA IS COPIED.
# Tests run only against this database (the tests/bootstrap.php safety lock).
set -euo pipefail

DB="${AIPBX_TEST_DB:-asterisk_test}"
USER="aipbx_test"
if [[ ! "$DB" =~ ^[a-zA-Z0-9_]+_test$ ]]; then
    echo "Refusing unsafe test database name '$DB' (must end with '_test')" >&2
    exit 1
fi
PASS="$(openssl rand -hex 16)"
REPO="$(cd "$(dirname "$0")/.." && pwd)"

echo "Setting up the test database: $DB"

MYSQL_CMD=(mysql)
if ! "${MYSQL_CMD[@]}" -e "SELECT 1" >/dev/null 2>&1; then
    if command -v sudo >/dev/null 2>&1 && sudo -n mysql -e "SELECT 1" >/dev/null 2>&1; then
        MYSQL_CMD=(sudo mysql)
    elif [[ -n "${MYSQL_PWD:-}" ]]; then
        MYSQL_CMD=(mysql -u "${MYSQL_USER:-root}")
    fi
fi

# Pass credentials via stdin heredoc so the password never appears in process argv.
"${MYSQL_CMD[@]}" <<SQL
DROP DATABASE IF EXISTS \`${DB}\`;
CREATE DATABASE \`${DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${USER}'@'localhost' IDENTIFIED BY '${PASS}';
ALTER USER '${USER}'@'localhost' IDENTIFIED BY '${PASS}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`${DB}\`.* TO '${USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

mkdir -p "$REPO/tests"
ENV_TMP="$(mktemp "$REPO/tests/.env.test.XXXXXX")"
trap 'rm -f "$ENV_TMP"' EXIT
(
    umask 077
    cat > "$ENV_TMP" <<EOF
DB_NAME=$DB
DB_USER=$USER
DB_PASS=$PASS
EOF
)
chmod 600 "$ENV_TMP"
mv -f "$ENV_TMP" "$REPO/tests/.env.test"
trap - EXIT

echo "Building the schema with Phinx..."
cd "$REPO"
DB_NAME="$DB" DB_USER="$USER" DB_PASS="$PASS" php vendor/bin/phinx migrate -e testing

"${MYSQL_CMD[@]}" <<SQL
INSERT IGNORE INTO \`${DB}\`.sys_roles (role_key, role_name, description, is_system) VALUES
('admin', 'Administrator', 'Full access', 1),
('read_only_admin', 'Viewer', 'Viewer', 1),
('cc_agent', 'Agent', 'Agent', 1),
('fax_user', 'Fax', 'Fax', 1),
('cc_manager', 'Queue manager', 'Queue manager', 1),
('user', 'User', 'User', 1);

INSERT IGNORE INTO \`${DB}\`.sys_users
(id, username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
VALUES (1, 'admin', '', 'Test Admin', 'admin@example.com', 'admin', '1000', 'sip', 'test-not-a-secret', 1);
SQL

echo ""
echo "Ready: $DB"
echo "Credentials: tests/.env.test (not in git)"
