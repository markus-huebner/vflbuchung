import { initPushDevices } from './push-devices.mjs';

export function initPushNotifications(document, window, app) {
  const controls = document.querySelector('[data-push-controls]');
  if (!controls) return;
  const status = controls.querySelector('[data-push-status]');
  const button = controls.querySelector('[data-push-toggle]');
  const dialog = controls.closest('dialog');
  const supported = window.isSecureContext && 'serviceWorker' in window.navigator
    && 'PushManager' in window && 'Notification' in window;
  let currentDeviceId = null;
  const devices = initPushDevices(document, window, app, async (id) => {
    try {
      if (supported && id === currentDeviceId) {
        const registration = await window.navigator.serviceWorker.getRegistration('/');
        const subscription = await registration?.pushManager.getSubscription();
        if (subscription && !await subscription.unsubscribe()) {
          throw new Error('Das Gerät wurde entfernt, aber die Browserfreigabe konnte nicht entfernt werden.');
        }
      }
    } finally {
      if (supported) await refreshStatus();
    }
  });
  if (!supported) {
    button.disabled = true;
    button.textContent = 'Push nicht verfügbar';
    status.textContent = 'Push wird hier nicht unterstützt. Auf dem iPhone muss die Seite zum Home-Bildschirm hinzugefügt und von dort geöffnet werden.';
    void devices.refresh();
    return;
  }

  let state = 'loading';
  let busy = false;
  const post = async (api, values) => {
    const body = new URLSearchParams({ _csrf: app.csrfToken, ...values });
    const response = await window.fetch(`/?api=${api}`, { method: 'POST', body });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Die Push-Einstellung konnte nicht gespeichert werden.');
    return result;
  };
  const refreshStatus = async (message = '') => {
    if (busy) return;
    busy = true;
    button.disabled = true;
    button.textContent = 'Push-Status wird geprüft …';
    try {
      const registration = await window.navigator.serviceWorker.getRegistration('/');
      const subscription = await registration?.pushManager.getSubscription();
      let registered = false;
      currentDeviceId = null;
      if (subscription) {
        const result = await post('push-status', { endpoint: subscription.endpoint });
        if (typeof result.registered !== 'boolean'
          || (result.registered && (!Number.isSafeInteger(result.device_id) || result.device_id < 1))) {
          throw new Error('Der Push-Status konnte nicht gelesen werden.');
        }
        registered = result.registered;
        currentDeviceId = registered ? result.device_id : null;
      }
      devices.setCurrent(currentDeviceId);
      state = registered ? 'active' : 'inactive';
      button.textContent = `Push auf diesem Gerät ${registered ? 'deaktivieren' : 'aktivieren'}`;
      const deviceStatus = registered && window.Notification.permission !== 'granted'
        ? 'Das Gerät ist registriert, aber die Benachrichtigungsberechtigung im Browser fehlt.'
        : `Push ist auf diesem Gerät ${registered ? 'aktiviert' : 'deaktiviert'}.`;
      status.textContent = message ? `${message} ${deviceStatus}` : deviceStatus;
    } catch (error) {
      currentDeviceId = null;
      devices.setCurrent(null);
      state = 'retry';
      button.textContent = 'Push-Status erneut prüfen';
      status.textContent = [message, error.message || 'Der Push-Status konnte nicht geprüft werden.'].filter(Boolean).join(' ');
    } finally {
      busy = false;
      button.disabled = false;
      void devices.refresh();
    }
  };

  button.addEventListener('click', async () => {
    if (busy) return;
    if (state === 'retry') {
      await refreshStatus();
      return;
    }
    if (state !== 'active' && state !== 'inactive') return;
    const activating = state === 'inactive';
    busy = true;
    button.disabled = true;
    let message = '';
    try {
      if (activating) {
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
      } else {
        const registration = await window.navigator.serviceWorker.getRegistration('/');
        const subscription = await registration?.pushManager.getSubscription();
        if (subscription) {
          await post('push-unsubscribe', { endpoint: subscription.endpoint });
          if (!await subscription.unsubscribe()) throw new Error('Die Gerätefreigabe konnte nicht entfernt werden.');
        }
      }
    } catch (error) {
      message = error.message || `Push konnte nicht ${activating ? 'aktiviert' : 'deaktiviert'} werden.`;
    } finally {
      busy = false;
      await refreshStatus(message);
    }
  });
  dialog?.addEventListener('toggle', () => {
    if (dialog.open) void refreshStatus();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && dialog?.open) void refreshStatus();
  });
  void refreshStatus();
}
