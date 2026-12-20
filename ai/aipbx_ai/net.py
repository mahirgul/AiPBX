"""Shared plumbing for outbound HTTP/HTTPS/WebSocket validation, TLS policy, and DNS-pinned requests (Layer 0, stdlib only)."""

from collections.abc import Callable
import http.client
import ipaddress
import socket
import ssl
import time
import urllib.parse
import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """A redirect is refused, not followed: the address was validated before the request, and
    following it would send the credentials somewhere else. urllib turns the refused redirect
    into HTTPError, which every caller maps to its own error type with the status code."""

    def redirect_request(self, *args, **kwargs):
        return None


# One shared opener: no proxies from the environment (the address was checked first), no redirects.
OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect)

_CONTROL_OR_WS_RE = ("\x00", "\r", "\n")


class HttpResponseError(Exception):
    """Non-2xx HTTP response status (including 3xx redirects, which are never followed)."""

    def __init__(self, status: int) -> None:
        self.status = status
        super().__init__(f"HTTP {status}")


class ResponseTooLargeError(Exception):
    """Raised when an HTTP response body exceeds its bounded byte limit."""


def tls_context(minimum_version: ssl.TLSVersion = ssl.TLSVersion.TLSv1_2) -> ssl.SSLContext:
    ctx = ssl.create_default_context()
    ctx.minimum_version = minimum_version
    return ctx


def is_forbidden_ip(ip: ipaddress.IPv4Address | ipaddress.IPv6Address, *,
                    allow_private: bool = False, allow_loopback: bool = False) -> bool:
    if getattr(ip, "ipv4_mapped", None) is not None:
        ip = ip.ipv4_mapped  # type: ignore[assignment]
    if str(ip) == "100.100.100.200":
        return True
    if not allow_loopback and ip.is_loopback:
        return True
    if ip.is_link_local or ip.is_multicast or ip.is_reserved or ip.is_unspecified:
        return True
    if not allow_private and (ip.is_private or not ip.is_global):
        return True
    return False


def _has_ctl(value: str) -> bool:
    return any(ord(ch) < 32 or ord(ch) == 127 for ch in value)


def validate_url(
    url: str,
    *,
    schemes: tuple[str, ...] = ("http", "https"),
    allow_cleartext: bool = True,
    resolve: bool = True,
    allow_private: bool = False,
    allow_loopback: bool = False,
    resolver: Callable[..., list] | None = None,
) -> tuple[urllib.parse.SplitResult, int, list]:
    """Validate URL syntax, host policy, and optional DNS resolution.

    Returns (split_parts, port, addrinfo_list). Raises ValueError on policy failure
    and OSError when DNS resolution fails.
    """
    if not isinstance(url, str) or not url or _has_ctl(url):
        raise ValueError("URL must be a valid non-empty string without control characters")
    parts = urllib.parse.urlsplit(url)
    if parts.scheme not in schemes or not parts.hostname:
        raise ValueError(f"URL must use {'/'.join(schemes)}")
    if not allow_cleartext and parts.scheme in ("http", "ws"):
        raise ValueError(f"cleartext scheme {parts.scheme!r} is not permitted")
    if parts.username is not None or parts.password is not None:
        raise ValueError("URL must not contain credentials")
    if parts.fragment:
        raise ValueError("URL must not contain a fragment")

    port = parts.port or (443 if parts.scheme in ("https", "wss") else 80)
    if not 1 <= port <= 65535:
        raise ValueError("URL port out of range")

    host = parts.hostname.strip(".").lower().split("%", 1)[0]
    if not host or host in ("metadata.google.internal", "metadata.goog") or host.endswith(".metadata.google.internal"):
        raise ValueError("private or local address is not allowed")
    if not allow_loopback and (
        host in ("localhost", "localhost.localdomain")
        or host.endswith((".localhost", ".local", ".internal"))
    ):
        raise ValueError("private or local address is not allowed")

    try:
        ip_obj = ipaddress.ip_address(host)
    except ValueError:
        ip_obj = None

    if ip_obj is not None:
        if is_forbidden_ip(ip_obj, allow_private=allow_private, allow_loopback=allow_loopback):
            raise ValueError("private or local address is not allowed")
        family = socket.AF_INET6 if ip_obj.version == 6 else socket.AF_INET
        return parts, port, [(family, socket.SOCK_STREAM, 6, "", (str(ip_obj), port))]

    if not resolve:
        return parts, port, []

    lookup = resolver or socket.getaddrinfo
    infos = lookup(parts.hostname, port, type=socket.SOCK_STREAM)
    if not infos:
        raise ValueError("hostname could not be resolved")
    for _, _, _, _, sockaddr in infos:
        resolved_ip = ipaddress.ip_address(sockaddr[0].split("%", 1)[0])
        if is_forbidden_ip(resolved_ip, allow_private=allow_private, allow_loopback=allow_loopback):
            raise ValueError("private or local address is not allowed")
    return parts, port, infos


def connect_pinned(
    url: str,
    *,
    schemes: tuple[str, ...] = ("http", "https"),
    allow_cleartext: bool = True,
    allow_private: bool = False,
    allow_loopback: bool = False,
    timeout: float = 8.0,
    deadline: float | None = None,
    resolver: Callable[..., list] | None = None,
) -> tuple[socket.socket, urllib.parse.SplitResult, int, float]:
    """Validate URL, resolve/check all IPs, and return a DNS-pinned (sock, parts, port, deadline)."""
    end = deadline if deadline is not None else (time.monotonic() + timeout)

    def _rem() -> float:
        rem = end - time.monotonic()
        if rem <= 0:
            raise TimeoutError("request deadline exceeded")
        return rem

    parts, port, infos = validate_url(
        url,
        schemes=schemes,
        allow_cleartext=allow_cleartext,
        resolve=True,
        allow_private=allow_private,
        allow_loopback=allow_loopback,
        resolver=resolver,
    )

    sock: socket.socket | None = None
    last_err: OSError | None = None
    for family, kind, proto, _, address in infos:
        candidate = socket.socket(family, kind, proto)
        try:
            candidate.settimeout(_rem())
            candidate.connect(address)
            sock = candidate
            break
        except OSError as exc:
            candidate.close()
            last_err = exc
    if sock is None:
        raise last_err or OSError("unable to connect to host")

    try:
        if parts.scheme in ("https", "wss"):
            sock.settimeout(_rem())
            sock = tls_context().wrap_socket(sock, server_hostname=parts.hostname)
    except Exception:
        sock.close()
        raise

    return sock, parts, port, end


def format_host_header(hostname: str, port: int, use_tls: bool) -> str:
    formatted = f"[{hostname}]" if ":" in hostname and not hostname.startswith("[") else hostname
    default_port = 443 if use_tls else 80
    return formatted if port == default_port else f"{formatted}:{port}"


def http_request(
    method: str,
    url: str,
    *,
    headers: dict[str, str] | None = None,
    body: bytes | None = None,
    timeout: float = 6.0,
    deadline: float | None = None,
    max_bytes: int = 1024 * 1024,
    allow_private: bool = False,
    allow_loopback: bool = False,
    allow_cleartext: bool = True,
    resolver: Callable[..., list] | None = None,
) -> bytes:
    """Perform a DNS-pinned HTTP(S) request without following redirects or env proxies."""
    req_headers: dict[str, str] = {}
    for k, v in (headers or {}).items():
        ks, vs = str(k), str(v)
        if any(c in ks or c in vs for c in _CONTROL_OR_WS_RE):
            raise ValueError("HTTP header contains invalid control characters")
        req_headers[ks] = vs

    sock, parts, port, end = connect_pinned(
        url,
        schemes=("http", "https"),
        allow_cleartext=allow_cleartext,
        allow_private=allow_private,
        allow_loopback=allow_loopback,
        timeout=timeout,
        deadline=deadline,
        resolver=resolver,
    )

    use_tls = parts.scheme == "https"
    if not any(k.lower() == "host" for k in req_headers):
        req_headers["Host"] = format_host_header(parts.hostname or "", port, use_tls)

    def _rem() -> float:
        rem = end - time.monotonic()
        if rem <= 0:
            raise TimeoutError("request deadline exceeded")
        return rem

    client: http.client.HTTPConnection | None = None
    try:
        client = http.client.HTTPConnection(parts.hostname or "", port, timeout=_rem())
        client.sock = sock
        target = urllib.parse.urlunsplit(("", "", parts.path or "/", parts.query, ""))
        sock.settimeout(_rem())
        client.request(method, target, body, req_headers)
        sock.settimeout(_rem())
        response = client.getresponse()
        if response.status >= 300:
            raise HttpResponseError(response.status)
        result = bytearray()
        while len(result) <= max_bytes and not response.isclosed():
            sock.settimeout(_rem())
            chunk = response.read1(min(16384, max_bytes + 1 - len(result)))
            if not chunk:
                break
            result.extend(chunk)
        if len(result) > max_bytes:
            raise ResponseTooLargeError("response exceeded max_bytes")
        _rem()
        return bytes(result)
    finally:
        if client is not None:
            client.close()
        sock.close()

