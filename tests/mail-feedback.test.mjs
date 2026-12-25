import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { initMailFeedback, isMailForm } from '../www/assets/js/mail-feedback.mjs';

test('mail feedback shows waiting, prevents cancellation, and acknowledges success', () => {
  const fields = Object.fromEntries([
    '[data-mail-feedback-title]', '[data-mail-feedback-message]',
    '[data-mail-feedback-icon]', '[data-mail-feedback-spinner]', '[data-mail-feedback-ok]',
  ].map(key => [key, { hidden: false, textContent: '', addEventListener(name, callback) { this[name] = callback; }, focus() { this.focused = true; } }]));
  const dialog = {
    open: false, attributes: {},
    querySelector: key => fields[key],
    setAttribute(name, value) { this.attributes[name] = value; },
    showModal() { this.open = true; },
    close() { this.open = false; },
    addEventListener(name, callback) { this[name] = callback; },
  };
  const doc = { querySelector: key => key === '#mail-feedback-dialog' ? dialog : null };
  const win = { addEventListener() {} };
  const feedback = initMailFeedback(doc, win);
  feedback.wait();
  assert.equal(dialog.open, true);
  assert.equal(fields['[data-mail-feedback-title]'].textContent, 'Bitte warten');
  assert.equal(fields['[data-mail-feedback-spinner]'].hidden, false);
  assert.equal(fields['[data-mail-feedback-icon]'].hidden, true);
  assert.equal(fields['[data-mail-feedback-ok]'].hidden, true);
  let prevented = false;
  dialog.cancel({ preventDefault() { prevented = true; } });
  assert.equal(prevented, true);
  feedback.success('Gespeichert');
  assert.equal(fields['[data-mail-feedback-spinner]'].hidden, true);
  assert.equal(fields['[data-mail-feedback-icon]'].hidden, false);
  assert.equal(fields['[data-mail-feedback-ok]'].hidden, false);
  assert.equal(fields['[data-mail-feedback-ok]'].focused, true);
  assert.equal(fields['[data-mail-feedback-message]'].textContent, 'Gespeichert');
  fields['[data-mail-feedback-ok]'].click();
  assert.equal(dialog.open, false);
});

test('waiting indicator animates and respects reduced-motion preferences', () => {
  const css = readFileSync(new URL('../www/assets/css/app.css', import.meta.url), 'utf8');
  const views = readFileSync(new URL('../www/app/Views.php', import.meta.url), 'utf8');
  assert.match(views, /data-mail-feedback-spinner aria-hidden="true" hidden/);
  assert.match(css, /animation:\s*mail-feedback-spin\s+\.8s\s+linear\s+infinite/);
  assert.match(css, /@media \(prefers-reduced-motion: reduce\)\s*\{\s*\.mail-feedback-spinner\s*\{\s*animation:\s*none/);
});

test('only mail-related post forms display a wait state', () => {
  assert.equal(isMailForm({ method: 'post', action: 'https://example.test/?action=booking-reject' }), false);
  assert.equal(isMailForm({ method: 'post', action: 'https://example.test/?action=user-invite' }), true);
  assert.equal(isMailForm({ method: 'post', action: 'https://example.test/?action=booking-notifications-send' }), true);
  assert.equal(isMailForm({ method: 'post', action: 'https://example.test/?action=booking-type-remove' }), false);
  assert.equal(isMailForm({ method: 'get', action: 'https://example.test/?action=user-invite' }), false);
});

test('booking actions never display the mail wait dialog', () => {
  for (const action of ['booking-cancel', 'booking-cabin-cancel']) {
    const form = { method: 'post', action: `https://example.test/?action=${action}`, dataset: { mailNotification: 'false' } };
    assert.equal(isMailForm(form), false);
    form.dataset.mailNotification = 'true';
    assert.equal(isMailForm(form), false);
  }
});
