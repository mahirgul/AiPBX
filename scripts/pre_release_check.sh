#!/usr/bin/env bash
# Automated cross-repo pre-release gate for AiPBX.
# Runs syntax, privilege isolation, i18n, PHPStan, mobile SIP core sync, and plugin manifest checks.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PROJECTS_DIR="$(cd "$ROOT/.." && pwd)"
FAIL=0

step() { printf '\n==> %s\n' "$*"; }
ok()   { printf '  [OK] %s\n' "$*"; }
err()  { printf '  [FAIL] %s\n' "$*" >&2; FAIL=1; }

step "1. Shell syntax check (aipbx-priv + aipbx-priv.d + sbin scripts)"
if bash -n "$ROOT/conf/sbin/aipbx-priv" "$ROOT"/conf/sbin/aipbx-priv.d/*.sh \
    "$ROOT/conf/sbin/aipbx-backup" "$ROOT/conf/sbin/aipbx-restore" "$ROOT/conf/sbin/aipbx-cert" \
    "$ROOT/conf/sbin/aipbx-update" "$ROOT/conf/sbin/aipbx-auto-update" "$ROOT/conf/sbin/aipbx-readdress" \
    "$ROOT/conf/sbin/aipbx-selftest" "$ROOT/scripts/asterisk-restart-needed.sh" \
    "$ROOT/scripts/release.sh" "$ROOT/scripts/test_install_watchdog.sh" "$ROOT/scripts/test_upgrade_path.sh"; then
    handler_count="$(find "$ROOT/conf/sbin/aipbx-priv.d" -maxdepth 1 -name '*.sh' | wc -l)"
    ok "aipbx-priv, ${handler_count} handlers, and shell helpers syntax-valid"
else
    err "shell syntax error in sbin or script helpers"
fi

step "2. Python helper & security tests (all scripts/test_*.py)"
py_failed=0
py_count=0
for tfile in "$ROOT"/scripts/test_*.py; do
    py_count=$((py_count + 1))
    if ! python3 "$tfile" >/dev/null 2>&1; then
        err "python test failed: $(basename "$tfile")"
        py_failed=1
    fi
done
if [ "$py_failed" -eq 0 ]; then
    ok "all ${py_count} scripts/test_*.py suites passed"
fi

step "3. PHPStan & i18n integrity"
if (cd "$ROOT/web" && php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress); then
    ok "phpstan clean"
else
    err "phpstan failed"
fi

if (cd "$ROOT" && php web/bin/lint_lang.php >/dev/null && python3 scripts/i18n.py check >/dev/null); then
    ok "i18n (all languages) clean"
else
    err "i18n check failed"
fi

step "4. Web & Mobile JS syntax + Android/iOS SIP core sync"
js_failed=0
js_count=0
while IFS= read -r -d '' js; do
    js_count=$((js_count + 1))
    if ! node --check "$js"; then
        err "JS syntax error: $js"
        js_failed=1
    fi
done < <(find "$ROOT/web/assets/js" -name '*.js' ! -name '*.min.js' -print0)
if [ -f "$ROOT/web/widget.js" ]; then
    js_count=$((js_count + 1))
    if ! node --check "$ROOT/web/widget.js"; then
        err "JS syntax error: $ROOT/web/widget.js"
        js_failed=1
    fi
fi
if [ "$js_failed" -eq 0 ]; then
    ok "all ${js_count} web JS files syntax-valid"
fi

if node --test "$ROOT"/web/tests/js/*.test.mjs >/dev/null 2>&1; then
    ok "web JS unit tests (node --test web/tests/js)"
else
    err "web JS unit tests failed: node --test web/tests/js/*.test.mjs"
fi

ANDROID_CORE="$PROJECTS_DIR/AiPBX-Android/app/src/main/assets/aipbx-sip-core.js"
IOS_CORE="$PROJECTS_DIR/AiPBX-ios/AiPBX/Resources/aipbx-sip-core.js"
if [ -f "$ANDROID_CORE" ] && [ -f "$IOS_CORE" ]; then
    if node --check "$ANDROID_CORE" && cmp -s "$ANDROID_CORE" "$IOS_CORE"; then
        ok "Android & iOS aipbx-sip-core.js are syntax-clean and byte-for-byte identical"
    else
        err "Android and iOS aipbx-sip-core.js differ or have syntax errors"
    fi
else
    printf '  [SKIP] sibling mobile repos not found next to %s\n' "$ROOT"
fi

step "5. Plugin isolation, manifest, RBAC/audit contract & upgrade-path checks"
if python3 "$ROOT/scripts/check_plugins.py" >/dev/null; then
    ok "bundled official plugins passed check_plugins.py"
else
    err "bundled official plugins failed check_plugins.py"
fi
COMMUNITY_PLUGINS_DIR="$PROJECTS_DIR/AiPBX-plugins/plugins/community"
if [ -d "$COMMUNITY_PLUGINS_DIR" ]; then
    if python3 "$ROOT/scripts/check_plugins.py" --plugins-dir "$COMMUNITY_PLUGINS_DIR" >/dev/null; then
        ok "AiPBX-plugins community plugins passed check_plugins.py (manifest + core RBAC/audit contracts)"
    else
        err "AiPBX-plugins community plugins failed check_plugins.py"
    fi
fi
PLUGINS_TEST="$PROJECTS_DIR/AiPBX-plugins/scripts/tests/plugin-isolation-runners.php"
PLUGINS_UPGRADE_TEST="$PROJECTS_DIR/AiPBX-plugins/scripts/tests/plugin-upgrade-paths.php"
if [ -f "$PLUGINS_TEST" ]; then
    if php "$PLUGINS_TEST" >/dev/null; then
        ok "AiPBX-plugins isolation runners verified"
    else
        err "AiPBX-plugins isolation runners test failed"
    fi
else
    printf '  [SKIP] sibling AiPBX-plugins repo not found\n'
fi
if [ -f "$PLUGINS_UPGRADE_TEST" ]; then
    if AIPBX_CORE_DIR="$ROOT" php "$PLUGINS_UPGRADE_TEST" >/dev/null; then
        ok "AiPBX-plugins schema & upgrade-path static contracts verified"
    else
        err "AiPBX-plugins schema & upgrade-path static check failed"
    fi
fi

echo ""
if [ "$FAIL" -ne 0 ]; then
    echo "PRE-RELEASE CHECK FAILED" >&2
    exit 1
fi
echo "PRE-RELEASE CHECK PASSED"
