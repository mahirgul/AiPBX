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


def tls_context(minimum_version: ssl.TLSVersion = ssl.TLSVersion.TLSv1_2) -> ssl.SSLContext:
    ctx = ssl.create_default_context()
    ctx.minimum_version = minimum_version
    return ctx


# One shared opener: no proxies from the environment, TLS 1.2+ floor, no redirects.
OPENER = urllib.request.build_opener(
    urllib.request.ProxyHandler({}),
    urllib.request.HTTPSHandler(context=tls_context()),
    NoRedirect,
)

_CONTROL_OR_WS_RE = ("\x00", "\r", "\n")

# Always-blocked IPv4/IPv6 special-use, IMDS, transition, and reserved ranges.
_ALWAYS_BLOCKED_V4 = (
    ipaddress.IPv4Network("0.0.0.0/8"),
    ipaddress.IPv4Network("169.254.0.0/16"),
    ipaddress.IPv4Network("100.100.100.200/32"),  # Alibaba Cloud IMDS
    ipaddress.IPv4Network("240.0.0.0/4"),
)
_PUBLIC_BLOCKED_V4 = (
    ipaddress.IPv4Network("100.64.0.0/10"),   # CGNAT
    ipaddress.IPv4Network("192.0.0.0/24"),    # IETF protocol assignments
    ipaddress.IPv4Network("192.0.2.0/24"),    # TEST-NET-1
    ipaddress.IPv4Network("198.18.0.0/15"),   # Benchmarking
    ipaddress.IPv4Network("198.51.100.0/24"), # TEST-NET-2
    ipaddress.IPv4Network("203.0.113.0/24"),  # TEST-NET-3
)
_ALWAYS_BLOCKED_V6 = (
    ipaddress.IPv6Network("fd00:ec2::/32"),      # AWS EC2 IPv6 IMDS
    ipaddress.IPv6Network("fe80::/10"),          # Link-local
    ipaddress.IPv6Network("fec0::/10"),          # Deprecated site-local
    ipaddress.IPv6Network("ff00::/8"),           # Multicast
    ipaddress.IPv6Network("100::/64"),           # Discard-Only
    ipaddress.IPv6Network("2001:db8::/32"),      # Documentation
    ipaddress.IPv6Network("64:ff9b::/96"),       # NAT64 well-known
    ipaddress.IPv6Network("64:ff9b:1::/48"),     # NAT64 local-use
    ipaddress.IPv6Network("::ffff:0:0:0/96"),    # IPv4-translated
)
_COMPAT_V6 = ipaddress.IPv6Network("::/96")


class HttpResponseError(Exception):
    """Non-2xx HTTP response status (including 3xx redirects, which are never followed)."""

    def __init__(self, status: int, body: bytes = b"") -> None:
        self.status = status
        self.body = body
        super().__init__(f"HTTP {status}")


class ResponseTooLargeError(Exception):
    """Raised when an HTTP response body exceeds its bounded byte limit."""


def is_forbidden_ip(ip: ipaddress.IPv4Address | ipaddress.IPv6Address, *,
                    allow_private: bool = False, allow_loopback: bool = False) -> bool:
    if isinstance(ip, ipaddress.IPv6Address):
        if ip.ipv4_mapped is not None:
            return is_forbidden_ip(ip.ipv4_mapped, allow_private=allow_private, allow_loopback=allow_loopback)
        if ip.is_loopback:
            return not allow_loopback
        if ip.is_unspecified or ip.is_link_local or ip.is_multicast:
            return True
        if ip.sixtofour is not None:
            return True
        if ip.teredo is not None:
            return True
        if ip in _COMPAT_V6:
            return True
        for net_v6 in _ALWAYS_BLOCKED_V6:
            if ip in net_v6:
                return True
        if ip.is_reserved:
            return True
        if not allow_private and (ip.is_private or not ip.is_global):
            return True
        return False

    # IPv4
    if ip.is_loopback:
        return not allow_loopback
    if ip.is_unspecified or ip.is_link_local or ip.is_multicast or ip.is_reserved:
        return True
    for net_v4 in _ALWAYS_BLOCKED_V4:
        if ip in net_v4:
            return True
    if not allow_private:
        if ip.is_private or not ip.is_global:
            return True
        for net_v4 in _PUBLIC_BLOCKED_V4:
            if ip in net_v4:
                return True
    return False


def _is_private_or_loopback_ip(ip: ipaddress.IPv4Address | ipaddress.IPv6Address) -> bool:
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped is not None:
        ip = ip.ipv4_mapped
    return bool(ip.is_loopback or ip.is_private)


def _has_ctl(value: str) -> bool:
    return any(ord(ch) < 32 or ord(ch) == 127 for ch in value)


def _is_noncanonical_ipv4_host(host: str) -> bool:
    """Reject decimal/hex/octal/shorthand IPv4 literals (e.g. 2852039166, 0177.0.0.1, 127.1)."""
    if not host or ":" in host:
        return False
    labels = host.split(".")
    if len(labels) > 4:
        return False
    # Check if every label looks like a decimal/octal/hex integer.
    all_num = True
    for lab in labels:
        if not lab:
            return False
        if lab.startswith("0x") and len(lab) > 2 and all(c in "0123456789abcdef" for c in lab[2:]):
            continue
        if lab.isdigit():
            continue
        all_num = False
        break
    if not all_num:
        return False
    try:
        ipaddress.IPv4Address(host)
        return False  # canonical dotted-quad
    except ValueError:
        return True


def validate_url(
    url: str,
    *,
    schemes: tuple[str, ...] = ("http", "https"),
    allow_cleartext: bool = True,
    allow_public_cleartext: bool = False,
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
    is_cleartext = parts.scheme in ("http", "ws")
    if is_cleartext and not allow_cleartext:
        raise ValueError(f"cleartext scheme {parts.scheme!r} is not permitted")
    if parts.username is not None or parts.password is not None:
        raise ValueError("URL must not contain credentials")
    if parts.fragment:
        raise ValueError("URL must not contain a fragment")

    raw_port = parts.port
    port = raw_port if raw_port is not None else (443 if parts.scheme in ("https", "wss") else 80)
    if not 1 <= port <= 65535:
        raise ValueError("URL port out of range")

    host = parts.hostname.strip(".").lower().split("%", 1)[0]
    if not host or host in ("metadata.google.internal", "metadata.goog", "instance-data") or host.endswith(".metadata.google.internal"):
        raise ValueError("private or local address is not allowed")
    if not allow_loopback and (host in ("localhost", "localhost.localdomain") or host.endswith(".localhost")):
        raise ValueError("private or local address is not allowed")
    if not allow_private and host.endswith((".local", ".internal")):
        raise ValueError("private or local address is not allowed")
    if _is_noncanonical_ipv4_host(host):
        raise ValueError("non-canonical IP address literal is not allowed")

    try:
        ip_obj = ipaddress.ip_address(host)
    except ValueError:
        ip_obj = None

    if ip_obj is not None:
        if is_forbidden_ip(ip_obj, allow_private=allow_private, allow_loopback=allow_loopback):
            raise ValueError("private or local address is not allowed")
        if is_cleartext and not allow_public_cleartext and not _is_private_or_loopback_ip(ip_obj):
            raise ValueError(f"cleartext scheme {parts.scheme!r} is only allowed for private or loopback hosts")
        family = socket.AF_INET6 if ip_obj.version == 6 else socket.AF_INET
        return parts, port, [(family, socket.SOCK_STREAM, 6, "", (str(ip_obj), port))]

    if not resolve:
        if is_cleartext and not allow_public_cleartext:
            is_local_name = host in ("localhost", "localhost.localdomain") or host.endswith((".localhost", ".local", ".internal"))
            if not is_local_name:
                raise ValueError(f"cleartext scheme {parts.scheme!r} is only allowed for private or loopback hosts")
        return parts, port, []

    lookup = resolver or socket.getaddrinfo
    infos = lookup(parts.hostname, port, type=socket.SOCK_STREAM)
    if not infos:
        raise ValueError("hostname could not be resolved")
    all_local_or_private = True
    for _, _, _, _, sockaddr in infos:
        resolved_ip = ipaddress.ip_address(sockaddr[0].split("%", 1)[0])
        if is_forbidden_ip(resolved_ip, allow_private=allow_private, allow_loopback=allow_loopback):
            raise ValueError("private or local address is not allowed")
        if not _is_private_or_loopback_ip(resolved_ip):
            all_local_or_private = False
    if is_cleartext and not allow_public_cleartext and not all_local_or_private:
        raise ValueError(f"cleartext scheme {parts.scheme!r} is only allowed for private or loopback hosts")
    return parts, port, infos


def connect_pinned(
    url: str,
    *,
    schemes: tuple[str, ...] = ("http", "https"),
    allow_cleartext: bool = True,
    allow_public_cleartext: bool = False,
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
        allow_public_cleartext=allow_public_cleartext,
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
    allow_public_cleartext: bool = False,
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
        allow_public_cleartext=allow_public_cleartext,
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
        sock.settimeout(min(_rem(), max(1.0, timeout)))
        response = client.getresponse()
        _rem()
        if response.status >= 300:
            err_body = b""
            try:
                sock.settimeout(min(_rem(), 1.0))
                err_body = response.read(512) or b""
            except OSError:
                pass
            raise HttpResponseError(response.status, err_body)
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
