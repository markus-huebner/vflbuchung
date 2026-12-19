import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';

const php = `
require '/var/www/app/www/vendor/autoload.php';
$teams = [['id' => 1, 'name' => 'U19', 'is_active' => 1], ['id' => 2, 'name' => 'U15', 'is_active' => 1],
    ['id' => 3, 'name' => 'U13', 'is_active' => 0]];
echo App\\Views::calendar(['role' => 'manager', 'teams' => $teams, 'assigned_teams' => []], 'csrf', []);
echo App\\Views::profile(['name' => 'Trainer', 'teams' => $teams, 'assigned_teams' => [$teams[0], $teams[2]]], 'csrf');
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const css = readFileSync('www/assets/build/app.css', 'utf8');
const bundle = readFileSync('www/assets/build/app.js', 'utf8');
const profile = await mkdtemp(join(tmpdir(), 'vfl-booking-team-'));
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
  for (const width of [320, 1000]) {
    const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
    const command = (method, params) => send(method, params, sessionId);
    await command('Page.enable');
    await command('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: width < 700 });
    const { frameTree } = await command('Page.getFrameTree');
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>${html}`,
    });
    const evaluate = async expression => {
      const response = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
      if (response.exceptionDetails) throw new Error(response.exceptionDetails.exception?.description || response.exceptionDetails.text);
      return response.result.value;
    };
    await evaluate(`(() => {
      Object.defineProperty(window, 'sessionStorage', { value: { getItem: () => null, setItem() {} } });
      window.VereinApp = { role: 'manager', isLoggedIn: true, bookingTypes: [] };
      const start = new Date(); start.setHours(10, 0, 0, 0);
      const end = new Date(start.getTime() + 90 * 60000);
      const resource = { id: 1, name: 'Platz 1', type: 'pitch', is_active: 1 };
      const event = {
        assignment_id: 1, occurrence_id: 42, group_id: 1, resource_id: 1, resource_name: 'Platz 1',
        resource_type: 'pitch', event_type: 'match', event_type_name: 'Spiel', team_name: 'U19',
        opponent: 'Gäste', title: 'Hinweis', start: start.toISOString(), end: end.toISOString(),
        game_start_time: '10:30:00', status: 'confirmed', occurrence_status: 'confirmed',
      };
      const details = {
        ...event, resource_mode: 'pitch', resource_ids: [1], resources: [resource], cabin_ids: [],
        cabins_detail: [], private_notes: '', recurrence_rule: null, scope_counts: { one: 1, future: 1, all: 1 },
      };
      window.fetch = async (url, options = {}) => {
        if (url.includes('api=resources')) return Response.json({ resources: [resource] });
        if (url.includes('api=events')) return Response.json([event]);
        if (url.includes('api=booking-details')) return Response.json(details);
        if (url.includes('api=booking-edit')) {
          window.savedBooking = Object.fromEntries(options.body.entries());
          return Response.json({ updated: 1, mail_errors: [] });
        }
        throw new Error('Unexpected request: ' + url);
      };
    })()`);
    await evaluate(`eval(${JSON.stringify(bundle)})`);
    const result = await evaluate(`(async () => {
      const waitFor = async predicate => {
        for (let i = 0; i < 80; i++) {
          const value = predicate();
          if (value) return value;
          await new Promise(resolve => setTimeout(resolve, 25));
        }
        throw new Error('Expected booking element did not appear');
      };
      const card = await waitFor(() => document.querySelector('.booking-card'));
      const displayed = card.querySelector('.booking-title').textContent;
      document.querySelector('[data-booking-option][data-resource-mode="pitch"]').click();
      const form = document.querySelector('#booking-form');
      form.elements.event_type.value = 'match';
      form.elements.event_type.dispatchEvent(new Event('change', { bubbles: true }));
      form.elements.team_id.value = '1';
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      const createState = {
        opponentRequired: form.elements.opponent.required,
        noteRequired: form.elements.combined_title.required,
        visible: !form.querySelector('[data-booking-team]').hidden,
      };
      document.querySelector('#booking-dialog').close();
      card.click();
      document.querySelector('[data-edit-event]').click();
      await waitFor(() => document.querySelector('#booking-dialog').open);
      const selectedTeam = form.elements.team_id.value;
      const editNote = form.elements.combined_title.value;
      const teamVisible = !form.querySelector('[data-booking-team]').hidden;
      const categoryRect = document.querySelector('#booking-event-type-choice').getBoundingClientRect();
      const teamRect = form.querySelector('[data-booking-team]').getBoundingClientRect();
      const opponentRect = form.querySelector('[data-booking-opponent]').getBoundingClientRect();
      form.elements.team_id.value = '2';
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      form.elements.opponent.value = '';
      form.elements.combined_title.value = 'Neuer Hinweis';
      form.requestSubmit();
      await waitFor(() => window.savedBooking);
      return {
        displayed, createState, selectedTeam, editNote, teamVisible,
        sameRow: categoryRect.top === teamRect.top && teamRect.top === opponentRect.top,
        fits: document.querySelector('#booking-dialog').getBoundingClientRect().right <= innerWidth,
        saved: { team: savedBooking.team_id, opponent: savedBooking.opponent, title: savedBooking.title },
      };
    })()`);
    assert.equal(result.displayed, 'U19 / Gäste\nHinweis');
    assert.deepEqual(result.createState, { opponentRequired: false, noteRequired: false, visible: true });
    assert.equal(result.selectedTeam, '1');
    assert.equal(result.editNote, 'Hinweis');
    assert.equal(result.teamVisible, true);
    assert.equal(result.sameRow, width >= 768);
    assert.equal(result.fits, true);
    assert.deepEqual(result.saved, { team: '2', opponent: '', title: 'Neuer Hinweis' });
    const profileResult = await evaluate(`(async () => {
      const dialog = document.querySelector('#own-profile-dialog');
      const form = dialog.querySelector('form');
      const rows = dialog.querySelector('[data-profile-team-rows]');
      const picker = dialog.querySelector('[data-profile-team-controls]');
      const values = () => new FormData(form).getAll('team_ids[]');
      const change = (select, value) => {
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
      };
      dialog.showModal();
      const initial = values();
      const emailBeforeTeams = Boolean(form.querySelector('#profile-email').compareDocumentPosition(picker) & Node.DOCUMENT_POSITION_FOLLOWING);
      const initialRows = [...rows.querySelectorAll('select')].map(select => ({
        value: select.value, text: select.selectedOptions[0].textContent,
      }));
      const firstRow = rows.firstElementChild;
      const selectRect = firstRow.querySelector('select').getBoundingClientRect();
      const removeRect = firstRow.querySelector('button').getBoundingClientRect();
      firstRow.querySelector('button').click();
      const afterRemove = values();
      picker.querySelector('[data-profile-team-add]').click();
      const added = rows.lastElementChild.querySelector('select');
      const blankInvalid = !form.checkValidity();
      change(added, '2');
      const selectedValid = form.checkValidity();
      const afterAdd = values();
      change(added, '3');
      const duplicate = {
        value: added.value,
        message: picker.querySelector('[data-profile-team-error]').textContent,
        hidden: picker.querySelector('[data-profile-team-error]').hidden,
        values: values(),
      };
      const closed = new Promise(resolve => dialog.addEventListener('close', resolve, { once: true }));
      dialog.close();
      await closed;
      dialog.showModal();
      const restored = values();
      const restoredRows = [...rows.querySelectorAll('select')].map(select => select.value);
      rows.querySelectorAll('button').forEach(button => button.click());
      const empty = values();
      picker.querySelector('[data-profile-team-add]').click();
      const blank = values();
      const emptyRowInvalid = !form.checkValidity();
      return { initial, initialRows, afterRemove, afterAdd, duplicate, restored, restoredRows, empty, blank,
        emailBeforeTeams, blankInvalid, selectedValid, emptyRowInvalid,
        sameRow: selectRect.top === removeRect.top && selectRect.right <= removeRect.left,
        fits: dialog.getBoundingClientRect().right <= innerWidth };
    })()`);
    assert.deepEqual(profileResult.initial, ['1', '3']);
    assert.deepEqual(profileResult.initialRows, [{ value: '1', text: 'U19' }, { value: '3', text: 'U13 (inaktiv)' }]);
    assert.deepEqual(profileResult.afterRemove, ['3']);
    assert.deepEqual(profileResult.afterAdd, ['2', '3']);
    assert.deepEqual(profileResult.duplicate, { value: '2', message: 'Diese Mannschaft ist bereits ausgewählt.', hidden: false, values: ['2', '3'] });
    assert.deepEqual(profileResult.restored, ['1', '3']);
    assert.deepEqual(profileResult.restoredRows, ['1', '3']);
    assert.deepEqual(profileResult.empty, []);
    assert.deepEqual(profileResult.blank, []);
    assert.equal(profileResult.emailBeforeTeams, true);
    assert.equal(profileResult.blankInvalid, true);
    assert.equal(profileResult.selectedValid, true);
    assert.equal(profileResult.emptyRowInvalid, true);
    assert.equal(profileResult.sameRow, true);
    assert.equal(profileResult.fits, true);
    await send('Target.closeTarget', { targetId });
  }
  console.log('Booking team browser checks passed.');
} finally {
  ws?.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await once(chrome, 'exit');
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
