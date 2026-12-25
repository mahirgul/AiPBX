#!/usr/bin/env python3
"""Unit and security tests for scripts/i18n.py."""

import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import i18n  # noqa: E402


class I18nSecurityTest(unittest.TestCase):
    def test_valid_code_rejects_traversal_and_php_injection(self):
        for ok in ('en', 'tr', 'pt_BR', 'zh-Hans'):
            self.assertEqual(i18n.valid_code(ok), ok)
        for bad in ('', '../en', 'tr"; system("id"); //', 'EN', 'english', 'tr\n'):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                i18n.valid_code(bad)

    def test_html_problems_allows_matching_tags_and_attributes(self):
        orig = 'See <a href="/settings" target="_blank" rel="noopener">Settings</a> and <b>save</b>.'
        tr = 'Ayarlar icin <a rel="noopener" target="_blank" href="/settings">Ayarlar</a> ve <b>kaydet</b>.'
        self.assertEqual(i18n.html_problems(orig, tr), '')

    def test_html_problems_blocks_event_handlers_style_and_javascript_urls(self):
        orig_bold = 'Click <b>Save</b> now'
        for evil in (
            'Click <b onclick="alert(1)">Save</b> now',
            'Click <b onmouseover="evil()">Save</b> now',
            'Click <b style="position:fixed">Save</b> now',
            'Click <b>Save</b> <script>alert(1)</script>',
        ):
            with self.subTest(evil=evil):
                self.assertNotEqual(i18n.html_problems(orig_bold, evil), '')

        orig_link = 'Open <a href="/docs">docs</a>'
        for evil in (
            'Open <a href="javascript:alert(1)">docs</a>',
            'Open <a href="data:text/html,<script>alert(1)</script>">docs</a>',
            'Open <a href="https://evil.example">docs</a>',
            'Open <a href="/docs" onclick="pwn()">docs</a>',
        ):
            with self.subTest(evil=evil):
                self.assertNotEqual(i18n.html_problems(orig_link, evil), '')

    def test_placeholders_normalizes_positional_args(self):
        self.assertEqual(i18n.placeholders('%2$s has %1$d items'), ['%d', '%s'])
        self.assertEqual(i18n.placeholders('%s has %d items'), ['%d', '%s'])


if __name__ == '__main__':
    unittest.main()
