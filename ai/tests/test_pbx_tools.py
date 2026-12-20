import http.server
import json
import threading
import unittest

from aipbx_ai.pbx_tools import PbxToolsClient, as_openai_tools, format_examples, format_for_prompt


class PbxToolsTest(unittest.TestCase):
    def test_schema_formatters(self) -> None:
        schemas = [
            {
                "name": "find_person",
                "description": "Find person",
                "confirm": False,
                "parameters": {"type": "object", "properties": {"query": {"type": "string"}}, "required": ["query"]},
                "input_examples": [{"query": "Jane Doe"}, {"query": "Accounting"}, {"query": "Ignored third"}],
            },
            {
                "name": "leave_message",
                "description": "Leave message",
                "confirm": True,
                "parameters": {"type": "object", "properties": {"recipient": {"type": "string"}, "message": {"type": "string"}}},
            },
        ]
        self.assertEqual('{"query":"Jane Doe"}; {"query":"Accounting"}', format_examples(schemas[0]["input_examples"]))
        self.assertEqual("", format_examples(None))
        self.assertEqual("", format_examples(["bad", {}]))

        oa = as_openai_tools(schemas)
        self.assertEqual(2, len(oa))
        self.assertEqual("function", oa[0]["type"])
        self.assertEqual("find_person", oa[0]["name"])
        self.assertEqual({"type", "name", "description", "parameters"}, set(oa[0].keys()))
        self.assertIn('Examples: {"query":"Jane Doe"}; {"query":"Accounting"}', oa[0]["description"])
        self.assertNotIn("Ignored third", oa[0]["description"])
        self.assertEqual("Leave message", oa[1]["description"])

        prompt = format_for_prompt(schemas)
        self.assertIn("find_person(query)", prompt)
        self.assertIn('[e.g. {"query":"Jane Doe"}; {"query":"Accounting"}]', prompt)
        self.assertIn("requires caller confirmation", prompt)

    def test_client_execute_over_http(self) -> None:
        captured: dict = {}

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                length = int(self.headers.get("Content-Length", "0"))
                captured["path"] = self.path
                captured["key_header"] = self.headers.get("X-AIPBX-Key", "")
                captured["body"] = json.loads(self.rfile.read(length).decode("utf-8"))
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(json.dumps({"ok": True, "kind": "lookup", "text": "Ahmet (ext 7891)"}).encode("utf-8"))

            def log_message(self, format, *args):
                pass

        srv = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        t = threading.Thread(target=srv.serve_forever, daemon=True)
        t.start()
        try:
            port = srv.server_address[1]
            client = PbxToolsClient(url=f"http://127.0.0.1:{port}/api/internal_ai_tools.php", key="secret123")
            self.assertEqual(10.0, client.timeout)
            res = client.execute("find_person", {"query": "Ahmet"}, caller={"caller": "100"})
            self.assertTrue(res["ok"])
            self.assertEqual("Ahmet (ext 7891)", res["text"])
            self.assertNotIn("key=", captured["path"])
            self.assertEqual("secret123", captured["key_header"])
            self.assertEqual("find_person", captured["body"]["tool"])
        finally:
            srv.shutdown()
            srv.server_close()
            t.join(timeout=2.0)

    def test_conversation_pbx_tools_prompt_and_parse_step(self) -> None:
        from aipbx_ai import conversation

        cfg = {
            "instructions": "Help callers.",
            "intents": [{"id": "sales", "name": "Sales"}],
            "tools": [],
            "pbx_tools": [
                {
                    "name": "set_dnd",
                    "description": "Enable or disable DND",
                    "confirm": True,
                    "parameters": {"type": "object", "properties": {"extension": {"type": "string"}, "enabled": {"type": "boolean"}, "confirmed": {"type": "boolean"}}},
                    "input_examples": [{"extension": "101", "enabled": True, "confirmed": True}],
                }
            ],
        }
        sys_text, user_text = conversation.prompt_parts(cfg, [("caller", "Rahatsız etmeyini aç")], "tr")
        self.assertIn('[e.g. {"extension":"101","enabled":true,"confirmed":true}]', sys_text)
        self.assertNotIn("input_examples", user_text)
        p = conversation.prompt(cfg, [("caller", "Rahatsız etmeyini aç")], "tr")
        self.assertIn('"set_dnd": Enable or disable DND', p)
        self.assertIn("requires verbal caller confirmation: confirmed=true", p)

        step1 = conversation.parse_step(
            json.dumps({"action": "lookup", "tool": "set_dnd", "args": {"extension": "101", "enabled": True, "confirmed": True}}),
            cfg,
        )
        self.assertEqual("lookup", step1["action"])
        self.assertEqual("set_dnd", step1["tool"])
        self.assertEqual({"extension": "101", "enabled": True, "confirmed": True}, json.loads(step1["query"]))

        step2 = conversation.parse_step(
            json.dumps({"action": "lookup", "tool": "set_dnd", "query": "101"}),
            cfg,
        )
        self.assertEqual("101", step2["query"])

    def test_resolve_lookup_passes_did_verified_customer_and_handles_action(self) -> None:
        from types import SimpleNamespace
        from unittest.mock import Mock, patch
        import queue
        from aipbx_ai.call_session import CallSession
        from aipbx_ai.calls import VoiceRequestsCall

        session = CallSession(1, "test", "100", "200", "uuid-pbx-1")
        session.did = "02129998877"
        session.verified_customer = "CUST-42"
        session.config = {
            "conversation": True,
            "intents": [],
            "pbx_tools": [
                {
                    "name": "transfer_call",
                    "description": "Transfer",
                    "parameters": {"type": "object", "properties": {"target": {"type": "string"}}},
                }
            ],
            "pbx_tools_key": "k2",
        }
        call = VoiceRequestsCall(SimpleNamespace(results=Mock()), Mock(), session, SimpleNamespace(audio=queue.Queue(), gone=threading.Event()))
        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", return_value={
            "ok": True,
            "kind": "action",
            "text": "Transferring to 7891.",
            "action": {"type": "transfer", "target": "7891"},
        }) as mock_exec:
            txt = call.resolve_lookup("transfer_call", {"target": "7891"})

        self.assertEqual("Transferring to 7891.", txt)
        caller_arg = mock_exec.call_args.kwargs["caller"]
        self.assertEqual("02129998877", caller_arg["did"])
        self.assertEqual("CUST-42", caller_arg["verified_customer"])
        self.assertEqual("7891", session.intent)
        self.assertEqual("ext:7891", session.route_id)
        self.assertEqual({"id": "7891", "name": "7891", "route_id": "ext:7891"}, call.matched)

        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", return_value={
            "ok": True,
            "kind": "action",
            "text": "Goodbye.",
            "action": {"type": "hangup"},
        }):
            txt2 = call.resolve_lookup("transfer_call", {"target": "7891"})
        self.assertEqual("Goodbye.", txt2)
        self.assertEqual("_end", session.intent)

    def test_channel_endpoint_populates_verified_auth_ext_and_forwards_to_tools(self) -> None:
        from types import SimpleNamespace
        from unittest.mock import Mock, patch
        import queue
        import threading
        from aipbx_ai.call_registry import CallRegistry
        from aipbx_ai.call_session import CallSession
        from aipbx_ai.calls import VoiceRequestsCall
        from aipbx_ai.realtime import RealtimeCall

        def make_reg():
            reg = object.__new__(CallRegistry)
            reg._mu = threading.Lock()
            reg._live = {}
            reg.apps = SimpleNamespace(get=lambda app: ({"id": app, "mode": "realtime", "tts_model": "cloud:x", "greeting": "Hi", "intents": []}, 1))
            reg._reserve = lambda sess, limit: reg._live.__setitem__(sess.uuid, sess)
            return reg

        reg = make_reg()
        uid1 = reg._start_voice_requests({
            "app": "1",
            "uniqueid": "u-ep-1",
            "caller": "101",
            "channel_endpoint": "7891-webrtc",
            "text": "Merhaba",
        })
        session1 = reg._live[uid1]
        self.assertEqual("7891-webrtc", session1.channel_endpoint)
        self.assertEqual("7891", session1.auth_ext)

        # Spoofed external trunk endpoint must leave auth_ext empty even if caller claims 7891.
        reg2 = make_reg()
        uid2 = reg2._start_voice_requests({
            "app": "1",
            "uniqueid": "u-ep-2",
            "caller": "7891",
            "channel_endpoint": "trunk-siptrunk-1",
            "text": "Merhaba",
        })
        session2 = reg2._live[uid2]
        self.assertEqual("trunk-siptrunk-1", session2.channel_endpoint)
        self.assertEqual("", session2.auth_ext)

        # Verify both VoiceRequestsCall (call_tools) and RealtimeCall forward auth_ext.
        session1.config = {
            "conversation": True,
            "intents": [],
            "pbx_tools": [{"name": "set_dnd", "description": "DND", "parameters": {"type": "object", "properties": {}}}],
            "pbx_tools_key": "k2",
        }
        vcall = VoiceRequestsCall(SimpleNamespace(results=Mock()), Mock(), session1, SimpleNamespace(audio=queue.Queue(), gone=threading.Event()))
        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", return_value={"ok": True, "text": "Done"}) as m_exec:
            vcall.resolve_lookup("set_dnd", {"confirmed": True})
        self.assertEqual("7891", m_exec.call_args.kwargs["caller"]["auth_ext"])

        rt = RealtimeCall.__new__(RealtimeCall)
        rt.call = vcall
        rt.cfg = session1.config
        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", return_value={"ok": True, "text": "Done"}) as m_rt_exec:
            rt._execute_tool("set_dnd", {"confirmed": True})
        self.assertEqual("7891", m_rt_exec.call_args.kwargs["caller"]["auth_ext"])


if __name__ == "__main__":
    unittest.main()
