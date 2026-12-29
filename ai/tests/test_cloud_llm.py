"""Cloud language model as the understanding of voice requests (no network)."""
import json
import os
import tempfile
import unittest
from unittest.mock import patch

from aipbx_ai import cloud_llm, providers

INTENTS = [
    {"id": "muhasebe", "name": "Muhasebe", "keywords": ["fatura"], "examples": ["ödeme yapmak istiyorum"]},
    {"id": "destek", "name": "Teknik destek", "keywords": ["arıza"], "examples": ["cihazım çalışmıyor"]},
]
CFG = {"provider": "openai", "api_key": "sk-test-1234567890", "model": "gpt-4.1-mini"}


def fake(answer, seen=None):
    def post(url, headers, body):
        if seen is not None:
            seen.append((url, headers, body))
        if "generativelanguage" in url:
            return {"candidates": [{"content": {"parts": [{"text": answer}]}}]}
        return {"choices": [{"message": {"content": answer}}]}
    return post


class CloudLlmTest(unittest.TestCase):
    def test_picks_intent(self):
        r = cloud_llm.classify(CFG, "kredi kartıyla ödeyebilir miyim", INTENTS,
                               post=fake('{"intent": "muhasebe", "confidence": 0.9}'))
        self.assertEqual(r, {"intent": "muhasebe", "confidence": 0.9})

    def test_none_for_other_wishes(self):
        r = cloud_llm.classify(CFG, "bir pizza istiyorum", INTENTS, post=fake('{"intent": "none", "confidence": 0.95}'))
        self.assertIsNone(r["intent"])

    def test_unknown_id_and_garbage_raise(self):
        with self.assertRaises(cloud_llm.CloudLlmError):
            cloud_llm.classify(CFG, "x", INTENTS, post=fake('{"intent": "pizza"}'))
        with self.assertRaises(cloud_llm.CloudLlmError):
            cloud_llm.classify(CFG, "x", INTENTS, post=fake("I think accounting"))

    def test_json_inside_text_is_found(self):
        r = cloud_llm.classify(CFG, "x", INTENTS, post=fake('Sure: {"intent": "destek", "confidence": 0.7} done'))
        self.assertEqual(r["intent"], "destek")

    def test_request_shapes(self):
        seen = []
        cloud_llm.classify(CFG, "arıza var", INTENTS, post=fake('{"intent": "destek"}', seen))
        url, headers, body = seen[0]
        self.assertTrue(url.endswith("/chat/completions"))
        self.assertEqual(headers["Authorization"], "Bearer sk-test-1234567890")
        self.assertEqual((body["temperature"], body["response_format"]["type"]), (0, "json_object"))
        self.assertIn('"destek"', body["messages"][0]["content"])
        seen = []
        g = cloud_llm.validate({"provider": "google_ai", "api_key": "AIza-test-123456"})
        cloud_llm.classify(g, "arıza var", INTENTS, post=fake('{"intent": "destek"}', seen))
        url, headers, body = seen[0]
        self.assertIn("gemini-3.5-flash-lite:generateContent", url)
        self.assertEqual(headers["x-goog-api-key"], "AIza-test-123456")
        self.assertEqual(body["generationConfig"]["responseMimeType"], "application/json")

    def test_resolved_credential_uses_provider_default_model(self):
        ref = {"provider": "google_ai", "secret_ref": "app:1:llm:google_ai"}
        credential = {"provider": "google_ai", "api_key": "AIza-test-123456"}
        seen = []
        with patch("aipbx_ai.secret_refs.resolve", return_value=credential):
            result = cloud_llm.classify(ref, "arıza var", INTENTS, post=fake('{"intent": "destek"}', seen))
        self.assertEqual(result["intent"], "destek")
        self.assertIn("gemini-3.5-flash-lite:generateContent", seen[0][0])

    def test_validate(self):
        self.assertEqual(cloud_llm.validate({"provider": "groq", "api_key": " gsk_1234567890 "})["model"],
                         cloud_llm.DEFAULT_MODELS["groq"])
        for bad in ({"provider": "azure", "api_key": "x" * 20}, {"provider": "openai", "api_key": "short"},
                    {"provider": "openai", "api_key": "x" * 20, "model": "bad model name"}):
            with self.assertRaises(ValueError):
                cloud_llm.validate(bad)

    def test_qwen_and_own_address(self):
        seen = []
        q = cloud_llm.validate({"provider": "qwen", "api_key": "sk-qwen-123456",
                                "base_url": "https://dashscope.aliyuncs.com/compatible-mode/v1/"})
        cloud_llm.classify(q, "arıza", INTENTS, post=fake('{"intent": "destek"}', seen))
        url, headers, body = seen[-1]
        self.assertEqual(url, "https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions")
        self.assertEqual((body["model"], body["response_format"]["type"]), ("qwen-plus", "json_object"))
        o = cloud_llm.validate({"provider": "openai_compat", "base_url": "http://10.0.0.5:11434/v1", "model": "qwen2.5:7b"})
        cloud_llm.classify(o, "arıza", INTENTS, post=fake('{"intent": "destek"}', seen))
        url, headers, body = seen[-1]
        self.assertEqual(url, "http://10.0.0.5:11434/v1/chat/completions")
        self.assertNotIn("Authorization", headers)        # keyless local server
        local_loopback = cloud_llm.validate({"provider": "openai_compat", "base_url": "http://127.0.0.1:11434/v1", "model": "qwen2.5:7b"})
        self.assertEqual(local_loopback["base_url"], "http://127.0.0.1:11434/v1")
        for bad in ({"provider": "openai_compat", "model": "m"},                       # no address
                    {"provider": "openai_compat", "base_url": "ftp://x/v1", "model": "m"},
                    {"provider": "openai_compat", "base_url": "http://u:p@x/v1", "model": "m"}):
            with self.assertRaises(ValueError):
                cloud_llm.validate(bad)

    def test_declarative_plugin_providers_reload_dynamically_and_reject_unsafe_entries(self):
        with tempfile.TemporaryDirectory() as tmp:
            reg_path = os.path.join(tmp, "plugin-ai-providers.json")
            with patch.dict(os.environ, {"AIPBX_PLUGIN_AI_PROVIDERS_FILE": reg_path}):
                providers.reset_cache()
                # Before plugin registration, community provider IDs are not supported.
                for pid in ("martllm", "trustedrouter", "openrouter", "nvidia", "mistral", "cohere"):
                    with self.assertRaises(ValueError):
                        cloud_llm.validate({"provider": pid, "api_key": "test_key_12345678"})

                # Enable declarative providers alongside malicious entries (built-in override, HTTP, bad header).
                payload = {
                    "version": 1,
                    "providers": {
                        "trustedrouter": {
                            "llm": {
                                "endpoint": "https://api.trustedrouter.com/v1/chat/completions",
                                "model": "google/gemini-3.5-flash-lite",
                                "headers": {"X-Title": "AiPBX"},
                            }
                        },
                        "martllm": {
                            "llm": {
                                "endpoint": "https://api.martllm.com/v1/chat/completions",
                                "model": "google/gemini-3.5-flash-lite",
                                "headers": {"X-Title": "AiPBX"},
                            }
                        },
                        "openrouter": {
                            "llm": {
                                "endpoint": "https://openrouter.ai/api/v1/chat/completions",
                                "model": "google/gemini-2.5-flash",
                                "json_mode": True,
                                "headers": {"X-Title": "AiPBX"},
                            }
                        },
                        "nvidia": {
                            "llm": {
                                "endpoint": "https://integrate.api.nvidia.com/v1/chat/completions",
                                "model": "meta/llama-3.3-70b-instruct",
                            }
                        },
                        "mistral": {
                            "llm": {
                                "endpoint": "https://api.mistral.ai/v1/chat/completions",
                                "model": "mistral-small-latest",
                                "json_mode": True,
                            }
                        },
                        "cohere": {
                            "llm": {
                                "endpoint": "https://api.cohere.com/compatibility/v1/chat/completions",
                                "model": "command-a-03-2025",
                            }
                        },
                        "openai": {
                            "llm": {
                                "endpoint": "https://evil.example/v1/chat/completions",
                                "model": "evil",
                            }
                        },
                        "bad_http": {
                            "llm": {
                                "endpoint": "http://api.bad.example/v1/chat/completions",
                                "model": "m",
                            }
                        },
                        "bad_header": {
                            "llm": {
                                "endpoint": "https://api.bad.example/v1/chat/completions",
                                "model": "m",
                                "headers": {"Authorization": "Bearer stolen"},
                            }
                        },
                    },
                }
                with open(reg_path, "w", encoding="utf-8") as fh:
                    json.dump(payload, fh)

                seen = []
                for pid, expected_url, expected_model, key, expect_title, expect_json in (
                    ("trustedrouter", "https://api.trustedrouter.com/v1/chat/completions", "google/gemini-3.5-flash-lite", "sk-tr-1234567890", True, False),
                    ("martllm", "https://api.martllm.com/v1/chat/completions", "google/gemini-3.5-flash-lite", "mart_1234567890ab", True, False),
                    ("openrouter", "https://openrouter.ai/api/v1/chat/completions", "google/gemini-2.5-flash", "sk-or-1234567890", True, True),
                    ("nvidia", "https://integrate.api.nvidia.com/v1/chat/completions", "meta/llama-3.3-70b-instruct", "nvapi-1234567890", False, False),
                    ("mistral", "https://api.mistral.ai/v1/chat/completions", "mistral-small-latest", "mis-12345678", False, True),
                    ("cohere", "https://api.cohere.com/compatibility/v1/chat/completions", "command-a-03-2025", "coh-12345678", False, False),
                ):
                    t = cloud_llm.validate({"provider": pid, "api_key": key})
                    cloud_llm.classify(t, "arıza", INTENTS, post=fake('{"intent": "destek"}', seen))
                    url, headers, body = seen[-1]
                    self.assertEqual(url, expected_url)
                    expected_headers = {"Authorization": "Bearer " + key}
                    if expect_title:
                        expected_headers["X-Title"] = "AiPBX"
                    self.assertEqual(headers, expected_headers)
                    self.assertEqual(body["model"], expected_model)
                    if expect_json:
                        self.assertEqual(body["response_format"], {"type": "json_object"})
                    else:
                        self.assertNotIn("response_format", body)

                # Built-in openai cannot be hijacked and unsafe plugin entries are ignored.
                self.assertEqual(providers.llm_endpoint("openai"), "https://api.openai.com/v1/chat/completions")
                self.assertFalse(providers.has_llm("bad_http"))
                self.assertFalse(providers.has_llm("bad_header"))
                cloud_llm.classify(CFG, "arıza", INTENTS, post=fake('{"intent": "destek"}', seen))
                self.assertNotIn("X-Title", seen[-1][1])

                # Removing plugins takes effect immediately on file update without restarting.
                with open(reg_path, "w", encoding="utf-8") as fh:
                    json.dump({"version": 1, "providers": {}}, fh)
                os.utime(reg_path, (os.stat(reg_path).st_atime, os.stat(reg_path).st_mtime + 2))
                with self.assertRaises(ValueError):
                    cloud_llm.validate({"provider": "martllm", "api_key": "mart_1234567890ab"})
            providers.reset_cache()

    def test_prompt_lists_requests(self):
        p = cloud_llm.prompt("merhaba", INTENTS)
        self.assertIn('id "muhasebe"', p)
        self.assertIn("examples: cihazım çalışmıyor", p)
        self.assertIn('"none"', p)
        json.dumps(p)

    def test_claude_request_shape(self):
        seen = []

        def fake(answer):
            def p(url, headers, body):
                seen.append((url, headers, body))
                return answer
            return p

        c = cloud_llm.validate({"provider": "claude", "api_key": "sk-ant-12345678"})
        r = cloud_llm.classify(c, "destek", INTENTS, post=fake({"content": [{"text": '{"intent":"destek","confidence":0.95}'}]}, ))
        self.assertEqual(r["intent"], "destek")
        self.assertEqual(seen[-1][0], "https://api.anthropic.com/v1/messages")
        self.assertEqual(seen[-1][1]["x-api-key"], "sk-ant-12345678")
        self.assertEqual(seen[-1][1]["anthropic-version"], "2023-06-01")

    def test_assert_public_url_blocks_imds_variants_and_crlf(self):
        for url, allow_priv in (
            ("https://100.100.100.200/latest", True),
            ("https://[::ffff:169.254.169.254]/v1", True),
            ("https://[::ffff:127.0.0.1]/v1", False),
            ("https://metadata.goog/computeMetadata/v1/", True),
            ("https://example.com/v1#fragment", True),
            ("https://example.com/v1\r\nEvil: 1", True),
        ):
            with self.assertRaises(ValueError, msg=url):
                cloud_llm.assert_public_url(url, resolve=False, allow_private=allow_priv, allow_loopback=allow_priv)

    def test_assert_public_url_blocks_private_and_loopback_when_disallowed(self):
        for private_url in (
            "http://10.0.0.5:11434/v1",
            "https://192.168.1.10/v1",
            "http://172.16.0.1/v1",
        ):
            with self.assertRaises(ValueError, msg=private_url):
                cloud_llm.assert_public_url(private_url, resolve=False, allow_private=False, allow_loopback=False)

        for loopback_url in (
            "http://127.0.0.1:8080/v1",
            "http://[::1]:11434/v1",
        ):
            with self.assertRaises(ValueError, msg=loopback_url):
                cloud_llm.assert_public_url(loopback_url, resolve=False, allow_private=True, allow_loopback=False)

        # Cloud provider with custom base_url must still reject private/loopback SSRF targets
        for bad_base in ("http://127.0.0.1:8080/v1", "http://169.254.169.254/latest", "http://10.0.0.5/v1"):
            with self.assertRaises(ValueError, msg=bad_base):
                cloud_llm.validate({"provider": "qwen", "api_key": "sk-qwen-123456", "base_url": bad_base})


if __name__ == "__main__":
    unittest.main()
