import assert from 'node:assert/strict';
import test from 'node:test';
import { initRecurrencePreview } from '../www/htdocs/assets/js/recurrence-preview.mjs';

function fixture() {
  const form = new EventTarget();
  form.dataset = { mode: 'create' };
  form.elements = Object.fromEntries(Object.entries({
    starts_at: '2032-01-31T10:00', ends_at: '2032-01-31T11:30', frequency: 'monthly',
    interval: '1', limit_type: 'count', until: '', count: '3', occurrence_id: '', scope: 'one',
    resource_mode: 'pitch',
  }).map(([name, value]) => [name, { value }]));
  const output = { value: '' };
  const status = { textContent: '' };
  form.querySelector = selector => selector === '#recurrence-last-date' ? output : status;
  return { form, output, status, preview: initRecurrencePreview(form) };
}

const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

test('previews the last appointment and refreshes the readonly output', async t => {
  let url;
  t.mock.method(globalThis, 'fetch', async value => {
    url = value;
    return { ok: true, json: async () => ({ last_date: '2032-05-31' }) };
  });
  const { preview, output, status } = fixture();
  preview.update();
  assert.equal(status.textContent, 'Wird berechnet …');
  await delay(310);
  assert.equal(output.value, '31.05.2032');
  assert.equal(status.textContent, '');
  const params = new URL(url, 'http://localhost').searchParams;
  assert.equal(params.get('api'), 'recurrence-preview');
  assert.equal(params.get('frequency'), 'monthly');
  assert.equal(params.get('count'), '3');
});

test('stale responses cannot replace a newer preview', async t => {
  let finish;
  t.mock.method(globalThis, 'fetch', () => new Promise(resolve => { finish = resolve; }));
  const { preview, output, form, status } = fixture();
  preview.update();
  await delay(280);
  form.elements.frequency.value = 'none';
  preview.update();
  finish({ ok: true, json: async () => ({ last_date: '2032-05-31' }) });
  await delay(10);
  assert.equal(output.value, '');
  assert.equal(status.textContent, '');
});

test('invalid inputs and server errors are visible rather than stale dates', async t => {
  t.mock.method(globalThis, 'fetch', async () => ({
    ok: false, json: async () => ({ error: 'Das Enddatum liegt vor dem Beginn.' }),
  }));
  const { preview, output, form, status } = fixture();
  form.elements.count.value = '';
  preview.update();
  assert.match(status.textContent, /vervollständige/);
  form.elements.count.value = '2';
  preview.update();
  await delay(310);
  assert.equal(output.value, '');
  assert.equal(status.textContent, 'Das Enddatum liegt vor dem Beginn.');
});

test('changing a relevant input requests a new preview with the editing scope', async t => {
  let url;
  t.mock.method(globalThis, 'fetch', async value => {
    url = value;
    return { ok: true, json: async () => ({ last_date: '2034-03-05' }) };
  });
  const { form, output, preview } = fixture();
  form.dataset.mode = 'request-edit';
  form.elements.occurrence_id.value = '42';
  form.elements.scope.value = 'all';
  form.elements.count.value = '4';
  const event = new Event('input');
  Object.defineProperty(event, 'target', { value: { matches: selector => selector.includes('[data-booking-end-date]') } });
  form.dispatchEvent(event);
  await delay(310);
  assert.equal(output.value, '05.03.2034');
  const params = new URL(url, 'http://localhost').searchParams;
  assert.equal(params.get('mode'), 'request-edit');
  assert.equal(params.get('scope'), 'all');
  assert.equal(params.get('occurrence_id'), '42');
  form.elements.frequency.value = 'none';
  preview.update();
});
