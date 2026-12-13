"""WireGuard keypair and OpenVPN PKI generation helpers for aipbx-vpn."""

import os
import secrets
import tempfile


def wg_keypair(run_fn):
    private = run_fn(['wg', 'genkey'])
    return private, run_fn(['wg', 'pubkey'], input_text=private + '\n')


def wg_server_keys(priv_fn, read_file_fn, write_private_fn, run_fn):
    path = priv_fn('wg', 'server.key')
    if not os.path.exists(path):
        write_private_fn(path, wg_keypair(run_fn)[0] + '\n')
    private = read_file_fn(path).strip()
    return private, run_fn(['wg', 'pubkey'], input_text=private + '\n')


def openssl(run_fn, *args):
    run_fn(['openssl', *args])


def ovpn_issue(name, priv_fn, run_fn, ca=False, server=False):
    """An EC key and a certificate. Certificates last ten years; a device is shut out by
    removing its ccd file (ccd-exclusive), not by waiting for its certificate to end."""
    base = priv_fn('ovpn', name)
    openssl(run_fn, 'ecparam', '-name', 'prime256v1', '-genkey', '-noout', '-out', base + '.key')
    os.chmod(base + '.key', 0o600)
    with tempfile.NamedTemporaryFile('w', dir=priv_fn('ovpn'), suffix='.ext', delete=False) as ext:
        if ca:
            ext.write('basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n')
        elif server:
            ext.write('basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n')
        else:
            ext.write('basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=clientAuth\n')
    try:
        if ca:
            openssl(run_fn, 'req', '-new', '-x509', '-key', base + '.key', '-sha256', '-days', '3650', '-subj', f'/CN={name}',
                    '-addext', 'basicConstraints=critical,CA:TRUE', '-addext', 'keyUsage=critical,keyCertSign,cRLSign',
                    '-out', base + '.crt')
        else:
            openssl(run_fn, 'req', '-new', '-key', base + '.key', '-subj', f'/CN={name}', '-out', base + '.csr')
            openssl(run_fn, 'x509', '-req', '-in', base + '.csr', '-CA', priv_fn('ovpn', 'ca.crt'), '-CAkey', priv_fn('ovpn', 'ca.key'),
                    '-CAcreateserial', '-sha256', '-days', '3650', '-extfile', ext.name, '-out', base + '.crt')
            os.unlink(base + '.csr')
    finally:
        os.unlink(ext.name)


def ovpn_ensure_pki(priv_fn, run_fn):
    if not os.path.exists(priv_fn('ovpn', 'ca.crt')):
        ovpn_issue('aipbx-vpn-ca-' + secrets.token_hex(4), priv_fn, run_fn, ca=True)
        ca_name = [f for f in os.listdir(priv_fn('ovpn')) if f.startswith('aipbx-vpn-ca-') and f.endswith('.crt')][0][:-4]
        os.replace(priv_fn('ovpn', ca_name + '.crt'), priv_fn('ovpn', 'ca.crt'))
        os.replace(priv_fn('ovpn', ca_name + '.key'), priv_fn('ovpn', 'ca.key'))
    if not os.path.exists(priv_fn('ovpn', 'server.crt')):
        ovpn_issue('server', priv_fn, run_fn, server=True)
    if not os.path.exists(priv_fn('ovpn', 'tls-crypt.key')):
        run_fn(['openvpn', '--genkey', 'secret', priv_fn('ovpn', 'tls-crypt.key')])
        os.chmod(priv_fn('ovpn', 'tls-crypt.key'), 0o600)
