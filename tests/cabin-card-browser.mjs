import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';

const source = readFileSync(new URL('../www/assets/js/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../www/assets/css/app.css', import.meta.url), 'utf8');
const functions = source.slice(source.indexOf('function bookingDisplayTitle('), source.indexOf('function renderPrintCabinTable('))
  + source.slice(source.indexOf('function isRecurring('), source.indexOf('function calendarResources()'))
  + source.slice(source.indexOf('function fitCabinText('), source.indexOf('function renderResourceDay('));
const profile = await mkdtemp(join(tmpdir(), 'vfl-cabin-card-'));
const chrome = spawn('C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', [
  '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`,
  '--no-first-run', '--no-default-browser-check', 'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'] });
let ws;
try {
  const endpoint = await new Promise((resolve, reject) => {
    let output = '';
    const timeout = setTimeout(() => reject(new Error('Chrome startup timeout')), 20000);
    chrome.stderr.on('data', data => {
      output += data;
      const match = output.match(/DevTools listening on (ws:\/\/[^\s]+)/);
      if (match) { clearTimeout(timeout); resolve(match[1]); }
    });
    chrome.once('error', reject);
  });
  ws = new WebSocket(endpoint);
  await once(ws, 'open');
  let nextId = 0;
  const pending = new Map();
  ws.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (!message.id || !pending.has(message.id)) return;
    const { resolve, reject } = pending.get(message.id);
    pending.delete(message.id);
    if (message.error) reject(new Error(JSON.stringify(message.error)));
    else resolve(message.result);
  });
  const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++nextId;
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const evaluate = async expression => {
    const result = await send('Runtime.evaluate', { expression, returnByValue: true }, sessionId);
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || 'Evaluation failed');
    return result.result.value;
  };
  await evaluate(`
    document.head.appendChild(Object.assign(document.createElement('style'), { textContent: ${JSON.stringify(styles)} }));
    const state = { resourceType: 'pitch' };
    const bookingTypeInfo = () => ({ name: 'Training' });
    ${functions}
    const card = document.createElement('div');
    card.className = 'booking-card resource-event';
    card.style.width = '200px';
    card.style.height = '200px';
    document.body.append(card);
    fillBookingCard(card, {
      event_type: 'training', title: 'Training', cabins: 'Kabine 1, Kabine 2, Kabine 3',
      start: '2026-01-01T12:00:00Z', end: '2026-01-01T13:00:00Z',
      cabins_detail: [{ name: 'Kabine 1', label: 'Heim' }, { name: 'Kabine 2', label: 'Gast' }, { name: 'Kabine 3', label: '' }],
    });
    function inspect() {
      fitCabinText(card);
      const details = card.querySelector('.booking-cabin-text');
      const fallback = card.querySelector('.booking-cabin');
      return {
        details: getComputedStyle(details).display,
        fallback: getComputedStyle(fallback).display,
        text: details.innerText,
        label: card.getAttribute('aria-label'),
        height: details.getBoundingClientRect().height,
      };
    }
  `);
  const expanded = await evaluate('inspect()');
  assert.equal(expanded.details, 'block');
  assert.equal(expanded.fallback, 'none');
  assert.equal(expanded.text, 'Kabine 1: Heim\nKabine 2: Gast\nKabine 3');
  assert.equal((expanded.label.match(/Kabine 1/g) || []).length, 1);
  const narrow = await evaluate("card.style.width = '80px'; inspect()");
  assert.equal(narrow.details, 'none');
  assert.equal(narrow.fallback, 'block');
  const short = await evaluate("card.style.width = '200px'; card.style.height = '45px'; inspect()");
  assert.equal(short.details, 'none');
  assert.equal(short.fallback, 'block');
  const restored = await evaluate("card.style.height = '200px'; inspect()");
  assert.equal(restored.details, 'block');
  assert.equal(restored.fallback, 'none');
} finally {
  ws?.close();
  const exited = once(chrome, 'exit');
  chrome.kill();
  await exited;
  await rm(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
}
