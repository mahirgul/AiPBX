// Minimal service worker — keeps live PBX data uncached and delivers Web Push
// notifications (incoming calls, chats, voicemails) when tabs are backgrounded.
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => e.waitUntil(self.clients.claim()));
self.addEventListener("fetch", () => {}); // every request goes to the network as usual

self.addEventListener("push", (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (_) {
        data = { title: "AiPBX", body: event.data ? event.data.text() : "" };
    }
    const title = data.title || "AiPBX";
    const isIncoming = data.type === "incoming_call";
    const options = {
        body: data.body || "",
        tag: data.tag || (isIncoming ? "aipbx-incoming-call" : "aipbx-alert"),
        icon: "/assets/images/icon-192.png",
        badge: "/assets/images/icon-192.png",
        renotify: isIncoming,
        requireInteraction: isIncoming,
        data: { url: data.url || "/my-phone" },
    };
    event.waitUntil((async () => {
        // If an AiPBX portal tab is already visible and focused, skip the OS notification
        // for incoming calls so the user only sees the clean in-page incoming call banner.
        if (isIncoming) {
            const clients = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
            if (clients.some((c) => c.focused && c.visibilityState === "visible")) {
                return;
            }
        }
        await self.registration.showNotification(title, options);
    })());
});

self.addEventListener("notificationclick", (event) => {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) || "/my-phone";
    event.waitUntil((async () => {
        const list = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
        for (const client of list) {
            if ("focus" in client) {
                await client.focus();
                if ("navigate" in client && targetUrl && !client.url.endsWith(targetUrl)) {
                    try { await client.navigate(targetUrl); } catch (_) {}
                }
                return;
            }
        }
        if (self.clients.openWindow) {
            await self.clients.openWindow(targetUrl);
        }
    })());
});
