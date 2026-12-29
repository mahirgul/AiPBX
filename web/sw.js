// Minimal service worker — keeps live PBX data uncached and delivers Web Push
// notifications (incoming calls, chats, voicemails) when tabs are backgrounded.
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => e.waitUntil(self.clients.claim()));

function safeSameOriginUrl(rawUrl) {
    const fallback = new URL("/my-phone", self.location.origin);
    if (typeof rawUrl !== "string") return fallback;
    const trimmed = rawUrl.trim();
    if (!trimmed || /^[\x00-\x1f\x7f]/.test(trimmed)) return fallback;
    try {
        const parsed = new URL(trimmed, self.location.origin);
        if (parsed.origin !== self.location.origin) return fallback;
        if (parsed.protocol !== "http:" && parsed.protocol !== "https:") return fallback;
        return parsed;
    } catch (_) {
        return fallback;
    }
}

self.addEventListener("push", (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (_) {
        data = { title: "AiPBX", body: event.data ? event.data.text() : "" };
    }
    const title = typeof data.title === "string" && data.title ? data.title : "AiPBX";
    const isIncoming = data.type === "incoming_call";
    const isMessage = data.type === "new_message" || data.type === "external_message" || data.type === "chat_message";
    const targetUrl = safeSameOriginUrl(data.url).pathname + safeSameOriginUrl(data.url).search;
    const options = {
        body: typeof data.body === "string" ? data.body : "",
        tag: typeof data.tag === "string" && data.tag ? data.tag : (isIncoming ? "aipbx-incoming-call" : "aipbx-alert"),
        icon: "/assets/images/icon-192.png",
        badge: "/assets/images/icon-192.png",
        renotify: isIncoming || isMessage,
        requireInteraction: isIncoming,
        data: { url: targetUrl },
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
    const dest = safeSameOriginUrl(event.notification.data && event.notification.data.url);
    event.waitUntil((async () => {
        const list = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
        for (const client of list) {
            if ("focus" in client) {
                await client.focus();
                if ("navigate" in client && client.url !== dest.href) {
                    try { await client.navigate(dest.href); } catch (_) {}
                }
                return;
            }
        }
        if (self.clients.openWindow) {
            await self.clients.openWindow(dest.href);
        }
    })());
});
