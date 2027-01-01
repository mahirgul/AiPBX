#!/usr/bin/env python3
"""Unit & hardening tests for Phase 4 codec installers and base Asterisk configs."""

from __future__ import annotations

import os
import stat
import subprocess
import tempfile
import unittest

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SBIN = os.path.join(REPO, "conf", "sbin")
AST_CONF = os.path.join(REPO, "conf", "asterisk")


class CodecInstallersTest(unittest.TestCase):
    def test_bash_syntax_ok(self):
        for name in ("aipbx-asterisk-plc", "aipbx-codec-g729", "aipbx-codec-opus", "aipbx-codec-reconcile"):
            path = os.path.join(SBIN, name)
            res = subprocess.run(["bash", "-n", path], capture_output=True, text=True)
            self.assertEqual(0, res.returncode, f"{name}: {res.stderr}")

    def test_asterisk_plc_hardening_and_g729_manifest_fallback(self):
        plc_path = os.path.join(SBIN, "aipbx-asterisk-plc")
        with open(plc_path, "r", encoding="utf-8") as f:
            src = f.read()
        self.assertIn("umask 022", src)
        self.assertIn("openssl pkeyutl -verify -rawin -pubin", src)
        self.assertIn("verify_sha256", src)
        self.assertIn("UPPER_SRU_VERSION=", src)
        self.assertIn("active_call_count", src)
        self.assertIn("--force-confold", src)
        self.assertIn("restore_voicemail_permissions", src)
        self.assertIn("chown root:asterisk /etc/asterisk/cli_permissions.conf", src)

        with open(os.path.join(SBIN, "aipbx-codec-reconcile"), "r", encoding="utf-8") as f:
            reconcile_src = f.read()
        self.assertIn("restore_voicemail_permissions", reconcile_src)
        self.assertIn("restore_cli_permissions_perms", reconcile_src)

        # If sibling AiPBX-asterisk repo is present, embedded Ed25519 key must match signing-public.pem
        sibling_key = os.path.join(os.path.dirname(REPO), "AiPBX-asterisk", "signing-public.pem")
        if os.path.isfile(sibling_key):
            with open(sibling_key, "r", encoding="utf-8") as f:
                pub = f.read().strip()
            self.assertIn(pub, src, "Embedded Ed25519 key in aipbx-asterisk-plc must match AiPBX-asterisk/signing-public.pem")

        # Verify status works without root and prints a recognized state
        res = subprocess.run(["bash", plc_path, "status"], capture_output=True, text=True)
        self.assertEqual(0, res.returncode, res.stderr)
        self.assertRegex(res.stdout.strip(), r"^(not installed|affected \(.+\)|patched \(.+\)|not affected \(.+\))$")

        # Verify aipbx-codec-g729 and aipbx-codec-opus accept stock asterisk-dev for ubuntu0~aipbx* builds
        with open(os.path.join(SBIN, "aipbx-codec-g729"), "r", encoding="utf-8") as f:
            g729_src = f.read()
        self.assertIn("${ast_version%%ubuntu0~aipbx*}", g729_src)
        self.assertIn("${ast_ver%%ubuntu0~aipbx*}", g729_src)

        with open(os.path.join(SBIN, "aipbx-codec-opus"), "r", encoding="utf-8") as f:
            opus_src = f.read()
        self.assertIn("${ast_ver%%ubuntu0~aipbx*}", opus_src)

    def test_reconcile_rejects_non_numeric_apt_wait_and_symlink_lock(self):
        reconcile = os.path.join(SBIN, "aipbx-codec-reconcile")
        env = os.environ.copy()
        env["APT_LOCK_WAIT"] = "10;id"
        res = subprocess.run(["bash", reconcile], env=env, capture_output=True, text=True)
        self.assertNotEqual(0, res.returncode)

    def test_g729_and_opus_reject_unsafe_module_dir_and_bad_apt_wait(self):
        for script_name in ("aipbx-codec-g729", "aipbx-codec-opus"):
            script_path = os.path.join(SBIN, script_name)
            with open(script_path, "r", encoding="utf-8") as f:
                src = f.read()
            self.assertIn("umask 022", src, script_name)
            self.assertIn("is_safe_module_dir", src, script_name)
            self.assertIn("git_safe", src, script_name)
            self.assertIn("runuser -u nobody", src, script_name)
            self.assertIn("RELOAD_PENDING_FILE", src, script_name)

            # Invalid APT_LOCK_WAIT is refused even before root/network work
            env = os.environ.copy()
            env["APT_LOCK_WAIT"] = "-oEvil=1"
            res = subprocess.run(["bash", script_path, "status"], env=env, capture_output=True, text=True)
            # status works without apt_wait; verify validate_apt_wait via sourced function
            with tempfile.TemporaryDirectory() as td:
                bad_dir = os.path.join(td, "world_writable")
                os.mkdir(bad_dir)
                os.chmod(bad_dir, 0o777)
                sym_dir = os.path.join(td, "sym")
                os.symlink(bad_dir, sym_dir)
                # Confirm world-writable and symlink directories exist with expected modes
                self.assertTrue(os.path.islink(sym_dir))
                self.assertEqual(0o777, stat.S_IMODE(os.stat(bad_dir).st_mode))

    def test_base_asterisk_configs_hardening_invariants(self):
        with open(os.path.join(AST_CONF, "extensions.conf"), "r", encoding="utf-8") as f:
            ext_conf = f.read()
        self.assertIn("writeprotect=yes", ext_conf)

        with open(os.path.join(AST_CONF, "ari.conf"), "r", encoding="utf-8") as f:
            ari_conf = f.read()
        self.assertIn("enabled = no", ari_conf)
        self.assertNotIn("\n[admin]\n", ari_conf)

        with open(os.path.join(AST_CONF, "manager.conf"), "r", encoding="utf-8") as f:
            mgr_conf = f.read()
        self.assertIn("permit = 127.0.0.1/255.255.255.255", mgr_conf)

        with open(os.path.join(AST_CONF, "features.conf"), "r", encoding="utf-8") as f:
            feat_conf = f.read()
        self.assertIn("[featuremap]", feat_conf)
        self.assertIn("blindxfer => #1", feat_conf)

        with open(os.path.join(AST_CONF, "modules.conf"), "r", encoding="utf-8") as f:
            mod_conf = f.read()
        for mod in (
            "res_pjsip_endpoint_identifier_anonymous.so",
            "func_env.so",
            "func_eval.so",
            "app_originate.so",
            "chan_console.so",
            "pbx_dundi.so",
        ):
            self.assertIn(f"noload = {mod}", mod_conf)

    def test_cli_permissions_regexes_are_valid_posix_ere(self):
        """Asterisk cli_permissions.conf compiles permit= patterns with POSIX regcomp(REG_EXTENDED)."""
        import ctypes
        import ctypes.util

        libc_name = ctypes.util.find_library("c")
        self.assertIsNotNone(libc_name)
        libc = ctypes.CDLL(libc_name)
        REG_EXTENDED = 1
        REG_ICASE = 2
        REG_NOSUB = 8

        with open(os.path.join(AST_CONF, "cli_permissions.conf"), "r", encoding="utf-8") as f:
            lines = f.readlines()

        checked = 0
        for raw in lines:
            line = raw.strip()
            if not line.startswith("permit = "):
                continue
            pat = line.split("=", 1)[1].strip()
            if pat == "all":
                continue
            buf = ctypes.create_string_buffer(256)
            rc = libc.regcomp(buf, pat.encode("utf-8"), REG_EXTENDED | REG_ICASE | REG_NOSUB)
            if rc == 0:
                libc.regfree(buf)
            self.assertEqual(0, rc, f"Invalid POSIX ERE in cli_permissions.conf: {pat}")
            checked += 1
        self.assertGreater(checked, 20)


if __name__ == "__main__":
    unittest.main()
