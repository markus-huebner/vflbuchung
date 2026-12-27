import test from 'node:test';
import assert from 'node:assert/strict';
import { initPushNotifications } from '../www/assets/js/push-notifications.mjs';

function setup({ permission = 'granted', enabled = true, subscribeFails = false } = {}) {
  const listeners = {};
  const controls = {
    '[data-push-status]': { textContent: '' },
    '[data-push-enable]': { disabled: false, addEventListener: (_, fn) => { listeners.enable = fn; } },
    '[data-push-disable]': { disabled: false, addEventListener: (_, fn) => { listeners.disable = fn; } },
  };
  const actions = [];
  let subscription = null;
  const manager = {
    async getSubscription() { return subscription; },
    async subscribe() {
      actions.push('subscribe');
      subscription = {
        endpoint: 'https://fcm.googleapis.com/fcm/send/test',
        toJSON() { return { endpoint: this.endpoint, keys: { p256dh: 'key', auth: 'auth' } }; },
        async unsubscribe() { actions.push('unsubscribe'); subscription = null; return true; },
      };
      return subscription;
    },
  };
  const registration = {};
  const activeRegistration = { pushManager: manager };
  const preference = { checked: enabled, defaultChecked: enabled };
  const document = {
    querySelector(selector) {
      if (selector === '[data-push-controls]') return { querySelector: key => controls[key] };
      if (selector === '#profile-push-notifications') return preference;
      return null;
    },
  };
  const window = {
    isSecureContext: true,
    PushManager: { supportedContentEncodings: ['aes128gcm'] },
    Notification: { async requestPermission() { actions.push('permission'); return permission; } },
    navigator: { serviceWorker: {
      async register() { actions.push('register'); return registration; },
      ready: Promise.resolve(activeRegistration),
      async getRegistration() { return activeRegistration; },
    } },
    atob: value => Buffer.from(value, 'base64').toString('binary'),
    async fetch(url, options) {
      actions.push(url);
      if (url.includes('subscribe') && options?.body.get('_csrf') !== 'csrf') throw new Error('CSRF fehlt');
      if (url === '/?api=push-subscribe' && subscribeFails) {
        return { ok: false, async json() { return { error: 'Registrierung fehlgeschlagen' }; } };
      }
      return { ok: true, async json() { return { publicKey: 'AQ' }; } };
    },
  };
  initPushNotifications(document, window, { csrfToken: 'csrf' });
  return { listeners, controls, actions, preference };
}

test('permission precedes async setup; activation and revocation update the server', async () => {
  const { listeners, controls, actions } = setup();
  await listeners.enable();
  assert.equal(actions[0], 'permission');
  assert.ok(actions.includes('/?api=push-subscribe'));
  assert.match(controls['[data-push-status]'].textContent, /aktiviert/);
  await listeners.disable();
  assert.ok(actions.includes('/?api=push-unsubscribe'));
  assert.ok(actions.includes('unsubscribe'));
});

test('one click activates a disabled profile and registers the device', async () => {
  const { listeners, controls, actions, preference } = setup({ enabled: false });
  await listeners.enable();
  assert.equal(actions[0], 'permission');
  assert.ok(actions.includes('/?api=push-subscribe'));
  assert.equal(preference.checked, true);
  assert.equal(preference.defaultChecked, true);
  assert.match(controls['[data-push-status]'].textContent, /aktiviert/);
});

test('permission denial or failed registration does not enable the profile', async () => {
  for (const options of [{ permission: 'denied' }, { subscribeFails: true }]) {
    const { listeners, controls, preference } = setup({ enabled: false, ...options });
    await listeners.enable();
    assert.equal(preference.checked, false);
    assert.equal(preference.defaultChecked, false);
    assert.notEqual(controls['[data-push-status]'].textContent, '');
  }
});
