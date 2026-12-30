#!/usr/bin/env python3
"""Validate database migrator privilege isolation (P1.3) and Asterisk CLI restrictions (P1.4)."""
import ast
import configparser
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest

ROOT_DIR = Path(__file__).resolve().parents[1]


class PrivilegeIsolationTest(unittest.TestCase):
    def test_cli_permissions_file_restricts_www_data(self):
        conf_path = ROOT_DIR / 'conf/asterisk/cli_permissions.conf'
        self.assertTrue(conf_path.is_file(), "cli_permissions.conf must exist")

        lines = conf_path.read_text().splitlines()
        current_section = None
        sections = {}
        for line in lines:
            line = line.strip()
            if not line or line.startswith(';'):
                continue
            if line.startswith('[') and line.endswith(']'):
                current_section = line[1:-1].strip()
                sections[current_section] = []
            elif current_section and '=' in line:
                k, v = line.split('=', 1)
                sections[current_section].append((k.strip(), v.strip()))

        # 1. [general] default_perm = deny
        self.assertIn('general', sections)
        general_dict = dict(sections['general'])
        self.assertEqual('deny', general_dict.get('default_perm'))

        # 2. [root] and [asterisk] have permit = all
        self.assertIn('root', sections)
        self.assertIn(('permit', 'all'), sections['root'])
        self.assertIn('asterisk', sections)
        self.assertIn(('permit', 'all'), sections['asterisk'])

        # 3. [www-data] has deny = all as first rule
        self.assertIn('www-data', sections)
        www_rules = sections['www-data']
        self.assertEqual(('deny', 'all'), www_rules[0])

        permitted_commands = [v for k, v in www_rules if k == 'permit']

        for pat in permitted_commands:
            self.assertTrue(pat.startswith('^') and pat.endswith('$'), f"permit '{pat}' must be anchored with ^...$")

        # 4. Check forbidden dangerous commands are NOT permitted
        dangerous = [
            'core stop',
            'core stop now',
            'core restart now',
            'core restart gracefully',
            'module load /tmp/bad.so',
            'module unload chan_pjsip.so',
            '! /bin/sh',
            '! id',
            'file convert /etc/shadow /tmp/shadow',
            'cli show permissions',
            'config reload',
            'channel originate Local/100@cc-internal application System /bin/sh',
            'channel originate Local/100@other extension 100@from-internal',
            'channel originate Local/100@cc-internal extension 100@evil-context',
            # Asterisk searches a permit anywhere in the command: an allowed phrase
            # inside a forbidden command must not open it (hence the ^...$ anchors).
            'module load x pjsip show.x',
            'zz core show version',
            'channel originate Local/1@x application System "sh -c id # pjsip show x"',
        ]
        for cmd in dangerous:
            matched = False
            for pat in permitted_commands:
                if re.search(pat, cmd, re.IGNORECASE):
                    matched = True
                    break
            self.assertFalse(matched, f"Dangerous command '{cmd}' must NOT match any permit pattern in [www-data]")

        # 5. Check legitimate operational commands ARE permitted
        legitimate = [
            'core show version',
            'core show uptime seconds',
            'core show channels concise',
            'core show channels count',
            'pjsip show contacts',
            'pjsip show endpoints',
            'queue show',
            'queue add member Local/100@from-internal-pbx/n to support',
            'queue add member Local/212@from-internal-pbx/n to Registrador penalty 0 as "Agent 212" state_interface hint:212@from-internal-pbx',
            'queue remove member Local/100@from-internal-pbx/n from support',
            'queue pause member Local/100@from-internal-pbx/n queue support',
            'queue pause member Local/999@from-internal-pbx/n queue support reason Break',
            'queue unpause member Local/100@from-internal-pbx/n queue support',
            'queue set penalty 10 on Local/100001@from-internal-pbx/n in support',
            'database show trunkblock',
            'database get Queue/PersistentMembers support',
            'database put Queue/PersistentMembers support 100',
            'database del Queue/PersistentMembers support',
            'confbridge list 800',
            'confbridge kick 800 PJSIP/100-00000001',
            'confbridge mute 800 PJSIP/100-00000001',
            'confbridge unmute 800 PJSIP/100-00000001',
            'dialplan reload',
            'pjsip reload',
            'queue reload all',
            'core reload',
            'moh reload',
            'voicemail reload',
            'module reload indications',
            'module reload res_rtp_asterisk.so',
            'module reload udptl',
            'module show like res_hep_pjsip.so',
            'module load res_hep_pjsip.so',
            'module show like res_hep_rtcp.so',
            'module load res_hep_rtcp.so',
            'module show like res_pjsip_acl.so',
            'module load res_pjsip_acl.so',
            'devstate change Custom:dnd_100 INUSE',
            'pjsip set logger on',
            'pjsip set logger off',
            'database deltree blacklist',
            'config show help pjsip',
            'dialplan show 100@from-internal',
            'core restart when convenient',
            'fax show sessions',
            'pjsip send notify aipbx-check-cfg endpoint 100',
            'pjsip send notify aipbx-reboot endpoint 200',
            'channel originate Local/100@cc-internal extension 05551234567@from-internal-web',
            'channel request hangup PJSIP/100-00000001',
            'logger rotate',
            'logger reload',
            'manager reload',
        ]
        for cmd in legitimate:
            # Asterisk 22 ast_cli_command_full() strips quotes and truncates the reconstructed
            # command to AST_MAX_ARGS (64) bytes before matching cli_permissions.conf.
            ast_cmd = cmd.replace('"', '')
            for variant in (ast_cmd, ast_cmd[:63], ast_cmd[:64]):
                matched = any(re.search(pat, variant, re.IGNORECASE) for pat in permitted_commands)
                self.assertTrue(
                    matched,
                    f"Operational command '{variant}' (from '{cmd}') should be permitted for [www-data]",
                )

    def test_all_codebase_asterisk_commands_are_permitted_in_cli_permissions(self):
        """Dynamic audit: all Asterisk CLI commands invoked across web/ and plugins/
        must match at least one permitted pattern in cli_permissions.conf for [www-data]."""
        conf_path = ROOT_DIR / 'conf' / 'asterisk' / 'cli_permissions.conf'
        self.assertTrue(conf_path.is_file())
        permitted = []
        in_www = False
        for line in conf_path.read_text().splitlines():
            l = line.strip()
            if l == '[www-data]':
                in_www = True
            elif l.startswith('[') and l.endswith(']'):
                in_www = False
            elif in_www and l.startswith('permit = '):
                pat = l.partition('=')[2].strip()
                permitted.append(re.compile(pat, re.IGNORECASE))

        php_targets = list((ROOT_DIR / 'web').rglob('*.php')) + list((ROOT_DIR / 'plugins').rglob('*.php'))
        # Exclude vendor and unit tests from source audit
        php_files = [p for p in php_targets if 'vendor' not in p.parts and 'tests' not in p.parts]

        def sanitize_cmd(raw: str) -> str:
            # Replace PHP variables / expressions with safe dummy values
            s = re.sub(r'\{\$[A-Za-z0-9_]+\}', '100', raw)
            s = re.sub(r'\$[A-Za-z0-9_]+', '100', s)
            s = re.sub(r'sprintf\s*\([^,]+,\s*', '', s)
            s = s.replace('%s', '100').replace('%d', '100')
            s = s.replace('"', '').replace("'", '').replace('\\', '').strip()
            return s

        commands_found = []
        for pf in php_files:
            txt = pf.read_text(encoding='utf-8', errors='ignore')
            lines = txt.splitlines()
            for idx, line in enumerate(lines, 1):
                if 'execCLI' in line or 'asterisk -rx' in line or 'notifyCommand' in line:
                    # Match literals inside execCLI('...') or execCLI("...")
                    for m in re.finditer(r'execCLI\s*\(\s*([\'\"][^\'\"]+[\'\"])', line):
                        val = m.group(1)[1:-1].strip()
                        if val and not val.startswith('$') and val != 'a command that does not exist':
                            commands_found.append((pf, idx, sanitize_cmd(val)))
                    # Match literals inside escapeshellarg('...')
                    for m in re.finditer(r'escapeshellarg\s*\(\s*([\'\"][^\'\"]+[\'\"])', line):
                        val = m.group(1)[1:-1].strip()
                        if val and not val.startswith('$') and val != 'a command that does not exist':
                            commands_found.append((pf, idx, sanitize_cmd(val)))
                    # Match string concatenation with asterisk -rx
                    for m in re.finditer(r'asterisk\s+-rx\s+[\'\"].*?escapeshellarg\s*\(\s*([^\)]+)\)', line):
                        val = m.group(1).strip()
                        if val and not val.startswith('$'):
                            commands_found.append((pf, idx, sanitize_cmd(val)))
                    # Match sprintf channel originate or similar commands
                    for m in re.finditer(r'sprintf\s*\(\s*[\'\"](channel originate[^\'\"]+)[\'\"]', line):
                        val = m.group(1).strip()
                        commands_found.append((pf, idx, sanitize_cmd(val)))
                    # Match pjsip send notify template
                    for m in re.finditer(r'[\'\"](pjsip send notify[^\'\"]+)[\'\"]', line):
                        val = m.group(1).strip()
                        commands_found.append((pf, idx, sanitize_cmd(val)))

        self.assertGreater(len(commands_found), 15, "Should find multiple Asterisk CLI commands across codebase")

        unmatched = []
        for pf, idx, cmd in commands_found:
            # Skip non-command fragments or empty strings
            if not cmd or cmd.startswith('.'):
                continue
            for variant in (cmd, cmd[:63], cmd[:64]):
                matched = any(p.search(variant) for p in permitted)
                if not matched:
                    unmatched.append(f"{pf.relative_to(ROOT_DIR)}:{idx} -> '{variant}' (full: '{cmd}')")
                    break

        self.assertEqual(unmatched, [], f"The following codebase CLI commands are NOT permitted in cli_permissions.conf:\n" + "\n".join(unmatched))

    def _get_installer_code(self):
        code = (ROOT_DIR / 'install.sh').read_text()
        steps_dir = ROOT_DIR / 'scripts' / 'install'
        if steps_dir.is_dir():
            for p in sorted(steps_dir.glob('*.sh')):
                code += '\n' + p.read_text()
        return code

    def test_install_script_separates_ddl_and_dml_environments(self):
        install_sh = self._get_installer_code()

        # DDL user/pass must NOT appear in generated /etc/ai-pbx.env template
        env_heredoc_match = re.search(r'cat > /etc/ai-pbx\.env << ENVFILE(.*?)ENVFILE', install_sh, re.DOTALL)
        self.assertIsNotNone(env_heredoc_match, "install.sh must generate /etc/ai-pbx.env")
        env_content = env_heredoc_match.group(1)

        self.assertNotIn('MIGRATOR_DB_USER', env_content, "MIGRATOR_DB_USER must NOT be written to /etc/ai-pbx.env")
        self.assertNotIn('MIGRATOR_DB_PASS', env_content, "MIGRATOR_DB_PASS must NOT be written to /etc/ai-pbx.env")
        self.assertIn('DB_USER=${DB_USER}', env_content)
        self.assertIn('DB_PASS=${DB_PASS}', env_content)

        # Migrator env file must be created with 0600 root:root
        self.assertIn('/etc/ai-pbx-migrator.env', install_sh)
        self.assertIn('chmod 0600 /etc/ai-pbx-migrator.env', install_sh)
        self.assertIn('chown root:root /etc/ai-pbx-migrator.env', install_sh)

        # Parent /etc/asterisk must NOT be 2775 (group writable)
        self.assertNotIn('chmod 2775 /etc/asterisk\n', install_sh)
        self.assertIn('chmod 0755 /etc/asterisk', install_sh)

        # cli_permissions.conf must be installed and protected
        self.assertIn('cli_permissions.conf', install_sh)
        self.assertIn('/etc/asterisk/cli_permissions.conf', install_sh)

    def test_aipbx_priv_validates_plugin_schema_subcommand(self):
        priv_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv').read_text()
        self.assertIn('plugin-schema)', priv_sh)
        self.assertIn('plugin_schema.php', priv_sh)
        # Test command argument validation pattern
        slug_match = re.search(r'plugin-schema\).*?match "\$2" \'([^\']+)\'', priv_sh, re.DOTALL)
        self.assertIsNotNone(slug_match)
        re_pattern = slug_match.group(1)
        self.assertTrue(re.match(re_pattern, 'auto-dialer'))
        self.assertTrue(re.match(re_pattern, 'ai_voicemail'))
        self.assertFalse(re.match(re_pattern, '../evil'))
        self.assertFalse(re.match(re_pattern, 'plugin;rm -rf /'))

    def test_web_port_handler_is_dispatched_and_validates_ports(self):
        """#187: the portal's own HTTPS port. The handler is only reachable through
        a literal in aipbx-priv, and it refuses the ports other AiPBX services bind."""
        priv_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv').read_text()
        self.assertRegex(priv_sh, r'\n    web-port\)\n        load webport\n')
        handler = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/webport.sh').read_text()
        self.assertIn('usage: web-port apply PORT', handler)
        self.assertIn('match "$port" \'^[0-9]{1,5}$\'', handler)
        # Every port the installer already binds is refused, so a change cannot
        # take nginx or Asterisk offline by binding their port a second time.
        for reserved in ['22', '80', '5060', '5061', '8443', '8089', '15349']:
            self.assertIn(reserved, handler, f'port {reserved} must be refused')
        # nginx must validate before the reload, and the previous file is restored.
        self.assertIn('nginx -t -q', handler)
        self.assertIn('restore_webport', handler)
        # fail2ban keeps banning the portal port too.
        f2b = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/f2b.sh').read_text()
        self.assertIn('sync-web-ports', f2b)
        self.assertIn('[aipbx-web]', f2b)

    def test_nginx_stream_connection_limits(self):
        install_sh = self._get_installer_code()
        self.assertIn('limit_conn_zone $binary_remote_addr zone=aipbx_stream_conn:10m', install_sh)
        self.assertIn('limit_conn aipbx_stream_conn 128', install_sh)
        self.assertIn('preread_timeout 5s', install_sh)

    def test_service_sandbox_inaccessible_paths(self):
        install_sh = self._get_installer_code()
        self.assertIn('-/etc/ai-pbx-migrator.env', install_sh)
        self.assertIn('UMask=0027', install_sh)

    def test_sync_transports_tls_verification(self):
        sync_code = (ROOT_DIR / 'web/src/sync/SyncTransports.php').read_text()
        self.assertIn('ca_list_file', sync_code)
        self.assertIn('verify_server', sync_code)

    def test_restore_rejects_reserved_database_users(self):
        restore_code = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        self.assertIn('RESERVED_DB_USERS', restore_code)
        self.assertIn("'root'", restore_code)
        self.assertIn("'mysql'", restore_code)
        self.assertIn("'mariadb.sys'", restore_code)
        # Check that untrusted restore preserves local DB_USER and DB_PASS
        self.assertIn("local_db", restore_code)
        self.assertIn('preserve_runtime_db', restore_code)

    def restore_env_merger(self):
        source = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        python = source.split("<<'PY'\n", 1)[1].split('\nPY\n}', 1)[0]
        definition = next(node for node in ast.parse(python).body
                          if isinstance(node, ast.FunctionDef) and node.name == 'preserve_runtime_db')
        namespace = {}
        exec(compile(ast.Module(body=[definition], type_ignores=[]), '<restore-env>', 'exec'), namespace)
        return namespace['preserve_runtime_db']

    def test_restore_keeps_literal_local_passwords(self):
        merge = self.restore_env_merger()
        for password in [r'fixture&value/with\backslash', "'quoted&value'", 'fixture=with$characters']:
            with self.subTest(password=password):
                current = 'DB_USER=aipbx_portal\nDB_PASS=' + password + '\n'
                result = merge('DB_USER=uploaded\nDB_PASS=uploaded\nSITE_NAME=Restored\n', current)
                self.assertEqual('SITE_NAME=Restored\n' + current, result)

    def test_restore_adds_missing_credentials_and_removes_duplicates(self):
        merge = self.restore_env_merger()
        current = 'DB_USER=aipbx_portal\nDB_PASS=fixture\n'
        for uploaded in ['SITE_NAME=Restored', 'SITE_NAME=Restored\nDB_USER=uploaded\nDB_USER=other\n DB_PASS=uploaded\n']:
            self.assertEqual('SITE_NAME=Restored\n' + current, merge(uploaded, current))

    def test_restore_refuses_missing_local_credentials(self):
        merge = self.restore_env_merger()
        for current in ['', 'DB_USER=aipbx_portal\n', 'DB_USER=aipbx_portal\nDB_PASS=\n']:
            with self.assertRaises(ValueError):
                merge('DB_USER=uploaded\nDB_PASS=uploaded\n', current)

    def test_mariadb_installer_rejects_reserved_users(self):
        install_sh = self._get_installer_code()
        self.assertIn('for reserved in root admin mysql mariadb.sys', install_sh)
        self.assertIn('Runtime database user cannot be reserved user', install_sh)

    def test_aipbx_priv_validates_plugin_unit_and_tls_policy_and_vpn_psk(self):
        priv_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv').read_text()

        # plugin-unit must validate slug format and dispatch via systemd-run
        self.assertIn('plugin-unit)', priv_sh)
        self.assertIn('/usr/local/sbin/aipbx-plugin-unit', priv_sh)
        unit_slug = re.search(r'plugin-unit\).*?match "\$2" \'([^\']+)\'', priv_sh, re.DOTALL)
        self.assertIsNotNone(unit_slug)
        self.assertTrue(re.match(unit_slug.group(1), 'auto-dialer'))
        self.assertFalse(re.match(unit_slug.group(1), '../evil'))
        self.assertFalse(re.match(unit_slug.group(1), 'bad_slug'))

        # tls-policy must validate strict modes, probe host (Bash ERE), ALPN allowlist, and dispatch apply-turns
        self.assertIn('tls-policy)', priv_sh)
        self.assertIn('/usr/local/sbin/aipbx-tls-policy', priv_sh)
        self.assertIn('match "$1" \'^(hybrid|strict_tls13|classical)$\'', priv_sh)
        self.assertIn('match "$1" \'^(default|tls13_only)$\'', priv_sh)
        probe_host = re.search(r'probe\).*?match "\$1" \'([^\']+)\'', priv_sh, re.DOTALL)
        self.assertIsNotNone(probe_host)
        bash_re = probe_host.group(1)
        self.assertTrue(re.match(bash_re, '127.0.0.1'))
        self.assertTrue(re.match(bash_re, '[::1]'))
        self.assertFalse(re.match(bash_re, '127.0.0.1;rm -rf /'))
        check_bash = subprocess.run(
            ['bash', '-c', '[[ "127.0.0.1" =~ $1 ]] && [[ "[::1]" =~ $1 ]] && ! [[ "evil;x" =~ $1 ]]', '_', bash_re],
            capture_output=True, text=True,
        )
        self.assertEqual(0, check_bash.returncode)

        # vpn must expose peer-rotate-psk in allowlist
        self.assertIn('peer-rotate-psk', priv_sh)

        # update subcommands dispatch through aipbx-priv.d/update.sh, enforce shared locks, and validate policy args
        self.assertRegex(priv_sh, r'\n    update\)\n        load update\n')
        update_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/update.sh').read_text()
        self.assertIn('priv_update_check_idle', update_sh)
        self.assertIn('/run/aipbx-auto-update.lock', update_sh)
        self.assertIn('/usr/local/sbin/aipbx-system-state update-policy', update_sh)
        self.assertIn('/usr/local/sbin/aipbx-system-state update-channel', update_sh)
        self.assertIn("'^(stable|next)$'", update_sh)
        self.assertIn('/usr/local/sbin/aipbx-system-state reboot-policy', update_sh)
        self.assertIn("'^(disabled|once|daily|weekly)$'", update_sh)
        self.assertIn('[ -f /var/run/reboot-required ]', update_sh)
        self.assertIn('/run/aipbx-backup.lock', update_sh)
        self.assertIn('aipbx-reboot', update_sh)
        self.assertIn('/usr/local/sbin/aipbx-auto-update --run-now', update_sh)

        # aipbx-update enforces SSH signer verification on both release tags and nightly branch commits
        updater_sh = (ROOT_DIR / 'conf/sbin/aipbx-update').read_text()
        self.assertIn('verify-tag', updater_sh)
        self.assertIn('verify-commit', updater_sh)

        # ai subcommands dispatch through aipbx-priv.d/ai.sh
        self.assertRegex(priv_sh, r'\n    ai\)\n        load ai\n')
        ai_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/ai.sh').read_text()
        self.assertIn('/usr/local/sbin/aipbx-ai-setup', ai_sh)

        # ha subcommands enforce argument checks, shared update locks, and systemd-run dispatch
        ha_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/ha.sh').read_text()
        for sub in ('ensure-key', 'scan-host', 'watchdog-configure', 'watchdog-disable', 'install-keepalived'):
            self.assertIn(f'{sub})', ha_sh)
        self.assertIn('/run/aipbx-update.lock', ha_sh)
        self.assertIn('/run/aipbx-auto-update.lock', ha_sh)
        self.assertIn('aipbx-ha-install-keepalived', ha_sh)

    def test_phase1_privilege_and_installer_hardening_invariants(self):
        priv_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv').read_text()
        self.assertIn('priv_lock_check()', priv_sh)

        postfix_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/postfix.sh').read_text()
        self.assertIn("grep -qa '[[:cntrl:]]'", postfix_sh)

        for handler_name in ('webport.sh', 'f2b.sh'):
            text = (ROOT_DIR / 'conf/sbin/aipbx-priv.d' / handler_name).read_text()
            self.assertIn('10#$port', text, f'{handler_name} must normalize leading-zero ports')

        install_09 = (ROOT_DIR / 'scripts/install/09-asterisk.sh').read_text()
        self.assertIn('runuser -u www-data -- /usr/bin/php /var/www/html/src/asterisk_sync.php', install_09)

        install_08 = (ROOT_DIR / 'scripts/install/08-webservers.sh').read_text()
        self.assertIn('php_admin_flag engine off', install_08)
        self.assertIn('visudo -cf', install_08)

        agi_unit = (ROOT_DIR / 'conf/systemd/aipbx-agi.service').read_text()
        self.assertIn('InaccessiblePaths=-/etc/ai-pbx-migrator.env', agi_unit)

        merge = self.restore_env_merger()
        current = 'DB_NAME=local_pbx\nDB_USER=aipbx_portal\nDB_PASS=fixture\n'
        merged = merge('DB_NAME=evil_db\nDB_USER=up\nDB_PASS=up\nSITE_NAME=Ok\n', current)
        self.assertIn('DB_NAME=local_pbx', merged)
        self.assertNotIn('DB_NAME=evil_db', merged)

    def test_phase2_database_isolation_and_sql_security_invoker_preservation(self):
        mariadb_sh = (ROOT_DIR / 'scripts/install/06-mariadb.sh').read_text()
        self.assertIn('aipbx_chat', mariadb_sh)
        self.assertIn('must be different accounts', mariadb_sh)
        self.assertIn("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${DB_USER}'@'localhost';", mariadb_sh)
        self.assertIn("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${MIGRATOR_USER}'@'localhost';", mariadb_sh)

        webservers_sh = (ROOT_DIR / 'scripts/install/08-webservers.sh').read_text()
        self.assertIn("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'asterisk_odbc'@'localhost';", webservers_sh)
        self.assertIn('reapply_security_views.php', webservers_sh)

        chat_sh = (ROOT_DIR / 'scripts/install/10-chat.sh').read_text()
        self.assertIn("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'aipbx_chat'@'127.0.0.1';", chat_sh)
        self.assertNotIn('ON asterisk.', chat_sh)

        restore_sh = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        self.assertIn("'aipbx_chat'", restore_sh)
        self.assertIn('aipbx_chat|asterisk', restore_sh)
        self.assertIn('reapply_security_views.php', restore_sh)
        # sed pipeline must strip DEFINER= while preserving SQL SECURITY INVOKER
        sample = '/*!50013 DEFINER=`old_mig`@`localhost` SQL SECURITY INVOKER */\n'
        sed_res = subprocess.run(
            ['sed', '-E', r's#^(/\*!50013 )DEFINER=[^*]* (SQL SECURITY (DEFINER|INVOKER) \*/)$#\1\2#'],
            input=sample, capture_output=True, text=True, check=True,
        )
        self.assertEqual('/*!50013 SQL SECURITY INVOKER */\n', sed_res.stdout)

    def test_phase6_backup_restore_and_fax_hardening_invariants(self):
        # 1. aipbx-restore untrusted archive hardening
        restore_sh = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        self.assertIn('var/lib/aipbx/plugins/', restore_sh)
        self.assertIn('os.statvfs', restore_sh)
        self.assertIn('#exec', restore_sh)

        # 2. aipbx-priv.d/backup.sh checks both backup and restore locks on delete/fetch
        backup_priv = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/backup.sh').read_text()
        self.assertIn('/run/aipbx-restore.lock', backup_priv)
        self.assertIn('/run/aipbx-backup.lock', backup_priv)

        # 3. aipbx-backup-storage blocks loopback/IMDS/link-local SSRF targets & unverified unencrypted pull
        storage_path = ROOT_DIR / 'conf/sbin/aipbx-backup-storage'
        storage_code = storage_path.read_text()
        self.assertIn('BLOCKED_BACKUP_NETWORKS', storage_code)
        self.assertIn('--noproxy', storage_code)
        self.assertIn('--max-redirs', storage_code)
        self.assertIn('refusing unverified unencrypted archive', storage_code)

        import importlib.machinery
        import importlib.util
        loader = importlib.machinery.SourceFileLoader('aipbx_backup_storage_p6', str(storage_path))
        spec = importlib.util.spec_from_loader(loader.name, loader)
        mod = importlib.util.module_from_spec(spec)
        loader.exec_module(mod)

        for bad_ip in ('127.0.0.1', '169.254.169.254', '0.0.0.0', '100.64.0.1', '::1', 'fe80::1', 'fd00:ec2::254'):
            self.assertTrue(mod.is_blocked_ip(bad_ip), f'backup storage must block {bad_ip}')
        for ok_ip in ('192.168.1.50', '10.0.0.5', '198.51.100.10'):
            self.assertFalse(mod.is_blocked_ip(ok_ip), f'backup storage should allow {ok_ip}')
        for bad_host in ('localhost', 'metadata.google.internal', '127.0.0.1', '169.254.169.254'):
            with self.assertRaises(mod.BackupError):
                mod.validate_host_target(bad_host)

        # 4. Fax shell scripts: private stall state + no TIFF-as-PostScript fallback
        sweep_sh = (ROOT_DIR / 'web/bin/fax_pending_sweep.sh').read_text()
        self.assertIn('/var/lib/aipbx-system/private', sweep_sh)
        self.assertNotIn('/tmp/aipbx_fax_stall_state', sweep_sh)
        self.assertIn('mv -Tf', sweep_sh)

        incoming_sh = (ROOT_DIR / 'web/bin/process_incoming_fax.sh').read_text()
        self.assertNotIn('gs -sDEVICE=pdfwrite', incoming_sh)
        self.assertNotIn('command -v gs', incoming_sh)
        self.assertIn('set -uo pipefail', incoming_sh)

    def test_cert_deploy_does_not_clobber_mode_and_restore_handles_asterisk_comments(self):
        # 1. aipbx-cert do_deploy must not shadow $mode with directory permission bits (e.g. 0750).
        cert_sh = (ROOT_DIR / 'conf/sbin/aipbx-cert').read_text()
        self.assertIn('local dir_spec d grp dmode', cert_sh)
        self.assertNotIn('local dir_spec d grp mode', cert_sh)

        # 2. aipbx-restore Asterisk config scanner must ignore ; comments (e.g. Ubuntu's
        # stock cdr_pgsql.conf "on this system (check ...)") and allow regenerated
        # etc/asterisk/pbx/* & voicemail.conf while still blocking active RCE directives.
        restore_sh = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        m = re.search(r"py\(\) \{ python3 -I - \"\$@\" <<'PY'\n(.*?)\nPY\n\}", restore_sh, re.S)
        self.assertIsNotNone(m, 'embedded python block missing in aipbx-restore')
        py_src = m.group(1).split('\ncmd = sys.argv[1]', 1)[0]
        ns = {}
        exec(compile(py_src, 'aipbx-restore', 'exec'), ns)

        # Stock Ubuntu cdr_pgsql.conf comment mentioning "system (" must NOT trigger scanner
        stock_comment = b'; This is configured on this system (check for pgsessions.conf)\n[global]\n'
        self.assertIsNone(ns['DANGEROUS_ASTERISK_CONF'].search(ns['strip_asterisk_comments'](stock_comment)))

        # Block comment ;-- System(id) --; must NOT trigger scanner
        block_comment = b';-- System(id) --;\n[global]\n'
        self.assertIsNone(ns['DANGEROUS_ASTERISK_CONF'].search(ns['strip_asterisk_comments'](block_comment)))

        # Active System(), SHELL(), mailcmd= MUST still be caught
        for payload in (
            b'exten => s,1,System(id)\n',
            b'same => n,Set(X=${SHELL(whoami)})\n',
            b'mailcmd=/tmp/evil.sh\n',
        ):
            self.assertIsNotNone(ns['DANGEROUS_ASTERISK_CONF'].search(ns['strip_asterisk_comments'](payload)), payload)

        # Preprocessor #exec MUST be caught even before comment stripping
        self.assertIsNotNone(ns['EXEC_DIRECTIVE'].search(b'#exec /bin/sh -c id\n'))

        # Regenerated paths are recognized so untrusted extract_config skips them
        self.assertTrue(ns['is_regenerated_asterisk_path']('etc/asterisk/pbx/extensions_general.conf'))
        self.assertTrue(ns['is_regenerated_asterisk_path']('etc/asterisk/voicemail.conf'))
        self.assertFalse(ns['is_regenerated_asterisk_path']('etc/asterisk/extensions.conf'))

        # 3. MariaDB client rejects -e after `--`, and --binary-mode --one-database requires
        #    positional DB argument (not --database=) or it silently skips all statements.
        for rel in ('conf/sbin/aipbx-runtime-health', 'conf/sbin/aipbx-restore', 'conf/sbin/aipbx-update'):
            txt = (ROOT_DIR / rel).read_text()
            self.assertNotRegex(txt, r'mysql\b[^\n]*\s--\s[^\n]*\s-e\b', f'{rel} passes -e after -- to mysql')
            self.assertNotRegex(txt, r'--binary-mode\s+--one-database\s+--database=', f'{rel} pairs --binary-mode --one-database with --database=')

        # 4. Apache /chat/ws proxy must use mod_proxy_http upgrade=websocket (not ws://
        #    mod_proxy_wstunnel) so X-Forwarded-Host is forwarded for Go CheckOrigin, and
        #    the HTTPS backend vhost must assert X-Forwarded-Proto "https".
        webservers_sh = (ROOT_DIR / 'scripts/install/08-webservers.sh').read_text()
        self.assertNotIn('ProxyPass /chat/ws ws://', webservers_sh)
        self.assertEqual(
            webservers_sh.count('ProxyPass /chat/ws http://127.0.0.1:8086/ws upgrade=websocket'),
            2,
            'both Port 80 and Port 8443 vhosts must proxy /chat/ws with upgrade=websocket',
        )
        self.assertIn('RequestHeader set X-Forwarded-Proto "https"', webservers_sh)
        # 5. Apache CSP must permit Gravatar avatars in img-src without opening wildcard https:.
        self.assertIn(
            "img-src 'self' data: blob: https://www.gravatar.com https://secure.gravatar.com https://gravatar.com;",
            webservers_sh,
        )

    def test_restore_blocks_untrusted_symlink_chains_and_07_certs_guards_links(self):
        import io
        import tarfile

        restore_sh = (ROOT_DIR / 'conf/sbin/aipbx-restore').read_text()
        m = re.search(r"py\(\) \{ python3 -I - \"\$@\" <<'PY'\n(.*?)\nPY\n\}", restore_sh, re.S)
        self.assertIsNotNone(m, 'embedded python block missing in aipbx-restore')
        py_src = m.group(1).split('\ncmd = sys.argv[1]', 1)[0]
        ns = {}
        exec(compile(py_src, 'aipbx-restore', 'exec'), ns)

        def make_tar(entries):
            buf = io.BytesIO()
            with tarfile.open(fileobj=buf, mode='w:gz') as tf:
                for name, linkname in entries:
                    ti = tarfile.TarInfo(name=name)
                    if linkname is not None:
                        ti.type = tarfile.SYMTYPE
                        ti.linkname = linkname
                        tf.addfile(ti)
                    else:
                        data = b'dummy\n'
                        ti.size = len(data)
                        tf.addfile(ti, io.BytesIO(data))
            buf.seek(0)
            return buf

        # 1. Symlink chain that passes lexical normpath but escapes etc/asterisk on disk
        #    MUST be rejected in untrusted mode.
        evil_buf = make_tar([
            ('etc/asterisk/keys/l1', '.'),
            ('etc/asterisk/keys/asterisk.key', 'l1/l1/../../profile.d/zz.sh'),
        ])
        with tarfile.open(fileobj=evil_buf, mode='r:gz') as tf:
            with self.assertRaises(SystemExit):
                list(ns['members'](tf, untrusted=True))

        # 2. Exact certbot live -> ../../archive symlink MUST still be accepted in untrusted mode.
        le_buf = make_tar([
            ('etc/letsencrypt/archive/pbx.example.com/fullchain1.pem', None),
            ('etc/letsencrypt/live/pbx.example.com/fullchain.pem', '../../archive/pbx.example.com/fullchain1.pem'),
        ])
        with tarfile.open(fileobj=le_buf, mode='r:gz') as tf:
            extracted = [p for _, p in ns['members'](tf, untrusted=True)]
        self.assertIn('etc/letsencrypt/live/pbx.example.com/fullchain.pem', extracted)

        # 3. Non-climbing relative symlink inside its folder stays allowed in untrusted mode.
        ok_buf = make_tar([
            ('etc/asterisk/keys/asterisk.pem', None),
            ('etc/asterisk/keys/alias.pem', 'asterisk.pem'),
        ])
        with tarfile.open(fileobj=ok_buf, mode='r:gz') as tf:
            extracted = [p for _, p in ns['members'](tf, untrusted=True)]
        self.assertIn('etc/asterisk/keys/alias.pem', extracted)

        # 4. 07-certificates.sh must unlink symlinks before generating DTLS certs and use chown -h.
        certs_sh = (ROOT_DIR / 'scripts/install/07-certificates.sh').read_text()
        self.assertIn('for _k in asterisk.pem asterisk.key asterisk.crt; do', certs_sh)
        self.assertIn('chown -h asterisk:asterisk', certs_sh)


if __name__ == '__main__':
    unittest.main()
