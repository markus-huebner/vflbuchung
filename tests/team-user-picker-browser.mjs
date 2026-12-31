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
echo App\\Views::teams([
    ['id' => 7, 'name' => 'U19', 'is_active' => 1, 'spielplus_matches' => 0, 'official_referee' => 1],
    ['id' => 8, 'name' => 'U17', 'is_active' => 1, 'spielplus_matches' => 0, 'official_referee' => 0],
], $users, [], 'csrf', '', [], '', [
    8 => ['name' => 'Wiederhergestellt', 'is_active' => '1',
        'spielplus_matches' => false, 'official_referee' => false],
]);
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const restorePhp = `
require '/var/www/app/www/vendor/autoload.php';
echo App\\Views::teams([], [], [], 'csrf', '', [], '', [
    'new-2' => ['name' => 'Erste', 'is_active' => '1', 'spielplus_matches' => true, 'official_referee' => false],
    'new-4' => ['name' => 'Zweite', 'is_active' => '0', 'spielplus_matches' => false, 'official_referee' => true],
]);
`;
const restoredHtml = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', restorePhp], { encoding: 'utf8' });
const css = readFileSync('www/assets/build/app.css', 'utf8');
const module = Buffer.from(readFileSync('www/assets/js/team-user-picker.mjs', 'utf8')).toString('base64');
const app = readFileSync('www/assets/js/app.js', 'utf8');
const inlineScript = app.slice(app.indexOf('function initTeamInlineForms() {'), app.indexOf('function initResourceOrdering() {'));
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
    const dirty = await evaluate(`(() => {
      ${inlineScript}
      initTeamInlineForms();
      const buttons = [...document.querySelectorAll('[data-teams-save]')];
      const row = document.querySelector('[data-resource-id="7"]');
      const restored = document.querySelector('[data-resource-id="8"]');
      const added = document.querySelector('[data-team-new]');
      const disabled = () => buttons.every(button => button.disabled);
      const enabled = () => buttons.every(button => !button.disabled);
      const initial = buttons.length === 2 && enabled();
      restored.querySelector('[data-team-field="name"]').value = 'U17';
      restored.querySelector('[data-team-field="name"]').dispatchEvent(new Event('input'));
      const restoredReset = disabled();
      const checkFields = target => ['name', 'spielplus_matches', 'official_referee', 'is_active'].map(name => {
        const field = target.querySelector('[data-team-field="' + name + '"]');
        const original = field.type === 'checkbox' ? field.checked : field.value;
        if (field.type === 'checkbox') field.checked = !original;
        else field.value = name === 'name' ? 'Anderer Name' : '0';
        field.dispatchEvent(new Event('input'));
        const changed = enabled();
        if (field.type === 'checkbox') field.checked = original;
        else field.value = original;
        field.dispatchEvent(new Event('change'));
        return changed && disabled();
      });
      const checks = checkFields(row);
      const newChecks = checkFields(added);
      return { initial, checks, restoredReset, newChecks,
        dialogFields: [...document.querySelector('#team-edit-form').elements]
          .filter(field => field.name).map(field => field.name) };
    })()`);
    assert.equal(dirty.initial, true, `${width}px: restored values must be compared with saved values`);
    assert.deepEqual(dirty.checks, [true, true, true, true], `${width}px: changes and reversals must update both buttons`);
    assert.equal(dirty.restoredReset, true);
    assert.deepEqual(dirty.newChecks, [true, true, true, true], `${width}px: new team fields must update both buttons`);
    assert.ok(dirty.dialogFields.every(name => ['_csrf', 'id', 'user_ids[]'].includes(name)));
    const inline = await evaluate(`(() => {
      const headings = [...document.querySelectorAll('.resource-management-table th')].map(th => th.textContent);
      const edit = document.querySelector('[data-resource-id="7"]');
      const added = document.querySelector('[data-team-new]');
      const set = (row, name, value) => {
        const field = row.querySelector('[data-team-field="' + name + '"]');
        if (field.type === 'checkbox') field.checked = value;
        else field.value = value;
        field.dispatchEvent(new Event('input'));
      };
      set(edit, 'name', 'U19 geändert');
      set(edit, 'spielplus_matches', true);
      set(edit, 'official_referee', false);
      set(edit, 'is_active', '0');
      set(added, 'name', 'U15');
      set(added, 'official_referee', true);
      const second = [...document.querySelectorAll('[data-team-new]')].at(-1);
      set(second, 'name', 'U13');
      set(second, 'spielplus_matches', true);
      const form = document.querySelector('#teams-table-form');
      const blank = [...document.querySelectorAll('[data-team-new]')].at(-1);
      set(blank, 'official_referee', true);
      const blankRequiresName = !form.checkValidity();
      set(blank, 'official_referee', false);
      const valid = form.checkValidity();
      const rightAligned = [...document.querySelectorAll('[data-teams-save]')]
        .every(button => Math.abs(button.getBoundingClientRect().right - button.parentElement.getBoundingClientRect().right) < 1);
      form.dispatchEvent(new Event('submit', { cancelable: true }));
      return {
        headings: headings.slice(0, 4),
        submitted: Object.fromEntries(new FormData(form)),
        valid, blankRequiresName, rightAligned, rows: document.querySelectorAll('[data-team-new]').length,
      };
    })()`);
    assert.deepEqual(inline.headings, ['Name', 'Spiele in SpielPlus', 'Schiedsrichter ansetzen', 'Status']);
    assert.deepEqual(inline.submitted, {
      _csrf: 'csrf', 'teams[7][name]': 'U19 geändert', 'teams[7][spielplus_matches]': '1',
      'teams[7][is_active]': '0', 'teams[new-0][name]': 'U15',
      'teams[new-0][official_referee]': '1', 'teams[new-0][is_active]': '1',
      'teams[new-1][name]': 'U13', 'teams[new-1][spielplus_matches]': '1', 'teams[new-1][is_active]': '1',
    });
    assert.equal(inline.valid, true);
    assert.equal(inline.blankRequiresName, true);
    assert.equal(inline.rightAligned, true);
    assert.ok(inline.rows >= 3);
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
  await command('Page.setDocumentContent', {
    frameId: frameTree.frame.id, html: `<!doctype html>${restoredHtml}`,
  });
  const restored = await evaluate(`(() => {
    ${inlineScript}
    initTeamInlineForms();
    const rows = [...document.querySelectorAll('[data-team-new]')];
    const fields = row => Object.fromEntries([...row.querySelectorAll('[data-team-field]')].map(field => [
      field.dataset.teamField, field.type === 'checkbox' ? field.checked : field.value,
    ]));
    const last = rows.at(-1).querySelector('[data-team-field="name"]');
    last.value = 'Dritte';
    last.dispatchEvent(new Event('input'));
    return { values: rows.slice(0, 2).map(fields), count: document.querySelectorAll('[data-team-new]').length,
      enabled: [...document.querySelectorAll('[data-teams-save]')].every(button => !button.disabled) };
  })()`);
  assert.deepEqual(restored.values, [
    { name: 'Erste', spielplus_matches: true, official_referee: false, is_active: '1' },
    { name: 'Zweite', spielplus_matches: false, official_referee: true, is_active: '0' },
  ]);
  assert.equal(restored.count, 4);
  assert.equal(restored.enabled, true);
  console.log('Team picker browser checks passed.');
} finally {
  ws?.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await once(chrome, 'exit');
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
