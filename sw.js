/**
 * HARSHVIK GROUP - Web Push Notification Service Worker
 */

self.addEventListener('install', (event) => {
  event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
  let data = {};
  if (event.data) {
    try {
      data = event.data.json();
    } catch {
      try {
        data = { body: event.data.text() };
      } catch {
        data = {};
      }
    }
  }

  const title = String(data.title || 'HARSHVIK GROUP').slice(0, 140);
  const body = String(data.body || 'You have a new platform update.').slice(0, 240);
  const url = typeof data.url === 'string' && data.url.startsWith('/') ? data.url : '/dashboard/#notifications';
  const tag = String(data.tag || 'harshvik-notification');

  event.waitUntil(
    self.registration.showNotification(title, {
      body,
      icon: data.icon || '/assets/images/brand-icon.png',
      badge: data.badge || '/assets/images/favicon-64.png',
      tag,
      renotify: false,
      data: { url, signal_uuid: data.signal_uuid || null },
    })
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const rawUrl = event.notification?.data?.url || '/dashboard/#notifications';
  const targetUrl = new URL(rawUrl, self.location.origin).href;

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientsList) => {
      for (const client of clientsList) {
        if (client.url.startsWith(self.location.origin + '/dashboard') && 'focus' in client) {
          client.postMessage({ type: 'HV_OPEN_URL', url: rawUrl });
          return client.focus();
        }
      }
      if (self.clients.openWindow) {
        return self.clients.openWindow(targetUrl);
      }
      return undefined;
    })
  );
});
