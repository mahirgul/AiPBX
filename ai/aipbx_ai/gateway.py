"""Version 1 gateway: bounded synchronous execution, one-use credential references.

No provider secrets or caller-supplied endpoints are accepted in the worker request.
The Unix resolver rechecks the current principal, settings and cloud policy.
"""
import hashlib
import json
import logging
import math
import os
import socket
import time
import threading
from . import net
from .cloud_llm import claude_body, claude_text

LOG = logging.getLogger(__name__)

VERSION = 1
OPERATIONS = ('chat', 'embed')
MAX_RESPONSE = 1024 * 1024


class GatewayError(Exception):
    def __init__(self, code):
        self.code = code
        super().__init__(code)


def remaining(deadline):
    seconds = deadline - time.monotonic()
    if seconds <= 0:
        raise GatewayError('deadline_exceeded')
    return seconds


def resolve(request_id, payload_hash, deadline):
    path = os.environ.get('AIPBX_AI_RESOLVER_SOCKET', '/run/aipbx-ai-resolver/resolve.sock')
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
        conn.settimeout(min(10, remaining(deadline)))
        conn.connect(path)
        conn.sendall(json.dumps({'request_id': request_id, 'payload_hash': payload_hash}).encode() + b'\n')
        chunks = bytearray()
        while len(chunks) <= 65536:
            conn.settimeout(min(10, remaining(deadline)))
            chunk = conn.recv(4096)
            if not chunk:
                break
            chunks.extend(chunk)
        if len(chunks) > 65536:
            raise GatewayError('resolver_unavailable')
    try:
        data = json.loads(chunks)
    except (ValueError, UnicodeDecodeError):
        raise GatewayError('resolver_unavailable')
    if not isinstance(data, dict) or data.get('ok') is not True:
        raise GatewayError(data.get('error', 'permission_denied') if isinstance(data, dict) else 'resolver_unavailable')
    return data


def post_json(url, headers, body, deadline, allow_private=False):
    """Pin the validated DNS address to the actual socket; no redirects/proxy env."""
    try:
        raw = net.http_request(
            'POST',
            url,
            headers=dict(headers, **{'Content-Type': 'application/json', 'User-Agent': 'aipbx-ai'}),
            body=json.dumps(body).encode(),
            deadline=deadline,
            max_bytes=MAX_RESPONSE,
            allow_private=allow_private,
            allow_loopback=allow_private,
            allow_cleartext=allow_private,
            resolver=socket.getaddrinfo,
        )
        return json.loads(raw)
    except ValueError:
        raise GatewayError('invalid_endpoint') from None
    except net.ResponseTooLargeError:
        raise GatewayError('response_too_large') from None
    except net.HttpResponseError as exc:
        codes = {401: 'provider_auth_failed', 403: 'provider_auth_failed', 404: 'model_unavailable',
                 410: 'model_unavailable', 429: 'rate_limited'}
        raise GatewayError(codes.get(exc.status, 'provider_unavailable')) from None
    except (json.JSONDecodeError, UnicodeDecodeError):
        raise GatewayError('provider_unavailable') from None


def chat(connection, prompt, max_tokens, deadline, post=post_json):
    adapter = connection['adapter']
    key = connection.get('api_key', '')
    if adapter == 'google':
        result = post(connection['url'], {'x-goog-api-key': key},
                      {'contents': [{'parts': [{'text': prompt}]}],
                       'generationConfig': {'temperature': 0, 'maxOutputTokens': max_tokens}}, deadline)
        return result['candidates'][0]['content']['parts'][0]['text'], result.get('usageMetadata', {}).get('totalTokenCount', 0)
    if adapter == 'anthropic':
        result = post(connection['url'], {'x-api-key': key, 'anthropic-version': '2023-06-01'},
                      claude_body(connection['model'], prompt, max_tokens), deadline)
        usage = result.get('usage', {})
        tokens = int(usage.get('input_tokens', 0)) + int(usage.get('output_tokens', 0))
        text = claude_text(result)
        if text is None:
            raise KeyError('content')
        return text, tokens
    if adapter != 'openai':
        raise GatewayError('capability_unsupported')
    headers = dict(connection.get('headers') or {})
    if key:
        headers['Authorization'] = 'Bearer ' + key
    result = post(connection['url'], headers,
                  {'model': connection['model'], 'messages': [{'role': 'user', 'content': prompt}],
                   'temperature': 0, 'max_tokens': max_tokens}, deadline, connection.get('allow_private', False))
    return result['choices'][0]['message']['content'], result.get('usage', {}).get('total_tokens', 0)


def embed(connection, text, deadline, post=post_json):
    adapter = connection.get('adapter')
    key = connection.get('api_key', '')
    if adapter == 'google':
        model = str(connection.get('model') or '')
        model_ref = model if model.startswith('models/') else f'models/{model}'
        result = post(
            connection['url'],
            {'x-goog-api-key': key},
            {'model': model_ref, 'content': {'parts': [{'text': text}]}},
            deadline,
        )
        vec = [float(v) for v in result['embedding']['values']]
        usage = result.get('usageMetadata', {}).get('totalTokenCount', 0)
        return vec, int(usage or 0)
    if adapter != 'openai':
        raise GatewayError('capability_unsupported')
    result = post(connection['url'], {'Authorization': 'Bearer ' + key} if key else {},
                  {'model': connection['model'], 'input': text}, deadline, connection.get('allow_private', False))
    vec = [float(v) for v in result['data'][0]['embedding']]
    return vec, int(result.get('usage', {}).get('total_tokens', 0))


def _execute(raw, resolver=resolve, runner=chat, embedder=embed):
    request_id = ''
    started = time.monotonic()
    try:
        body = json.loads(raw)
    except (ValueError, UnicodeDecodeError):
        body = None
    try:
        if not isinstance(body, dict):
            raise GatewayError('invalid_request')
        request_id = body.get('request_id', '')
        if not isinstance(request_id, str) or len(request_id) != 32 or any(c not in '0123456789abcdef' for c in request_id):
            raise GatewayError('invalid_request')
        if type(body.get('protocol_version')) is not int or body['protocol_version'] != VERSION:
            raise GatewayError('protocol_mismatch')
        op = body.get('operation')
        if op not in OPERATIONS:
            raise GatewayError('capability_unsupported')
        if set(body) != {'protocol_version', 'request_id', 'operation', 'input', 'max_tokens', 'deadline_at'}:
            raise GatewayError('invalid_request')
        prompt, tokens, expires = body['input'], body['max_tokens'], body['deadline_at']
        if not isinstance(prompt, str) or not prompt.strip() or len(prompt.encode()) > 100000:
            raise GatewayError('invalid_request')
        if type(tokens) is not int or not 1 <= tokens <= 2048 or type(expires) is not int:
            raise GatewayError('invalid_request')
        seconds = expires - time.time()
        if seconds <= 0 or seconds > 95:
            raise GatewayError('deadline_exceeded')
        deadline = started + seconds
        context = resolver(request_id, hashlib.sha256(raw).hexdigest(), deadline)
        remaining(deadline)
        if op == 'embed':
            vec, usage = embedder(context['connection'], prompt, deadline)
            remaining(deadline)
            if not isinstance(vec, list) or not vec:
                raise GatewayError('empty_response')
            if not isinstance(usage, (int, float)) or not math.isfinite(usage) or usage < 0:
                usage = 0
            return {'protocol_version': VERSION, 'request_id': request_id, 'status': 'succeeded',
                    'resolved_model_ref': context['model_ref'], 'config_revision': context['config_revision'],
                    'embedding': vec, 'dimensions': len(vec),
                    'usage': {'unit': 'tokens', 'amount': usage, 'source': 'provider'},
                    'timings': {'total_ms': round((time.monotonic() - started) * 1000)}}
        answer, usage = runner(context['connection'], prompt, tokens, deadline)
        remaining(deadline)
        if not isinstance(answer, str) or not answer.strip():
            raise GatewayError('empty_response')
        if not isinstance(usage, (int, float)) or not math.isfinite(usage) or usage < 0:
            usage = 0
        return {'protocol_version': VERSION, 'request_id': request_id, 'status': 'succeeded',
                'resolved_model_ref': context['model_ref'], 'config_revision': context['config_revision'],
                'output': answer.strip(), 'usage': {'unit': 'tokens', 'amount': usage, 'source': 'provider'},
                'timings': {'total_ms': round((time.monotonic() - started) * 1000)}}
    except GatewayError as exc:
        code = exc.code
    except (TimeoutError, socket.timeout):
        code = 'deadline_exceeded'
    except Exception as exc:  # API boundary: no backend diagnostics or credentials in responses
        # The log gets the kind of failure (never the request or a key), or nobody can tell why.
        LOG.warning("gateway request failed: %s", type(exc).__name__)
        code = 'provider_unavailable'
    return {'protocol_version': VERSION, 'request_id': request_id, 'status': 'failed',
            'error': {'code': code, 'retryable': False}}


_SLOTS = threading.BoundedSemaphore(4)


def execute(raw, resolver=resolve, runner=chat, embedder=embed):
    if not _SLOTS.acquire(blocking=False):
        try:
            request_id = json.loads(raw).get('request_id', '')
        except (ValueError, AttributeError):
            request_id = ''
        return {'protocol_version': VERSION, 'request_id': request_id, 'status': 'failed',
                'error': {'code': 'capacity_exceeded', 'retryable': False}}
    try:
        return _execute(raw, resolver, runner, embedder=embedder)
    finally:
        _SLOTS.release()
