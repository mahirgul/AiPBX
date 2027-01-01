# Desk phones (provisioning)

**Provisioning → Phones** sets up SIP desk phones without typing anything on them: the phone fetches its
configuration over HTTPS from AiPBX and registers with the right extension, keys and settings.
Supported: **Yealink**, **Grandstream**, **Fanvil**, **Snom** (including the D865), **Gigaset**, **Cisco SPA**, **Cisco Multiplatform (MPP / 3PCC)**, **Poly** and **NEC** DT700/DT800/DT900 (`255` models listed on the page).
Cisco's 6800/7800/8800 phones with **Multiplatform** firmware work out of the box: see [Cisco Multiplatform (MPP / 3PCC)](cisco-mpp.md).
Cisco's enterprise **7900/8800 series** (CallManager firmware) are supported too, but they need firmware, an
Asterisk patch and a folder of shared files that AiPBX cannot ship: see [Cisco 7900 / 8800 series](cisco-callmanager.md).
A 7900 that is still running SCCP firmware is switched to Cisco's SIP load as part of provisioning — name the
load for each model on the settings tab, and restart the phone once so it reads its file.

The page is admin-only, like *Users* and *Firewall*: the provisioning URLs it shows hand out the
SIP password of the extension.

## Adding phones

| Way | How |
|-----|-----|
| One phone | **+** → MAC address (any format: `00:15:65:AA:BB:CC`, `001565aabbcc`), model, extension |
| Many phones | **CSV import**: one phone per line, `mac,model,extension` (`;` or tab also work, a header line is skipped). Multi-account devices and DECT base stations also take multiple extensions (`1001+1002+1003`, numeric ranges like `1001-1025`, or extra columns). Model is the name on the page (`Yealink T46U`), its short name (`T46U`) or its key (`yealink-t46u`). A known MAC is updated. |
| Waiting phones | A phone that asked by MAC address but is not known yet (see *Zero touch* below) is listed under **Waiting phones** with its MAC, vendor, IP and User-Agent; pick a model and an extension and press ✓. |
| Found on the network | The discovery engine (*Phones found on the network*, below) records phones it sees on the network without asking anybody; press ✓, ignore them, or let an extension pool provision them. |

Each phone gets:

- a **provisioning URL** with a random token: `https://<portal>/provision/<token>/` (*Copy URL*);
- its own **web admin password** (generated, kept encrypted; the lock button shows it). It is
  written to the phone, so the factory password stops working after the first provisioning.

**New URL** replaces the token; the old URL stops working at once (use it when a URL leaked).

## Phones found on the network (discovery)

A phone does not have to be typed in. The **discovery engine** (`engine/`, a Python module the install puts on a
5-minute cron entry) looks at the network and records what it found under *Discovered on the network* at the
top of the page; from there a phone is one click, or none at all.

| Source | Sends packets? | What it sees |
|--------|----------------|--------------|
| AiPBX's DHCP lease file | no | phones that took an address from AiPBX's own DHCP server |
| the ARP table | no | anything on the local segment that talked recently |
| dnsmasq's DHCP log | no | phones that asked for DHCP, even after the lease file was rotated or dnsmasq restarted |
| a bounded ARP sweep | **yes** | the same as the ARP table, but for every address, so an idle phone answers too |

Only a MAC whose prefix is a desk-phone vendor (`PhoneModels::OUI`) counts: laptops, printers, access points and
the PBX itself are filtered out, and anything unrecognised is not even recorded. The sweep is off by default
(it is the only source that puts traffic on the wire) and bounded to 1024 addresses per network, two networks
and about 30 seconds per run; the rest of a network is left for the next run.

**What happens to a discovered phone:**

| State | How it gets there |
|-------|-------------------|
| **New** | the engine saw it. On the page: ✓ *Provision this phone* (pick the model and an extension), or ✗ *Ignore*. |
| **Ignored** | an administrator said no. It stays on the page, and the automatic step never touches it again. |
| **Provisioned** | a phone exists for that MAC. It is shown as a phone that is on the network. |
| **Was a phone, now deleted** | the phone was deleted. Nothing re-creates it on its own; ✓ provisions it again if you mean it. |

**Automatic provisioning** happens only when you ask for it, in *Provisioning → Phones → Discovery*:

- **Extension pool** (e.g. `5000-5099`): a discovered phone takes the next extension in the pool that is an
  active SIP user without a phone yet. Empty: every phone is only recorded, and you press ✓ yourself.
- **Model per vendor** (e.g. `yealink=yealink-t46u`): the MAC tells us who made the phone, never which model it
  is, so a vendor without a line here is never provisioned automatically.

A MAC that is already a phone is **never** provisioned again — not by the automatic step, and not by ✓, which
refuses and says so. Only a phone seen in the last 24 hours is taken automatically, at most 25 per run, and the
whole path goes through the same code as the +, the CSV import and the waiting list, so tokens, admin passwords,
vendor templates and the TFTP export all keep working the same way.

On a shell: `php web/bin/aipbx_phone_discovery.php status` shows what the engine saw and what the settings would
do about it (read-only), and `python3 -m aipbx_engine check` (as `www-data`) verifies the engine could run.

## Pointing a phone at AiPBX

**Per-phone URL (works everywhere).** Enter the copied URL as the provisioning / auto-provision
server in the phone's web interface:

| Vendor | Where |
|--------|-------|
| Yealink | *Settings → Auto Provision → Server URL* |
| Grandstream | *Maintenance → Upgrade and Provisioning → Config Server Path* (HTTPS) |
| Fanvil | *Maintenance → Auto Provision → Server Address* (HTTPS) |
| Snom | *Setup → Advanced → Update → Setting URL*: the copied URL |
| Cisco SPA | *Admin login → Advanced → Voice → Provisioning → Profile Rule*: the copied URL |
| Cisco MPP (3PCC) | *Advanced → Voice → Provisioning → Profile Rule*: the copied URL (it ends in `mpp$MA.xml`), or zero touch: [Cisco Multiplatform](cisco-mpp.md) |
| Poly | *Settings → Provisioning Server*: server type HTTPS, the copied URL as server address |
| NEC | The phone's file (configuration) server setting, or DHCP option 66: the copied URL |
| Cisco 79xx/88xx (CallManager) | Not a URL: these phones ask their server for `SEP<MAC>.cnf.xml` by name, so they are pointed at the PBX by DHCP **option 150** and read the file from the TFTP folder. See [Cisco 7900 / 8800 series](cisco-callmanager.md). |

Files use HTTPS by default and are served only to **Allowed networks** in *Provisioning → Regions*.
List the phone VLANs there before provisioning, including when using a per-phone token. **Copy URL**
uses the phone region's provisioning address. The phone must be able to reach the address and trust
its TLS certificate. AiPBX’s Apache access log redacts provisioning request URLs. When
using a reverse proxy, use the generated logging rules or redact those paths independently.

The phone then asks for its own file under that URL; AiPBX checks that the MAC in the file name
is the phone's:

| Vendor | Per-phone file(s) | Shared file (not served) |
|--------|-------------------|--------------------------|
| Yealink | `<mac>.cfg` | `y0000000000xx.cfg` |
| Grandstream | `cfg<mac>.xml` (or `cfg<mac>`) | `cfg.xml` |
| Fanvil | `<mac>.cfg` (W-series Wi-Fi handsets also accept `<mac>.xml`) | `f0<model>.cfg` / `F0V<model>.cfg` |
| Snom | `snom<model>-<MAC>.htm` (plug and play) or `snom-<mac>.xml` (setting URL) | `snom<model>.htm` |
| Cisco SPA | `spa<mac>.xml` | `spa<model>.cfg` (e.g. `spa514G.cfg`), a bootstrap without secrets (also in the TFTP folder) |
| Cisco MPP (3PCC) | `mpp<mac>.xml` (also asked as `Cisco/CP-<model>-3PCC/<mac>.cfg`) | `<model>-3PCC.xml`, a bootstrap without secrets (also in the TFTP folder); language files from the Locales folder |
| Poly | `<mac>.cfg` (master file, names the next one) and `phone<mac>.cfg` (settings) | `000000000000.cfg` |
| Cisco 79xx/88xx | `SEP<MAC>.cnf.xml` | `SIPDefault.cnf.xml`, `Softkeys.xml`, `DialTemplate.xml` |
| NEC | `dt-<mac>.cfg` (master), `dt-<mac>-phone.cfg`, `dt-<mac>-local.cfg` | `dt-000000000000.cfg`, `dt-sip.cfg` |

A Cisco SPA fresh from the box asks for `spa<model>.cfg` (its factory Profile Rule is
`/spa$PSN.cfg`) and gets a bootstrap that points its Profile Rule at `spa$MA.xml`, its own file.
SPA firmware trusts no public certificate authority, so it fetches over HTTP: turn on **Allow legacy HTTP provisioning**
and give it the full URL in DHCP **option 160** (or 66), e.g. `http://pbx.example.com/provision/spa514G.cfg`
(the model name in the URL does not matter, every SPA gets the same answer). With option 66 = the PBX
address and *Export to the TFTP folder* on, the same bootstrap is in the TFTP folder for each model.

**Zero touch (DHCP option 66).** Fill **Allowed networks** in *Provisioning → Regions* with your
phone networks (e.g. `192.168.10.0/24`) and hand out `https://<portal>/provision/` (or the
*provisioning address*, below) as option 66.
Phones inside these networks then ask for their MAC-based file directly; a known MAC gets its
configuration, an unknown one appears under *Waiting phones*.
A MAC-based file is answered to anyone inside the allowed networks who knows the MAC, and it
holds the phone's SIP password. MAC addresses are not secret (they are printed on the phone and
show up in ARP and DHCP tables), so keep **Allowed networks** to the phone network or voice VLAN
only, never the office or guest network. Where that is not possible, give the phones their
per-phone URL instead of option 66.
AiPBX can also be that DHCP server for a phone network or VLAN, or serve TFTP next to your own
DHCP server: see [Network services](network-services.md).

## Server addresses (networks without DNS)

Phone networks often have no DNS or no internet access, so a phone cannot resolve the PBX's name.
*Provisioning → Regions* (the general addresses above the regions) takes IP addresses instead (empty: the domain):

| Field | Written to / used for |
|-------|-----------------------|
| **SIP server (registration)** | the registrar in every vendor's file |
| **Outbound proxy** | the outbound proxy of the line (Yealink, Grandstream, Fanvil, Snom, Poly, Cisco SPA, NEC), same port as the SIP server; empty: none |
| **Provisioning address** | where phones fetch their files, e.g. `https://pbx.example.com`. Used for per-phone URLs and DHCP option 66/160. Addresses without a scheme use HTTPS by default. |
| **NTP server** | a name or an IP address (NEC: IP address only); this server's IP with [NTP server](network-services.md#ntp-server-time) on under Network services |
| **Syslog server** | where phones send their log (UDP 514), an IPv4 address (NEC); this server's IP with *Syslog* on under Network services: read on [Troubleshooting → Phone logs](network-services.md#syslog-phone-logs) |

Re-provision the phones after changing these addresses. For a handset that requires HTTP,
enable **Allow legacy HTTP provisioning** explicitly, enter an address beginning with `http://`,
and limit the allowlist to an isolated phone network.
HTTP exposes SIP credentials to devices that can observe the traffic. Use phone VLANs for
the allowlist and rotate old per-phone tokens if they were stored in access logs.

**TFTP / FTP.** For phones that read their file from TFTP or FTP (NEC), tick *Also write the
phones' files into the TFTP/FTP folder*: every assigned phone's file (`dt-<mac>.cfg`, `<mac>.cfg`,
…) is written into the folder of [Network services](network-services.md) and kept current — right
after a change on this page and every 5 minutes (`bin/provision_tftp.php`, so a SIP password
changed elsewhere follows). Files of removed phones are deleted, and all of them when the option
is switched off. The files contain the SIP password; TFTP and FTP answer only the allowed networks.

## Provisioning settings

**Provisioning settings** on *Provisioning → Phones* holds what every phone gets unless its region
sets its own (see [Regions](#regions)): SIP transport, SRTP, codecs and their order, time zone, phone
language, the request limit per IP, *Also write the phones' files into the TFTP/FTP folder* and the
Cisco firmware loads ([Cisco 7900 / 8800](cisco-callmanager.md)). The addresses phones are given and
the allowed networks are on *Provisioning → Regions* since 1.70.0.

## What is written to the phone

| Setting | Value |
|---------|-------|
| SIP server | the *SIP server* of the phone's region or the general one (*Provisioning → Regions*), else the installation's domain (the same setting as the links in e-mails: `PORTAL_DOMAIN`, else the external domain on *PBX Settings*), never the address the phone used |
| Outbound proxy | the *Outbound proxy* of the region or the general one (empty: none) |
| Transport | UDP, TCP or TLS, from the region or *Provisioning settings*; the port is the region's *SIP port*, else the PBX's port for that protocol (*PBX Settings*, default 5060 / 5061). A region with SIP over TLS on port 443 gets TLS on 443 |
| Account | the extension number as user and authentication name, its SIP password, the user's name as display name |
| SRTP | off, optional or required |
| Codecs | the selected ones, in the order Opus, G.722, PCMA, PCMU, G.729. A phone without Opus uses the next one it has |
| Time | NTP server and the offset of the chosen time zone |
| Language | the phone's display language |
| Voicemail | `*97` on the message key |
| Keys | the user's key layout (below) |
| Admin password | the phone's own web admin password |

**Show the phone's file** (the file icon in a phone's row) opens exactly what the phone downloads, one
tab per file (Poly: the master file and the settings file), with a copy button. The SIP and admin
passwords are hidden; users who may edit phones can show them, which is written to the audit log.
A phone without an active user gets no file, so the button is shown only for assigned phones.

Changes reach a phone at its next configuration download. **Re-provision** (↻) sends it a SIP
NOTIFY through Asterisk so it reloads at once; **Reboot** (⏻) restarts it. Both need the phone to be
registered.

| Vendor | Re-provision (`pjsip_notify.conf`) | Reboot |
|--------|-----------------------------------|--------|
| Yealink | `yealink-check-cfg` | `yealink-reboot` |
| Grandstream | `grandstream-check-cfg` | — (restarts after re-provisioning anyway) |
| Fanvil | `fanvil-check-cfg` | `fanvil-reboot` |
| Snom | `snom-check-cfg` | `snom-reboot` |
| Cisco SPA | `sipura-check-cfg` (`resync`) | `linksys-cold-restart` |
| Cisco MPP (3PCC) | `sipura-check-cfg` (`resync`) | `linksys-cold-restart` (`reboot_now`) |
| Poly | `polycom-check-cfg` | — (restarts by itself when the new settings need it) |
| NEC | `nec-check-sync` (the phone restarts and reads its file) | — |

## Key layout

**Phone keys** (from the Phones page, or the ⊞ button on *Extensions*) draws the keys of the user's
phone model, plus one page per expansion module where the model takes one. Each key has a type,
a number and a label:

| Type | Number | On the phone |
|------|--------|--------------|
| BLF | extension to watch | lamp shows free / ringing / busy; pressing calls, a ringing key picks up with `*21` + extension |
| Speed dial | any number | calls it |
| Call park | parking slot | parks / retrieves |
| Do not disturb | — | toggles DND |
| Line | — or a device-only extension | the account's line key (usually key 1); with a device-only extension, one more account on that key |

## Multiple accounts and DECT base stations

DECT base stations, multi-cell DECT managers and multi-line SIP phones can register **multiple active SIP extensions** (both regular user extensions and device-only extensions) on a single MAC address:

- **In the Add / Edit Phone modal (*Provisioning → Phones*):** choose the primary extension (**Account 1**), then press **+** under **Additional SIP accounts** to add **Account 2..N** (each new row automatically pre-selects the next unassigned extension for fast sequential assignment).
- **Via CSV import:** pass a `+`-separated list (`00:15:65:11:22:33,yealink-w80b,1001+1002+1003`), a numeric extension range (`00:15:65:11:22:33,yealink-w80b,1001-1025`), or extra columns (`mac,model,1001,1002,1003`).

| Vendor / DECT family | Models & account capacity | What is written |
|----------------------|---------------------------|-----------------|
| **Yealink DECT** | W60B (`8`), W70B (`10`), W80B / W80DM (`100`), W90B / W90DM (`250`) | `account.1.*` .. `account.N.*` plus 1-to-1 handset line routing (`handset.N.name`, `incoming_lines`, `dial_out_lines`, `dial_out_default_line`) when 2+ accounts are assigned, without overwriting paired handset IPEIs |
| **Snom DECT** | M400 (`20`), M700 (`40`), M900 (`100`) | `<phone-settings>` identities `idx="1"` .. `idx="N"` (`user_name`, `user_pass`, `user_realname`, `user_host`, `user_outbound`, SRTP, codecs), leaving paired `<subscr_dect_ipui>` entries intact |
| **Gigaset PRO DECT** | N510 IP PRO (`6`), N670 IP PRO (`20`), N720 IP PRO (`30`), N870 IP PRO (`60`) | `<Account_1>` .. `<Account_N>` inside `<prov_file>` |
| **Grandstream DECT** | DP755 (`20`); DP750 & DP752 (`1`) | DP755 writes accounts 1–20 on their GDMS P-values (`P271`, `P401..P601`, `P1701..P1801`, `P50601..P51501`, `P30901..P31201`); DP750/DP752 keep a single shared account ringing all handsets |
| **Multi-line desk phones** | Yealink T-series (up to `16`), Snom D-series (up to `12`), Grandstream GRP/GXP/GXV (up to `16`), Fanvil V-series / XU / X-V2 / X30x / X7 / X210 / W-series (up to `20`), Gigaset Maxwell (up to `12`), Cisco MPP 6800/7800/8800 (up to `16`) | Accounts `1..N` in the vendor's configuration file |

**A second number via a DSS Line key.** On desk phones with programmable keys, a user's **Line** key may also name a [device-only extension](extensions.md#the-form)
(a shared line, the lobby number). The phone registers that extension in the next free account slot and binds the key to it; only device-only extensions can be put on a user-editable key layout, whereas administrators on *Provisioning → Phones* can assign any active SIP extension to accounts `2..N`.

| Vendor | Written | Accounts |
|--------|---------|----------|
| Yealink | `account.N.*`, the key's `line = N` | 2 (T31G), 4 (T33G), 12 or 16 on the larger models |
| Snom | identity `idx="N"`, the key's `context="N"` | 4 (D315, D715), 12 on the others |
| Grandstream | accounts 2 and up (P401…, P501…), and the account of the line key | 1 (GXP1610, GXP1615) to 16 (GRP2615, GRP2616, GRP2636, GRP2650, GRP2670, GXV) |
| Fanvil | `<line index="N">` (modern `<sysConf>`) or `<SIP_Line_List_Entry>` (legacy), and the key's account (`SIPN` / `@N/…`) | 2 (X1S, X301, X3S, H-series) to 20 (V65–V67, X6U, X7, X210) |
| Cisco MPP | `Line_Enable_N_`, `User_ID_N_`, `Password_N_` | 2 (6821, 7821) to 16 (7861), 10 on 88xx |
| Gigaset | `<Account_N>` | 4–12 on Maxwell, 6–60 on N-series DECT |

A key beyond what the model registers, or one whose extension is no longer device only, falls back
to the user's own line. Other vendors keep a single account. The Grandstream P-values are from the
vendor's configuration templates and not yet confirmed on a phone.

Empty keys are cleared on the phone, so a key removed on the page disappears from the phone too.
**Copy to other users** gives the same layout to several users at once ("the same 15 keys for the
sales team").

Limits in this first version:

- **Grandstream:** every key of the phone is written, from the vendor's configuration templates. On models
  with multi-purpose keys beside the screen (GRP2604, GRP2614, GRP2616, GRP2634, GRP2636, GXP1628, GXP1630,
  GXP2130, GXP2160) these come first and the line keys with their further pages follow; a Line key works only
  on the latter. An empty line key goes back to the factory setting. The GXP1620 and GXP1625 take only Line and
  Speed dial, the GXP1628 and GXP1630 have no Do not disturb key, and the Android phones (GXV, WP856) take BLF,
  Speed dial and Call park on 160 virtual keys. The page names the types a model takes. The GXP1760, GXP1780 and GXP1782 are not
  in the vendor's templates: only their first 7 keys are written, as before, on the older GXP models' P-values.
  Expansion modules have a page each (40 keys, up to 4) on the GRP2615, GRP2624, GRP2624 Pro, GRP2650, GRP2670,
  GXP2140 and GXP2170; leave the phone's *One Page Display Mode* off, as it halves the keys per module.
  Checked against the templates, not yet on real phones.
- **Grandstream hotel phones (GHP):** speed dial only. The programmable keys come first; the last 10 positions are the
  phone's speed dial list. The WP phones other than the WP856 and the GAC conference phones get no keys: the *Quick
  Access* list of the WP816, WP826 and WP836 holds shortcuts from the factory that would be lost.
- **Grandstream DECT bases (DP750, DP752, DP755):** the DP755 supports up to 20 provisioned SIP accounts; the DP750 and DP752 write one shared extension per base, which rings on all its handsets at once (assign further extensions to individual handsets on the base's own web page if needed).
- **Grandstream language and time:** a display language the model lacks becomes English. The DECT bases, the GAC2570 and
  the GHP61x/62x have no such setting. The GXV phones, WP820, WP856 and GAC2570 only take a time zone from their own list: another zone
  becomes one with the same time all year, and UTC, which has none, is not written.
- **Yealink T21P and T21P E2:** the T21P ends at firmware 72 and gets the setting names of that version; its display has no
  other languages than English, German, French, Turkish, Italian, Polish, Spanish and Portuguese (its web page only English, German,
  Turkish and Italian), and it has no Opus. The T21P E2 gets the names of firmware 80 and those of later versions. Both are
  past the vendor's end of life. Checked against the vendor's guides, not yet on real phones.
- **Fanvil:** modern V-series (`V61G`–`V67`), X30x (`X301`/`X303`), XU / XU-V2 (`X3U`–`X6U`), `X1S`, `X7`/`X7C`/`X7A`, `X210`/`X210i`, `H2U`/`H2U V2`, and W-series Wi-Fi handsets (`W610W`/`W611W`/`W620W`) use Fanvil's `<sysConf>` XML format (with quarter-hour time zones, recurring by-week DST rules, ordered audio codecs, multi-account SIP lines, TLS = `3`, SRTP, syslog, LDAP phonebook, always-on display, and paginated `<dssSide>` / `<internal>` DSS keys); classic pre-2019 `X3S`/`X3G`/`X4`/`X5S`/`X6` and `H3`/`H5` hotel phones use `<VOIP_CONFIG_FILE>` XML. Expansion modules (`EX20`/`EX30`/`EM60`) are not written yet. Checked against Fanvil's `<sysConf>` templates and vendor guides, not yet confirmed on every hardware revision.
- **Yealink daylight saving time:** the phone gets the change dates of the chosen time zone and changes its clock by
  itself. Where they follow no weekly rule (Egypt, Israel, Chile), it gets the next two dates: provision the phones again
  once a year. Checked against the vendor's guides, not yet on real phones.
- **Snom:** keys are one list (`fkey` 0…): the D7 module keys follow the phone's own keys. Park
  keys are `orbit` keys.
- **Cisco SPA:** line keys use *Extended Function* (`fnc=blf+sd+cp`, `sd`, `prk`, `dnd`), SPA500S
  keys `Unit_<n>_Key_<k>`. Three preferred codecs at most; Opus is not offered. Models: SPA303,
  SPA501G, SPA502G, SPA504G, SPA508G, SPA509G, SPA512G, SPA514G and SPA525G2.
  - *Dial plan:* the factory plan is American, and its `0` rule dials as soon as 0 is pressed, so an
    Italian number (0…) could never be dialled. AiPBX writes `([x*#].)`: the phone dials 3 seconds after
    the last digit, or at once with the Dial key, and Asterisk decides what the number is.
  - *Time and tones:* the same as on the Multiplatform phones: the region's time zone with its daylight
    saving rule (the phone changes the hour by itself), 24-hour clock and day/month outside North
    America, Italian tones for Italy and the ETSI 425 Hz tones for the rest of continental Europe.
  - *Display language:* like the Multiplatform phones, a SPA shows English until it gets Cisco's
    dictionaries; the language setting alone changes nothing. Cisco publishes them per firmware
    release: `spa50x_30x_<language>_v<release>.xml` (SPA303, SPA50x, SPA51x) and
    `spa525_<language>_v<release>.xml` (SPA525G2), e.g. `spa50x_30x_it_v762.xml` for firmware 7.6.2.
    Upload the language **and the English file of the same release** (`spa50x_30x_en_v762.xml`) on
    *Cisco phone languages* (the zip as Cisco publishes it will do: only these files are kept), or copy
    them into `/var/lib/aipbx/tftp/Locales/`, the folder of the Multiplatform files. AiPBX picks the release
    closest to the firmware the phone reports and writes `Dictionary_Server_Script` and
    `Language_Selection`; without the files the phone gets English and its file says why in a comment.
    The files are served from `/provision/` without a token, like the Multiplatform ones, and only names
    of this form are. The phone fetches them over plain HTTP, like its own file (it trusts no public
    certificate authority), so "Allow legacy HTTP provisioning" must be on.
  - *Provisioning:* the file keeps the phone asking for it every hour and on the PBX's NOTIFY (it turns
    off the phone's challenge of that NOTIFY, which Asterisk cannot answer); the
    Profile Rule stays the one that brought the phone (the copied URL, or the bootstrap above).
- **Poly:** keys use line key reassignment; BLF keys watch the number, speed dial and park keys
  are *automata* entries of the same list (they dial without a lamp). Expansion module keys follow
  the phone's own keys.
- **NEC:** the file follows NEC's data file template for DT700/DT800/DT900 group by group. The phone
  checks every value against its schema and rejects the **whole file** when one is out of range
  (syslog: *XmlConfig: configuration is invalid*, then it restarts), so AiPBX keeps to the schema:
  the NTP and syslog servers are written only as IP addresses (a name is left empty), the display
  name is the extension (no spaces allowed), all six codecs get a distinct rank, the time zone is
  whole hours with daylight saving off. The admin password is **not** written: the phone's menu
  takes digits only, so it keeps its own (`6633222` by default). Telnet stays on. Keys are not
  written (the phone keeps its own line key layout). The phone's firmware files are NEC's and are
  not part of AiPBX. Turkish is not among the phone's languages, English is used instead.
  The phone reads three files: `dt-<mac>.cfg` is its **master file** (as NEC's
  `dt-000000000000.cfg`) and only names the data file `dt-<mac>-phone.cfg`, which holds the
  settings; a data file under the master name is not applied (the phone logs *data config file
  name is unavailable*). Line ends are Unix (LF); the phones read them as well as NEC's CRLF. After
  the data file the phone reads `dt-<mac>-local.cfg`, its *local override* (settings changed on the
  phone's menu); AiPBX writes it too, in the phone's own format with the same values, so an old
  local file cannot override AiPBX's settings and the phone does not log a missing file.
  The local file starts with `<VERSION Version="n"/>`: the phone applies it only when `n` is higher
  than the version it applied last. AiPBX keeps `n` per phone and raises it by one whenever any of
  the three files changes (a setting, the SIP password, the server address …); an unchanged file
  keeps its number. Numbering starts at 3, above the version-2 files the first phones were set up
  with. When files are copied to another file server by hand, copy all three after every change.
  The file server (where the phone fetches `dt-<mac>.cfg`) cannot be set from the file: set it in
  the phone's menu (FTP, user `NECSDT700`) or by DHCP.

## Logging and protection

- Every request is logged (time, MAC, file, result, IP, User-Agent) on *Troubleshooting → Phone logs*;
  rows are kept 90 days. Passwords and tokens are never logged.
- **Rate limit:** requests per minute per IP address (default 60); more get HTTP 429.
- **Allowed networks:** list the phone VLANs. File downloads require an allowed source, including token URLs.
  When empty, only the per-phone URLs work (from anywhere, e.g. home workers), and MAC-based file
  names are refused.
- Apache's access log records request paths, which contain the token of a per-phone URL. Keep
  access to the server's logs as restricted as access to the portal.

## Adding a vendor

The templates live in `web/src/services/phones/`: a `PhoneTemplate` subclass per vendor (file
names, rendering, NOTIFY events), the models with their key counts in `PhoneModels`, and the
NOTIFY sections in `conf/asterisk/pjsip_notify.conf`. Values go through `PhoneTemplate::clean()`
(line-based files) or `PhoneTemplate::xml()` (XML), so a name or label cannot add settings.

## Regions

**Provisioning → Regions** gives groups of phones their own addresses and settings, for example one set inside your network
and another for phones outside it. Installations start with **Internal** (the default) and **External**. You can add
more, rename them and delete any but the default; a region that still has phones stays until they are moved.

You choose the region on each phone. A new phone starts in the default region, however it was added: the form, CSV
import, discovery or the automatic pool.

Each region can set the SIP server, SIP port, outbound proxy, address for phone files, transport, SRTP, codecs, NTP, syslog, time
zone and language. An empty field takes the general value, so a region changes nothing until you fill it. Write `none`
in the proxy or syslog field when these phones should use none.

Some limits:

- **A phone has to reach the server once.** It learns its first address from DHCP, plug and play or a URL you enter; the region's settings arrive with its file.
- **Outside phones need more than this.** The server's NAT settings, firewall and certificate have to be right too.
- **Allowed networks stay general.** To give a region its own SIP port, add a transport for it first (*PBX → Transports*).
- **TCP is written for Yealink, Grandstream, Fanvil, Snom, Cisco SPA and Poly.** NEC and Cisco CallManager phones stay on UDP when TCP is chosen, as their values for it are not confirmed.

### SIP over TLS on port 443

Some networks let TLS out only on 443. Tick **SIP over TLS on port 443** on the region of those phones: they get TLS and port 443, and nginx on 443 hands their connections to Asterisk's TLS transport instead of the portal or the TURN server. nginx cannot read inside TLS, so it tells a phone from a browser in one of two ways:

- **By the region's own name (best).** Give the region a SIP server name of its own, for example `sip1.example.com` for one region and `sip2.example.com` for another, with the portal on `sip.example.com`. Each name must point to this server in DNS. A connection that names it goes to Asterisk; everything else on 443 stays as it was, so browsers and the apps keep TURN on 443 from those networks too. The phones are known by that name, so save the region and press Apply. With Let's Encrypt, press **Renew now** on the Certificates page once the name points here: one certificate then carries all the names, for phones that check it ([Certificates](certificates.md)).
- **By address, when the region has no name of its own** (empty, an IP address or the portal's name): list the addresses or networks of those phones, separated by commas. A TLS connection from them that asks for no web protocol goes to Asterisk. Browsers ask for none when they use TURN either, so from these addresses TURN on 443 does not work.

Either way the phones' calls still need their audio (RTP over UDP) to get through, and Asterisk sees them as 127.0.0.1: fail2ban does not block them and address checks do not apply.

Checking it on the server:

- `/etc/nginx/aipbx-sip443/names.conf` and `addresses.conf` hold the lists the regions wrote. An update writes them again from the saved regions.
- `/var/log/nginx/stream.log`: a phone's connection shows `backend=unix:/run/aipbx-sip443.sock`. `backend=127.0.0.1:15349` means it went to the TURN server: the name or address is not in the lists. A registered phone keeps its connection open, so its line appears when the connection ends.
- `asterisk -rx "pjsip show contacts"`: the phone appears with a `127.0.0.1` contact and `transport=TLS`.

Tried on a live installation (v1.71.1): a Snom desk phone registers over 443 with a region name in another domain than the portal's. Calls with audio from a network that allows only 443 are not tried yet.

## Model settings

**Provisioning → Phones → Model settings** adds settings to the files of every phone of one model, one `name = value` per line; `#` starts a comment. A setting AiPBX also writes takes the value given here, whatever its case, and the file holds only that value. On Snom, `name.2` means idx 2 of a setting and `fkey.0` sets a function key. On Fanvil `<sysConf>` models, use dotted XML paths such as `phone.display.BacklightOffTime = 0` or `sip.line.1.RegisterTTL = 600`. They are kept in the database, so updates keep them. Available for NEC, Yealink, Grandstream, Fanvil, Poly, Snom, Cisco Multiplatform and Cisco SPA. On a Cisco SPA or Multiplatform phone the name is the label on its web page with underscores: `Back_Light_Timer = Always On`.

**Settings of one phone** (the phone's edit window) take the same lines for that phone only. The file gets, from first to last, AiPBX's own settings, *Display always on*, the model's settings, then the phone's; a later one replaces an earlier one of the same name, whatever its case (the earlier spelling is kept). Lines are checked like the model's, and a phone saved with a wrong line is not saved at all; a model that takes no extra settings takes none here either. The CSV import and the waiting list leave a phone's own settings as they are.

**Phonebook on the phone** (Provisioning settings) writes the [AiPBX LDAP phonebook](phonebook.md#ldap-phonebook-for-desk-phones) into the files of Cisco SPA, Cisco Multiplatform, Yealink and Fanvil phones, once the phonebook is served over LDAP (Phonebook page): the server is the host the phone fetches its files from (its region's address first), with the phonebook's user and password. The phone's Directory key then searches extensions and contacts by any part of the name; the directory's name and the number labels (work, mobile, other) are in the phone's language, and the first number an entry has is the one dialled. Yealink and Fanvil also show the name of a caller found in it. Port 389 must be open on the **Firewall** page for the phones' network. Like *Display always on*, these settings go under the model's and the phone's own, so either can change one (for example `ldap.max_hits = 20` or `phone.ldap.1.MaxHits = 20`).

**Display always on** (Provisioning settings) keeps the display lit on Cisco SPA and Multiplatform (`Back_Light_Timer = Always On`), Yealink (`phone_setting.backlight_time = 0`) and Fanvil (`phone.display.BacklightOffTime = 0`) phones; on other vendors use their own setting in Model settings.

Snom models also take Snom's own XML, single lines or a whole file, so you can paste from Snom's documentation. Attributes such as `perm` and a key's `label` reach the phone:

```xml
<language perm="RW">Deutsch</language>
<fkey idx="0" context="active" label="Boss" perm="">speed 100</fkey>
```

For example, to make NEC phones dial known numbers without waiting:

```
line.1.digitmap = [36789]xxx|1[3-9]xxx|0[2-58]xxxxxxxxx|x.T|[*]x.T|[#]x.T
```

Names and values go to the phone as they are, so a wrong one can stop a phone working: try a new setting on a model with one phone first where you can. Phones read them when they next fetch their configuration, usually at a restart. Delete the lines to go back to what AiPBX writes.
