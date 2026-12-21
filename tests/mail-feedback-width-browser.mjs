import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { mkdtemp, rm } from 'node:fs/promises';
import { once } from 'node:events';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const css = readFileSync(new URL('../www/htdocs/assets/css/app.css', import.meta.url), 'utf8');
const profile = await mkdtemp(join(tmpdir(), 'vfl-feedback-width-'));
const chrome = spawn('C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', [
  '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`,
  '--no-first-run', '--no-default-browser-check', 'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'] });
let ws;
try {
  const endpoint = await new Promise((resolve, reject) => {
    let output = '';
    const timer = setTimeout(() => reject(new Error('Chrome startup timeout')), 20000);
    chrome.stderr.on('data', data => {
      output += data;
      const match = output.match(/DevTools listening on (ws:\/\/[^\s]+)/);
      if (match) { clearTimeout(timer); resolve(match[1]); }
    });
    chrome.once('error', reject);
  });
  ws = new WebSocket(endpoint);
  await once(ws, 'open');
  let id = 0;
  const pending = new Map();
  ws.addEventListener('message', ({ data }) => {
    const result = JSON.parse(data);
    if (!pending.has(result.id)) return;
    const { resolve, reject } = pending.get(result.id);
    pending.delete(result.id);
    result.error ? reject(new Error(JSON.stringify(result.error))) : resolve(result.result);
  });
  const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const requestId = ++id;
    pending.set(requestId, { resolve, reject });
    ws.send(JSON.stringify({ id: requestId, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const evaluate = async expression => {
    const response = await send('Runtime.evaluate', { expression, returnByValue: true }, sessionId);
    if (response.exceptionDetails) throw new Error(response.exceptionDetails.text);
    return response.result.value;
  };
  await evaluate(`
    document.head.appendChild(Object.assign(document.createElement('style'), {textContent: ${JSON.stringify(css)}}));
    document.body.innerHTML = '<dialog id="mail-feedback-dialog"><div class="dialog-body mail-feedback-body"><span class="mail-feedback-spinner"></span><h2>Bitte warten</h2><p>Bitte warten, die Aktion wird verarbeitet.</p></div></dialog>';
    document.querySelector('dialog').showModal();
  `);
  for (const width of [320, 390, 768, 1440]) {
    await send('Emulation.setDeviceMetricsOverride', {
      width, height: 900, deviceScaleFactor: 1, mobile: false,
    }, sessionId);
    for (const text of ['Bitte warten, die Aktion wird verarbeitet.', 'Die Buchungsanfrage wurde erfolgreich bearbeitet.']) {
      const measured = await evaluate(`(() => {
        const dialog = document.querySelector('dialog');
        dialog.querySelector('p').textContent = ${JSON.stringify(text)};
        const rect = dialog.getBoundingClientRect();
        return { width: rect.width, viewport: innerWidth, scroll: dialog.scrollWidth, client: dialog.clientWidth };
      })()`);
      assert.ok(Math.abs(measured.width - width * 2 / 3) < 0.1, JSON.stringify(measured));
      assert.ok(measured.scroll <= measured.client, JSON.stringify(measured));
    }
  }
} finally {
  ws?.close();
  const exited = once(chrome, 'exit');
  chrome.kill();
  await exited;
  await rm(profile, { recursive: true, force: true });
}
