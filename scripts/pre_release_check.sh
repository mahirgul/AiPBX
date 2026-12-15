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

step "1. Shell syntax check (aipbx-priv + aipbx-priv.d)"
if bash -n "$ROOT/conf/sbin/aipbx-priv" "$ROOT"/conf/sbin/aipbx-priv.d/*.sh; then
    ok "aipbx-priv and $(ls -1 "$ROOT"/conf/sbin/aipbx-priv.d/*.sh | wc -l) handlers valid"
else
    err "shell syntax error in aipbx-priv"
fi

step "2. Python helper & security tests"
if (cd "$ROOT/scripts" && python3 -m unittest \
    test_privilege_isolation \
    test_tls_policy \
    test_aipbx_ha \
    test_aipbx_vpn); then
    ok "privilege isolation, TLS policy, HA, and VPN tests passed"
else
    err "python helper tests failed"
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
for js in \
    "$ROOT/web/assets/js/header_phone.js" \
    "$ROOT/web/assets/js/header_phone_transfer.js" \
    "$ROOT/web/assets/js/header_phone_devices.js" \
    "$ROOT/web/assets/js/header_phone_video.js" \
    "$ROOT/web/assets/js/chat.js" \
    "$ROOT/web/assets/js/chat_groups.js" \
    "$ROOT/web/assets/js/nav.js" \
    "$ROOT/web/assets/js/meeting_room.js" \
    "$ROOT/web/assets/js/push_settings.js" \
    "$ROOT/web/widget.js"; do
    if node --check "$js"; then
        ok "syntax ok: $(basename "$js")"
    else
        err "JS syntax error: $js"
    fi
done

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

step "5. Plugin isolation, schema & upgrade-path checks (AiPBX-plugins)"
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
