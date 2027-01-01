# Cisco Multiplatform phones (MPP / 3PCC)

Cisco sells the same desk phones with two firmwares:

| Firmware | For | AiPBX page |
|----------|-----|------------|
| **Enterprise** (CallManager, `SEP<MAC>.cnf.xml`) | Cisco's own call control | [Cisco 7841 / 7900 / 8800](cisco-callmanager.md) |
| **Multiplatform** (MPP, also called **3PCC**, third-party call control) | SIP platforms like AiPBX, and many hosted PBX offers | this page |

A Multiplatform phone says so on the box and on its label (`CP-8841-3PCC-K9`), in **Settings → Status →
Product information**, and in its web page (title *Cisco IP Phone … Multiplatform*). These phones need no
Asterisk patch and no firmware from Cisco to work with AiPBX: they register as standard SIP phones.

Supported models: **6821, 6841, 6851, 6861, 6871**, **7811, 7821, 7841, 7861**, **8811, 8841, 8845, 8851,
8861, 8865**, and the conference phones **7832** and **8832**. Pick the *Cisco … MPP* entry on
**Provisioning → Phones**: the entries without *MPP* are the CallManager firmware, a different file.
In a CSV import the part number works too (`CP-8841-3PCC-K9`); a bare `8841` still means the CallManager entry.

## Pointing the phone at AiPBX

| Way | What to set |
|-----|-------------|
| **By hand** | The phone's web page (`http://<phone IP>/admin/advanced`) → **Voice → Provisioning → Profile Rule** = the URL copied on the Phones page. It ends in `mpp$MA.xml`: the phone puts its own MAC address in place of `$MA`. Then **Submit All**. |
| **Zero touch, URL** | DHCP **option 160** (or 159) = `https://<portal>/provision/`, with *Allowed networks* in **Provisioning → Regions** set to the phone network. |
| **Zero touch, address** | DHCP **option 66** (or 150) = the PBX address, with **Export to the TFTP folder** on: the phone tries TFTP first, then HTTP and HTTPS. |

**Zero touch, step by step.** A phone fresh from the box (or after a factory reset) does not know its file
name yet: it asks for Cisco's default profile, `<model>-3PCC.xml` (`8841-3PCC.xml`), then
`Cisco/CP-<model>-3PCC/<MAC>.cfg`. Over HTTP(S) AiPBX recognises a Multiplatform phone by what it says it
is (`Cisco-CP-8841-3PCC/11.3.7 (00562b…)`) and answers the first with a tiny file that only says *your file
is `mpp$MA.xml`*, and the second with the phone's own file; over TFTP the same tiny files, one per model,
are in the TFTP folder. They hold no password and no settings: anyone may read them. The phone fetches its own file at once; a MAC AiPBX does not
know yet appears under **Waiting phones** (vendor *Cisco MPP*): pick the model and the extension, press ✓,
and the phone has its configuration at its next request (within a minute). The *Enter activation code*
screen a new phone shows goes away once it is provisioned.

When **Every phone must use its own URL** is on (*Provisioning settings*), zero touch is off for every
vendor, this one included: set the Profile Rule by hand.

## What AiPBX writes

The file is Cisco's XML flat profile (`<flat-profile>`), element names as in Cisco's *Cisco IP Desk Phone
with Multiplatform Firmware — Administration Guide*. A setting the file does not name keeps the phone's value.

| Setting | Value |
|---------|-------|
| Extension 1 | the user's extension: `User_ID_1_`, `Auth_ID_1_` (with *Use Auth ID*), `Password_1_`, `Display_Name_1_`, `Proxy_1_` = SIP server:port, outbound proxy when set |
| More extensions | a **Line** key whose number is a device-only extension registers that extension on the next free line (2, 3, …), up to the model's limit |
| Transport | `SIP_Transport_n_` UDP, TCP or TLS; SRTP *optional* or *required* as `Secure_Call_Option_n_` |
| Codecs | the region's codecs in order as *Preferred / Second / Third* (Opus, G.722, G.711a/u, G.729a); the others are turned off. G.711 is always available on these phones |
| Registration | every 600 s, NAT keep-alive on (Asterisk takes care of NAT), no calls without registration |
| Re-provisioning | `Resync_From_SIP` on and `Auth_Resync-Reboot_n_` **off**, so **↻** and **Reboot** on the Phones page work (see *Security* below); the phone also checks its file every hour |
| Time | `Time_Zone` and the **daylight saving rule computed from the region's time zone** (Europe/Rome: `start=3/-1/7/2;end=10/-1/7/3;save=1`), so the clock changes by itself; 24-hour clock and day/month outside the United States and Canada |
| Tones | Italy, San Marino and the Vatican: the Italian call progress tones (425 Hz); the rest of continental Europe: the ETSI 425 Hz tones; elsewhere the phone keeps its own |
| Dial plan | `([x*#].)`: the phone sends what was dialled after 3 s (or at once with the call key) and Asterisk decides; Cisco's default plan is American |
| Voicemail | `*97`, pickup `*21` |
| Web admin password | the password AiPBX generated for the phone (Phones page → 🔑) |
| Language | see below |

**Keys** (Phones page → Phone keys):

| Key type | Written as |
|----------|------------|
| Line | `Extension_n_` = the line it shows |
| BLF | `fnc=blf+sd+cp;sub=<ext>@$PROXY;ext=<ext>@$PROXY;nme=<label>` — lamp, call when idle, pick up when ringing |
| Speed dial | `fnc=sd;ext=<number>@$PROXY;nme=<label>` |
| Call park | a speed dial to the slot: during a call it transfers the call into the slot, idle it picks the parked call up |
| Do not disturb | `fnc=dnd` |

With BLF keys the file also sets the attendant console for Asterisk (`Server_Type` = Asterisk,
`BXfer_On_Speed_Dial_Enable`). **Key expansion modules**: the 6851 takes one, the 8851 two and the
8861/8865 three, 28 keys each (14 keys × 2 pages, `Unit_<m>_Key_<k>_`); `Number_of_Units` is the last
module with keys.

Anything else Cisco documents can be added per model on the Phones page as **extra settings**
(`Back_Light_Timer = Always On`); an extra setting replaces what AiPBX writes under the same name.

## Display language (Italian and the others)

The phones show **English** out of the box. Any other language needs Cisco's **dictionary** for it, and
Chinese also a **font**. They are Cisco's files, so AiPBX cannot ship them; a phone without its dictionary
silently stays in English, which is the usual reason a Multiplatform phone "refuses" Italian. AiPBX
therefore writes a language only when its file is really there, and writes the settings that have to
agree from one place:

```xml
<Dictionary_Server_Script>serv=https://<portal>/provision/;d0=English;x0=en-US_88xx-11.3.7.0003.xml;d1=Italian;x1=it-IT_88xx-11.3.7.0003.xml;</Dictionary_Server_Script>
<Language_Selection>Italian</Language_Selection>
<Locale>it-IT</Locale>
<Default_Character_Encoding>ISO-8859-1</Default_Character_Encoding>
```

Three details are the usual traps, and AiPBX takes care of them: `Language_Selection` must be the very name
given as `d1`; English must be entry `d0` of the script (with Italian alone in the script the phone may fail
to load the set and fall back to English); and the dictionary must be the one of the phone's series and
release. The encoding gives the accented letters (è, à, ù) of Italian and the other western languages.

1. Download from Cisco (software.cisco.com, the phone series → *Multiplatform firmware* → the release your
   phones run) the **locale package** for that release.
2. Upload the package on **PBX → Phones → Cisco phone languages**: the zip as it comes from Cisco,
   or the `.xml` and `.ttf` files in it. AiPBX keeps only the files named like Cisco's language files,
   checks that each is a well-formed dictionary or a font, and puts them into the **Locales** folder
   inside the TFTP/FTP folder (default `/var/lib/aipbx/tftp/Locales`); the rest of the archive is
   skipped. The same window lists the files and deletes them. Or copy them by hand, without renaming them:
   ```sh
   sudo install -d -o www-data -g www-data /var/lib/aipbx/tftp/Locales
   sudo cp en-US_88xx-*.xml it-IT_88xx-*.xml en-US_78xx_68xx-*.xml it-IT_78xx_68xx-*.xml /var/lib/aipbx/tftp/Locales/
   sudo chown www-data:www-data /var/lib/aipbx/tftp/Locales/*
   ```
3. Set the language in **Provisioning settings** (or on the phone's region) and press **↻** on the phones.

For each phone AiPBX takes the dictionary of its series (`88xx` for the 8800, `78xx_68xx` for the 7800 and
6800) and of the release it runs (from the version it reports when it fetches its file); with no exact match,
the newest older one. The phones download the dictionary from AiPBX over HTTPS like their configuration
(only from the *allowed networks*). Check what each phone gets:

```sh
sudo -u www-data php /opt/aipbx/web/bin/aipbx_cisco_mpp_locales.php
```

It lists the files found and, per phone, the language and file it gets or why it stays in English; the
phone's own file also says why in a comment at the top (**Show file** on the Phones page).

Languages Cisco offers and AiPBX maps: Italian, German, French, Spanish, Portuguese, Dutch, Russian,
Turkish, Polish, Czech, Danish, Finnish, Greek, Croatian, Hungarian, Norwegian, Swedish, Bulgarian,
Ukrainian, Chinese (simplified, with its `.ttf`). Azerbaijani, Romanian and Serbian are not offered by Cisco:
those phones stay in English.

## Firmware

AiPBX does not upgrade Multiplatform phones by itself. To move a fleet to another release, put
Cisco's firmware files for the model (`sip88xx.12-0-7MPP0001-66.loads` and the files it lists) in the
TFTP folder, then add to that model on the Phones page the extra setting

```
Upgrade_Rule = tftp://<PBX address>/sip88xx.12-0-7MPP0001-66.loads
```

(or an `http://` URL to a web server that has the files). The phones upgrade at their next resync (↻) and
restart; the release they report afterwards picks the matching dictionary by itself. Use the release's
locale package together with its firmware. Do not mix series: 6800 and 7800 use `sip68xx`/`sip78xx`
files, the 8800 `sip88xx` (`sip8845_65` for the 8845/8865).

## Wallpaper and ringtones

**Wallpaper.** *Phones → Cisco 8800 wallpaper* takes one JPEG or PNG for the colour Multiplatform phones
(8841, 8845, 8851, 8861, 8865). AiPBX does not serve the upload: it decodes it, crops it to fill the
800×480 screen and writes a new JPEG under Cisco's 625 KB limit into `/var/lib/aipbx/tftp/Wallpapers/`,
named after its content (`wallpaper-<hash>.jpg`). The phones' files then say

```
Phone_Background = Download Picture
Picture_Download_URL = https://<portal>/provision/wallpaper-<hash>.jpg
```

and the phones show it after their next resync (↻). A new picture replaces the old one (the name changes,
so the phones download it again); *Remove* puts `Phone_Background = Default` back. The picture is served
from `/provision/` without a token, only to the allowed networks and only under that name, like the
language files; it holds nothing secret. The 6800 and 7800 series and the 8811 have no colour screen and
their files are not touched. Uploading needs the Phones page's *edit* permission, removing *delete*.

**Ringtones.** The Multiplatform firmware plays its built-in rings only: Cisco's phones do not load a
ringtone from a server (their ring scripts only point inside the phone). The ring of each line is
*Default Ring (n)* under *User → Audio* on the phone's web page; to set it for a whole model, use Model
settings with the name the phone itself writes for it in its exported configuration (*Voice → Provisioning*,
the label with underscores). Users can still pick another ring on the phone.

## Security

- The per-phone file holds the SIP password: it is served only to the **allowed networks**, like every
  vendor's file. The bootstrap file and the language files hold no secrets.
- Only names of Cisco's language files (`xx-YY_<series>-<version>.xml|.ttf`) are served from the Locales
  folder; no other name, no sub-folder, no symbolic link and nothing outside the folder. Nothing in that
  folder is ever executed.
- `Auth_Resync-Reboot_n_` is off because Asterisk cannot answer the phone's challenge of a NOTIFY: anyone on
  the phone network could then make a phone fetch its file again (from AiPBX, the address in its Profile
  Rule) or restart it. Keep the phones on their own VLAN, as for every vendor. To keep the challenge, add
  `Auth_Resync-Reboot_1_ = Yes` as an extra setting: the phones then pick up changes at their hourly check.
- HTTPS: Multiplatform phones check the server certificate against the authorities built into their
  firmware, which are mostly Cisco's own; Let's Encrypt (ISRG Root X1) is not documented among them. If a
  phone refuses the portal's certificate (its syslog shows a TLS error), give it the authority with the
  extra setting `Custom_CA_Rule = http://<portal>/<file>.pem` (one URL to a PEM file; the phone's status page
  shows *Custom CA Provisioning Status*), make sure the web server sends the full chain, or provision that
  network over HTTP with **Allow legacy HTTP provisioning** on and the network kept to the phone VLAN.
- The phone's name in the request (`User-Agent`) only decides which bootstrap to answer: it gives no
  access. A phone's own file is still given only to the allowed networks.

## Troubleshooting

| Symptom | Check |
|---------|-------|
| Stays on *Enter activation code* | DHCP option 66/160 is not reaching it, or its network is not in *Allowed networks*: **Troubleshooting → Phone logs** shows every request and its result (*first contact: address sent* is the bootstrap). |
| Appears under *Waiting phones* with another vendor | It is a CallManager phone, not Multiplatform: see [Cisco 7841 / 7900 / 8800](cisco-callmanager.md). |
| Registers but stays in English | `aipbx_cisco_mpp_locales.php`: the dictionary for its series and release is missing; copy it in and press ↻. |
| ↻ does nothing | `Auth_Resync-Reboot_1_ = Yes` set as an extra setting, or a firewall between AiPBX and the phone for SIP; it still checks within the hour. |
| Wrong hour for a week in spring or autumn | The region's time zone (Provisioning → Regions): the daylight saving rule comes from it. |

Tested against: AiPBX's own tests (profile structure, language choice, file serving, bootstrap); element
names from Cisco's administration guide for the 6800/7800/8800 Multiplatform phones. Not yet on physical
hardware: reports from real phones are welcome.
