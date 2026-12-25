"""Pure constants, validators, archive security checks, env merger, and unit/Keepalived renderers for aipbx-ha."""
from __future__ import annotations

import base64
from dataclasses import dataclass
import hashlib
import ipaddress
from pathlib import Path
import posixpath
import re
import tarfile


CONFIG_PATH = '/var/lib/aipbx-system/private/ha-config.json'
KEY_PATH = '/var/lib/aipbx-system/private/ha-id_ed25519'
STATUS_PATH = '/var/lib/aipbx-system/ha-status.json'
JOB_PATH = '/var/lib/aipbx-system/ha-job.json'
FENCE_FILE = '/var/lib/aipbx-system/ha-standby.fence'
FENCE_CRON_BACKUP = '/var/lib/aipbx-system/private/cron-aipbx.standby'
HA_CRON_FILE = '/etc/cron.d/aipbx-ha'
LOCK_FILE = '/run/aipbx-ha.lock'
STATUS_LOCK_FILE = '/run/aipbx-ha-status.lock'
BACKUP_LOCK = '/run/aipbx-backup.lock'
RESTORE_LOCK = '/run/aipbx-restore.lock'
UPDATE_LOCK = '/run/aipbx-update.lock'
DB_DIRTY_FILE = '/var/lib/aipbx-system/private/ha-db-dirty'
LOG_FILE = '/var/log/aipbx/ha.log'

ACTIVE_CRON_FILE = '/etc/cron.d/aipbx'
AUTHORIZED_KEYS_PATH = '/root/.ssh/authorized_keys'
KEEPALIVED_CONF_PATH = '/etc/keepalived/keepalived.conf'
ENV_FILE = '/etc/ai-pbx.env'
MIGRATOR_ENV_FILE = '/etc/ai-pbx-migrator.env'
ASTDB_PATH = '/var/lib/asterisk/astdb.sqlite3'
VERSION_PATH = '/opt/aipbx/VERSION'
SYSTEMD_DIR = '/etc/systemd/system'

FENCE_DROPIN_NAME = '90-ha-standby.conf'
AUTHORIZED_KEYS_MARKER = '# aipbx-ha managed'
KEEPALIVED_MANAGED_MARKER = '# Managed by aipbx-ha'
HA_MANAGED_UNIT_MARKER = '# Managed by aipbx-ha'
WATCHDOG_UNIT_NAME = 'aipbx-ha-watchdog.service'
BOOT_GUARD_UNIT_NAME = 'aipbx-ha-boot-guard.service'

DEFAULT_CHECK_INTERVAL_SEC = 5
DEFAULT_FAILOVER_TIMEOUT_SEC = 20
DEFAULT_FAILBACK_STABLE_SEC = 60

# 10 deterministic active-only units + 2 glob-discovered unit families = 12 total
FENCED_STATIC_UNITS = (
    'asterisk.service',
    'aipbx-webhook-worker.service',
    'aipbx-call-events.service',
    'aipbx-agi.service',
    'aipbx-chat.service',
    'aipbx-signaling.service',
    'aipbx-dnsmasq.service',
    'aipbx-vsftpd.service',
    'aipbx-syslog.service',
    'aipbx-mdns.service',
)
FENCED_GLOB_PATTERNS = (
    'aipbx-plugin-*.service',
    'aipbx-vpn@*.service',
)

PROTECTED_ENV_KEYS = ('DB_NAME', 'DB_USER', 'DB_PASS', 'ODBC_DB_PASS', 'AMI_USER', 'AMI_PASS')
DANGEROUS_ENV_KEYS = {
    'AIPBX_BACKUP_COPY_TO', 'AIPBX_BACKUP_DIR', 'GS_BINARY',
    'SYNC_QUEUE_LOGS_SCRIPT', 'PATH', 'PYTHONPATH', 'PYTHONHOME',
    'ENV', 'BASH_ENV',
}
RESERVED_DB_USERS = {'root', 'admin', 'mysql', 'mariadb.sys', 'debian-sys-maint', 'asterisk_odbc', 'aipbx_chat', 'asterisk'}
SKIP_ON_RECEIVE_ASTERISK = {
    'etc/asterisk/asterisk.conf',
    'etc/asterisk/manager.conf',
    'etc/asterisk/res_odbc.conf',
    'etc/asterisk/cli_permissions.conf',
    'etc/asterisk/ari.conf',
}

HA_ALLOWED_FILES = (
    'etc/ai-pbx.env',
    'var/lib/aipbx/settings.key',
)
HA_ALLOWED_ROOTS = (
    'etc/asterisk',
    'etc/letsencrypt',
    'etc/ssl/aipbx',
    'etc/aipbx',
    'var/lib/aipbx/plugins',
    'var/lib/aipbx-vpn',
    'var/www/html/assets/images/brand',
    'var/lib/asterisk/sounds/custom',
    'var/lib/asterisk/moh/custom',
    'var/spool/asterisk/monitor',
    'var/spool/asterisk/voicemail',
    'var/www/faxes',
    'var/lib/aipbx/chat_files',
    'var/lib/aipbx/tts',
)

MAX_STDIN_JSON_BYTES = 65536
MAX_SYNC_HEADER_BYTES = 65536
MAX_DB_BYTES = 200 * 1024 ** 3
MAX_ASTDB_BYTES = 64 * 1024 * 1024
MAX_CONFIG_BYTES = 50 * 1024 ** 3
MAX_INSPECT_BYTES = 16 * 1024 * 1024

RE_HOST = re.compile(
    r'^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?'
    r'(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\Z'
)
RE_KNOWN_HOST = re.compile(
    r'^(?:\[?[A-Za-z0-9.:_-]+\]?(?::[0-9]{1,5})?(?:,\[?[A-Za-z0-9.:_-]+\]?(?::[0-9]{1,5})?)*'
    r'|\|1\|[A-Za-z0-9+/=]+\|[A-Za-z0-9+/=]+) '
    r'(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)'
    r'|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) '
    r'([A-Za-z0-9+/=]+)(?: [^\r\n\x00]*)?\Z'
)
RE_SSH_PUBKEY = re.compile(
    r'^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) '
    r'([A-Za-z0-9+/=]{16,})(?: ([A-Za-z0-9._@:/+-]{1,128}))?\Z'
)
RE_IFACE = re.compile(r'^[A-Za-z0-9_.:-]{1,15}\Z')
RE_AUTH_PASS = re.compile(r'^[A-Za-z0-9._@%^&*+-]{1,8}\Z')
RE_DB_NAME = re.compile(r'^[A-Za-z0-9_]{1,64}\Z')
RE_DB_USER = re.compile(r'^[A-Za-z0-9_]{1,32}\Z')

ENV_KEY = re.compile(r'^[A-Z][A-Z0-9_]{0,63}\Z')
ENV_USER_KEY = re.compile(r'^(DB_USER|MIGRATOR_DB_USER)\Z')
ENV_USER_VALUE = re.compile(r'^[A-Za-z0-9_]{1,32}\Z')
ENV_SECRET_KEY = re.compile(r'(PASS|SECRET|TOKEN|KEY)')
ENV_SECRET_VALUE = re.compile(r'^[A-Za-z0-9._@:/+=,%~!^*#?-]*\Z')
ENV_NAME_KEY = re.compile(r'_NAME\Z')
ENV_NAME_VALUE = re.compile(r'^[^\x00-\x1f`$"\'\\;<>|&{}()\[\]]*\Z')
ENV_VALUE = re.compile(r'^[A-Za-z0-9._@:/+=,%~-]*\Z')
EXEC_DIRECTIVE = re.compile(rb'^[ \t]*#[ \t]*(?:try)?exec\b', re.M | re.I)
CERTBOT_HOOK_DIRECTIVE = re.compile(rb'^[ \t]*[A-Za-z0-9_-]*_hook[ \t]*=', re.M | re.I)
RE_LE_LIVE_SYMLINK = re.compile(r'^etc/letsencrypt/live/[A-Za-z0-9._-]+/(?:cert|chain|fullchain|privkey)\.pem\Z')
RE_LE_ARCHIVE_TARGET = re.compile(r'^\.\./\.\./archive/[A-Za-z0-9._-]+/(?:cert|chain|fullchain|privkey)[0-9]*\.pem\Z')
LE_TOP_KEYS = {'version', 'archive_dir', 'cert', 'privkey', 'chain', 'fullchain'}
LE_RENEWAL_ALLOWED_KEYS = {
    'account', 'authenticator', 'installer', 'server', 'key_type', 'elliptic_curve',
    'rsa_key_size', 'webroot_path', 'pref_challs', 'preferred_challenges',
    'preferred_chain', 'reuse_key', 'must_staple', 'issuance_timeout',
    'cert_name', 'domains', 'email', 'agree_tos', 'non_interactive', 'quiet',
    'renew_by_default', 'force_renewal', 'http01_port', 'http01_address',
    'max_log_backups', 'dns_cloudflare_credentials', 'dns_cloudflare_propagation_seconds',
}
RE_LE_SAFE_VAL = re.compile(r'^[A-Za-z0-9._@:/,=+\-\s]*\Z')
RE_LE_WEBROOT_DOMAIN = re.compile(r'^[A-Za-z0-9.*_-]{1,253}\Z')
RE_LE_WEBROOT_PATH = re.compile(r'^/(?:var/www|var/lib/letsencrypt|etc/letsencrypt)[A-Za-z0-9._/-]*\Z')


class HaError(ValueError):
    """Refused operation or validation failure safe to show to administrators."""


@dataclass(frozen=True)
class HaPaths:
    state_dir: Path = Path('/var/lib/aipbx-system')
    private_dir: Path = Path('/var/lib/aipbx-system/private')
    config_path: Path = Path(CONFIG_PATH)
    key_path: Path = Path(KEY_PATH)
    status_path: Path = Path(STATUS_PATH)
    job_path: Path = Path(JOB_PATH)
    fence_file: Path = Path(FENCE_FILE)
    fence_cron_backup: Path = Path(FENCE_CRON_BACKUP)
    ha_cron_file: Path = Path(HA_CRON_FILE)
    active_cron_file: Path = Path(ACTIVE_CRON_FILE)
    lock_file: Path = Path(LOCK_FILE)
    status_lock_file: Path = Path(STATUS_LOCK_FILE)
    backup_lock: Path = Path(BACKUP_LOCK)
    restore_lock: Path = Path(RESTORE_LOCK)
    db_dirty_file: Path = Path(DB_DIRTY_FILE)
    log_file: Path = Path(LOG_FILE)
    authorized_keys_path: Path = Path(AUTHORIZED_KEYS_PATH)
    keepalived_conf_path: Path = Path(KEEPALIVED_CONF_PATH)
    env_file: Path = Path(ENV_FILE)
    migrator_env_file: Path = Path(MIGRATOR_ENV_FILE)
    astdb_path: Path = Path(ASTDB_PATH)
    version_path: Path = Path(VERSION_PATH)
    systemd_dir: Path = Path(SYSTEMD_DIR)
    brand_dir: Path = Path('/var/www/html/assets/images/brand')
    settings_key_path: Path = Path('/etc/aipbx/settings.key')
    legacy_settings_key_path: Path = Path('/var/lib/aipbx/settings.key')
    netsvc_dir: Path = Path('/var/lib/aipbx-netsvc')
    update_lock: Path = Path(UPDATE_LOCK)


def validate_ip_or_host(value: object) -> str:
    """Validate an IPv4/IPv6 address or RFC 1123 hostname without SSH flag prefixes."""
    if not isinstance(value, str):
        raise HaError('Invalid peer host')
    cleaned = value.strip()
    if not cleaned or len(cleaned) > 253 or cleaned.startswith('-'):
        raise HaError('Invalid peer host')
    if any(ch in cleaned for ch in ('\x00', '\r', '\n', ' ', '\t', '@', ';', '"', "'", '/', '\\')):
        raise HaError('Invalid peer host')
    candidate = cleaned[1:-1] if (cleaned.startswith('[') and cleaned.endswith(']')) else cleaned
    try:
        ip = ipaddress.ip_address(candidate)
    except ValueError:
        if not RE_HOST.fullmatch(cleaned):
            raise HaError(f'Invalid peer host: {cleaned[:64]}') from None
        host_lower = cleaned.rstrip('.').lower()
        if host_lower in ('localhost', 'localhost.localdomain') or host_lower.endswith('.localhost'):
            raise HaError('Peer host cannot be localhost')
        return cleaned
    if ip.is_unspecified or ip.is_multicast or ip.is_loopback or ip.is_link_local:
        raise HaError('Peer host cannot be unspecified, multicast, loopback, or link-local')
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped is not None:
        mapped = ip.ipv4_mapped
        if mapped.is_unspecified or mapped.is_multicast or mapped.is_loopback or mapped.is_link_local:
            raise HaError('Peer host cannot be unspecified, multicast, loopback, or link-local')
    return str(ip)


def validate_port(value: object) -> int:
    """Validate TCP port 1..65535 (rejects booleans and malformed strings)."""
    if isinstance(value, bool):
        raise HaError('Invalid SSH port')
    if isinstance(value, int):
        port = value
    elif isinstance(value, str) and re.fullmatch(r'[0-9]{1,5}', value.strip()):
        port = int(value.strip())
    else:
        raise HaError('Invalid SSH port')
    if not 1 <= port <= 65535:
        raise HaError('SSH port must be between 1 and 65535')
    return port


def validate_known_hosts(text: object) -> str:
    """Validate OpenSSH known_hosts lines (no markers, comments, or shell metacharacters)."""
    if not isinstance(text, str) or '\x00' in text or '\r' in text or len(text) > 16384:
        raise HaError('Invalid SSH known_hosts payload')
    lines = [line.strip() for line in text.splitlines() if line.strip()]
    if not lines:
        raise HaError('Enter at least one pinned SSH host key in known_hosts format')
    cleaned: list[str] = []
    for line in lines:
        if line.startswith('#') or line.startswith('@') or line.startswith('-'):
            raise HaError('known_hosts lines cannot contain comments, markers, or options')
        match = RE_KNOWN_HOST.fullmatch(line)
        if not match:
            raise HaError('Invalid SSH known_hosts line format')
        b64 = match.group(2)
        try:
            decoded = base64.b64decode(b64.encode('ascii'), validate=True)
        except Exception as exc:
            raise HaError('Invalid base64 key in known_hosts') from exc
        if not decoded:
            raise HaError('Empty key in known_hosts')
        cleaned.append(line)
    return '\n'.join(cleaned) + '\n'


def validate_ssh_pubkey(pubkey: object) -> str:
    """Validate a single-line SSH public key (ed25519, ecdsa, or rsa)."""
    if not isinstance(pubkey, str) or '\x00' in pubkey or '\r' in pubkey or '\n' in pubkey:
        raise HaError('SSH public key must be a single line')
    cleaned = pubkey.strip()
    if not cleaned or len(cleaned) > 4096:
        raise HaError('Invalid SSH public key')
    match = RE_SSH_PUBKEY.fullmatch(cleaned)
    if not match:
        raise HaError('Invalid SSH public key format')
    key_type, b64, comment = match.groups()
    try:
        decoded = base64.b64decode(b64.encode('ascii'), validate=True)
    except Exception as exc:
        raise HaError('Invalid base64 encoding in SSH public key') from exc
    if not decoded:
        raise HaError('Empty SSH public key data')
    return f'{key_type} {b64}' + (f' {comment}' if comment else '')


def validate_interface(iface: object) -> str:
    """Validate a Linux network interface name (rejecting loopback and path chars)."""
    if not isinstance(iface, str):
        raise HaError('Invalid network interface')
    cleaned = iface.strip()
    if (
        not RE_IFACE.fullmatch(cleaned)
        or cleaned in ('lo', '.', '..')
        or cleaned.startswith('-')
    ):
        raise HaError(f'Invalid network interface: {cleaned[:32]}')
    return cleaned


def validate_vip_cidr(vip_cidr: object) -> str:
    """Validate a VRRP Virtual IP in CIDR notation (e.g. 10.0.0.100/24)."""
    if not isinstance(vip_cidr, str) or '/' not in vip_cidr:
        raise HaError('Virtual IP must include a CIDR prefix (e.g. 10.0.0.100/24)')
    cleaned = vip_cidr.strip()
    try:
        iface = ipaddress.ip_interface(cleaned)
    except ValueError as exc:
        raise HaError(f'Invalid Virtual IP CIDR: {cleaned[:64]}') from exc
    ip = iface.ip
    if ip.is_loopback or ip.is_unspecified or ip.is_multicast:
        raise HaError('Virtual IP cannot be loopback, unspecified, or multicast')
    if iface.network.prefixlen == 0:
        raise HaError('Virtual IP prefix cannot be /0')
    if isinstance(ip, ipaddress.IPv4Address) and iface.network.prefixlen <= 30:
        if ip == iface.network.network_address or ip == iface.network.broadcast_address:
            raise HaError('Virtual IP cannot be the subnet network or broadcast address')
    return str(iface)


def pubkey_fingerprint(pubkey: str) -> str:
    """Compute OpenSSH SHA256:<digest> fingerprint from a validated public key line."""
    if not pubkey:
        return ''
    parts = pubkey.strip().split()
    if len(parts) < 2:
        return ''
    try:
        raw = base64.b64decode(parts[1].encode('ascii'), validate=True)
    except Exception:
        return ''
    digest = base64.b64encode(hashlib.sha256(raw).digest()).decode('ascii').rstrip('=')
    return f'SHA256:{digest}'


def parse_keyscan_output(raw_text: str) -> tuple[str, list[str]]:
    """Strip ssh-keyscan banner comments, validate host keys, and return SHA-256 fingerprints."""
    if not isinstance(raw_text, str):
        raise HaError('Empty ssh-keyscan output')
    lines = [
        line.strip()
        for line in raw_text.splitlines()
        if line.strip() and not line.strip().startswith('#')
    ]
    if not lines:
        raise HaError('No SSH host keys returned by peer')
    cleaned = validate_known_hosts('\n'.join(lines))
    fingerprints: list[str] = []
    seen: set[str] = set()
    for line in cleaned.splitlines():
        parts = line.split()
        if len(parts) >= 3:
            fp = pubkey_fingerprint(f'{parts[1]} {parts[2]}')
            if fp and fp not in seen:
                seen.add(fp)
                fingerprints.append(fp)
    return cleaned, fingerprints


def _parse_bool_flag(value: object, default: bool = False) -> bool:
    if value is None:
        return default
    if isinstance(value, bool):
        return value
    if isinstance(value, (int, float)):
        return bool(int(value))
    if isinstance(value, str):
        s = value.strip().lower()
        if s in ('1', 'true', 'yes', 'on'):
            return True
        if s in ('0', 'false', 'no', 'off', ''):
            return False
    raise HaError('Invalid boolean field in watchdog configuration')


def _parse_bounded_int(value: object, name: str, lo: int, hi: int, default: int) -> int:
    if value is None or (isinstance(value, str) and value.strip() == ''):
        return default
    if isinstance(value, bool):
        raise HaError(f'{name} must be an integer between {lo} and {hi}')
    if isinstance(value, int):
        num = value
    elif isinstance(value, str) and re.fullmatch(r'[0-9]{1,5}', value.strip()):
        num = int(value.strip())
    else:
        raise HaError(f'{name} must be an integer between {lo} and {hi}')
    if not lo <= num <= hi:
        raise HaError(f'{name} must be between {lo} and {hi}')
    return num


def validate_watchdog_config(data: object, default_role: str = 'primary') -> dict:
    """Validate automatic failover & failback watchdog policy parameters."""
    if not isinstance(data, dict):
        raise HaError('Invalid watchdog configuration payload')

    fallback_role = default_role if default_role in ('primary', 'standby') else 'primary'
    pref_raw = str(data.get('preferred_role') or fallback_role).strip().lower()
    if pref_raw not in ('primary', 'standby'):
        raise HaError('preferred_role must be primary or standby')

    check_interval = _parse_bounded_int(
        data.get('check_interval_sec'), 'check_interval_sec', 2, 30, DEFAULT_CHECK_INTERVAL_SEC
    )
    failover_timeout = _parse_bounded_int(
        data.get('failover_timeout_sec'), 'failover_timeout_sec', 10, 600, DEFAULT_FAILOVER_TIMEOUT_SEC
    )
    if failover_timeout < check_interval:
        raise HaError('failover_timeout_sec must be greater than or equal to check_interval_sec')

    failback_stable = _parse_bounded_int(
        data.get('failback_stable_sec'), 'failback_stable_sec', 10, 3600, DEFAULT_FAILBACK_STABLE_SEC
    )
    if failback_stable < check_interval:
        raise HaError('failback_stable_sec must be greater than or equal to check_interval_sec')

    raw_quorum = str(data.get('quorum_host') or '').strip()
    quorum_host = validate_ip_or_host(raw_quorum) if raw_quorum else ''

    readdress = _parse_bool_flag(data.get('readdress_on_failover'), False)
    old_ip = str(data.get('failover_old_ip') or '').strip()
    new_ip = str(data.get('failover_new_ip') or '').strip()
    if readdress:
        try:
            old_ip = str(ipaddress.IPv4Address(old_ip))
            new_ip = str(ipaddress.IPv4Address(new_ip))
        except ValueError as exc:
            raise HaError('Failover readdress old/new must be valid IPv4 addresses') from exc
        if old_ip == new_ip:
            raise HaError('Failover readdress old and new IPs must differ')
    else:
        old_ip = ''
        new_ip = ''

    return {
        'enabled': _parse_bool_flag(data.get('enabled'), False),
        'preferred_role': pref_raw,
        'check_interval_sec': check_interval,
        'failover_timeout_sec': failover_timeout,
        'auto_failback': _parse_bool_flag(data.get('auto_failback'), False),
        'failback_stable_sec': failback_stable,
        'failback_wait_idle': _parse_bool_flag(data.get('failback_wait_idle'), True),
        'quorum_host': quorum_host,
        'readdress_on_failover': readdress,
        'failover_old_ip': old_ip,
        'failover_new_ip': new_ip,
    }


def _is_ephemeral_astdb_key(key: object) -> bool:
    if not isinstance(key, str) or not key or '\x00' in key:
        return True
    norm = key if key.startswith('/') else '/' + key
    return (
        norm == '/registrar'
        or norm.startswith('/registrar/')
        or norm == '/dundi'
        or norm.startswith('/dundi/')
    )


def filter_astdb_entries(entries):
    """Drop ephemeral /registrar/ and /dundi/ AstDB entries while keeping persistent state."""
    if isinstance(entries, dict):
        return {k: v for k, v in entries.items() if not _is_ephemeral_astdb_key(k)}
    if isinstance(entries, (list, tuple)):
        out = []
        for item in entries:
            if isinstance(item, dict):
                key = item.get('key', '')
                if not _is_ephemeral_astdb_key(key):
                    out.append(item)
            elif isinstance(item, (list, tuple)) and len(item) >= 2:
                if not _is_ephemeral_astdb_key(item[0]):
                    out.append((item[0], item[1]))
            elif isinstance(item, str):
                if not _is_ephemeral_astdb_key(item):
                    out.append(item)
        return out
    raise HaError('AstDB entries must be a dict or sequence')


def check_env_text(text: str) -> None:
    """Validate untrusted env text to block shell/unit injection."""
    if not isinstance(text, str) or '\x00' in text:
        raise HaError('Invalid environment file')
    for raw in text.splitlines():
        line = raw.strip()
        if not line or line.startswith('#'):
            continue
        key, sep, value = line.partition('=')
        key = key.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in ('"', "'"):
            value = value[1:-1]
        if key == 'DB_NAME':
            allowed = RE_DB_NAME
        elif ENV_USER_KEY.fullmatch(key):
            allowed = ENV_USER_VALUE
            if key == 'DB_USER' and value.lower() in RESERVED_DB_USERS:
                raise HaError(f'Refused reserved database user {value[:32]!r}')
        elif ENV_SECRET_KEY.search(key):
            allowed = ENV_SECRET_VALUE
        elif ENV_NAME_KEY.search(key):
            allowed = ENV_NAME_VALUE
        else:
            allowed = ENV_VALUE
        if not sep or not ENV_KEY.fullmatch(key) or not allowed.fullmatch(value):
            raise HaError(f'Refused unsafe environment line for {key[:40]!r}')


def merge_runtime_env(standby_env_text: str, primary_env_text: str) -> str:
    """Merge primary shared env settings onto standby while preserving standby credentials."""
    if not isinstance(standby_env_text, str) or not isinstance(primary_env_text, str):
        raise HaError('Invalid environment content')
    check_env_text(primary_env_text)

    local_protected: dict[str, str] = {}
    for line in standby_env_text.splitlines():
        key, sep, value = line.partition('=')
        k = key.strip()
        if sep and k in PROTECTED_ENV_KEYS:
            local_protected[k] = value

    if not local_protected.get('DB_USER') or not local_protected.get('DB_PASS'):
        raise HaError('Standby runtime database credentials (DB_USER/DB_PASS) are missing')

    merged_lines: list[str] = []
    for line in primary_env_text.splitlines():
        key, sep, _ = line.partition('=')
        k = key.strip() if sep else ''
        ku = k.upper()
        if (
            k in PROTECTED_ENV_KEYS
            or ku in DANGEROUS_ENV_KEYS
            or ku.startswith(('MIGRATOR_DB_', 'LD_'))
            or ku.endswith(('_SCRIPT', '_BINARY', '_CMD'))
        ):
            continue
        merged_lines.append(line)

    for k in PROTECTED_ENV_KEYS:
        if k in local_protected:
            merged_lines.append(f'{k}={local_protected[k]}')

    return '\n'.join(merged_lines) + '\n'


def _clean_tar_path(name: str) -> str:
    p = name[2:] if name.startswith('./') else name
    p = p.rstrip('/')
    if not p or p.startswith('/') or '\\' in p or '\x00' in p or any(s in ('', '.', '..') for s in p.split('/')):
        raise HaError(f'Refused unsafe archive path: {name!r}')
    return p


def _tar_root_of(path: str) -> str | None:
    if path in HA_ALLOWED_FILES:
        return path
    for root in HA_ALLOWED_ROOTS:
        if path == root or path.startswith(root + '/'):
            return root
    return None


def _is_tar_parent_dir(path: str) -> bool:
    return any(a == path or a.startswith(path + '/') for a in HA_ALLOWED_ROOTS + HA_ALLOWED_FILES)


def check_certbot_renewal(content: bytes, path: str) -> None:
    """Strictly allowlist Certbot renewal config keys/sections (blocking hooks, *_ctl, quoted keys)."""
    try:
        text = content.decode('utf-8', 'strict')
    except UnicodeDecodeError as exc:
        raise HaError(f'Refused non-UTF-8 Certbot renewal file: {path}') from exc
    if '\x00' in text:
        raise HaError(f'Refused NUL byte in Certbot renewal file: {path}')
    section = ''
    for raw in text.splitlines():
        line = raw.strip()
        if not line or line.startswith('#'):
            continue
        if line.startswith('['):
            if line == '[renewalparams]':
                section = 'renewalparams'
                continue
            if line == '[[webroot_map]]':
                section = 'webroot_map'
                continue
            raise HaError(f'Refused unsupported Certbot section in {path}')
        key, sep, val = line.partition('=')
        if not sep:
            raise HaError(f'Refused malformed Certbot renewal line in {path}')
        key = key.strip()
        val = val.strip()
        if any(q in key for q in ('"', "'", '\\')) or '..' in val or any(ord(c) < 0x20 for c in val):
            raise HaError(f'Refused unsafe Certbot renewal directive in {path}')
        if section == '':
            if key not in LE_TOP_KEYS:
                raise HaError(f'Refused unsupported Certbot key {key[:40]!r} in {path}')
            if key != 'version' and not val.startswith('/etc/letsencrypt/'):
                raise HaError(f'Refused unsafe Certbot path in {path}')
            if not RE_LE_SAFE_VAL.fullmatch(val):
                raise HaError(f'Refused unsafe Certbot value in {path}')
        elif section == 'renewalparams':
            kl = key.lower()
            if (
                'hook' in kl
                or kl.startswith(('apache_', 'nginx_', 'manual_'))
                or kl not in LE_RENEWAL_ALLOWED_KEYS
            ):
                raise HaError(f'Refused Certbot hook or unsafe directive {key[:40]!r} in {path}')
            if kl.endswith('_credentials') and not (val.startswith('/etc/letsencrypt/') or val.startswith('/etc/aipbx/')):
                raise HaError(f'Refused unsafe Certbot credentials path in {path}')
            if not RE_LE_SAFE_VAL.fullmatch(val):
                raise HaError(f'Refused unsafe Certbot renewal value in {path}')
        elif section == 'webroot_map':
            if not RE_LE_WEBROOT_DOMAIN.fullmatch(key) or not RE_LE_WEBROOT_PATH.fullmatch(val):
                raise HaError(f'Refused unsafe Certbot webroot_map entry in {path}')
        else:
            raise HaError(f'Refused unsupported Certbot section in {path}')


def _needs_content_inspection(path: str) -> bool:
    return (
        path.startswith('etc/asterisk/')
        or (path.startswith('etc/letsencrypt/renewal/') and path.endswith('.conf'))
        or path == 'etc/ai-pbx.env'
    )


def validate_tar_members(members, reader=None) -> list[tuple[tarfile.TarInfo, str]]:
    """Validate tar members against path traversal, escaping symlinks, devices, hardlinks, and #exec."""
    tar_obj = members if isinstance(members, tarfile.TarFile) else None
    validated: list[tuple[tarfile.TarInfo, str]] = []
    total_size = 0

    for entry in members:
        inline_data = None
        if isinstance(entry, tuple) and len(entry) == 2:
            member, inline_data = entry
        else:
            member = entry
        if not isinstance(member, tarfile.TarInfo):
            raise HaError('Invalid tar member entry')

        path = _clean_tar_path(member.name)
        if path == 'etc/ai-pbx-migrator.env' or path.startswith('etc/ai-pbx-migrator.env/'):
            raise HaError('Refused migrator credential file in HA archive')
        if path == 'var/lib/aipbx-vpn/run' or path.startswith('var/lib/aipbx-vpn/run/'):
            raise HaError('Refused runtime VPN socket directory in HA archive')
        if path == 'etc/letsencrypt/renewal-hooks' or path.startswith('etc/letsencrypt/renewal-hooks/'):
            raise HaError('Refused Certbot renewal-hooks path in HA archive')
        if path == 'etc/letsencrypt/cli.ini' or path.startswith('etc/letsencrypt/cli.ini/'):
            raise HaError('Refused Certbot cli.ini in HA archive')

        root = _tar_root_of(path)
        if root is None:
            if member.isdir() and _is_tar_parent_dir(path):
                validated.append((member, path))
                continue
            raise HaError(f'Refused path outside HA allowlist: {path}')

        if member.islnk():
            raise HaError(f'Refused hardlink in HA archive: {path}')
        if not (member.isfile() or member.isdir() or member.issym()):
            raise HaError(f'Refused special/device file in HA archive: {path}')

        if member.issym():
            if root in HA_ALLOWED_FILES:
                raise HaError(f'Refused symlink for protected file: {path}')
            if '\x00' in member.linkname or member.linkname.startswith('/'):
                raise HaError(f'Refused absolute symlink in HA archive: {path}')
            if root == 'etc/letsencrypt':
                if not RE_LE_LIVE_SYMLINK.fullmatch(path) or not RE_LE_ARCHIVE_TARGET.fullmatch(member.linkname):
                    raise HaError(f'Refused unsafe letsencrypt symlink: {path} -> {member.linkname}')
            resolved = posixpath.normpath(posixpath.join(posixpath.dirname(path), member.linkname))
            if not (resolved == root or resolved.startswith(root + '/')):
                raise HaError(f'Refused symlink escaping root {root}: {path} -> {member.linkname}')

        if member.size < 0:
            raise HaError(f'Refused negative size member: {path}')
        total_size += member.size
        if total_size > MAX_CONFIG_BYTES:
            raise HaError('Refused HA archive exceeding maximum size')

        if member.isfile() and _needs_content_inspection(path):
            if member.size > MAX_INSPECT_BYTES:
                raise HaError(f'Refused oversized config file in HA archive: {path}')
            content: bytes | None = inline_data
            if content is None and hasattr(member, '_ha_data'):
                content = getattr(member, '_ha_data')
            if content is None and reader is not None:
                content = reader(member)
            if content is None and tar_obj is not None:
                extracted = tar_obj.extractfile(member)
                content = extracted.read(MAX_INSPECT_BYTES + 1) if extracted is not None else b''
            if content is not None:
                if len(content) > MAX_INSPECT_BYTES:
                    raise HaError(f'Refused oversized config file in HA archive: {path}')
                if path.startswith('etc/asterisk/') and EXEC_DIRECTIVE.search(content):
                    raise HaError(f'Refused #exec directive in {path}')
                if path.startswith('etc/letsencrypt/renewal/') and path.endswith('.conf'):
                    check_certbot_renewal(content, path)
                if path == 'etc/ai-pbx.env':
                    check_env_text(content.decode('utf-8', 'strict'))

        validated.append((member, path))

    return validated


def render_authorized_keys_line(peer_ip: str, pubkey: str) -> str:
    """Render a forced-command OpenSSH authorized_keys entry pinned to peer IP/host."""
    clean_peer = validate_ip_or_host(peer_ip)
    clean_pubkey = validate_ssh_pubkey(pubkey)
    return (
        f'restrict,from="{clean_peer}",command="/usr/local/sbin/aipbx-ha receive" '
        f'{clean_pubkey}'
    )


def render_keepalived_conf(cfg: dict) -> str:
    """Render Keepalived VRRP config with chk_aipbx health script and mandatory nopreempt."""
    if not isinstance(cfg, dict):
        raise HaError('Invalid Keepalived configuration payload')
    iface = validate_interface(cfg.get('interface', ''))
    vip_cidr = validate_vip_cidr(cfg.get('vip_cidr', ''))

    vrid_raw = cfg.get('virtual_router_id', 51)
    if isinstance(vrid_raw, bool) or not isinstance(vrid_raw, (int, str)) or not re.fullmatch(r'[0-9]{1,3}', str(vrid_raw)):
        raise HaError('Invalid virtual_router_id')
    vrid = int(vrid_raw)
    if not 1 <= vrid <= 255:
        raise HaError('virtual_router_id must be between 1 and 255')

    prio_raw = cfg.get('priority', 100)
    if isinstance(prio_raw, bool) or not isinstance(prio_raw, (int, str)) or not re.fullmatch(r'[0-9]{1,3}', str(prio_raw)):
        raise HaError('Invalid VRRP priority')
    priority = int(prio_raw)
    if not 1 <= priority <= 254:
        raise HaError('priority must be between 1 and 254')

    auth_pass = str(cfg.get('auth_pass') or '').strip()
    if not auth_pass or not RE_AUTH_PASS.fullmatch(auth_pass):
        raise HaError('auth_pass must be 1..8 safe ASCII characters')

    unicast_peer = str(cfg.get('unicast_peer') or '').strip()
    unicast_block = ''
    if unicast_peer:
        try:
            peer_ip = str(ipaddress.ip_address(unicast_peer))
        except ValueError as exc:
            raise HaError('Invalid unicast_peer IP address') from exc
        unicast_block = f'    unicast_peer {{\n        {peer_ip}\n    }}\n'

    return (
        f'{KEEPALIVED_MANAGED_MARKER}\n'
        'vrrp_script chk_aipbx {\n'
        '    script "/usr/local/sbin/aipbx-ha vrrp-check"\n'
        '    interval 2\n'
        '    timeout 2\n'
        '    fall 2\n'
        '    rise 2\n'
        '}\n\n'
        'vrrp_instance VI_AIPBX {\n'
        '    state BACKUP\n'
        f'    interface {iface}\n'
        f'    virtual_router_id {vrid}\n'
        f'    priority {priority}\n'
        '    advert_int 1\n'
        '    nopreempt\n'
        '    authentication {\n'
        '        auth_type PASS\n'
        f'        auth_pass {auth_pass}\n'
        '    }\n'
        f'{unicast_block}'
        '    virtual_ipaddress {\n'
        f'        {vip_cidr}\n'
        '    }\n'
        '    track_script {\n'
        '        chk_aipbx\n'
        '    }\n'
        '    notify_master "/usr/local/sbin/aipbx-ha vrrp-notify MASTER"\n'
        '    notify_backup "/usr/local/sbin/aipbx-ha vrrp-notify BACKUP"\n'
        '    notify_fault "/usr/local/sbin/aipbx-ha vrrp-notify FAULT"\n'
        '}\n'
    )


def render_boot_guard_unit() -> str:
    """Render systemd oneshot unit preventing split-brain when a downed primary reboots."""
    before_units = ' '.join((*FENCED_STATIC_UNITS, 'cron.service'))
    return (
        f'{HA_MANAGED_UNIT_MARKER}\n'
        '[Unit]\n'
        'Description=AiPBX HA Boot Split-Brain Guard\n'
        'After=network-online.target ssh.service\n'
        'Wants=network-online.target\n'
        f'Before={before_units}\n\n'
        '[Service]\n'
        'Type=oneshot\n'
        'Environment=HOME=/root\n'
        'ExecStart=/usr/local/sbin/aipbx-ha boot-guard\n'
        'TimeoutStartSec=90\n\n'
        '[Install]\n'
        'WantedBy=multi-user.target\n'
    )


def render_watchdog_unit() -> str:
    """Render systemd daemon unit running the automatic failover/failback watchdog."""
    return (
        f'{HA_MANAGED_UNIT_MARKER}\n'
        '[Unit]\n'
        'Description=AiPBX HA Auto-Failover & Failback Watchdog\n'
        f'After=network-online.target {BOOT_GUARD_UNIT_NAME}\n'
        'Wants=network-online.target\n\n'
        '[Service]\n'
        'Type=simple\n'
        'Environment=HOME=/root\n'
        'ExecStart=/usr/local/sbin/aipbx-ha watchdog\n'
        'Restart=on-failure\n'
        'RestartSec=3\n\n'
        '[Install]\n'
        'WantedBy=multi-user.target\n'
    )
