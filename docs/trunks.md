# Trunks

A trunk is a SIP connection to another PBX (for example a NEC system) or to a carrier. Trunks are
managed on **Trunks**; the edit dialog is split into tabs.

| Tab | Settings |
|-----|----------|
| Basic | System name, title, IP/host, port, transport, codecs, outbound proxy, extra matched hosts |
| Authentication | IP-based or registration mode, username/password, registration timers |
| Caller ID | Outbound caller ID, From user/domain, send name, PAI / RPID headers |
| Media & Fax | DTMF mode, T.38 options, fax detection |
| Network & NAT | Qualify interval, direct media, RTP symmetric, rewrite contact, force rport, session timers, 100rel (PRACK) |
| Routing | Context, max concurrent channels, max calls per minute, monthly minutes / cost limit, inbound DID normalization, transit routing, outbound caller ID normalization, carrier dialled number format |
| Advanced | Extra PJSIP parameters, one per line |

## Identification

Calls from a trunk are recognised by source IP (the trunk address plus *matched hosts*). Two trunks
must not share an address: a call would match both. Change the IP when you copy a trunk.

In **registration mode** (the far PBX registers to AiPBX) the trunk is also recognised by the user
name it authenticates with, so the far end may register from any address, also when that user name
differs from the trunk's system name.

The free-text SIP fields are checked on save: *From user* (no spaces), *From domain* and the entries
of *matched hosts* (an IP, a CIDR range or a host name), and the *outbound proxy* (`sip:` is added when
it is missing; parameters such as `;lr` or `;transport=tls` are typed plain and reach Asterisk as they are). A wrong value used to pass the Apply and remove the trunk at the next Asterisk restart.
With a *From domain* set, registration goes to that domain on the trunk's port.

## Media and signaling

Configured per trunk under **Media & Fax** and **Network & NAT**:

- **DTMF mode:** How keypad touch tones are transmitted:
  - `RFC 4733 / RFC 2833` (`rfc4733`, default and recommended): Out-of-band RTP payload (RFC 4733).
  - `Inband` (`inband`): Transmitted within the voice audio stream (requires uncompressed G.711 codecs).
  - `SIP INFO` (`info`): Sent in SIP `INFO` request messages.
  - `Auto` (`auto`): Negotiated with the remote peer.
- **Session timers:** Periodic `re-INVITE` or `UPDATE` messages to verify the call is still alive:
  - `Yes` (`yes`): Session timers enabled (Asterisk default).
  - `No` (`no`): Session timers disabled. (Older releases offered "Never", which Asterisk does not
    know; 1.50.11 changed such trunks to "No".)
  - `Required` (`required`): Rejects incoming calls if the remote peer does not support session timers.
  - `Always` (`always`): Forces session timers even when the remote peer does not request them.
- **100rel (PRACK):** Reliable transmission of provisional SIP responses (RFC 3262): `Supported (yes)`,
  `Disabled (no)`, or `Required` (`required`).
- **T.38 options:**
  - **T.38 support:** `Active (T.38 UDPTL)` or `Inactive (Audio Pass-through)`. Keep off unless the
    carrier explicitly supports T.38; carriers that reject T.38 make faxes fail.
  - **Error correction:** `Redundancy` (recommended), `FEC` (Forward Error Correction), or `None`.
  - **T.38 NAT:** `Yes` (behind NAT) or `No` (direct IP).
  - **Max Datagram:** 100–2000 bytes (default 400).
  - **Fax detection:** on or off; when on, a fax tone during the first seconds of a call (default 10 s, was 30)
    sends the call to fax reception. Keep it short: later the call is in a ring group, queue or IVR,
    where a fax cannot be taken and the fax machine rings people's phones.

## Inbound DID normalization

**Keep only the last N digits of the DID** trims the called number before it is matched against
inbound routes, e.g. `4` turns `03704187840` into `7840`. `0` keeps the full number.

Trimming applies to every call from the trunk. If the trunk also sends transit calls (below), trimming
cuts those numbers too — `4440478` becomes `0478`. Use it only when the trunk sends nothing but
DIDs; otherwise define the inbound routes with the full numbers the trunk sends.

### Calls without a DID

Some carriers, mostly on registration trunks, send no dialled number: the call arrives as `s`.
AiPBX then looks for the number in these headers, in this order, and follows the first one that has
an inbound route (as sent, or after the DID trim above):

1. `To`
2. `P-Called-Party-ID` (`sip:` and `tel:` numbers)
3. `Diversion`

A number from a header without an inbound route is not followed; with transit routing on, an
internal number counts as well. This way a carrier header cannot send a call out again.

When no header helps, **Number for calls without a DID** is used: the call is routed as if that
number had been dialled, so an [inbound route](inbound-routes.md) for it decides where the call goes
(extension, queue, IVR, recording, fax detection and so on). Usually this is the line's own number.
Left empty, such calls are refused as "no matching inbound route".

Other carriers send the trunk's own user instead of `s`: the **Authentication user** or the
**From user** (the account the trunk registers with). If that number has no inbound route of its own
(as sent, or after the DID trim and inbound normalization), AiPBX looks in the same headers. If
it has one, that route is used as before.

## Limits

Two limits per trunk (**Routing** tab), both for inbound and outbound calls together, 0 = none:

- **Max concurrent channels**: calls on the trunk at the same time.
- **Max calls per minute**: new calls in one minute.

A call over a limit is refused: an inbound one is hung up with cause 34 (no circuit), so the carrier
may try another way; an outbound one counts as congestion, so the next trunk of the route is tried.
Refused calls raise the [health check](health.md) *Trunk limits* ("Trunk nectip refused 412 calls over
its calls-per-minute limit since 15:00"), shown in the alert bell and e-mailed like every alarm.

The per-minute count is kept in Asterisk's database and is approximate when many calls start in the
same instant; it is meant as a brake, not for billing. A per-minute limit a little above the busiest real minute stops a call loop between two PBXes (one
once made 6 000 calls an hour on one trunk) and toll fraud through a stolen account early.

### Monthly minutes and cost

**Routing → Monthly minutes / cost limit** sets a limit for outbound calls in a calendar month, for a carrier
package or a budget:

| Field | Meaning |
| --- | --- |
| Minutes per month | 0 = none |
| Price per minute | Used for the cost and the cost limit; the currency is yours |
| Cost per month | 0 = none; counts only with a price |
| Warn at (%) | The alert bell (and its e-mail) says when the trunk reaches this part of a limit |
| Refuse outbound calls at the limit | On: from the limit until the 1st of next month, outbound calls through the trunk count as congestion and the next trunk of the route is tried. Off: only the warning |

The month is counted from the call records once a minute: answered calls that went out through the trunk,
each rounded up to whole minutes. Calls in progress count when they end, so a busy trunk can pass its limit by
a few minutes. Inbound calls do not count. Emergency routes are never refused. The trunk list shows the minutes
used this month and the share of the limit. Refused calls also appear in the *Trunk limits* health check.

The minutes of a deleted trunk are kept for its month, so a new trunk with the same name does not start the month at zero.

## Transit routing

**Allow outbound routing** lets calls arriving on this trunk use the outbound routes of the selected
**route group** and reach local extensions. A NEC system can then send external calls out through
the carrier trunk via AiPBX. Without it, only inbound routes are available to the trunk.

## Outbound caller ID normalization

Applied to the caller number of every call leaving through this trunk:

1. **Keep only the last N digits** (`0` = the whole number)
2. **Prepend** a prefix

Example — main number `903704187000`, extension `7840` on a NEC system calling out:
keep `4`, prepend `90370418` → the carrier receives `903704187840`.

When a route falls back to the next trunk, the original caller number is restored first, so each trunk
applies its own rule to the original number.

## Carrier dialled number format

Configured under the **Routing** tab (*Carrier Dialled Number Format*):

- **Strip prefix** only: a number starting with it loses it (e.g. `+90`).
- **Add prefix** only: it is put in front of every number (e.g. `0` or a carrier routing code).
- **Both:** a number starting with the strip prefix gets the add prefix instead of it (`+90532…` →
  `0532…`); other numbers are sent unchanged.

**Applied to every trunk attempt:** Unlike outbound route pattern manipulation (which applies once when
the call enters the route), trunk dialled number format applies dynamically to every trunk that is tried.
When an outbound route fails over to a secondary or backup trunk, the dialled number is transformed
according to the secondary trunk's own format rules.

## Renaming, copying, ordering

- The **system name** needs at least one letter: a number-only name would clash with an extension.
- The **system name** can be changed after creation. The old PJSIP objects are removed, outbound routes
  that use the trunk are updated, and the dialplan is marked for *Apply*. Old CDRs keep the old name.
- **Copy** creates a new trunk with the same settings (see [Portal basics](portal.md#copying-records)).
- **Order** the list by dragging; the first active trunk is the primary trunk.

## Numbers and SIP headers

A trunk can change the numbers of its calls: **Strip and Prepend Prefix** and **Send as E.164** for the dialled number, **Keep only the last N digits** and **Prepend** for the caller ID, and **Inbound DID Trim** for incoming calls. These run together with the settings on routes and on the normalization pages: see [How numbers change on a call](number-normalization.md) for the order.

**Extra SIP headers**, on the Advanced tab, are added to outgoing calls on outbound routes, one `Name: value` per line.

Settings for some carriers are available as templates in the community [provider-templates](https://github.com/mahirgul/AiPBX-plugins/tree/main/plugins/community/provider-templates) plugin.
