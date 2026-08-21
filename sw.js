// Service Worker — nhắc nhở chấm công (Web Push)
self.addEventListener('install', (e) => { self.skipWaiting(); });
self.addEventListener('activate', (e) => { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', (event) => {
  let title = '⏰ Nhắc chấm công';
  let body = 'Đến giờ hoặc sắp hết ca — kiểm tra và chấm công (vào ca/ra ca) nếu chưa chấm nhé!';
  if (event.data) {
    try { const d = event.data.json(); title = d.title || title; body = d.body || body; }
    catch (e) { const t = event.data.text(); if (t) body = t; }
  }
  event.waitUntil(self.registration.showNotification(title, {
    body: body,
    vibrate: [200, 100, 200],
    tag: 'cham-cong-reminder',
    renotify: true
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil((async () => {
    const all = await clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) { if ('focus' in c) return c.focus(); }
    if (clients.openWindow) return clients.openWindow('/');
  })());
});
