"""Gateway policy boundary and real loopback transport attacks; stdlib only."""
import http.server
import json
import os
import sys
import socket
import threading
import time
import unittest
from unittest.mock import Mock, patch
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))
from aipbx_ai import gateway as g


class GatewayTest(unittest.TestCase):
    def payload(self, **changes):
        body = dict(protocol_version=1, request_id='a'*32, operation='chat', input='Hello', max_tokens=300, deadline_at=int(time.time())+30)
        body.update(changes)
        return json.dumps(body).encode()

    def test_untrusted_config_and_unsupported_operation_never_resolve(self):
        for body in [self.payload(api_key='SECRET'), self.payload(operation='transcribe'), self.payload(protocol_version=2), self.payload(deadline_at=0)]:
            resolver = Mock()
            result = g.execute(body, resolver=resolver)
            self.assertEqual(result['status'], 'failed')
            resolver.assert_not_called()
            self.assertNotIn('SECRET', json.dumps(result))

    def test_policy_rejection_never_calls_provider(self):
        runner = Mock()
        result = g.execute(self.payload(), resolver=Mock(side_effect=g.GatewayError('policy_blocked')), runner=runner)
        self.assertEqual(result['error']['code'], 'policy_blocked')
        runner.assert_not_called()

    def test_success_records_resolved_model_and_usage(self):
        ctx = {'connection': {'adapter': 'openai', 'model':'test'}, 'model_ref':'local:test', 'config_revision':'v1'}
        result = g.execute(self.payload(), resolver=Mock(return_value=ctx), runner=Mock(return_value=(' OK ',12)))
        self.assertEqual(result['output'],'OK')
        self.assertEqual(result['resolved_model_ref'],'local:test')
        self.assertEqual(result['usage']['amount'],12)

    def test_empty_answer_and_provider_exception_are_sanitized(self):
        ctx = {'connection':{}, 'model_ref':'test', 'config_revision':'v1'}
        for runner in [Mock(return_value=('',0)),Mock(side_effect=RuntimeError('secret-key-123'))]:
            result = g.execute(self.payload(), resolver=Mock(return_value=ctx), runner=runner)
            self.assertEqual(result['status'],'failed')
            self.assertNotIn('secret-key',json.dumps(result))

    def test_expired_after_resolution_never_calls_provider(self):
        runner=Mock()
        def resolver(*args):
            raise g.GatewayError('deadline_exceeded')
        result=g.execute(self.payload(),resolver=resolver,runner=runner)
        self.assertEqual(result['error']['code'],'deadline_exceeded')
        runner.assert_not_called()

    def test_real_transport_refuses_redirect_and_does_not_leak_credentials(self):
        requests=[]
        class Handler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                requests.append(self.path)
                self.send_response(302)
                self.send_header('Location','http://127.0.0.1:'+str(self.server.server_port)+'/stolen')
                self.end_headers()
            def log_message(self,*args):pass
        server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
        thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
        try:
            with self.assertRaises(g.GatewayError):
                g.post_json('http://127.0.0.1:'+str(server.server_port)+'/original',{'Authorization':'Bearer secret'}, {},time.monotonic()+3,True)
            self.assertEqual(requests,['/original'])
        finally:server.shutdown();server.server_close();thread.join()

    def test_http10_response_closing_connection_is_read_successfully(self):
        class Handler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                self.rfile.read(int(self.headers['Content-Length']))
                body = b'{"ok": true}'
                self.send_response(200)
                self.send_header('Content-Length', str(len(body)))
                self.end_headers()
                self.wfile.write(body)
            def log_message(self, *args): pass
        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            result = g.post_json('http://127.0.0.1:' + str(server.server_port), {}, {}, time.monotonic()+3, True)
            self.assertEqual(result, {'ok': True})
        finally:
            server.shutdown(); server.server_close(); thread.join()

    def test_an_unreachable_first_address_falls_back_to_the_next(self):
        class Handler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                self.rfile.read(int(self.headers['Content-Length']))
                body = b'{"ok": true}'
                self.send_response(200)
                self.send_header('Content-Length', str(len(body)))
                self.end_headers()
                self.wfile.write(body)
            def log_message(self, *args): pass
        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        port = server.server_port
        dead = socket.socket(); dead.bind(('127.0.0.1', 0)); dead_port = dead.getsockname()[1]; dead.close()
        try:
            # A dual-stack name whose first answer refuses the connection (an IPv6 without a route, say).
            with patch.object(g.socket, 'getaddrinfo', return_value=[
                    (socket.AF_INET, socket.SOCK_STREAM, 6, '', ('127.0.0.1', dead_port)),
                    (socket.AF_INET, socket.SOCK_STREAM, 6, '', ('127.0.0.1', port))]):
                result = g.post_json('http://provider.test:%d/chat' % port, {}, {}, time.monotonic()+3, True)
            self.assertEqual(result, {'ok': True})
        finally:
            server.shutdown(); server.server_close(); thread.join()

    def test_metadata_loopback_and_dns_rebinding_rejected(self):
        for url,private in [('http://169.254.169.254/token',True),('https://127.0.0.1/token',False)]:
            with self.assertRaises(g.GatewayError):g.post_json(url,{}, {},time.monotonic()+2,private)
        with patch.object(g.socket,'getaddrinfo',return_value=[(2,1,6,'',('169.254.169.254',443))]):
            with self.assertRaises(g.GatewayError):g.post_json('https://provider.example/chat',{}, {},time.monotonic()+2)

    def test_capacity_is_bounded(self):
        for _ in range(4):self.assertTrue(g._SLOTS.acquire(False))
        try:self.assertEqual(g.execute(self.payload())['error']['code'],'capacity_exceeded')
        finally:
            for _ in range(4):g._SLOTS.release()

    def test_anthropic_adapter_formats_messages_and_counts_tokens(self):
        seen = []
        def fake_post(url, headers, body, deadline, allow_private=False):
            seen.append((url, headers, body))
            return {'content': [{'type': 'thinking', 'thinking': ''}, {'type': 'text', 'text': 'OK'}],
                    'usage': {'input_tokens': 12, 'output_tokens': 3}}
        ans, tokens = g.chat({'adapter': 'anthropic', 'url': 'https://api.anthropic.com/v1/messages',
                              'model': 'claude-haiku-5-5', 'api_key': 'sk-ant-123'}, 'Hello', 100, 9999999999.0, post=fake_post)
        self.assertEqual((ans, tokens), ('OK', 15))
        self.assertEqual(seen[0][1]['x-api-key'], 'sk-ant-123')
        self.assertEqual(seen[0][1]['anthropic-version'], '2023-06-01')
        self.assertNotIn('temperature', seen[0][2])
        self.assertEqual(seen[0][2]['output_config'], {'effort': 'low'})

    def test_openai_adapter_sends_the_headers_of_the_connection(self):
        seen = []
        def fake_post(url, headers, body, deadline, allow_private=False):
            seen.append(headers)
            return {'choices': [{'message': {'content': 'OK'}}], 'usage': {'total_tokens': 2}}
        connection = {'adapter': 'openai', 'url': 'https://api.trustedrouter.com/v1/chat/completions', 'model': 'm', 'api_key': 'sk-tr-123'}
        g.chat({**connection, 'headers': {'X-Title': 'AiPBX'}}, 'Hello', 100, 9999999999.0, post=fake_post)
        g.chat(connection, 'Hello', 100, 9999999999.0, post=fake_post)
        self.assertEqual(seen, [{'X-Title': 'AiPBX', 'Authorization': 'Bearer sk-tr-123'}, {'Authorization': 'Bearer sk-tr-123'}])

    def test_local_adapters_are_gone(self):
        for adapter in ('runtime', 'ollama'):
            with self.assertRaises(g.GatewayError):
                g.chat({'adapter': adapter, 'model': 'm'}, 'p', 50, time.monotonic() + 5)

    def test_embed_succeeds_for_openai_and_rejects_unsupported_adapters(self):
        ctx = {'connection': {'adapter': 'openai', 'model': 'text-embedding-3-small', 'url': 'https://api.openai.com/v1/embeddings', 'api_key': 'sk-test'},
               'model_ref': 'cloud:openai', 'config_revision': 'v1'}
        seen = []
        def fake_post(url, headers, body, deadline, allow_private=False):
            seen.append((url, headers, body, allow_private))
            return {'data': [{'embedding': [0.25, -0.5, 0.75]}], 'usage': {'total_tokens': 7}}
        res = g.execute(self.payload(operation='embed', max_tokens=1),
                        resolver=Mock(return_value=ctx),
                        embedder=lambda conn, text, dl: g.embed(conn, text, dl, post=fake_post))
        self.assertEqual(res['status'], 'succeeded')
        self.assertEqual(res['embedding'], [0.25, -0.5, 0.75])
        self.assertEqual(res['dimensions'], 3)
        self.assertEqual(res['usage']['amount'], 7)
        self.assertEqual(seen[0][0], 'https://api.openai.com/v1/embeddings')
        self.assertEqual(seen[0][2], {'model': 'text-embedding-3-small', 'input': 'Hello'})

        google_ctx = {
            'connection': {
                'adapter': 'google',
                'model': 'text-embedding-004',
                'url': 'https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent',
                'api_key': 'AIza-test',
            },
            'model_ref': 'cloud:google_ai',
            'config_revision': 'v1',
        }
        g_seen = []
        def fake_google_post(url, headers, body, deadline, allow_private=False):
            g_seen.append((url, headers, body, allow_private))
            return {'embedding': {'values': [0.1, 0.2, 0.3]}, 'usageMetadata': {'totalTokenCount': 5}}
        g_res = g.execute(self.payload(operation='embed', max_tokens=1),
                          resolver=Mock(return_value=google_ctx),
                          embedder=lambda conn, text, dl: g.embed(conn, text, dl, post=fake_google_post))
        self.assertEqual(g_res['status'], 'succeeded')
        self.assertEqual(g_res['embedding'], [0.1, 0.2, 0.3])
        self.assertEqual(g_res['dimensions'], 3)
        self.assertEqual(g_res['usage']['amount'], 5)
        self.assertEqual(g_seen[0][1], {'x-goog-api-key': 'AIza-test'})
        self.assertEqual(g_seen[0][2], {'model': 'models/text-embedding-004', 'content': {'parts': [{'text': 'Hello'}]}})

        bad_ctx = {'connection': {'adapter': 'anthropic', 'model': 'claude-haiku-4-5', 'url': 'https://example.com'},
                   'model_ref': 'cloud:claude', 'config_revision': 'v1'}
        bad_res = g.execute(self.payload(operation='embed', max_tokens=1), resolver=Mock(return_value=bad_ctx))
        self.assertEqual(bad_res['status'], 'failed')
        self.assertEqual(bad_res['error']['code'], 'capability_unsupported')

    def test_gateway_blocks_alibaba_imds_metadata_goog_and_malformed_json(self):
        for url, allow_priv in (
            ('https://100.100.100.200/v1', True),
            ('https://[::ffff:169.254.169.254]/v1', True),
            ('https://[::ffff:127.0.0.1]/v1', False),
            ('https://metadata.goog/computeMetadata/v1', True),
            ('https://api.openai.com/v1#frag', True),
        ):
            with self.assertRaises(g.GatewayError, msg=url):
                g.post_json(url, {}, {}, time.monotonic() + 2, allow_private=allow_priv)

        bad_json_res = g.execute(b'{not-valid-json')
        self.assertEqual('failed', bad_json_res['status'])
        self.assertEqual('invalid_request', bad_json_res['error']['code'])


if __name__ == '__main__':unittest.main()
