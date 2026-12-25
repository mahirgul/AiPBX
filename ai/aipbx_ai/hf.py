"""Safe HTTPS model downloads (Layer 0, stdlib only).

Enforces strict per-source HTTPS host allowlists (Hugging Face Hub/CDN and
GitHub Releases/CDN), disables environment proxies, sets a TLS 1.2 floor,
validates every redirect target, and bounds streamed file writes so an
oversized remote payload can never exhaust disk or memory.
"""
import os
import ssl
import urllib.error
import urllib.parse
import urllib.request

HUB = "https://huggingface.co"
HUB_HOST = "huggingface.co"
_CDN_SUFFIXES = (".huggingface.co", ".hf.co")

_GITHUB_HOSTS = frozenset((
    "github.com",
    "objects.githubusercontent.com",
    "release-assets.githubusercontent.com",
))
_GITHUB_SUFFIXES = (".githubusercontent.com",)

MAX_METADATA_BYTES = 16 * 1024 * 1024  # 16 MiB cap for voices.json / API metadata


class HfError(Exception):
    pass


class HfSecurityError(HfError):
    pass


def _tls_context():
    ctx = ssl.create_default_context()
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    return ctx


def _is_allowed_url(url):
    parsed = urllib.parse.urlsplit(url)
    if parsed.scheme != "https" or parsed.username is not None or parsed.password is not None:
        return False
    host = (parsed.hostname or "").lower()
    if host == HUB_HOST:
        return True
    return any(host.endswith(suf) for suf in _CDN_SUFFIXES)


def _is_allowed_github_url(url):
    parsed = urllib.parse.urlsplit(url)
    if parsed.scheme != "https" or parsed.username is not None or parsed.password is not None:
        return False
    host = (parsed.hostname or "").lower()
    if host in _GITHUB_HOSTS:
        return True
    return any(host.endswith(suf) for suf in _GITHUB_SUFFIXES)


class _SafeRedirectHandler(urllib.request.HTTPRedirectHandler):
    def __init__(self, allow_fn=_is_allowed_url):
        super().__init__()
        self._allow_fn = allow_fn

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        resolved = urllib.parse.urljoin(req.full_url, newurl)
        if not self._allow_fn(resolved):
            raise HfSecurityError(f"redirect to untrusted host rejected: {resolved}")
        return super().redirect_request(req, fp, code, msg, headers, resolved)


def _build_safe_opener(allow_fn):
    return urllib.request.build_opener(
        urllib.request.ProxyHandler({}),
        urllib.request.HTTPSHandler(context=_tls_context()),
        _SafeRedirectHandler(allow_fn),
    )


_OPENER = _build_safe_opener(_is_allowed_url)
_GITHUB_OPENER = _build_safe_opener(_is_allowed_github_url)


def default_fetch(url, timeout=30, max_bytes=MAX_METADATA_BYTES):
    if not _is_allowed_url(url):
        raise HfSecurityError(f"only {HUB} URLs are allowed")
    headers = {"User-Agent": "aipbx-ai"}
    req = urllib.request.Request(url, headers=headers)
    try:
        with _OPENER.open(req, timeout=timeout) as resp:
            data = resp.read(max_bytes + 1)
            if len(data) > max_bytes:
                raise HfError("Hugging Face response exceeded maximum allowed size")
            return data
    except urllib.error.HTTPError as e:
        if e.code in (401, 403):
            raise HfError("Hugging Face rejected the request (gated or private repo)") from None
        if e.code == 404:
            raise HfError("Hugging Face repository or revision not found") from None
        raise HfError(f"Hugging Face HTTP {e.code}") from None
    except HfError:
        raise
    except Exception as e:  # noqa: BLE001
        raise HfError(f"Hugging Face request failed: {e}") from None


def open_download(url, timeout=60):
    if not _is_allowed_url(url):
        raise HfSecurityError("untrusted model download URL")
    headers = {"User-Agent": "aipbx-ai"}
    return _OPENER.open(urllib.request.Request(url, headers=headers), timeout=timeout)


def open_github_download(url, timeout=60):
    if not _is_allowed_github_url(url):
        raise HfSecurityError("untrusted GitHub release download URL")
    headers = {"User-Agent": "aipbx-ai"}
    return _GITHUB_OPENER.open(urllib.request.Request(url, headers=headers), timeout=timeout)


def stream_to_file(resp, part_path, *, max_bytes, on_chunk=None):
    """Stream `resp` into a fresh `part_path` (no symlink follow), enforcing `max_bytes`."""
    part_path = os.fspath(part_path)
    try:
        os.unlink(part_path)
    except FileNotFoundError:
        pass
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    if hasattr(os, "O_NOFOLLOW"):
        flags |= os.O_NOFOLLOW
    fd = os.open(part_path, flags, 0o600)
    written = 0
    try:
        with os.fdopen(fd, "wb") as out:
            while block := resp.read(1 << 16):
                written += len(block)
                if max_bytes and written > max_bytes:
                    raise RuntimeError(f"download exceeded size limit ({max_bytes} bytes)")
                out.write(block)
                if on_chunk is not None:
                    on_chunk(len(block))
    except BaseException:
        try:
            os.unlink(part_path)
        except OSError:
            pass
        raise
    return written
