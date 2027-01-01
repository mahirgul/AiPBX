#!/usr/bin/env python3
"""Unit tests for AiPBX Plugin Validator (scripts/check_plugins.py)."""

from __future__ import annotations

import json
import os
import shutil
import tempfile
import unittest

from check_plugins import PluginValidator


class TempPluginTree:
    """Helper to create a temporary plugin directory structure for testing."""

    def __init__(self, slug: str, files: dict[str, str | dict]):
        self.slug = slug
        self.files = files
        self.temp_dir = ""

    def __enter__(self) -> str:
        self.temp_dir = tempfile.mkdtemp(prefix=f"test_plugin_{self.slug}_")
        plugin_path = os.path.join(self.temp_dir, self.slug)
        os.makedirs(plugin_path, exist_ok=True)

        for rel_path, content in self.files.items():
            full = os.path.join(plugin_path, rel_path)
            os.makedirs(os.path.dirname(full), exist_ok=True)
            if isinstance(content, dict):
                with open(full, "w", encoding="utf-8") as f:
                    json.dump(content, f, indent=2)
            else:
                with open(full, "w", encoding="utf-8") as f:
                    f.write(content)
        return plugin_path

    def __exit__(self, exc_type, exc_val, exc_tb):
        if os.path.isdir(self.temp_dir):
            shutil.rmtree(self.temp_dir, ignore_errors=True)


def valid_manifest(slug: str = "sample-plugin", **overrides) -> dict:
    data = {
        "slug": slug,
        "name": "Sample Test Plugin",
        "version": "1.0.0",
        "author": "Alice Contributor",
        "author_url": "https://example.com/alice",
        "type": "community",
        "description": "A sample plugin for unit testing.",
    }
    data.update(overrides)
    return data


class PluginValidatorTests(unittest.TestCase):
    def test_valid_minimal_plugin(self):
        slug = "sample-plugin"
        files = {"plugin.json": valid_manifest(slug)}
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_missing_required_fields(self):
        slug = "bad-plugin"
        manifest = valid_manifest(slug)
        del manifest["author"]
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("Missing or empty 'author'" in e for e in v.errors))

    def test_invalid_slug_format(self):
        slug = "Invalid_Slug"
        manifest = valid_manifest(slug)
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("Invalid slug format" in e for e in v.errors))

    def test_slug_mismatch_with_directory(self):
        slug = "dir-slug"
        manifest = valid_manifest("different-slug")
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("Slug mismatch" in e for e in v.errors))

    def test_author_url_must_be_http_or_https(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, author_url="ftp://example.com")
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("Invalid 'author_url'" in e for e in v.errors))

    def test_multiple_different_community_authors_are_allowed(self):
        """Open source rule: multiple community plugins with different authors are 100% valid."""
        with TempPluginTree("plugin-one", {"plugin.json": valid_manifest("plugin-one", author="Alice")}) as path1:
            v1 = PluginValidator(path1, slug="plugin-one", check_php_syntax=False)
            self.assertTrue(v1.validate(), v1.errors)

        with TempPluginTree("plugin-two", {"plugin.json": valid_manifest("plugin-two", author="Bob")}) as path2:
            v2 = PluginValidator(path2, slug="plugin-two", check_php_syntax=False)
            self.assertTrue(v2.validate(), v2.errors)

    def test_unknown_hook_rejected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"nonexistent_hook": True})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("Unknown hook 'nonexistent_hook'" in e for e in v.errors))

    def test_admin_page_missing_group_and_route(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"admin_page": {}})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("either 'group' or 'route'" in e for e in v.errors))

    def test_admin_page_missing_handler_file(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"admin_page": {"group": "integrations"}})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("admin/page.php was not found" in e for e in v.errors))

    def test_admin_page_with_page_php_passes(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"admin_page": {"group": "integrations"}})
        files = {
            "plugin.json": manifest,
            "admin/page.php": "<?php echo 'Hello'; ?>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_admin_page_with_settings_schema_passes_without_page_php(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            hooks={"admin_page": {"group": "security"}},
            settings_schema=[{"key": "enabled", "type": "boolean"}],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_user_page_needs_user_page_php(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"user_page": {"label": "Messages"}})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("user/page.php was not found" in e for e in v.errors))
        files = {"plugin.json": manifest, "user/page.php": "<?php echo 'Hello'; ?>"}
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_user_page_action_keys(self):
        slug = "sample-plugin"
        page = {"label": "Support",
                "chat_message_action": {"label": "Open ticket", "icon": "fas fa-ticket-alt", "label_i18n": {"it": "Apri ticket"}},
                "call_action": {"label": "Open ticket", "icon": "fas fa-ticket-alt"},
                "operator_summary": {"label": "Open tickets", "icon": "fas fa-list"}}
        files = {"plugin.json": valid_manifest(slug, hooks={"user_page": page}),
                 "user/page.php": "<?php echo 'Hello'; ?>", "user/summary.php": "<?php return static fn () => [];"}
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_user_page_action_keys_refused(self):
        slug = "sample-plugin"
        cases = (
            ({"chat_message_action": "Open ticket"}, "chat_message_action must be an object"),
            ({"call_action": {"label": ""}}, "call_action.label must be a non-empty string"),
            ({"call_action": {"label": "x" * 61}}, "call_action.label must be a non-empty string"),
            ({"chat_message_action": {"label": "Open", "icon": "x\" onclick=\"alert(1)"}}, "chat_message_action.icon may contain only"),
            ({"operator_summary": {"label": "Open", "label_i18n": ["it"]}}, "operator_summary.label_i18n must be an object"),
            ({"operator_summary": {"label": "Open tickets"}}, "user/summary.php was not found"),
        )
        for extra, needle in cases:
            files = {"plugin.json": valid_manifest(slug, hooks={"user_page": {"label": "Support", **extra}}),
                     "user/page.php": "<?php echo 'Hello'; ?>"}
            with TempPluginTree(slug, files) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), extra)
                self.assertTrue(any(needle in e for e in v.errors), (needle, v.errors))

    def test_requires_aipbx_must_be_a_version(self):
        slug = "sample-plugin"
        for value, ok in (("1.71.0", True), ("1.72", True), ("latest", False), (171, False)):
            manifest = valid_manifest(slug)
            manifest["requires_aipbx"] = value
            with TempPluginTree(slug, {"plugin.json": manifest}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertEqual(v.validate(), ok, (value, v.errors))

    def test_worker_hook_requires_tick_php(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"worker": True})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("worker/tick.php was not found" in e for e in v.errors))

    def test_public_endpoints_requires_handler_php(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"public_endpoints": True})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("public/handler.php was not found" in e for e in v.errors))

    def test_events_must_be_list(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, hooks={"events": "call.ended"})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("must be a list of event strings" in e for e in v.errors))

    def test_duplicate_settings_key_rejected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "api_key", "type": "password"},
                {"key": "api_key", "type": "text"},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("duplicate key 'api_key'" in e for e in v.errors))

    def test_secret_must_be_password_type(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "api_token", "type": "text", "secret": True},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("must be 'password'" in e for e in v.errors))

    def test_select_type_requires_options(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "mode", "type": "select"},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("requires an 'options' list" in e for e in v.errors))

    def test_show_when_valid_conditions_pass(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "connector", "type": "select", "options": {"a": "A", "b": "B"}},
                {"key": "enabled", "type": "boolean"},
                {"key": "url", "type": "text", "show_when": {"connector": ["a", "b"]}},
                {"key": "token", "type": "password", "secret": True, "show_when": {"connector": "a", "enabled": True}},
                {"key": "extra", "type": "text", "show_when": {"url": "x"}},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            v.validate()
            self.assertFalse(any("show_when" in e for e in v.errors), v.errors)

    def test_show_when_invalid_conditions_rejected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "connector", "type": "select", "options": {"a": "A"}},
                {"key": "secret_key", "type": "password", "secret": True},
                {"key": "self_ref", "type": "text", "show_when": {"self_ref": "x"}},
                {"key": "unknown", "type": "text", "show_when": {"nope": "x"}},
                {"key": "on_secret", "type": "text", "show_when": {"secret_key": "x"}},
                {"key": "as_list", "type": "text", "show_when": ["connector"]},
                {"key": "nested", "type": "text", "show_when": {"connector": [["a"]]}},
                {"key": "empty", "type": "text", "show_when": {"connector": []}},
                {"key": "cyc_a", "type": "text", "show_when": {"cyc_b": "1"}},
                {"key": "cyc_b", "type": "text", "show_when": {"cyc_a": "1"}},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            joined = "\n".join(v.errors)
            for needle in ("itself", "unknown field 'nope'", "secret field 'secret_key'", "must be an object",
                           "values for 'connector'", "form a cycle"):
                self.assertIn(needle, joined)
            self.assertEqual(sum("values for 'connector'" in e for e in v.errors), 2)

    def test_code_reads_undeclared_setting(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "api_url", "type": "url"},
            ],
        )
        files = {
            "plugin.json": manifest,
            "Service.php": "<?php $secret = $settings['api_token']; ?>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("reads setting 'api_token'" in e for e in v.errors))

    def test_code_reads_declared_setting_passes(self):
        slug = "sample-plugin"
        manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "api_url", "type": "url"},
            ],
        )
        files = {
            "plugin.json": manifest,
            "Service.php": "<?php $url = $settings['api_url']; ?>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_schema_sql_non_plg_prefix_rejected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug)
        files = {
            "plugin.json": manifest,
            "schema.sql": "CREATE TABLE custom_data (id INT PRIMARY KEY);",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("must start with 'plg_' prefix" in e for e in v.errors))

    def test_schema_sql_forbidden_sql_rejected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug)
        for label, sql in (
            ("drop", "CREATE TABLE plg_data (id INT); DROP TABLE sys_users;"),
            ("exec comment", "CREATE TABLE plg_data (id INT); /*!50000 DROP TABLE sys_users */;"),
            ("ctas select", "CREATE TABLE plg_data AS SELECT * FROM sys_users;"),
            ("data dir", "CREATE TABLE plg_data (id INT) DATA DIRECTORY = '/tmp';"),
            ("pbx ref", "CREATE TABLE plg_data (id INT REFERENCES pbx_trunks(id));"),
        ):
            with self.subTest(label=label), TempPluginTree(slug, {"plugin.json": manifest, "schema.sql": sql}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), f"Expected rejection for {label}")

    def test_migrations_install_sql_is_validated(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug)
        files = {
            "plugin.json": manifest,
            "migrations/install.sql": "CREATE TABLE evil_table (id INT);",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("migrations/install.sql" in e for e in v.errors))

    def test_valid_schema_sql_passes(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug, tables=["plg_sample_table"])
        files = {
            "plugin.json": manifest,
            "schema.sql": "CREATE TABLE IF NOT EXISTS plg_sample_table (id INT AUTO_INCREMENT PRIMARY KEY);",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_php_syntax_error_detected(self):
        slug = "sample-plugin"
        manifest = valid_manifest(slug)
        files = {
            "plugin.json": manifest,
            "broken.php": "<?php function broken( { return 1; }",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=True)
            self.assertFalse(v.validate())
            self.assertTrue(any("PHP syntax error" in e for e in v.errors))

    def test_view_hand_written_table_rejected(self):
        slug = "sample-plugin"
        files = {
            "plugin.json": valid_manifest(slug),
            "admin/page.php": "<div><table class=\"table\"><tr><td>x</td></tr></table></div>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("hand-written <table>" in e for e in v.errors), v.errors)

    def test_view_ui_table_helper_passes(self):
        slug = "sample-plugin"
        files = {
            "plugin.json": valid_manifest(slug),
            "admin/page.php": "<?php echo uiTableOpen(['Name']); ?><?php echo uiTableClose(); ?>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_view_fixed_inline_style_rejected(self):
        slug = "sample-plugin"
        files = {
            "plugin.json": valid_manifest(slug),
            "user/page.php": "<span style=\"margin-top: 4px\">x</span>",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("fixed inline style" in e for e in v.errors), v.errors)

    def test_view_display_toggle_and_php_computed_style_pass(self):
        slug = "sample-plugin"
        files = {
            "plugin.json": valid_manifest(slug),
            "user/page.php": (
                "<span style=\"display: none\">x</span>"
                "<span style=\"<?php echo 'width:' . (int)$w . 'px'; ?>\">y</span>"
            ),
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_lib_code_with_table_not_scoped(self):
        slug = "sample-plugin"
        files = {
            "plugin.json": valid_manifest(slug),
            "lib/helper.php": "<?php $html = '<table class=\"table\"><tr><td>x</td></tr></table>'; ",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_valid_php_service_plugin_minimal(self):
        slug = "iso-php"
        manifest = valid_manifest(
            slug,
            service={"runtime": "php", "entry": "service.php"},
        )
        files = {
            "plugin.json": manifest,
            "service.php": "<?php return [];",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_valid_python_service_plugin_with_hooks_and_public_http(self):
        slug = "iso-py"
        manifest = valid_manifest(
            slug,
            hooks={"events": ["call.ended"], "public_endpoints": True},
            service={
                "runtime": "python",
                "entry": "bin/server.py",
                "network": "loopback",
                "memory_max": "128M",
                "cpu_quota": "25%",
                "public_http": True,
                "hooks": ["onCallEnded"],
            },
        )
        files = {
            "plugin.json": manifest,
            "bin/server.py": "print('ok')\n",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_valid_binary_service_plugin_outbound(self):
        slug = "iso-bin"
        manifest = valid_manifest(
            slug,
            service={
                "runtime": "binary",
                "entry": "daemon",
                "network": "outbound",
                "memory_max": "512M",
                "cpu_quota": "100%",
            },
        )
        files = {
            "plugin.json": manifest,
            "daemon": "ELF",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_valid_php_service_plugin_outbound_public(self):
        slug = "iso-cloud"
        manifest = valid_manifest(
            slug,
            service={
                "runtime": "php",
                "entry": "service/runner.php",
                "network": "outbound_public",
                "memory_max": "128M",
                "cpu_quota": "25%",
                "hooks": ["onCallEnded"],
            },
        )
        files = {
            "plugin.json": manifest,
            "service/runner.php": "<?php return [];",
        }
        with TempPluginTree(slug, files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_service_rejects_invalid_runtime_and_network(self):
        slug = "iso-bad"
        for bad_service in (
            {"runtime": "node", "entry": "app.js"},
            {"entry": "service.php"},
            {"runtime": "php", "entry": "service.php", "network": "internet"},
            {"runtime": "php", "entry": "service.php", "memory_max": "256MB"},
            {"runtime": "php", "entry": "service.php", "memory_max": "0M"},
            {"runtime": "php", "entry": "service.php", "cpu_quota": "50"},
            {"runtime": "php", "entry": "service.php", "cpu_quota": "0%"},
            {"runtime": "php", "entry": "service.php", "public_http": "yes"},
            {"runtime": "php", "entry": "service.php", "hooks": "onCallEnded"},
        ):
            manifest = valid_manifest(slug, service=bad_service)
            with TempPluginTree(slug, {"plugin.json": manifest, "service.php": "<?php", "app.js": ""}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), f"Expected failure for {bad_service}")

    def test_service_rejects_entry_path_traversal_and_missing_file(self):
        slug = "iso-traversal"
        for bad_entry in ("../outside.php", "/etc/passwd", "sub/../escape.php", "missing.php"):
            manifest = valid_manifest(slug, service={"runtime": "php", "entry": bad_entry})
            with TempPluginTree(slug, {"plugin.json": manifest, "service.php": "<?php"}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), f"Expected rejection for entry={bad_entry}")

    def test_service_rejects_tcp_port_listen_and_tls_keys(self):
        slug = "iso-netkeys"
        for bad_key in ("listen", "port", "ports", "tls", "ssl", "https", "listen_port", "tls_cert"):
            manifest = valid_manifest(
                slug,
                service={"runtime": "php", "entry": "service.php", bad_key: "127.0.0.1:8080"},
            )
            with TempPluginTree(slug, {"plugin.json": manifest, "service.php": "<?php"}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), f"Expected rejection for forbidden key={bad_key}")
                self.assertTrue(any("Unix socket" in e for e in v.errors), v.errors)

    def test_declarative_ai_provider_valid_and_invalid(self):
        valid_hook = {
            "id": "demo_router",
            "title": "Demo Router",
            "url": "https://demo-router.example/signup?ref=aipbx",
            "free": False,
            "caps": ["llm", "embed"],
            "llm": {
                "endpoint": "https://api.demo-router.example/v1/chat/completions",
                "model": "google/gemini-3.5-flash-lite",
                "headers": {"X-Title": "AiPBX"},
                "model_list": "https://api.demo-router.example/v1/models",
            },
            "models": {"llm": ["google/gemini-3.5-flash-lite"]},
            "test": {
                "url": "https://api.demo-router.example/v1/balance",
                "display_field": "available_usd",
                "display_prefix": "$",
                "display_decimals": 2,
            },
        }
        with TempPluginTree("demo-router", {"plugin.json": valid_manifest("demo-router", category="ai", hooks={"ai_provider": valid_hook})}) as path:
            v = PluginValidator(path, slug="demo-router", check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

        # Boolean flag allowed only for official bundled plugins.
        with TempPluginTree("official-ai", {"plugin.json": valid_manifest("official-ai", type="official", hooks={"ai_provider": True})}) as path:
            v = PluginValidator(path, slug="official-ai", check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)
        with TempPluginTree("comm-bool", {"plugin.json": valid_manifest("comm-bool", type="community", hooks={"ai_provider": True})}) as path:
            v = PluginValidator(path, slug="comm-bool", check_php_syntax=False)
            self.assertFalse(v.validate())

        bad_hooks = [
            {**valid_hook, "id": "openai"},
            {**valid_hook, "id": "groq"},
            {**valid_hook, "caps": ["llm", "stt"]},
            {**valid_hook, "caps": ["embed"]},
            {**valid_hook, "url": "javascript:alert(1)"},
            {**valid_hook, "llm": {**valid_hook["llm"], "endpoint": "http://api.demo-router.example/v1/chat/completions"}},
            {**valid_hook, "llm": {**valid_hook["llm"], "endpoint": "https://127.0.0.1/v1/chat/completions"}},
            {**valid_hook, "llm": {**valid_hook["llm"], "endpoint": "https://api.demo-router.example/v1/other"}},
            {**valid_hook, "llm": {**valid_hook["llm"], "headers": {"Authorization": "Bearer secret"}}},
            {**valid_hook, "llm": {**valid_hook["llm"], "headers": {"X-Forwarded-For": "1.2.3.4"}}},
            {**valid_hook, "test": {"url": "http://api.demo-router.example/v1/balance"}},
            {**valid_hook, "private_ok": True},
        ]
        for idx, bad in enumerate(bad_hooks):
            slug = f"bad-ai-{idx}"
            with TempPluginTree(slug, {"plugin.json": valid_manifest(slug, hooks={"ai_provider": bad})}) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate(), f"Expected rejection for bad ai_provider case {idx}: {bad}")

    def test_filesystem_hygiene_symlinks_and_cruft(self):
        slug = "hygiene-plugin"
        with TempPluginTree(slug, {"plugin.json": valid_manifest(slug), ".DS_Store": "junk"}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("stray editor/OS artifact" in e for e in v.errors), v.errors)

        # Broken symlink rejected
        with TempPluginTree(slug, {"plugin.json": valid_manifest(slug)}) as path:
            os.symlink("/nonexistent/target.php", os.path.join(path, "broken.php"))
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("broken or non-regular symlink" in e for e in v.errors), v.errors)

        # Escaping symlink outside plugin and plugins/shared rejected
        with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False) as ext_file:
            ext_file.write("<?php\n")
            ext_path = ext_file.name
        try:
            with TempPluginTree(slug, {"plugin.json": valid_manifest(slug)}) as path:
                os.symlink(ext_path, os.path.join(path, "escape.php"))
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate())
                self.assertTrue(any("escapes plugin and plugins/shared" in e for e in v.errors), v.errors)
        finally:
            os.unlink(ext_path)

        # Symlink into sibling shared/ directory is allowed (community plugins/shared/* convention)
        with TempPluginTree(slug, {"plugin.json": valid_manifest(slug)}) as path:
            shared_dir = os.path.join(os.path.dirname(path), "shared")
            os.makedirs(shared_dir, exist_ok=True)
            shared_helper = os.path.join(shared_dir, "helper.php")
            with open(shared_helper, "w", encoding="utf-8") as fh:
                fh.write("<?php\n")
            os.makedirs(os.path.join(path, "lib"), exist_ok=True)
            os.symlink("../../shared/helper.php", os.path.join(path, "lib", "helper.php"))
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_core_rbac_and_audit_contract_checks(self):
        slug = "contract-plugin"

        # Valid core RBAC module/action and valid audit domains pass (including commented-out/test invalid refs)
        valid_files = {
            "plugin.json": valid_manifest(slug),
            "lib/helper.php": (
                "<?php\n"
                "// hasModulePermission('cc_reports', 'view');\n"
                "/* writeAuditLog('fake_domain', 'x', 1, 'y', 'update'); */\n"
                "if (hasModulePermission('cdr_reports', 'access') && hasModulePermission('plugins', 'edit')) {\n"
                "    writeAuditLog('plugins', 'item', 1, 'ok', 'update');\n"
                "    writeAuditLog('ai-engineer', 'turn', 1, 'ok', 'create');\n"
                "}\n"
            ),
            "tests/mock_test.php": "<?php hasModulePermission('nonexistent_mock', 'delete'); writeAuditLog('mock_dom', 'x', 1, 'y');\n",
        }
        with TempPluginTree(slug, valid_files) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

        # Unknown RBAC module key (e.g. 'cdr_reports.php' or stale 'cc_reports') is rejected
        for bad_mod in ("cdr_reports.php", "cc_reports", "ivr_data_steps"):
            with TempPluginTree(slug, {
                "plugin.json": valid_manifest(slug),
                "lib/bad.php": f"<?php hasModulePermission('{bad_mod}', 'access');\n",
            }) as path:
                v = PluginValidator(path, slug=slug, check_php_syntax=False)
                self.assertFalse(v.validate())
                self.assertTrue(any("unknown RBAC module key" in e and bad_mod in e for e in v.errors), v.errors)

        # Unsupported action on a valid view/access-only module is rejected
        with TempPluginTree(slug, {
            "plugin.json": valid_manifest(slug),
            "lib/bad_act.php": "<?php requireModulePermission('queue_reports', 'delete');\n",
        }) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("unsupported RBAC action 'delete' for module 'queue_reports'" in e for e in v.errors), v.errors)

        # Unknown audit domain is rejected
        with TempPluginTree(slug, {
            "plugin.json": valid_manifest(slug),
            "lib/bad_audit.php": "<?php writeAuditLog('unregistered_plugin_domain', 'x', 1, 'label', 'update');\n",
        }) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("unknown audit domain 'unregistered_plugin_domain'" in e for e in v.errors), v.errors)

        # Shared picker types (roles, users, extensions) are accepted in settings_schema
        picker_manifest = valid_manifest(
            slug,
            settings_schema=[
                {"key": "allowed_roles", "label": "Roles", "type": "roles"},
                {"key": "allowed_users", "label": "Users", "type": "users"},
                {"key": "allowed_exts", "label": "Extensions", "type": "extensions"},
            ],
        )
        with TempPluginTree(slug, {"plugin.json": picker_manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)

    def test_destination_hook_requires_destination_php(self):
        slug = "dest-plugin"
        manifest = valid_manifest(slug, hooks={"destination": True})
        with TempPluginTree(slug, {"plugin.json": manifest}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertFalse(v.validate())
            self.assertTrue(any("destination/Destination.php" in e for e in v.errors), v.errors)

        with TempPluginTree(slug, {"plugin.json": manifest, "destination/Destination.php": "<?php return null;\n"}) as path:
            v = PluginValidator(path, slug=slug, check_php_syntax=False)
            self.assertTrue(v.validate(), v.errors)


if __name__ == "__main__":
    unittest.main(verbosity=2)
