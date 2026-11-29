# AiPBX ideas

Proposals and research for AiPBX core. Agreed work is tracked in the [roadmap](docs/roadmap.md).

## The PBX as a mail server

Today Postfix only sends (fax, voicemail and alert mails, through a relay if set on *System → E-Mail*).
The idea: an optional full mail server that receives for a domain (Postfix + Dovecot IMAP, a spam
filter, DKIM/SPF/DMARC records shown to copy, the PBX's certificate), with mailboxes for portal users,
and mail-to-fax without an outside mailbox. To weigh first: port 25 is blocked on many clouds and home
lines, a new server needs a reverse DNS name and a clean IP reputation, and a mail server is a large
area to secure and keep up to date, so it may suit a community plugin better than the core.

## Feature comparison with Issabel

This November 2026 comparison included features delivered in later releases. Check the
current product before promoting an item to the roadmap.

- **Calls:** call parking, paging and intercom, Follow Me (ring a list of numbers one after the
  other), a day/night switch with a phone key (manual override of time conditions), queue priorities,
  wake-up calls, callback.
- **Destinations:** change the call's language, add a prefix to the caller's name, send the call into
  a Custom Dialplan context, a plain number as a destination.
- **Voicemail:** one message to a group of mailboxes (voicemail blasting).
- **Limits:** PIN codes for outbound routes (only the night guard has a PIN today), monthly minutes or
  cost per trunk (today: concurrent calls and calls per minute).
- **Operations:** Asterisk's log in the portal with its log level, writing a line into the queue log.
- **Contacts:** done — shared phonebook with an LDAP directory for phones (1.77.1,
  [Phonebook](docs/phonebook.md)), Active Directory / OpenLDAP contacts (`ldap-sync` plugin) and caller name
  lookup (`cnam` plugin, #159). Next: the shared contacts in the mobile apps.
- **Mail:** see [The PBX as a mail server](#the-pbx-as-a-mail-server).

Already in AiPBX under other names: Class of Service (Calling Permissions), Dynamic Routes (IVR data
steps), Dialplan Injection and Custom Extensions (Custom Dialplan), System Recordings and Music on
Hold (Sounds), Route Congestion Messages (spoken status). Not planned: DAHDI and IAX, pages for the
manager interface and log files, a DISA page (Custom Dialplan has a recipe).

## Voice-agent product comparison

October 2026 research notes. The external SIP agent described below was later
removed in 1.82. Two products seen as examples: **CentraVox** (custom Turkish voice assistant: inbound and
outbound calls, appointments with calendar and clash checks, confirmation and reminder calls,
assistants handing over to each other with the whole conversation, recordings with transcripts,
asking the panel questions; critical promises are spoken by the system, not the language model)
and **talku.ai** (inbound voice agents as a service, attached to an existing PBX through a SIP
address, ~650 ms response, n8n/Zapier, priced per minute). For AiPBX this suggests, in order:
(1) a destination "external AI assistant (SIP)" so any such service can take calls while
recording and CDR stay here; (2) transcripts of call recordings in the CDR, searchable *(done in 1.79.0 via `cdr_ai`)*;
(3) an own assistant (cloud language model, local Turkish voice, allowed actions only, hand-over
to a person when unsure); (4) appointments with a calendar and outbound confirmation calls;
(5) several assistants with hand-over.


## Optional QUIC gateway integration

Revisit PBX integration once the gateway passes two-way Asterisk calls and the
Android pilot reports its results. The PBX would own optional installation,
the UDP 443 firewall rule, certificate renewal, gateway health in the portal
and client capability discovery. Validate the Asterisk media profile before
choosing the local gateway connection.

## AI call statistics export

Evaluate a JSON export alongside the existing CSV for AI call statistics.
Define how sensitive tool argument values should be masked in exports and
diagnostic views.

## PBX MCP server

Yeastar's P-Series v26.2 beta lets external MCP clients query PBX resources and call data,
generate reports, and make authorized configuration changes. AiPBX can expose the same
class of integration using its existing PBX and CDR services.
[Yeastar release notes](https://www.yeastar.com/blog/p-series-v262-beta/)

- Pilot with an opt-in HTTPS endpoint using MCP Streamable HTTP. Test tool discovery
  and calls with representative clients. For remote access, use OAuth resource-server
  authorization with audience and scope checks and map the consenting user's PBX permissions.
- Start with system health, extension status, queue summaries, and CDR aggregates. Mask
  phone numbers by default. Keep recordings, transcripts, and credentials out of the tool outputs.
- For a later write phase, preview the exact change, require approval in the portal,
  and use the existing service, audit log, and pending Apply workflow.

[MCP transport](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports)
· [MCP authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)

## Unify OpenStage and OpenScape Desk Phone provisioning

AiPBX currently serves model-specific provisioning files under a tokenized URL.
OpenStage SIP devices documented by Unify use a WorkPoint Interface (WPI) exchange over
HTTPS, with DHCP option 43 for deployment-server discovery. The Gemeinschaft directory
contains device-side XML applications and provisioning entry points. Its installation
guide and packaged Siemens provisioning service show the deployment flow.
[Unify Asterisk guide](https://wiki.unify.com/images/2/25/HowTo_OpenStage_Asterisk.pdf)
· [Unify provisioning interface guide](https://www.herweck.de/itkdownloads/Mitel%20-%20Unify/Troubleshooting/OpenStage_Provisioning_Interface_Developer%27s_Guide.pdf)
· [Gemeinschaft deployment guide](https://github.com/amooma/GS3/blob/master/opt/gemeinschaft/doc/de/docbook/installation-siemens-prov.xml)

The request came from Reddit. Ask for the exact model number, whether the phone is
running SIP firmware rather than HFA, the firmware version, and whether the requester
can test an AiPBX build on that phone. Use the confirmed device for the first pilot.
The OpenStage and Desk Phone IP developer guide and the CP SIP administrator
guide describe a DLS/WPI exchange for automated device configuration. The
[community WPI plugin](https://github.com/mahirgul/AiPBX-plugins/tree/main/plugins/community/unify-provisioning)
implements a pilot for OpenStage and Desk Phone IP SIP devices.
Verify HTTPS trust, device discovery, mapping the registered device to its extension,
delivering SIP credentials only to that device, registration after reboot, and two-way
audio. Treat the GPL Gemeinschaft code as a behavioral reference and build the adapter
from the protocol documentation.

## PBX API support for a ClientFence SIP product

In [issue #167](https://github.com/mahirgul/AiPBX/issues/167#issuecomment-7256920481),
the requester wants a product managed inside ClientFence, with AiPBX provisioning the
SIP account. ClientFence v1.0.63 can call a Custom product adapter on activation,
suspension, resumption and cancellation. Keep the eventual adapter in its own project.
[ClientFence Custom product lifecycle](https://github.com/cPFence/clientfence/blob/v1.0.63/src/modules/Servicecustom/Service.php)

The pilot order API binds each token and order ID to one AiPBX account. It
uses a reserved extension range and a PBX-configured calling policy. The
ClientFence adapter is in the separate AiPBX-ClientFence project. QR generation
uses the verified account ID. Extension changes wait for an administrator to
Apply them in AiPBX.
[AiPBX REST API](docs/rest-api-v1.md#core-endpoints-apiv1)

Test buyer and staff flows on a ClientFence pilot before accepting paid
orders. Evaluate a way to apply order changes automatically while preserving
unrelated pending configuration changes, and support key rotation that keeps
the original account mapping.
