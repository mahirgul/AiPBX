=== AiPBX Call Widget ===
Tags: click to call, webrtc, call back, voip, pbx
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPL-3.0-or-later

Adds the AiPBX "Call us" button to your WordPress site.

== Description ==

Visitors click the button and talk to your company from the browser (WebRTC),
or leave their number and your AiPBX calls them back. Where the call goes,
which websites may use the widget, office hours, and all limits are set in
AiPBX, not here.

== Installation ==

1. In AiPBX open Integrations → Web widgets, create a widget and add your
   site (e.g. www.example.com) to its allowed websites. Press Apply.
2. Click the built-in WordPress (.zip) download button on the Web widgets page
   and upload it under Plugins → Add New → Upload in WordPress, then activate it.
3. Open Settings → AiPBX Call Widget: paste the embed code OR enter your PBX
   HTTPS URL + a `pbx:read` API key to pick a widget directly from AiPBX.

The button shows on every page by default. To show it only on specific pages,
untick "Show the button on every page" and place `[aipbx_call_widget]` (or
`[aipbx_call_widget id="w_..."]` to override the widget per page) on those pages.
