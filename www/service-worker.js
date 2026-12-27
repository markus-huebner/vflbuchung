self.addEventListener('push', (event) => {
  const data = event.data?.json();
  event.waitUntil(self.registration.showNotification(data?.title || 'VfL Kaufering', {
    body: data?.body || 'Es gibt eine neue Benachrichtigung.',
    icon: '/assets/images/push-192.png',
    data: { url: data?.url || '/?page=dashboard' },
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil(clients.openWindow(event.notification.data.url));
});
