import assert from 'node:assert/strict';
import test from 'node:test';
import { initSystemSettings } from '../www/htdocs/assets/js/system-settings.mjs';

test('dialog tests retain unsaved input, report errors, and save independently', async () => {
  const originalFormData = globalThis.FormData;
  globalThis.FormData = class {
    constructor(form) { this.values = { ...form.values }; }
  };
  try {
    const element = () => Object.assign(new EventTarget(), { disabled: false, hidden: true, textContent: '' });
    const dialog = Object.assign(element(), {
      id: 'system-mail-dialog',
      showModal() { this.open = true; },
      close() { this.open = false; this.dispatchEvent(new Event('close')); },
    });
    const opener = element();
    const close = element();
    const testButton = element();
    const saveButton = element();
    const result = element();
    const host = Object.assign(element(), { name: 'MAIL_HOST', type: 'text', value: 'unsaved.example.test' });
    const password = Object.assign(element(), { name: 'MAIL_PASSWORD', type: 'password', value: 'secret' });
    const form = Object.assign(element(), {
      action: '/?api=system-settings-mail-save',
      dataset: { testUrl: '/?api=system-settings-mail-test' },
      elements: [close, testButton, saveButton, host, password],
      values: { MAIL_HOST: 'unsaved.example.test', MAIL_PASSWORD: 'secret' },
      closest: () => dialog,
      reportValidity: () => true,
      reset() { this.values.MAIL_PASSWORD = ''; },
      querySelector: (selector) => ({
        '[data-system-settings-close]': close,
        '[data-system-settings-test]': testButton,
        '[data-system-settings-result]': result,
      })[selector],
    });
    const requests = [];
    let response = { ok: false, error: 'Test fehlgeschlagen' };
    const browser = {
      fetch: async (url, options) => {
        requests.push({ url, options });
        return { ok: response.ok, json: async () => response };
      },
    };
    initSystemSettings({
      querySelectorAll: () => [form],
      querySelector: () => opener,
    }, browser);

    opener.dispatchEvent(new Event('click'));
    assert.equal(dialog.open, true);
    testButton.dispatchEvent(new Event('click'));
    await new Promise(setImmediate);
    assert.equal(requests[0].url, '/?api=system-settings-mail-test');
    assert.equal(requests[0].options.body.values.MAIL_HOST, 'unsaved.example.test');
    assert.equal(result.textContent, 'Test fehlgeschlagen');
    assert.equal(form.values.MAIL_PASSWORD, 'secret');

    response = { ok: true, success: true, message: 'Test erfolgreich', values: null };
    testButton.dispatchEvent(new Event('click'));
    await new Promise(setImmediate);
    assert.equal(result.textContent, 'Test erfolgreich');
    form.dispatchEvent(new Event('input'));
    assert.equal(result.hidden, true);
    response = { ok: true, success: true, message: 'Gespeichert', values: { MAIL_HOST: 'normalized.example.test' } };
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await new Promise(setImmediate);
    assert.equal(requests[2].url, '/?api=system-settings-mail-save');
    assert.equal(result.textContent, 'Gespeichert');
    assert.equal(dialog.open, true);
    assert.equal(host.value, 'normalized.example.test');
    assert.equal(host.defaultValue, 'normalized.example.test');
    assert.equal(password.value, '');
    dialog.close();
    assert.equal(form.values.MAIL_PASSWORD, '');
  } finally {
    globalThis.FormData = originalFormData;
  }
});
