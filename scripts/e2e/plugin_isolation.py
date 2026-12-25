#!/usr/bin/env python3
"""Root-only E2E regression checks for per-plugin systemd + Unix-socket isolation."""

from __future__ import annotations

import json
import os
from pathlib import Path
import pwd
import shutil
import subprocess

PRIV = '/usr/local/sbin/aipbx-priv'
SLUG = 'e2e-iso-test'
PLUGIN_DIR = Path('/var/lib/aipbx/plugins') / SLUG
SECRET_CANARY = Path('/etc/aipbx/secret.key')


def run(args: list[str], data: bytes | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(args, input=data, capture_output=True, text=True, timeout=60)


def check(ok: bool, label: str) -> None:
    if not ok:
        raise RuntimeError(label)
    print(f'PASS {label}', flush=True)


def curl_unix_as_www(sock: str, method: str, path: str, token: str | None = None, body: str | None = None) -> tuple[int, str]:
    cmd = [
        'runuser', '-u', 'www-data', '--',
        'curl', '-sS', '-o', '-', '-w', '\n%{http_code}',
        '--unix-socket', sock,
        '-X', method,
    ]
    if token is not None:
        cmd.extend(['-H', f'X-AiPBX-Plugin-Token: {token}'])
    if body is not None:
        cmd.extend(['-H', 'Content-Type: application/json', '--data', body])
    cmd.append(f'http://localhost{path}')
    res = run(cmd)
    if res.returncode != 0:
        raise RuntimeError(f'curl failed ({res.returncode}): {res.stderr}')
    parts = res.stdout.rsplit('\n', 1)
    payload = parts[0] if len(parts) == 2 else ''
    code = int(parts[1]) if len(parts) == 2 and parts[1].isdigit() else 0
    return code, payload


def main() -> None:
    if os.geteuid() != 0 or os.environ.get('AIPBX_E2E') != '1':
        raise RuntimeError('Use root and AIPBX_E2E=1 only on a disposable installation')

    created_canary = False
    if not SECRET_CANARY.exists():
        SECRET_CANARY.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
        SECRET_CANARY.write_text('e2e-top-secret-canary\n', encoding='utf-8')
        SECRET_CANARY.chmod(0o600)
        created_canary = True

    www = pwd.getpwnam('www-data')
    www_uid, www_gid = www.pw_uid, www.pw_gid

    try:
        shutil.rmtree(PLUGIN_DIR, ignore_errors=True)
        PLUGIN_DIR.mkdir(mode=0o750, parents=True, exist_ok=True)
        os.chown(PLUGIN_DIR, www_uid, www_gid)

        manifest = {
            'slug': SLUG,
            'name': 'E2E Isolation Test Plugin',
            'version': '1.0.0',
            'author': 'AiPBX E2E',
            'type': 'community',
            'service': {
                'runtime': 'php',
                'entry': 'service.php',
                'network': 'none',
                'memory_max': '128M',
                'cpu_quota': '25%',
                'public_http': True,
                'hooks': ['onCallEnded'],
            },
        }
        (PLUGIN_DIR / 'plugin.json').write_text(json.dumps(manifest, indent=2), encoding='utf-8')
        (PLUGIN_DIR / 'service.php').write_text(
            """<?php
return [
    'hooks' => [
        'onCallEnded' => static function (array $payload): array {
            return ['ok' => true, 'hook' => 'onCallEnded', 'call_id' => $payload['call_id'] ?? null];
        },
    ],
    'http' => [
        '/public' => static function (): array {
            return ['ok' => true, 'public' => true];
        },
        '/probe' => static function (): array {
            $ifaces = [];
            $netDev = @file_get_contents('/proc/net/dev');
            if (is_string($netDev)) {
                foreach (explode("\\n", $netDev) as $line) {
                    if (str_contains($line, ':')) {
                        $ifaces[] = trim(explode(':', $line, 2)[0]);
                    }
                }
            }
            $errno = 0;
            $errstr = '';
            $inetSock = @stream_socket_client('tcp://127.0.0.1:80', $errno, $errstr, 1);
            $inetBlocked = ($inetSock === false);
            if (is_resource($inetSock)) {
                fclose($inetSock);
            }
            return [
                'ok' => true,
                'uid' => function_exists('posix_geteuid') ? posix_geteuid() : -1,
                'secret_key_blocked' => (@file_get_contents('/etc/aipbx/secret.key') === false),
                'asterisk_blocked' => (@scandir('/etc/asterisk') === false),
                'var_lib_aipbx_blocked' => (@file_get_contents('/var/lib/aipbx/settings.key') === false && @scandir('/var/lib/aipbx') === false),
                'net_interfaces' => $ifaces,
                'inet_blocked' => $inetBlocked,
            ];
        },
    ],
];
""",
            encoding='utf-8',
        )
        os.chown(PLUGIN_DIR / 'plugin.json', www_uid, www_gid)
        os.chown(PLUGIN_DIR / 'service.php', www_uid, www_gid)

        en = run([PRIV, 'plugin-unit', 'enable', SLUG])
        check(en.returncode == 0, f'aipbx-priv plugin-unit enable {SLUG} succeeds ({en.stderr.strip()})')

        st_res = run([PRIV, 'plugin-unit', 'status', SLUG])
        check(st_res.returncode == 0, 'status command succeeds')
        st = json.loads(st_res.stdout)
        check(st.get('active_state') == 'active' and st.get('socket_exists') is True, 'systemd unit active and Unix socket exists')
        check(int(st.get('main_pid', 0)) > 0, 'unit reports live MainPID')

        token_file = Path(f'/etc/aipbx/plugins/{SLUG}/api_token')
        check(token_file.is_file() and (token_file.stat().st_mode & 0o777) == 0o640, 'api_token has mode 0640')
        token = token_file.read_text(encoding='utf-8').strip()
        sock = st['socket_path']

        code, body = curl_unix_as_www(sock, 'GET', '/healthz', token=token)
        check(code == 200 and json.loads(body).get('ok') is True, 'Unix socket /healthz returns 200 with valid token')

        code, body = curl_unix_as_www(sock, 'POST', '/hook/onCallEnded', token=token, body='{"call_id":"e2e-1"}')
        hook_json = json.loads(body)
        check(code == 200 and hook_json.get('hook') == 'onCallEnded' and hook_json.get('call_id') == 'e2e-1', 'POST /hook/onCallEnded roundtrip works')

        code, body = curl_unix_as_www(sock, 'GET', '/probe', token=token)
        probe = json.loads(body)
        check(code == 200 and probe.get('uid', 0) >= 61184, f"process runs under DynamicUser UID ({probe.get('uid')})")
        check(probe.get('secret_key_blocked') is True, 'DynamicUser cannot read /etc/aipbx/secret.key')
        check(probe.get('asterisk_blocked') is True, 'DynamicUser cannot read /etc/asterisk')
        check(probe.get('var_lib_aipbx_blocked') is True, 'DynamicUser cannot read /var/lib/aipbx')
        check(probe.get('net_interfaces') == ['lo'], f"network=none exposes only lo ({probe.get('net_interfaces')})")
        check(probe.get('inet_blocked') is True, 'AF_INET socket creation blocked under network=none')

        bad_code, _ = curl_unix_as_www(sock, 'GET', '/healthz', token='wrong-token-value')
        check(bad_code in (401, 403), f'wrong token rejected over Unix socket (HTTP {bad_code})')

        notok_code, _ = curl_unix_as_www(sock, 'GET', '/healthz', token=None)
        check(notok_code in (401, 403), f'missing token rejected over Unix socket (HTTP {notok_code})')

        # Verify Apache front-end proxy path (TLS terminated by nginx/apache):
        # internal /healthz and /hook endpoints must stay blocked publicly (HTTP 403),
        # while ordinary public_http routes (/public) are proxied cleanly (HTTP 200).
        hz_res = run(['curl', '-sk', '-o', '-', '-w', '\n%{http_code}', f'https://127.0.0.1/api/plugins/{SLUG}/healthz'])
        check(hz_res.returncode == 0, f'public_http healthz probe curl succeeded ({hz_res.stderr.strip()})')
        hz_parts = hz_res.stdout.rsplit('\n', 1)
        hz_code = int(hz_parts[1]) if len(hz_parts) == 2 and hz_parts[1].isdigit() else 0
        check(hz_code == 403, f'public_http proxy blocks internal /api/plugins/{SLUG}/healthz with HTTP 403 (got {hz_code})')

        pub_res = run(['curl', '-sk', '-o', '-', '-w', '\n%{http_code}', f'https://127.0.0.1/api/plugins/{SLUG}/public'])
        check(pub_res.returncode == 0, f'public_http proxy curl succeeded ({pub_res.stderr.strip()})')
        pub_parts = pub_res.stdout.rsplit('\n', 1)
        pub_code = int(pub_parts[1]) if len(pub_parts) == 2 and pub_parts[1].isdigit() else 0
        check(pub_code == 200 and json.loads(pub_parts[0]).get('public') is True,
              f'public_http proxy /api/plugins/{SLUG}/public returns HTTP 200 (got {pub_code})')
    finally:
        rm_res = run([PRIV, 'plugin-unit', 'remove', SLUG])
        shutil.rmtree(PLUGIN_DIR, ignore_errors=True)
        if created_canary and SECRET_CANARY.exists():
            SECRET_CANARY.unlink()
        check(rm_res.returncode == 0, f'plugin-unit remove {SLUG} cleans up cleanly')
        check(not Path(f'/etc/systemd/system/aipbx-plugin-{SLUG}.service').exists(), 'unit file removed')
        check(not Path(f'/etc/apache2/aipbx/plugins/{SLUG}.conf').exists(), 'Apache proxy conf removed')
        check(not Path(f'/run/aipbx-plugins/{SLUG}/plugin.sock').exists(), 'Unix socket removed')


if __name__ == '__main__':
    main()
