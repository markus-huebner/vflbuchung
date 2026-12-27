import test from 'node:test';
import assert from 'node:assert/strict';
import { initPushNotifications } from '../www/assets/js/push-notifications.mjs';

function setup({ permission = 'granted', enabled = true, subscribeFails = false,
  initialSubscription = false, registered = false, statusFails = false, supported = true } = {}) {
  const listeners = {};
  const actions = [];
  const button = {
    disabled: true, textContent: '',
    addEventListener: (_, fn) => { listeners.click = fn; },
  };
  const status = { textContent: '' };
  let serverRegistered = registered;
  const device = {
    endpoint: 'https://fcm.googleapis.com/fcm/send/test',
    toJSON() { return { endpoint: this.endpoint, keys: { p256dh: 'key', auth: 'auth' } }; },
    async unsubscribe() { actions.push('unsubscribe'); subscription = null; return true; },
  };
  let subscription = initialSubscription ? device : null;
  const manager = {
    async getSubscription() { return subscription; },
    async subscribe() { actions.push('subscribe'); subscription = device; return subscription; },
  };
  const activeRegistration = { pushManager: manager };
  const preference = { checked: enabled, defaultChecked: enabled };
  const dialog = { open: false, addEventListener: (_, fn) => { listeners.toggle = fn; } };
  const controls = {
    querySelector(selector) {
      return selector === '[data-push-toggle]' ? button : status;
    },
    closest() { return dialog; },
  };
  const document = {
    visibilityState: 'visible',
    addEventListener: (_, fn) => { listeners.visibilitychange = fn; },
    querySelector(selector) {
      if (selector === '[data-push-controls]') return controls;
      if (selector === '#profile-push-notifications') return preference;
      return null;
    },
  };
  const window = {
    isSecureContext: supported,
    PushManager: { supportedContentEncodings: ['aes128gcm'] },
    Notification: {
      permission,
      async requestPermission() { actions.push('permission'); return permission; },
    },
    navigator: { serviceWorker: {
      async register() { actions.push('register'); return activeRegistration; },
      ready: Promise.resolve(activeRegistration),
      async getRegistration() { return activeRegistration; },
    } },
    atob: value => Buffer.from(value, 'base64').toString('binary'),
    async fetch(url, options) {
      actions.push(url);
      if (options?.body && options.body.get('_csrf') !== 'csrf') throw new Error('CSRF fehlt');
      if (url === '/?api=push-status') {
        if (statusFails) return { ok: false, async json() { return { error: 'Status nicht verfügbar' }; } };
        return { ok: true, async json() { return { registered: serverRegistered, device_id: serverRegistered ? 11 : null }; } };
      }
      if (url === '/?api=push-subscribe') {
        if (subscribeFails) return { ok: false, async json() { return { error: 'Registrierung fehlgeschlagen' }; } };
        serverRegistered = true;
      }
      if (url === '/?api=push-unsubscribe') serverRegistered = false;
      return { ok: true, async json() { return { publicKey: 'AQ' }; } };
    },
  };
  initPushNotifications(document, window, { csrfToken: 'csrf' });
  return {
    listeners, button, status, actions, preference, dialog,
    setRegistered(value) { serverRegistered = value; },
  };
}

async function waitReady(button) {
  for (let attempt = 0; attempt < 20 && button.disabled; attempt++) {
    await new Promise(resolve => setImmediate(resolve));
  }
  assert.equal(button.disabled, false);
}

test('one button follows device registration through activation and deactivation', async () => {
  const { listeners, button, status, actions, preference } = setup({ enabled: false });
  await waitReady(button);
  assert.equal(button.textContent, 'Push auf diesem Gerät aktivieren');
  assert.match(status.textContent, /deaktiviert/);
  await listeners.click();
  assert.equal(actions[0], 'permission');
  assert.ok(actions.includes('/?api=push-subscribe'));
  assert.equal(preference.checked, true);
  assert.equal(preference.defaultChecked, true);
  assert.equal(button.textContent, 'Push auf diesem Gerät deaktivieren');
  assert.match(status.textContent, /aktiviert/);
  await listeners.click();
  assert.ok(actions.includes('/?api=push-unsubscribe'));
  assert.ok(actions.includes('unsubscribe'));
  assert.equal(button.textContent, 'Push auf diesem Gerät aktivieren');
  assert.match(status.textContent, /deaktiviert/);
});

test('existing subscriptions are checked for the current user and refreshed on opening', async () => {
  const { listeners, button, status, dialog, setRegistered } = setup({ initialSubscription: true, registered: true });
  await waitReady(button);
  assert.equal(button.textContent, 'Push auf diesem Gerät deaktivieren');
  setRegistered(false);
  dialog.open = true;
  listeners.toggle();
  await waitReady(button);
  assert.equal(button.textContent, 'Push auf diesem Gerät aktivieren');
  assert.match(status.textContent, /deaktiviert/);
});

test('permission denial and failed registration remain actionable and preserve account preference', async () => {
  for (const options of [{ permission: 'denied' }, { subscribeFails: true }]) {
    const { listeners, button, status, preference } = setup({ enabled: false, ...options });
    await waitReady(button);
    await listeners.click();
    assert.equal(preference.checked, false);
    assert.equal(preference.defaultChecked, false);
    assert.equal(button.textContent, 'Push auf diesem Gerät aktivieren');
    assert.match(status.textContent, /nicht erteilt|Registrierung fehlgeschlagen/);
  }
});

test('status failures offer retry rather than guessing registration state', async () => {
  const { listeners, button, status, actions } = setup({ initialSubscription: true, statusFails: true });
  await waitReady(button);
  assert.match(button.textContent, /erneut prüfen/);
  assert.match(status.textContent, /Status nicht verfügbar/);
  await listeners.click();
  assert.equal(actions.filter(action => action === '/?api=push-status').length, 2);
});

test('missing browser permission and unsupported environments are explained', async () => {
  const denied = setup({ initialSubscription: true, registered: true, permission: 'denied' });
  await waitReady(denied.button);
  assert.equal(denied.button.textContent, 'Push auf diesem Gerät deaktivieren');
  assert.match(denied.status.textContent, /berechtigung.*fehlt/);
  const unsupported = setup({ supported: false });
  assert.equal(unsupported.button.disabled, true);
  assert.match(unsupported.status.textContent, /nicht unterstützt/);
});
