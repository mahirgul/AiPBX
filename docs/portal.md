# Portal basics

## Finding your way

- **The menu** opens on the left; the button beside it closes it, and a closed menu is remembered for
  this browser session only.
- **Sidebar layout.** To change the default **Operations** and **Settings** sections to a single list,
  open **System → Appearance → Logo & Icon** and set **Sidebar layout** to **Single menu**.
  The saved layout applies to everyone who signs in to the portal. Menu entries follow each user's permissions.
- **Menu search:** The search field at the top of the sidebar filters navigation entries as you type and presses <kbd>Enter</kbd> to send a query straight to **PBX Assistant** when enabled.
- **Live Contacts, Chat & WebPhone:** Users can browse real-time extension availability and shared internal/external favorite numbers on **Contacts** (`/contacts`), open the floating always-on **Chat** drawer (`window.AiPBXChat`) from any portal view (supporting group voice/video calls with configurable participant limits and audited message/attachment deletion), and make attended consultation transfers (`Consult` + searchable extension/phonebook target picker) from the header WebPhone. Users can also enable **Always show header keypad** in **My Phone** and place calls directly from the keypad drawer's **Call** button.
- **Help:** every page explains itself behind the **?** button in its title bar.
- **Theme, branding & per-user appearance:** **System → Appearance** sets the
  default theme (Classic/Minimal, light/dark, monochrome icons, 16-slot CMS widget layout) and can enforce one theme for everyone; see [Theme & slot layout architecture](theme-and-slot-architecture.md). Individual users can customize their own theme/layout and upload or remove their **profile photo** under **My Phone → Appearance** (`/my-phone?tab=appearance`). The company logo (light and dark), favicon, and brand colour configured on **System → Appearance** are also provided to the mobile apps (`ping.php`), and the configured **brand subtitle** appears as a hover tooltip on the portal logo.
- **Try it first:** [aipbx.bid/demo](https://aipbx.bid/demo/) shows every page with made-up data.

## The dashboard

**Panel → Overview** (`/dashboard`) shows the live system state as individual compact `X / Y` KPI cards (calls, channels, today's calls, trunk use, refreshed every 5 seconds; call-center queue waiting metrics live on `/cc-board`), the server's metrics and **Services**: every service of the server with
its state and a **Restart** button. **PBX Reload** reloads the dialplan and PJSIP without dropping
calls; restarting Asterisk ends every call, and the page asks first.

**Customizable masonry card layouts (`/dashboard`, `/cc-agent`, `/cc-board`):** Click the grid layout icon in
the page header to choose `1`, `2`, `3`, or `4` columns (default `4` on `/dashboard` and `/cc-board`, `2` on `/cc-agent`), toggle individual cards on or
off, toggle **Show card titles** (enabled by default with short titles), set each card's column width (`1..4`), and reorder cards via drag-and-drop or arrow buttons.
Preferences are saved per browser in `localStorage` and apply in place without dropping active calls.

## Saving and applying changes

Telephony pages (extensions, trunks, routes, queues, IVRs, …) save to the database first. The change
is listed on **Pending Changes** and reaches Asterisk only when you press **Apply**:

1. the portal regenerates the affected files under `/etc/asterisk/pbx/`;
2. Asterisk reloads them;
3. if the reload fails, the previous working file is restored and the error is shown.

A change stays in the pending list until it has really been written and loaded, so a failed Apply can
simply be retried. Reloads do not drop calls.

**Apply changes at once** (a switch on **Pending Changes**) skips the waiting: after every save the changes are
written to Asterisk straight away. When applying fails, the change stays on the list. A change of the server's
address always waits.

When the server's IP address changed outside the portal (a new DHCP lease, a cloned VM), moving
everything that still holds the old address also waits on **Pending Changes**, naming what it
changes ([Network settings](network-settings.md)).

## Edit dialogs

- Edit dialogs close only with their **✕** or **Cancel** button. Clicking outside the dialog or
  pressing <kbd>Esc</kbd> does not close them, so half-finished input is not lost. Viewers (PDF,
  recordings) still close on an outside click.
- Dialogs open at a fixed distance from the top of the screen; switching tabs only moves their bottom
  edge.
- Dialogs with tabs (trunks, queues) grow with the screen so all tabs fit; on narrow screens the tab row
  scrolls.

## Ordering lists

Trunks and outbound routes have a drag handle (⋮⋮) at the start of each row. Drag a row to its new
place; the order is saved immediately. New records are added at the end.

- **Trunks:** the first active trunk is the *primary trunk*, used when an outbound route has no trunk
  and for sending faxes.
- **Outbound routes:** the order is used for the list and the generated dialplan. Which route handles
  a number is decided by pattern specificity, not by order (see [Outbound routes](outbound-routes.md)).

## Copying records

Trunks and outbound routes have a **Copy** button next to *Edit*. It opens a new-record dialog filled
with all settings of the original:

- a copied trunk gets the system name `<name>_copy` — change it and, usually, the IP address;
- a copied route gets the name `<name> (kopya)` with the cursor in the pattern field — two routes in the
  same group cannot have the same pattern.
