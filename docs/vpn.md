# VPN server and VPN client

**Network → VPN Server** and **VPN Client**. Both pages are admin-only and everything is off by default.
You can choose **WireGuard** or **OpenVPN** on each page.

## VPN Server: devices reach this PBX

Use it for phones, softphones and laptops outside your network.

1. Choose the type. WireGuard is the simpler and faster one; use OpenVPN when a device needs it or when only TCP gets through a firewall.
2. Enter the public address of this server (IP or host name), the port and a private VPN network that is not used anywhere else. The port is opened in the firewall for you.
3. Add a device, then download its profile (or scan the QR code with the WireGuard app) and load it on the device. A profile holds the device's private key, and every download is in the audit log.
4. Register the phone to the server's VPN address, shown under **Devices** (the first address of the VPN network, `10.99.0.1` by default).
5. Press **Apply** so that calls use the VPN network.

Deleting a device shuts it out at once; the other devices stay connected.

**What a device can reach:** this PBX only: the portal, SIP, call audio, fax (T.38) and TURN. The server does not route between networks, so a device cannot reach other devices or the networks behind the server, and SSH, FTP and TFTP are not open to it.

### Pre-shared keys and control-channel encryption

- **WireGuard (`PSK`):** Every WireGuard server peer and client profile receives a 256-bit symmetric `PresharedKey` (`wg genpsk`) for post-quantum resistance on handshake transcripts. Both **VPN Server** and **VPN Client** inspect live kernel state (`wg show <iface> preshared-keys`) to show `PSK` status badges, and peers support live **Rotate PSK** (`sudo aipbx-vpn peer-rotate-psk <iface> <pubkey>`) without dropping the tunnel.
- **OpenVPN (`tls-crypt`):** Server and client profiles wrap the TLS control channel with symmetric `tls-crypt` / `tls-crypt-v2` keys, indicated by `tls_crypt` badges on the VPN pages. See [Post-Quantum Cryptography & Configurable TLS](post-quantum-cryptography.md#5-wireguard-psk--openvpn-tls-crypt).

Changing the type, the port or the public address means loading the profiles again. Devices of the other type are kept and work again when you go back. To change the VPN network, remove the devices first.

### Yealink phones

With the OpenVPN server, each device has a **Yealink** button next to **Download**. It gives the
package Yealink phones load: a `.tar` with `vpn.cnf` and a `keys/` folder (the device's certificate and key,
the server's CA and the `tls-crypt` key).

1. Add a device for the phone and press **Yealink**.
2. On the phone's web page: **Network → Advanced → VPN**, upload the `.tar`, turn **Active** on and confirm. The phone restarts.
3. Set the phone's provisioning server to the server's VPN address (**Settings → Auto Provision**), or
   register it to that address by hand.

The phone's OpenVPN must know `tls-crypt` (OpenVPN 2.4 or newer): firmware that only knows `tls-auth`
cannot connect. Newer options the phone does not know (`data-ciphers`) are skipped. Discovery by broadcast
does not cross the tunnel, so a phone behind the VPN does not appear under *Discovered on the network*.

## VPN Client: this PBX connects to another network

Use it for a SIP trunk or another PBX that is only reachable through a VPN, or to manage this server through a VPN.

1. Give the connection a name and upload the profile (`.conf` or `.ovpn`) or paste it. The type is found from the content.
2. List the **networks to reach through this connection**, for example the provider's SIP network. Left empty, they are taken from the profile: `AllowedIPs` with WireGuard, the `route` lines with OpenVPN.
3. If the profile asks for a login and does not hold it, enter the username and password.
4. Turn on **Manage this server through this connection** only if you want SSH and the portal open to the other side. Without it, only SIP and call audio are open there.
5. Press **Apply** so that calls use these networks.

Several connections can run together. **Show log** tells why one does not connect, for example a wrong password.

### Moving an existing tunnel to this page

An OpenVPN you started by hand (`openvpn-client@NAME`) keeps running and is not touched. To move it, stop it first (otherwise both use the same address) and upload the same file:

```bash
sudo systemctl disable --now openvpn-client@NAME
```

Do this from a console, or from a connection that does not use the tunnel, and turn on **Manage this server through this connection** if you reach the server through it. The interface is then called `aipbxc<number>` instead of `tun0`, so check any firewall rule of your own that names `tun0`.

## Tailscale: this PBX in your tailnet

**Network → VPN → Tailscale** makes the PBX a device of your tailnet. Phones, softphones and administrators with Tailscale reach it from anywhere, and the PBX reaches services on other devices of the tailnet. Nothing has to be opened to the internet for it. AiPBX is only a client: the tailnet itself is run by Tailscale or by a control server of your own, such as Headscale.

1. Press **Install Tailscale**. This adds Tailscale's package repository to the server; nothing is installed until you do.
2. In the admin console of your tailnet, create an **auth key**. A one-time key is enough; do not make it *ephemeral*, or the device disappears when the PBX is offline.
3. Enter the key and a device name. With a control server of your own, enter its address too.
4. Press **Connect**, then **Apply** so that calls use the tailnet.
5. Register phones to the address shown on the page (`100.x.y.z`).

**What the tailnet can reach on the PBX:** the same as a device of the VPN server: portal, SIP, call audio, fax and TURN. SSH is open only with **Allow SSH to this server from the tailnet**. The firewall decides this, not Tailscale; use the access rules of your tailnet to limit which people and devices get there at all.

**What the PBX takes from the tailnet:** only its address. Its name servers, routes and firewall stay as they are: no MagicDNS names, subnet routes, exit nodes, Tailscale SSH (`--ssh=false` + `TS_SSH_DISABLE_FORWARDING=1`), built-in web client (`--webclient=false`), or tailnet auto-updates (`--auto-update=false`). Reach services by their `100.x.y.z` address.

**Tailnet access policy (do not keep Tailscale's default "allow all" ACL):** By default, a new Tailscale tailnet permits every device to reach every other device on all ports. On the PBX side, AiPBX's `aipbx-vpnt` firewalld zone already blocks SSH (unless explicitly enabled) and all internal services (MariaDB, AMI, Chat, PeerAPI/Taildrop), exposing only the portal and SIP/RTP/TURN ports. In production, replace Tailscale's default `allow-all` policy in the Tailscale Admin Console with explicit ACLs or Grants (for example, tag the PBX `tag:pbx` and allow only authorized staff/phones to reach ports `443`, `5060`, `5061`, and `22` if SSH is enabled).

**Services in the tailnet:**

- An AI server of your own works with its `100.x.y.z` address.
- Webhooks, connections, data sources and holiday calendars may not use private addresses. List the addresses they need under **Tailnet addresses webhooks and connections may use**, one by one. The PBX's own address and Tailscale's `100.100.100.100` cannot be listed. Signing out clears the list.

**Direct or relayed:** the device list shows how traffic to each device travels. *Relayed* takes a detour through a relay server and can delay call audio. Allow UDP port 41641 to the PBX in your router or cloud firewall to make a direct path more likely.

**Sign-in expiry:** tailnets let a sign-in expire, usually after 180 days, and the PBX is then cut off. Disable key expiry for this device in the admin console, or give the server a tag. The page warns 30 days ahead; **Sign in again** with a new key keeps the address.

**Refused:**

| Refused | Why |
|---|---|
| A server that already has a Tailscale | Changing it could cut off whoever manages the server through it. Remove it, with `/var/lib/tailscale`, to use this page |
| A server with `100.64.0.0/10` on a card or in another tunnel, or an active trunk with an address in it | Tailscale uses this range for itself, and packets from it that arrive on another card are dropped |

**High availability:** both servers share one identity, so the tailnet address moves with a failover. Install the package on the standby beforehand (`sudo aipbx-vpn ts-install`); the HA audit warns when it is missing. After a failover the first seconds may be relayed.

## What is refused, and why

| Refused | Why |
|---|---|
| `PostUp`, `PreDown`, `up`, `down`, `plugin`, `script-security` and other settings not on the list | These files can run commands on the server as root |
| `ca`, `cert`, `key` naming a file | Certificates must be inside the profile (`<ca>...</ca>`) |
| A key protected by a password | A service cannot type a password in |
| The default route, or a network wider than /8 | All calls, trunks and access to the server would move into the tunnel and could be lost |
| A network this server already has a route to | That network would be cut off |

Left out without an error (the card lists them): DNS settings, `redirect-gateway`, routes the far side sends, `route ... net_gateway`. IPv6 addresses in a profile are not used. A profile with `0.0.0.0/0` is accepted as long as you list the real networks.

## Good to know

- Keys and the settings of these pages are in `/var/lib/aipbx-vpn`, readable by root only, and go into the daily backup. Treat backups as secret. Restoring a backup uploaded from a file leaves them out, so such a file cannot let anyone in over the VPN.
- Each server or connection is a service of its own: `systemctl status aipbx-vpn@server`, `aipbx-vpn@t<number>`. They start at boot. An update does not restart them unless their configuration changed.
- Tailscale runs as `aipbx-vpn@ts` with the interface `aipbxts0`; the package's own `tailscaled.service` stays masked. It sends no logs to Tailscale (`--no-logs-no-support`), so Tailscale's support cannot look into them, and it is updated with the system's packages, not by the tailnet. Its identity is in `/var/lib/aipbx-vpn/ts` and is covered by the same backup rules. Do not run a restored copy next to the original: two servers with one identity disturb each other.
- In an Incus or LXD container, OpenVPN and Tailscale need `/dev/net/tun` and WireGuard needs the kernel module on the host.
