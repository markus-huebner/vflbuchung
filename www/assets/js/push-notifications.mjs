export function initPushNotifications(document, window, app) {
  const controls = document.querySelector('[data-push-controls]');
  if (!controls) return;
  const status = controls.querySelector('[data-push-status]');
  const enable = controls.querySelector('[data-push-enable]');
  const disable = controls.querySelector('[data-push-disable]');
  const supported = window.isSecureContext && 'serviceWorker' in window.navigator
    && 'PushManager' in window && 'Notification' in window;
  if (!supported) {
    enable.disabled = true;
    disable.disabled = true;
    status.textContent = 'Push wird hier nicht unterstützt. Auf dem iPhone muss die Seite zum Home-Bildschirm hinzugefügt und von dort geöffnet werden.';
    return;
  }
  const post = async (api, values) => {
    const body = new URLSearchParams({ _csrf: app.csrfToken, ...values });
    const response = await window.fetch(`/?api=${api}`, { method: 'POST', body });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Die Push-Einstellung konnte nicht gespeichert werden.');
  };
  enable.addEventListener('click', async () => {
    enable.disabled = true;
    try {
      const permission = await window.Notification.requestPermission();
      if (permission !== 'granted') throw new Error('Die Benachrichtigungsberechtigung wurde nicht erteilt.');
      const response = await window.fetch('/?api=push-key');
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Push ist nicht eingerichtet.');
      await window.navigator.serviceWorker.register('/service-worker.js');
      const registration = await window.navigator.serviceWorker.ready;
      let subscription = await registration.pushManager.getSubscription();
      const key = result.publicKey.replace(/-/g, '+').replace(/_/g, '/');
      const bytes = Uint8Array.from(window.atob(key.padEnd(Math.ceil(key.length / 4) * 4, '=')), c => c.charCodeAt(0));
      const oldKey = subscription?.options?.applicationServerKey;
      if (oldKey && (new Uint8Array(oldKey).length !== bytes.length
        || new Uint8Array(oldKey).some((value, index) => value !== bytes[index]))) {
        await post('push-unsubscribe', { endpoint: subscription.endpoint });
        if (!await subscription.unsubscribe()) throw new Error('Die alte Gerätefreigabe konnte nicht entfernt werden.');
        subscription = null;
      }
      if (!subscription) {
        subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes });
      }
      const data = subscription.toJSON();
      data.contentEncoding = window.PushManager.supportedContentEncodings?.includes('aes128gcm') ? 'aes128gcm' : 'aesgcm';
      await post('push-subscribe', { subscription: JSON.stringify(data) });
      const preference = document.querySelector('#profile-push-notifications');
      if (preference) {
        preference.checked = true;
        preference.defaultChecked = true;
      }
      status.textContent = 'Push-Benachrichtigungen sind auf diesem Gerät aktiviert.';
    } catch (error) {
      status.textContent = error.message || 'Push konnte nicht aktiviert werden.';
    } finally {
      enable.disabled = false;
    }
  });
  disable.addEventListener('click', async () => {
    disable.disabled = true;
    try {
      const registration = await window.navigator.serviceWorker.getRegistration('/');
      const subscription = await registration?.pushManager.getSubscription();
      if (subscription) {
        await post('push-unsubscribe', { endpoint: subscription.endpoint });
        if (!await subscription.unsubscribe()) throw new Error('Die Gerätefreigabe konnte nicht entfernt werden.');
      }
      status.textContent = 'Push-Benachrichtigungen sind auf diesem Gerät deaktiviert.';
    } catch (error) {
      status.textContent = error.message || 'Push konnte nicht deaktiviert werden.';
    } finally {
      disable.disabled = false;
    }
  });
}
