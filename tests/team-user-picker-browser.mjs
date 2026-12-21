import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';

const php = `
require '/var/www/app/www/vendor/autoload.php';
$users = [];
for ($i = 1; $i <= 50; $i++) {
    $users[] = ['id' => $i, 'name' => 'Person ' . $i, 'username' => 'trainer' . $i];
}
echo App\\Views::teams([], $users, [], 'csrf');
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const css = readFileSync('www/htdocs/assets/build/app.css', 'utf8');
const module = Buffer.from(readFileSync('www/htdocs/assets/js/team-user-picker.mjs', 'utf8')).toString('base64');
const profile = await mkdtemp(join(tmpdir(), 'vfl-team-picker-'));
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
      if (match) {
        clearTimeout(timeout);
        resolve(match[1]);
      }
    });
    chrome.once('error', reject);
  });
  ws = new WebSocket(endpoint);
  await once(ws, 'open');
  let nextId = 0;
  const pending = new Map();
  ws.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    const request = pending.get(message.id);
    if (!request) return;
    pending.delete(message.id);
    if (message.error) request.reject(new Error(JSON.stringify(message.error)));
    else request.resolve(message.result);
  });
  const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++nextId;
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const command = (method, params) => send(method, params, sessionId);
  await command('Page.enable');
  const { frameTree } = await command('Page.getFrameTree');
  const evaluate = async expression => {
    const response = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (response.exceptionDetails) throw new Error(response.exceptionDetails.text);
    return response.result.value;
  };
  for (const width of [320, 760]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 700, deviceScaleFactor: 1, mobile: width < 700 });
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>${html}`,
    });
    const result = await evaluate(`(async () => {
      const dialog = document.querySelector('#team-create-dialog');
      dialog.showModal();
      const picker = dialog.querySelector('[data-team-user-picker]');
      (await import('data:text/javascript;base64,${module}')).initTeamUserPicker(picker);
      const list = picker.querySelector('[data-team-user-list]');
      const scrollable = list.scrollHeight > list.clientHeight;
      const firstRow = picker.querySelector('label[for="team-create-user-1"]');
      firstRow.click();
      firstRow.click();
      const deselected = !picker.querySelector('#team-create-user-1').checked;
      firstRow.click();
      const search = picker.querySelector('[data-team-user-search]');
      search.value = 'trainer50';
      search.dispatchEvent(new Event('input'));
      picker.querySelector('label[for="team-create-user-50"]').click();
      const values = new FormData(dialog.querySelector('form')).getAll('user_ids[]');
      const count = picker.querySelector('[data-team-user-count]').textContent;
      const rect = dialog.getBoundingClientRect();
      return { scrollable, deselected, values, count, fits: rect.left >= 0 && rect.right <= innerWidth,
        horizontalOverflow: document.documentElement.scrollWidth > innerWidth };
    })()`);
    assert.equal(result.scrollable, true, `${width}px: long lists must scroll`);
    assert.equal(result.deselected, true, `${width}px: clicking the row twice must deselect the person`);
    assert.deepEqual(result.values, ['1', '50'], `${width}px: filtered selections must be submitted`);
    assert.equal(result.count, '2 zugeordnet · 1 angezeigt');
    assert.equal(result.fits, true, `${width}px: dialog must fit the viewport`);
    assert.equal(result.horizontalOverflow, false, `${width}px: page must not overflow horizontally`);
  }
  console.log('Team picker browser checks passed.');
} finally {
  ws?.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await once(chrome, 'exit');
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
