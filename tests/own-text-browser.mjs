import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const php = `
require '/var/www/app/www/vendor/autoload.php';
$teams = [['id' => 1, 'name' => 'U19', 'is_active' => 1], ['id' => 2, 'name' => 'U15', 'is_active' => 1]];
echo App\\Views::calendar(['id' => 7, 'role' => 'trainer', 'teams' => $teams, 'assigned_teams' => $teams], 'csrf', []);
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const css = readFileSync('www/htdocs/assets/build/app.css', 'utf8');
const bundle = readFileSync('www/htdocs/assets/build/app.js', 'utf8');
const profile = await mkdtemp(join(tmpdir(), 'vfl-own-text-'));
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
    chrome.once('error', error => { clearTimeout(timer); reject(error); });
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
    const timer = setTimeout(() => { pending.delete(id); reject(new Error(`CDP timeout: ${method}`)); }, 20000);
    pending.set(id, {
      resolve: value => { clearTimeout(timer); resolve(value); },
      reject: error => { clearTimeout(timer); reject(error); },
    });
    ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
  });

  for (const [type, team] of [['training', 'U19'], ['match', 'U19'], ['bus', 'U19'], ['training', 'Alte Mannschaft'], ['training', '']]) {
    const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
    const command = (method, params = {}) => send(method, params, sessionId);
    const evaluate = async expression => {
      const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
      if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || 'Evaluation failed');
      return result.result.value;
    };
    await command('Page.enable');
    await command('Runtime.enable');
    const { frameTree } = await command('Page.getFrameTree');
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>${html}`,
    });
    await evaluate(`(() => {
      Object.defineProperty(window, 'sessionStorage', { value: {
        getItem: key => key === 'vflbuchung:calendar-resource-type' ? '${type === 'bus' ? 'bus' : 'pitch'}' : null,
        setItem() {},
      } });
      window.VereinApp = { role: 'trainer', isLoggedIn: true, bookingTypes: [] };
      const start = new Date(); start.setHours(10, 0, 0, 0);
      const end = new Date(start.getTime() + 90 * 60000);
      const resource = { id: 1, name: '${type === 'bus' ? 'Bus 1' : 'Platz 1'}', type: '${type === 'bus' ? 'bus' : 'pitch'}', is_active: 1 };
      const event = { assignment_id: 1, occurrence_id: 41, group_id: 1, resource_id: 1,
        resource_name: resource.name, resource_type: resource.type, event_type: '${type}',
        title: 'Hinweis – mit Trenner', team_name: ${JSON.stringify(team)}, opponent: '${type === 'match' ? 'Altgegner' : ''}',
        start: start.toISOString(), end: end.toISOString(), status: 'confirmed', occurrence_status: 'confirmed',
        private_notes: 'Notiz', recurrence_rule: null, cabins_detail: [], can_edit_own_text: true };
      window.fetch = async url => {
        if (url.includes('api=resources')) return Response.json({ resources: [resource] });
        if (url.includes('api=events')) return Response.json([event]);
        throw new Error('Unexpected request: ' + url);
      };
    })()`);
    await evaluate(`eval(${JSON.stringify(bundle)})`);
    const result = await evaluate(`(async () => {
      for (let attempt = 0; attempt < 100 && !document.querySelector('.booking-card'); attempt++) {
        await new Promise(resolve => setTimeout(resolve, 25));
      }
      document.querySelector('.booking-card').click();
      document.querySelector('[data-edit-own-text]').click();
      const form = document.querySelector('#own-text-form');
      const input = form.elements.combined_title;
      const initial = {
        team: form.elements.team_id.value,
        note: input.value,
        label: form.querySelector('label[for="own-text-title"]').textContent,
        opponentVisible: !form.querySelector('[data-own-text-opponent]').hidden,
        opponent: form.elements.opponent.value,
        teamRequired: form.elements.team_id.required,
      };
      form.elements.team_id.value = '';
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      const missingTeamRejected = !form.elements.team_id.checkValidity();
      form.elements.team_id.value = ${JSON.stringify(team === 'Alte Mannschaft' ? 'existing' : team === '' ? '' : '2')};
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      input.value = '   ';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      const blankRejected = !input.checkValidity();
      input.value = 'Neuer – Hinweis';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      if (!form.elements.opponent.disabled) form.elements.opponent.value = 'Neuer Gegner';
      form.addEventListener('submit', event => { event.preventDefault(); window.saved = Object.fromEntries(new FormData(form)); });
      form.requestSubmit();
      return { initial, missingTeamRejected, blankRejected, saved: window.saved };
    })()`);
    assert.deepEqual(result.initial, {
      team: team === 'Alte Mannschaft' ? 'existing' : team === '' ? '' : '1',
      note: 'Hinweis – mit Trenner',
      label: type === 'bus' ? 'Fahrtzweck' : 'Hinweis',
      opponentVisible: type === 'match',
      opponent: type === 'match' ? 'Altgegner' : '',
      teamRequired: team !== '',
    });
    assert.equal(result.missingTeamRejected, team !== '');
    assert.equal(result.blankRejected, type === 'bus' || team === '');
    assert.equal(result.saved.structured_text, '1');
    assert.equal(result.saved.team_id, team === 'Alte Mannschaft' ? 'existing' : team === '' ? '' : '2');
    assert.equal(result.saved.team_name, team === 'Alte Mannschaft' ? team : team === '' ? '' : 'U15');
    assert.equal(result.saved.title, 'Neuer – Hinweis');
    assert.equal(result.saved.original_title, 'Hinweis – mit Trenner');
    assert.equal(result.saved.original_team_name, team);
    assert.equal(result.saved.original_opponent, type === 'match' ? 'Altgegner' : '');
    assert.equal(result.saved.opponent, type === 'match' ? 'Neuer Gegner' : undefined);
    await send('Target.closeTarget', { targetId });
  }
  await send('Browser.close');
} finally {
  ws?.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await Promise.race([once(chrome, 'exit'), new Promise(resolve => setTimeout(resolve, 3000))]);
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
}
