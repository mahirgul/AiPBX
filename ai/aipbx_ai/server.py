"""HTTP API of aipbx-ai (standard library only).

Listens on 127.0.0.1 and trusts nobody: every request needs the shared token
(Authorization: Bearer <token>, compared in constant time), and requests
that carry X-Forwarded-For / Forwarded are refused — something proxied them,
and the portal never does. The one exception is POST /v1/calls/start, which
the dialplan calls with CURL(): it carries the dialplan key (an HMAC of the
token, see calls.py) instead and always answers 200 with the call's UUID or
an empty body. See the package docstring for the endpoints.
"""
import base64
import binascii
import hmac
import json
import logging
import os
import platform
import re
import threading
import urllib.parse
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from . import __version__, sysinfo
from .call_registry import CallRegistry
from .voice_requests import APP_MAX, ConfigError
from .models import (ERROR, INSTALLED, LOADING, READY, DiskLimit, ModelBusy,
                     NotReady, ServiceBusy, UnknownModel, WrongKind)
from .custom import CatalogError
from .custom import model_id_for as catalog_model_id
from .custom import tinyasr_model_id_for as catalog_tinyasr_id
from .tinyasr_backend import MAX_WAV_BYTES, tinyasr_available
from .voice_requests import public as public_app_config
from .wav import wav_bytes

log = logging.getLogger("aipbx_ai.server")

MAX_BODY = 128 * 1024          # 5000 characters, even fully \u-escaped, fit
MAX_STT_JSON_BODY = 36 * 1024 * 1024  # up to 24 MiB WAV base64-encoded + metadata
MAX_TEXT = 5000
SAMPLE_RATES = (8000, 16000, 24000, 48000)
SPEED_MIN, SPEED_MAX = 0.5, 2.0
BENCHMARK_RATE = 8000
# The speed test reads a sentence in the model's own language (a voice that
# reads another language is slower and sounds wrong, which skews the figure).
BENCHMARK_TEXTS = {
    "tr": ("Merhaba, bizi aradığınız için teşekkür ederiz. Görüşmeniz kalite "
           "standartları gereği kayıt altına alınabilir. Lütfen hatta kalın, "
           "ilk uygun temsilcimiz size yardımcı olacaktır."),
    "de": ("Guten Tag, vielen Dank für Ihren Anruf. Ihr Gespräch kann zur Qualitätssicherung "
           "aufgezeichnet werden. Bitte bleiben Sie in der Leitung, der nächste freie Mitarbeiter "
           "ist gleich für Sie da."),
    "en": ("Hello, thank you for calling. Your call may be recorded for quality purposes. "
           "Please stay on the line, the next available agent will be with you shortly."),
}
BENCHMARK_TEXT = BENCHMARK_TEXTS["tr"]


def benchmark_text(languages):
    for lang in languages or ():
        text = BENCHMARK_TEXTS.get(str(lang).split("-")[0].split("_")[0].lower())
        if text:
            return text
    return BENCHMARK_TEXTS["en"]

_MODEL_ACTION = re.compile(r"^/v1/models/([a-z0-9][a-z0-9._-]{0,63})/(install|remove|benchmark|run|stop|cancel|tts-settings)$")
_APP = re.compile(r"^/v1/apps/([0-9]{1,7})$")
_CALL = re.compile(r"^/v1/calls/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(/audio|/result|/summary)?$")
_OUTBOUND_JOB = re.compile(r"^/v1/outbound/navigate/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$")
MAX_APP_BODY = 4 * 1024 * 1024  # an app config: up to 30 intents x 61 texts of 1000 characters


class ApiError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status
        self.message = message


class AiServer(ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = True
    max_concurrent_requests = 64

    def __init__(self, address, token, manager, catalog=None, calls=None):
        if not token:
            raise ValueError("empty token")
        self.token = token.encode() if isinstance(token, str) else bytes(token)
        self.manager = manager
        self.catalog = catalog
        self.calls = calls if calls is not None else CallRegistry(manager, self.token)
        self.cpu = sysinfo.CpuMeter()
        self._req_slots = threading.BoundedSemaphore(self.max_concurrent_requests)
        super().__init__(address, Handler)

    def process_request(self, request, client_address):
        if not self._req_slots.acquire(blocking=False):
            log.warning("HTTP server at max concurrency (%d), closing connection", self.max_concurrent_requests)
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except Exception:
            self._req_slots.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self._req_slots.release()


def _redact_key(text):
    return re.sub(r"([?&]key=)[^&\s\"']+", r"\1***", str(text))


class Handler(BaseHTTPRequestHandler):
    server_version = "aipbx-ai/" + __version__
    sys_version = ""
    # Seconds a client may take to send its request; a long synthesis is not
    # limited by this (no socket I/O while the model runs).
    timeout = 60

    # ---- plumbing --------------------------------------------------------

    def log_message(self, fmt, *args):  # noqa: D401 - journal, no client data
        log.info("%s %s", self.address_string(), _redact_key(fmt % args))

    def _send(self, status, body, content_type):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def _json(self, status, obj):
        self._send(status, json.dumps(obj, ensure_ascii=False).encode(), "application/json; charset=utf-8")

    def _error(self, status, message):
        try:
            self._json(status, {"error": message})
        except (BrokenPipeError, ConnectionResetError):
            self.close_connection = True

    def _authorize(self):
        if self._forwarded():
            raise ApiError(HTTPStatus.FORBIDDEN, "forwarded requests are not accepted")
        auth = self.headers.get("Authorization") or ""
        scheme, _, given = auth.partition(" ")
        if scheme.lower() != "bearer" or not hmac.compare_digest(given.strip().encode(), self.server.token):
            raise ApiError(HTTPStatus.UNAUTHORIZED, "missing or invalid token")

    def _authorize_or_key(self):
        if self._forwarded():
            raise ApiError(HTTPStatus.FORBIDDEN, "forwarded requests are not accepted")
        if self.headers.get("Authorization") is not None:
            return self._authorize()
        from urllib.parse import parse_qs, urlsplit
        key = (parse_qs(urlsplit(self.path).query).get("key") or [""])[0]
        if not key or not self.server.calls.key_ok(key):
            raise ApiError(HTTPStatus.UNAUTHORIZED, "missing or invalid token")

    def _body(self, limit=MAX_BODY):
        length = self.headers.get("Content-Length")
        if self.headers.get("Transfer-Encoding"):
            raise ApiError(HTTPStatus.BAD_REQUEST, "chunked bodies are not supported")
        if length is None or length.strip() == "":
            return {}
        if not length.strip().isdigit():
            raise ApiError(HTTPStatus.BAD_REQUEST, "invalid Content-Length")
        n = int(length)
        if n > limit:
            self.close_connection = True
            raise ApiError(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, "request body too large")
        if n == 0:
            return {}
        raw = self.rfile.read(n)
        try:
            data = json.loads(raw.decode("utf-8"))
        except (UnicodeDecodeError, ValueError):
            raise ApiError(HTTPStatus.BAD_REQUEST, "invalid JSON body") from None
        if not isinstance(data, dict):
            raise ApiError(HTTPStatus.BAD_REQUEST, "the JSON body must be an object")
        return data

    def _forwarded(self):
        return self.headers.get("X-Forwarded-For") is not None or self.headers.get("Forwarded") is not None

    def _call_start(self):
        """POST /v1/calls/start from the dialplan: 200 text/plain, the UUID or empty."""
        answer = ""
        try:
            length = (self.headers.get("Content-Length") or "").strip()
            if self._forwarded():
                log.warning("call refused: forwarded request")
            elif self.headers.get("Transfer-Encoding") or not length.isdigit():
                log.warning("call refused: no Content-Length")
            elif int(length) > MAX_BODY:
                log.warning("call refused: body too large")
                self.close_connection = True
            else:
                answer = self.server.calls.start(self.rfile.read(int(length)))
        except Exception:  # noqa: BLE001 - the dialplan only ever sees an empty answer
            log.exception("call start failed")
            answer = ""
        self._send(HTTPStatus.OK, answer.encode("ascii"), "text/plain; charset=utf-8")

    def _app(self, method, app_id):
        """PUT/GET/DELETE /v1/apps/<id>: a voice_requests application config."""
        apps = self.server.calls.apps
        if not 1 <= app_id <= APP_MAX:
            raise ApiError(HTTPStatus.NOT_FOUND, "not found")
        if method == "PUT":
            try:
                config = apps.put(app_id, self._body(MAX_APP_BODY))
            except ConfigError as e:
                raise ApiError(HTTPStatus.BAD_REQUEST, str(e)) from None
            return self._json(HTTPStatus.OK, dict(public_app_config(config), id=app_id))
        if method == "GET":
            config, _ = apps.get(app_id)
            if config is None:
                raise ApiError(HTTPStatus.NOT_FOUND, "no config for this application")
            return self._json(HTTPStatus.OK, dict(public_app_config(config), id=app_id))
        if method == "DELETE":
            return self._json(HTTPStatus.OK, {"deleted": apps.delete(app_id)})
        raise ApiError(HTTPStatus.METHOD_NOT_ALLOWED, "method not allowed")

    def _call_read(self, call_uuid, part):
        """GET /v1/calls/<uuid>[/audio|/result].

        /result is for the dialplan: ?key=<dialplan key>, always 200 text/plain
        (the intent id, "none", or empty). The call itself and its audio take
        the bearer token or the dialplan key (?key=, for the portal's script
        that the dialplan starts as the asterisk user)."""
        from urllib.parse import parse_qs, urlsplit

        calls = self.server.calls
        key = (parse_qs(urlsplit(self.path).query).get("key") or [""])[0]
        if part in ("/result", "/summary"):
            answer = ""
            if self._forwarded():
                log.warning("call %s refused: forwarded request", part[1:])
            elif part == "/result":
                answer = calls.result_for_dialplan(call_uuid, key)
            else:
                answer = calls.summary_for_dialplan(call_uuid, key)
            return self._send(HTTPStatus.OK, answer.encode("utf-8"), "text/plain; charset=utf-8")
        if self._forwarded():
            raise ApiError(HTTPStatus.FORBIDDEN, "forwarded requests are not accepted")
        if self.headers.get("Authorization") is not None or not key:
            self._authorize()
        elif not calls.key_ok(key):
            raise ApiError(HTTPStatus.UNAUTHORIZED, "missing or invalid token")
        result = calls.results.get(call_uuid)
        if result is None:
            raise ApiError(HTTPStatus.NOT_FOUND, "unknown call")
        if part == "/audio":
            path = calls.results.audio_path(call_uuid)
            if path is None:
                raise ApiError(HTTPStatus.NOT_FOUND, "no audio for this call")
            return self._send(HTTPStatus.OK, path.read_bytes(), "audio/wav")
        return self._json(HTTPStatus.OK, result)

    def _dispatch(self, method):
        try:
            path = self.path.split("?", 1)[0]
            if method == "POST" and path == "/v1/calls/start":
                return self._call_start()
            call = _CALL.match(path)
            if call and method == "GET":
                return self._call_read(call.group(1), call.group(2))
            if call:
                self._authorize()
                raise ApiError(HTTPStatus.METHOD_NOT_ALLOWED, "method not allowed")
            if method == "POST" and path == "/v1/ari/dtmf":
                self._authorize()
                return self._ari_dtmf(self._body())
            if method == "POST" and path == "/v1/outbound/navigate":
                self._authorize()
                return self._outbound_navigate(self._body())
            out_job = _OUTBOUND_JOB.match(path)
            if out_job and method == "GET":
                self._authorize()
                return self._outbound_status(out_job.group(1))
            self._authorize()
            if method == "POST" and path == "/v1/gateway/execute":
                from .gateway import execute
                if self.headers.get("Transfer-Encoding"):
                    raise ApiError(HTTPStatus.BAD_REQUEST, "chunked bodies are not supported")
                length = (self.headers.get("Content-Length") or "").strip()
                if not length.isdigit() or not 0 < int(length) <= MAX_BODY:
                    raise ApiError(HTTPStatus.BAD_REQUEST, "invalid gateway request size")
                result = execute(self.rfile.read(int(length)))
                return self._json(HTTPStatus.OK, result)
            if method == "GET" and path == "/v1/apps":
                return self._json(HTTPStatus.OK, {"apps": self.server.calls.apps.list()})
            app = _APP.match(path)
            if app:
                return self._app(method, int(app.group(1)))
            if method == "GET" and path == "/v1/health":
                return self._json(HTTPStatus.OK, self._health())
            if method == "GET" and path == "/v1/models":
                return self._json(HTTPStatus.OK, {"models": self.server.manager.describe_all(),
                                                  "disk": self.server.manager.disk()})
            if method == "POST" and path == "/v1/tts":
                return self._tts(self._body())
            if method == "POST" and path == "/v1/stt":
                return self._stt()
            if method == "POST" and path == "/v1/tts-cache/clear":
                self._authorize()
                calls = self.server.calls
                return self._json(HTTPStatus.OK, calls.apps.clear_tts_cache() if calls is not None else {"removed": 0, "bytes": 0})
            if method == "GET" and path == "/v1/calls/log":
                self._authorize()          # the bearer token only, never the per-application key
                q = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
                try:
                    limit = int((q.get("limit") or ["100"])[0])
                except ValueError:
                    limit = 100
                return self._json(HTTPStatus.OK, {"calls": self.server.calls.log.recent(limit)})
            if method == "GET" and path == "/v1/calls":
                return self._json(HTTPStatus.OK, self.server.calls.snapshot())
            if method == "POST" and path == "/v1/calls/drain":
                body = self._body()
                return self._json(HTTPStatus.OK, self.server.calls.drain(bool(body.get("drain", True))))
            if method == "GET" and path == "/v1/catalog/piper":
                return self._piper_catalog()
            if method == "GET" and path == "/v1/catalog/tinyasr":
                return self._tinyasr_catalog()
            if method == "POST" and path == "/v1/models/add":
                return self._add_model(self._body())
            m = _MODEL_ACTION.match(path)
            if m and method == "POST":
                return self._model_action(m.group(1), m.group(2), self._body())
            if path in ("/v1/health", "/v1/models", "/v1/tts", "/v1/stt", "/v1/calls", "/v1/calls/start", "/v1/apps", "/v1/calls/log", "/v1/tts-cache/clear", "/v1/catalog/piper", "/v1/catalog/tinyasr") or m:
                raise ApiError(HTTPStatus.METHOD_NOT_ALLOWED, "method not allowed")
            raise ApiError(HTTPStatus.NOT_FOUND, "not found")
        except (BrokenPipeError, ConnectionResetError):
            self.close_connection = True
        except ApiError as e:
            self._error(e.status, e.message)
        except UnknownModel:
            self._error(HTTPStatus.NOT_FOUND, "unknown model")
        except Exception:  # noqa: BLE001 - never leak a traceback to the client
            log.exception("request failed: %s %s", method, _redact_key(self.path))
            self._error(HTTPStatus.INTERNAL_SERVER_ERROR, "internal error")

    def do_GET(self):  # noqa: N802
        self._dispatch("GET")

    def do_POST(self):  # noqa: N802
        self._dispatch("POST")

    def do_PUT(self):  # noqa: N802
        self._dispatch("PUT")

    def do_DELETE(self):  # noqa: N802
        self._dispatch("DELETE")

    # ---- endpoints -------------------------------------------------------

    def _health(self):
        total, available = sysinfo.ram_mb()
        return {
            "ok": True,
            "gateway": {"protocol_version": 1, "operations": ["chat", "embed"]},
            "version": __version__,
            "python": platform.python_version(),
            "onnxruntime": sysinfo.runtime_version(),
            "tinyasr": tinyasr_available(),
            "cpu": {"cores": os.cpu_count() or 1, "model": sysinfo.cpu_model()},
            "ram": {"total_mb": total, "available_mb": available},
            "process": {"rss_mb": sysinfo.rss_mb(), "cpu_percent": self.server.cpu.percent()},
        }

    def _known_files(self):
        known = {}
        for m in self.server.manager.describe_all():
            for path in self.server.manager.source_files(m["id"]):
                known[path] = m["id"]
        return known

    def _piper_catalog(self):
        catalog = self.server.catalog
        if catalog is None:
            raise ApiError(HTTPStatus.NOT_FOUND, "not found")
        try:
            voices = catalog.piper_voices(self._known_files())
        except CatalogError as e:
            raise ApiError(HTTPStatus.BAD_GATEWAY, str(e)) from None
        return self._json(HTTPStatus.OK, {"voices": voices})

    def _tinyasr_catalog(self):
        catalog = self.server.catalog
        if catalog is None:
            raise ApiError(HTTPStatus.NOT_FOUND, "not found")
        try:
            models = catalog.tinyasr_models(self._known_files())
        except CatalogError as e:
            raise ApiError(HTTPStatus.BAD_GATEWAY, str(e)) from None
        return self._json(HTTPStatus.OK, {"models": models})

    def _add_model(self, body):
        catalog, manager = self.server.catalog, self.server.manager
        if catalog is None:
            raise ApiError(HTTPStatus.NOT_FOUND, "not found")
        if body.get("accept_license") is not True:
            raise ApiError(HTTPStatus.BAD_REQUEST, "the model license must be accepted (accept_license: true)")
        engine = body.get("engine")
        if engine == "piper":
            key = body.get("key")
            if isinstance(key, str) and catalog_model_id(key) in self._known_files().values():
                raise ApiError(HTTPStatus.CONFLICT, "this voice is already in the list")
            try:
                spec = catalog.piper_spec(key)
            except CatalogError as e:
                bad_req = str(e) == "unknown voice" or str(e).startswith("unsupported voice")
                raise ApiError(HTTPStatus.BAD_REQUEST if bad_req else HTTPStatus.BAD_GATEWAY, str(e)) from None
            known = self._known_files()
            if any(path in known for path in spec.source["files"]) or manager.has(spec.id):
                raise ApiError(HTTPStatus.CONFLICT, "this voice is already in the list")
        elif engine == "tinyasr":
            key = body.get("key")
            if isinstance(key, str) and (catalog_tinyasr_id(key) in self._known_files().values() or manager.has(catalog_tinyasr_id(key))):
                raise ApiError(HTTPStatus.CONFLICT, "this model is already in the list")
            try:
                spec = catalog.tinyasr_spec(key)
            except CatalogError as e:
                bad_req = str(e) == "unknown TinyASR model"
                raise ApiError(HTTPStatus.BAD_REQUEST if bad_req else HTTPStatus.BAD_GATEWAY, str(e)) from None
            known = self._known_files()
            if spec.source["model"]["path"] in known or manager.has(spec.id):
                raise ApiError(HTTPStatus.CONFLICT, "this model is already in the list")
        else:
            raise ApiError(HTTPStatus.BAD_REQUEST, "engine must be piper or tinyasr")
        try:
            state = manager.add(spec, persist=catalog.save)
        except ValueError as e:
            raise ApiError(HTTPStatus.CONFLICT, str(e)) from None
        except DiskLimit:
            raise ApiError(HTTPStatus.INSUFFICIENT_STORAGE, "the disk limit for models would be exceeded") from None
        return self._json(HTTPStatus.ACCEPTED, {"id": spec.id, "state": state})

    def _model_action(self, model_id, action, body):
        manager = self.server.manager
        if action == "install":
            if body.get("accept_license") is not True:
                raise ApiError(HTTPStatus.BAD_REQUEST, "the model license must be accepted (accept_license: true)")
            try:
                state = manager.install(model_id)
            except DiskLimit:
                raise ApiError(HTTPStatus.INSUFFICIENT_STORAGE, "the disk limit for models would be exceeded") from None
            return self._json(HTTPStatus.ACCEPTED, {"state": state})
        if action == "run":
            if manager.state(model_id) not in (INSTALLED, READY, LOADING, ERROR):
                raise ApiError(HTTPStatus.CONFLICT, "the model is not downloaded")
            if manager.state(model_id) == ERROR and not manager.files_present(model_id):
                raise ApiError(HTTPStatus.CONFLICT, "the model is not downloaded")
            return self._json(HTTPStatus.ACCEPTED, {"state": manager.install(model_id)})
        if action == "stop":
            try:
                state = manager.stop(model_id)
            except ModelBusy:
                raise ApiError(HTTPStatus.CONFLICT, "model is busy downloading or loading") from None
            return self._json(HTTPStatus.OK, {"state": state})
        if action == "cancel":
            try:
                state = manager.cancel(model_id)
            except ModelBusy:
                raise ApiError(HTTPStatus.CONFLICT, "the model is not downloading") from None
            return self._json(HTTPStatus.ACCEPTED, {"state": state})
        if action == "remove":
            try:
                state = manager.remove(model_id)
            except ModelBusy:
                raise ApiError(HTTPStatus.CONFLICT, "model is busy downloading or loading") from None
            return self._json(HTTPStatus.OK, {"state": state})
        if action == "tts-settings":
            try:
                saved = manager.set_tts_settings(model_id, body.get("speed", 1.0), body.get("speaker"), body.get("pause", "normal"))
            except WrongKind:
                raise ApiError(HTTPStatus.BAD_REQUEST, "this model is not a text-to-speech model") from None
            except ValueError as e:
                raise ApiError(HTTPStatus.BAD_REQUEST, str(e)) from None
            if self.server.calls is not None:
                self.server.calls.apps.clear_tts_cache()      # the voice sounds different now: made again on use
            return self._json(HTTPStatus.OK, saved)
        # benchmark
        try:
            result = manager.benchmark(model_id, benchmark_text(manager.describe(model_id)["languages"]), BENCHMARK_RATE)
        except NotReady:
            raise ApiError(HTTPStatus.CONFLICT, "model not ready") from None
        except WrongKind:
            raise ApiError(HTTPStatus.BAD_REQUEST, "this model has no speed test") from None
        except ServiceBusy:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "too many requests waiting") from None
        return self._json(HTTPStatus.OK, result)

    def _tts(self, body):
        model_id = body.get("model")
        if not isinstance(model_id, str) or not model_id:
            raise ApiError(HTTPStatus.BAD_REQUEST, "model is required")
        text = body.get("text")
        if not isinstance(text, str):
            raise ApiError(HTTPStatus.BAD_REQUEST, "text must be a string")
        text = text.strip()
        if not 1 <= len(text) <= MAX_TEXT:
            raise ApiError(HTTPStatus.BAD_REQUEST, f"text must be 1 to {MAX_TEXT} characters")
        speed = body.get("speed", 1.0)
        if isinstance(speed, bool) or not isinstance(speed, (int, float)) or not SPEED_MIN <= speed <= SPEED_MAX:
            raise ApiError(HTTPStatus.BAD_REQUEST, f"speed must be a number from {SPEED_MIN} to {SPEED_MAX}")
        rate = body.get("sample_rate", 8000)
        if isinstance(rate, bool) or rate not in SAMPLE_RATES:
            raise ApiError(HTTPStatus.BAD_REQUEST, "sample_rate must be one of 8000, 16000, 24000, 48000")
        rate = int(rate)
        try:
            pcm = self.server.manager.synthesize(model_id, text, float(speed), rate)
        except NotReady:
            raise ApiError(HTTPStatus.CONFLICT, "model not ready") from None
        except WrongKind:
            raise ApiError(HTTPStatus.BAD_REQUEST, "model is not a text-to-speech model") from None
        except ServiceBusy:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "too many requests waiting") from None
        except UnknownModel:
            raise
        except Exception:  # noqa: BLE001
            log.exception("synthesis failed (%d characters)", len(text))
            raise ApiError(HTTPStatus.INTERNAL_SERVER_ERROR, "synthesis failed") from None
        self._send(HTTPStatus.OK, wav_bytes(pcm, rate), "audio/wav")

    def _stt(self):
        ctype = (self.headers.get("Content-Type") or "").split(";", 1)[0].strip().lower()
        if ctype in ("audio/wav", "audio/x-wav", "application/octet-stream"):
            if self.headers.get("Transfer-Encoding"):
                raise ApiError(HTTPStatus.BAD_REQUEST, "chunked bodies are not supported")
            length = (self.headers.get("Content-Length") or "").strip()
            if not length.isdigit():
                raise ApiError(HTTPStatus.BAD_REQUEST, "invalid Content-Length")
            n = int(length)
            if n <= 44 or n > MAX_WAV_BYTES:
                if n > MAX_WAV_BYTES:
                    self.close_connection = True
                    raise ApiError(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, "audio too large")
                raise ApiError(HTTPStatus.BAD_REQUEST, "invalid WAV body")
            q = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
            model_id = (q.get("model") or [""])[0].strip()
            lang = (q.get("lang") or [""])[0].strip()
            try:
                beam = int((q.get("beam") or ["4"])[0])
            except ValueError:
                beam = 4
            keyterms = [k.strip() for k in (q.get("keyterm") or []) if k.strip()][:32]
            wav_data = self.rfile.read(n)
        else:
            body = self._body(limit=MAX_STT_JSON_BODY)
            model_id = body.get("model") if isinstance(body.get("model"), str) else ""
            lang = body.get("lang") if isinstance(body.get("lang"), str) else ""
            raw_beam = body.get("beam", 4)
            beam = int(raw_beam) if isinstance(raw_beam, int) and not isinstance(raw_beam, bool) else 4
            raw_kt = body.get("keyterms")
            keyterms = [str(k).strip()[:64] for k in raw_kt if isinstance(k, str) and k.strip()][:32] if isinstance(raw_kt, list) else []
            audio_b64 = body.get("audio_b64")
            if not isinstance(audio_b64, str) or not audio_b64.strip():
                raise ApiError(HTTPStatus.BAD_REQUEST, "audio_b64 is required")
            try:
                wav_data = base64.b64decode(audio_b64, validate=True)
            except (binascii.Error, ValueError):
                raise ApiError(HTTPStatus.BAD_REQUEST, "invalid base64 audio") from None
            if len(wav_data) > MAX_WAV_BYTES:
                raise ApiError(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, "audio too large")

        if not model_id:
            raise ApiError(HTTPStatus.BAD_REQUEST, "model is required")
        if len(wav_data) < 44 or not wav_data.startswith(b"RIFF") or wav_data[8:12] != b"WAVE":
            raise ApiError(HTTPStatus.BAD_REQUEST, "audio must be a valid WAV file")
        try:
            result = self.server.manager.transcribe(
                model_id,
                wav_data,
                lang=lang[:16],
                keyterms=tuple(keyterms),
                beam=max(1, min(8, beam)),
            )
        except NotReady:
            raise ApiError(HTTPStatus.CONFLICT, "model not ready") from None
        except WrongKind:
            raise ApiError(HTTPStatus.BAD_REQUEST, "model is not a speech-to-text model") from None
        except ServiceBusy:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "too many requests waiting") from None
        except UnknownModel:
            raise
        except Exception:  # noqa: BLE001
            log.exception("transcription failed (%d bytes)", len(wav_data))
            raise ApiError(HTTPStatus.INTERNAL_SERVER_ERROR, "transcription failed") from None
        return self._json(HTTPStatus.OK, result)

    def _ari_dtmf(self, body):
        from .ari import AriError, MAX_DTMF_LENGTH

        ari = getattr(self.server.calls, "ari_manager", None)
        if ari is None:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "ARI is not configured")
        target = str(body.get("call_uuid") or body.get("channel_id") or "").strip()
        digits = str(body.get("digits") or body.get("dtmf") or "").strip()
        if not target or not digits:
            raise ApiError(HTTPStatus.BAD_REQUEST, "call_uuid/channel_id and digits are required")
        if len(digits) > MAX_DTMF_LENGTH:
            raise ApiError(HTTPStatus.BAD_REQUEST, f"digits must be at most {MAX_DTMF_LENGTH} characters")
        try:
            between = max(50, min(500, int(body.get("between", 100))))
            duration = max(50, min(500, int(body.get("duration", 100))))
        except (ValueError, TypeError):
            raise ApiError(HTTPStatus.BAD_REQUEST, "invalid between or duration") from None
        try:
            ok = ari.send_dtmf_for_call(target, digits, between=between, duration=duration)
        except AriError as e:
            raise ApiError(HTTPStatus.BAD_REQUEST, str(e)) from None
        if not ok:
            raise ApiError(HTTPStatus.NOT_FOUND, "active call/channel not found")
        return self._json(HTTPStatus.OK, {"ok": True})

    def _outbound_navigate(self, body):
        nav = getattr(self.server.calls, "outbound_navigator", None)
        if nav is None:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "outbound navigator unavailable")
        try:
            app_id = int(body.get("app_id") or 0)
        except (ValueError, TypeError):
            raise ApiError(HTTPStatus.BAD_REQUEST, "invalid app_id") from None
        try:
            perm_grp = int(body.get("permission_group_id") or 0)
        except (ValueError, TypeError):
            raise ApiError(HTTPStatus.BAD_REQUEST, "invalid permission_group_id") from None
        res = nav.start_navigation(
            target_number=str(body.get("target_number") or ""),
            requester_ext=str(body.get("requester_ext") or ""),
            target_dtmf=str(body.get("target_dtmf") or ""),
            goal=str(body.get("goal") or ""),
            app_id=app_id,
            caller_call_uuid=str(body.get("call_uuid") or ""),
            mode=str(body.get("mode") or "callback"),
            outbound_context=str(body.get("outbound_context") or "from-internal-pbx"),
            permission_group_id=perm_grp,
        )
        if not res.get("ok"):
            raise ApiError(HTTPStatus.BAD_REQUEST, str(res.get("error") or "invalid request"))
        return self._json(HTTPStatus.OK, res)

    def _outbound_status(self, job_id):
        nav = getattr(self.server.calls, "outbound_navigator", None)
        if nav is None:
            raise ApiError(HTTPStatus.SERVICE_UNAVAILABLE, "outbound navigator unavailable")
        job = nav.get_job(job_id)
        if job is None:
            raise ApiError(HTTPStatus.NOT_FOUND, "unknown job")
        return self._json(HTTPStatus.OK, {"ok": True, "job": job})
