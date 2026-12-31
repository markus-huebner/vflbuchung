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
$users = [
  ['id' => 101, 'name' => 'Admin', 'username' => 'admin', 'email' => 'admin@example.test', 'role' => 'admin',
   'status' => 'active', 'has_password' => 1, 'team_name' => 'U19, U13', 'team_ids' => [1, 3], 'booking_notifications_enabled' => 1],
  ['id' => 102, 'name' => 'Trainer', 'username' => 'trainer', 'email' => 'trainer@example.test', 'role' => 'trainer',
   'status' => 'active', 'has_password' => 1, 'team_name' => 'U15', 'team_ids' => [2], 'booking_notifications_enabled' => 0],
  ['id' => 103, 'name' => 'Ohne Team', 'username' => 'empty', 'email' => '', 'role' => 'trainer',
   'status' => 'inactive', 'has_password' => 0, 'team_name' => '', 'team_ids' => [], 'booking_notifications_enabled' => 1],
];
echo App\\Views::users($users, 'csrf', 101, '', '', $teams);
echo App\\Views::functionalSettings('spielplus', [
    'spielplus_contact_name' => '', 'spielplus_contact_email' => '',
    'import_young' => 90,
    'import_other' => 120, 'import_warmup' => 60,
], 'csrf');
echo (new ReflectionMethod(App\\Views::class, 'actionConfirmationDialog'))->invoke(null);
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const digestDashboard = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r',
  `require '/var/www/app/www/vendor/autoload.php'; echo App\\Views::dashboard(['role' => 'manager'], [], 'csrf', embedded: true);`,
], { encoding: 'utf8' });
const emptyDigestDashboard = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r',
  `require '/var/www/app/www/vendor/autoload.php'; echo App\\Views::dashboard(['role' => 'manager'], [], 'csrf', embedded: true);`,
], { encoding: 'utf8' });
const mailPage = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r',
  `require '/var/www/app/www/vendor/autoload.php'; echo App\\Views::bookingMails([], ['items' => [], 'page' => 1, 'page_count' => 1], 1, 0, 'csrf');`,
], { encoding: 'utf8' });
const testHtml = `${html}<div id="mail-page-test" hidden>${mailPage}</div>`;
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
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>${testHtml}`,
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
      const vehicles = [
        { id: 2, name: 'Bus 1', type: 'bus', is_active: 1 },
        { id: 3, name: 'Bus 2', type: 'bus', is_active: 1 },
      ];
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
      window.mockBookingDetails = details;
      window.mockRequestDetails = details;
      window.setInterval = (callback, delay) => {
        if (delay === 30000) window.mailCountPoll = callback;
        return 0;
      };
      window.fetch = async (url, options = {}) => {
        if (url.includes('api=mail-count')) {
          return Response.json({ pending_mail_count: window.digestPending ? 1 : 0 });
        }
        if (url.includes('api=resources')) return Response.json({ resources: [resource, ...vehicles] });
        if (url.includes('api=events')) return Response.json([event]);
        if (url.includes('api=booking-details')) return Response.json(window.mockBookingDetails);
        if (url.includes('api=request-details')) return Response.json(window.mockRequestDetails);
        if (url.includes('api=recurrence-preview')) return Response.json({ last_date: '2028-07-31' });
        if (url.includes('api=booking-notifications-preview')) {
          await new Promise(resolve => setTimeout(resolve, 20));
          if (window.previewMode === 'error') return Response.json({ error: 'Vorschau nicht verfügbar.' }, { status: 500 });
          if (window.previewMode === 'empty') return Response.json({ emails: [] });
          return Response.json({ emails: [{
            recipient_name: 'Trainer <Test>', recipient_email: 'trainer@example.test', subject: 'Buchungsübersicht',
            scheduled_at: '20.12.2026, 16:00',
            body: 'Hallo Trainer! Kategorie: Spiel / U12-1. Hinweis: <Test>',
          }, {
            recipient_name: 'Verwalter', recipient_email: 'manager@example.test', subject: 'Neue Anfrage',
            scheduled_at: '21.12.2026, 00:00',
            body: 'Die Anfrage wartet auf Bearbeitung.',
          }] });
        }
        if (url.includes('api=request-dashboard')) {
          window.dashboardRefreshes = (window.dashboardRefreshes || 0) + 1;
          return Response.json({ html: window.digestPending ? ${JSON.stringify(digestDashboard)} : ${JSON.stringify(emptyDigestDashboard)} });
        }
        if (url.includes('api=booking-edit')) {
          window.savedBooking = Object.fromEntries(options.body.entries());
          return Response.json({ updated: 1, mail_errors: [] });
        }
        if (url.includes('api=booking-create')) {
          window.savedVehicle = Object.fromEntries(options.body.entries());
          window.digestPending = true;
          return Response.json({ pending: false, mail_errors: [] });
        }
        throw new Error('Unexpected request: ' + url);
      };
    })()`);
    await evaluate(`eval(${JSON.stringify(bundle)})`);
    const resetConfirmation = await evaluate(`(() => {
      const form = document.querySelector('form[data-confirm-action="spielplus-reset"]');
      const dialog = document.querySelector('#action-confirm-dialog');
      let submissions = 0;
      const capture = event => {
        if (event.target === form && !event.defaultPrevented) {
          submissions++;
          event.preventDefault();
        }
      };
      document.addEventListener('submit', capture);
      form.requestSubmit();
      const opened = dialog.open;
      const title = dialog.querySelector('[data-confirm-title]').textContent;
      const message = dialog.querySelector('[data-confirm-message]').textContent;
      dialog.querySelector('[data-confirm-cancel]').click();
      const afterCancel = submissions;
      form.requestSubmit();
      dialog.querySelector('[data-confirm-submit]').click();
      document.removeEventListener('submit', capture);
      return { opened, title, message, afterCancel, submissions, closed: !dialog.open };
    })()`);
    assert.equal(resetConfirmation.opened, true);
    assert.equal(resetConfirmation.title, 'Importeinstellungen löschen?');
    assert.match(resetConfirmation.message, /Buchungen und allgemeine Vorgaben bleiben erhalten/);
    assert.equal(resetConfirmation.afterCancel, 0);
    assert.equal(resetConfirmation.submissions, 1);
    assert.equal(resetConfirmation.closed, true);
    if (process.env.SPIELPLUS_RESET_ONLY === '1') {
      await send('Target.closeTarget', { targetId });
      continue;
    }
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
      const times = () => [form.elements.starts_at.value.slice(11), form.elements.ends_at.value.slice(11)];
      const kickoff = value => {
        form.elements.game_start_time.value = value;
        form.elements.game_start_time.dispatchEvent(new Event('input', { bubbles: true }));
        form.elements.game_start_time.dispatchEvent(new Event('change', { bubbles: true }));
      };
      const editTimes = times();
      kickoff('11:30');
      const shiftedEditTimes = times();
      kickoff('10:30');
      document.querySelector('#booking-dialog').close();
      document.querySelector('[data-booking-option][data-resource-mode="pitch"]').click();
      form.elements.event_type.value = 'match';
      form.elements.event_type.dispatchEvent(new Event('change', { bubbles: true }));
      const startTime = form.querySelector('[data-booking-time="start"]');
      startTime.value = '10:00';
      startTime.dispatchEvent(new Event('change', { bubbles: true }));
      kickoff('10:30');
      startTime.value = '10:00';
      startTime.dispatchEvent(new Event('change', { bubbles: true }));
      const createTimes = times();
      kickoff('14:00');
      const shiftedCreateTimes = times();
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
      await waitFor(() => window.dashboardRefreshes);
      return {
        displayed, createState, selectedTeam, editNote, teamVisible,
        kickoff: { editTimes, shiftedEditTimes, createTimes, shiftedCreateTimes },
        sameRow: categoryRect.top === teamRect.top && teamRect.top === opponentRect.top,
        fits: document.querySelector('#booking-dialog').getBoundingClientRect().right <= innerWidth,
        saved: { team: savedBooking.team_id, opponent: savedBooking.opponent, title: savedBooking.title },
        dashboardRefreshed: window.dashboardRefreshes > 0,
      };
    })()`);
    assert.equal(result.displayed, 'U19 / Gäste\nHinweis');
    assert.deepEqual(result.kickoff, {
      editTimes: ['10:00', '11:30'], shiftedEditTimes: ['11:00', '12:30'],
      createTimes: ['10:00', '12:30'], shiftedCreateTimes: ['13:30', '16:00'],
    });
    assert.deepEqual(result.createState, { opponentRequired: false, noteRequired: false, visible: true });
    assert.equal(result.selectedTeam, '1');
    assert.equal(result.editNote, 'Hinweis');
    assert.equal(result.teamVisible, true);
    assert.equal(result.sameRow, width >= 768);
    assert.equal(result.fits, true);
    assert.deepEqual(result.saved, { team: '2', opponent: '', title: 'Neuer Hinweis' });
    assert.equal(result.dashboardRefreshed, true);
    const vehicleResult = await evaluate(`(async () => {
      document.querySelector('#booking-dialog').close();
      document.querySelector('[data-booking-option][data-resource-mode="bus"]').click();
      const form = document.querySelector('#booking-form');
      const digestInitiallyDisabled = document.querySelector('[action="/?action=booking-notifications-send"] button').disabled;
      // The preselected time follows the clock and would cross midnight late in the evening.
      const startTime = form.querySelector('[data-booking-time="start"]');
      startTime.value = '10:00';
      startTime.dispatchEvent(new Event('change', { bubbles: true }));
      const teamVisible = !form.querySelector('[data-booking-team]').hidden;
      const label = form.querySelector('#booking-title-label').textContent;
      const initiallyRequired = form.elements.combined_title.required;
      const input = form.querySelector('.vehicle-row input[readonly]');
      const picker = input.closest('.suggestion-input-wrap');
      const noVehicle = !form.querySelector('[data-vehicle-id]').value;
      picker.querySelector('.suggestion-picker-trigger').click();
      [...picker.querySelectorAll('.suggestion-picker-option')].find(option => option.textContent === 'Bus 2').click();
      form.elements.team_id.value = '2';
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      const purposeRequired = form.elements.combined_title.required;
      form.elements.combined_title.value = '   ';
      form.elements.combined_title.dispatchEvent(new Event('input', { bubbles: true }));
      const whitespaceRejected = !form.elements.combined_title.checkValidity();
      form.elements.combined_title.value = 'Fahrt zum Spiel';
      form.elements.combined_title.dispatchEvent(new Event('input', { bubbles: true }));
      form.requestSubmit();
      for (let i = 0; i < 80 && !window.savedVehicle; i++) await new Promise(resolve => setTimeout(resolve, 25));
      if (!window.savedVehicle) throw new Error('Vehicle form was not submitted');
      await window.mailCountPoll();
      const digestButton = document.querySelector('[action="/?action=booking-notifications-send"] button');
      return { teamVisible, label, initiallyRequired, noVehicle, purposeRequired, whitespaceRejected,
        vehicle: input.value, team: savedVehicle.team_id, title: savedVehicle.title, id: savedVehicle['resource_ids[]'],
        rowCount: form.querySelectorAll('.vehicle-row').length, digestInitiallyDisabled,
        digestEnabled: !digestButton.disabled, digestText: digestButton.textContent.trim() };
    })()`);
    assert.deepEqual(vehicleResult, { teamVisible: true, label: 'Fahrtzweck', initiallyRequired: true,
      noVehicle: true, purposeRequired: true, whitespaceRejected: true, vehicle: 'Bus 2', team: '2',
      title: 'Fahrt zum Spiel', id: '3', rowCount: 1, digestInitiallyDisabled: true,
      digestEnabled: true, digestText: 'Mails versenden (1)' });
    const confirmation = await evaluate(`(async () => {
      document.querySelector('#mail-page-test').hidden = false;
      const form = document.querySelector('[action="/?action=booking-notifications-send"]');
      form.action = 'http://localhost:8100/?action=booking-notifications-send';
      const dialog = document.querySelector('#action-confirm-dialog');
      const summary = dialog.querySelector('[data-confirm-mail-summary]');
      const confirm = dialog.querySelector('[data-confirm-submit]');
      const waitFor = async predicate => {
        for (let i = 0; i < 80 && !predicate(); i++) await new Promise(resolve => setTimeout(resolve, 25));
        if (!predicate()) throw new Error('Preview did not finish loading');
      };
      let submissions = 0;
      document.addEventListener('submit', event => {
        if (event.target === form && !event.defaultPrevented) {
          submissions++;
          event.preventDefault();
        }
      });
      form.requestSubmit();
      const opened = dialog.open;
      const title = dialog.querySelector('[data-confirm-title]').textContent;
      const message = dialog.querySelector('[data-confirm-message]').textContent;
      const buttonText = confirm.textContent;
      const loadingDisabled = confirm.disabled;
      const before = submissions;
      await waitFor(() => !confirm.disabled);
      const table = summary.querySelector('table');
      const headers = [...table.querySelectorAll('thead th')].map(th => th.textContent);
      const rows = [...table.querySelectorAll('tbody .confirm-mail-row')];
      const rowCells = rows.map(row => [...row.cells].map(cell => cell.textContent));
      const detailRows = [...table.querySelectorAll('tbody tr:not(.confirm-mail-row)')];
      const initiallyCollapsed = detailRows.every(row => row.hidden);
      const toggle = rows[0].querySelector('button');
      const initiallyAria = toggle.getAttribute('aria-expanded');
      rows[0].cells[1].click();
      const expanded = !detailRows[0].hidden && detailRows[1].hidden && toggle.getAttribute('aria-expanded') === 'true';
      const content = detailRows[0].querySelector('pre').textContent;
      toggle.click();
      const collapsedAgain = detailRows[0].hidden && toggle.getAttribute('aria-expanded') === 'false';
      const dialogWidth = dialog.getBoundingClientRect().width;
      const dialogWideEnough = dialogWidth >= Math.min(700, innerWidth - 48) && dialogWidth <= innerWidth;
      const noInjectedHtml = !summary.querySelector('test');
      if (opened) dialog.querySelector('[data-confirm-cancel]').click();
      const afterCancel = submissions;
      window.previewMode = 'error';
      form.requestSubmit();
      await waitFor(() => summary.textContent.includes('Vorschau nicht verfügbar.'));
      const errorDisabled = confirm.disabled;
      dialog.querySelector('[data-confirm-cancel]').click();
      window.previewMode = 'empty';
      form.requestSubmit();
      await waitFor(() => summary.textContent.includes('keine E-Mails'));
      const emptyDisabled = confirm.disabled;
      dialog.querySelector('[data-confirm-cancel]').click();
      window.previewMode = 'success';
      form.requestSubmit();
      await waitFor(() => !confirm.disabled);
      confirm.click();
      return { opened, title, message, buttonText, loadingDisabled, before, afterCancel,
        headers, rowCells, initiallyCollapsed, initiallyAria, expanded, content, collapsedAgain, dialogWideEnough,
        noInjectedHtml, errorDisabled, emptyDisabled, afterConfirm: submissions };
    })()`);
    assert.deepEqual(confirmation, {
      opened: true, title: 'Mails versenden?',
      message: 'Diese E-Mails sind aktuell für den Versand vorgemerkt:',
      buttonText: 'Jetzt versenden', loadingDisabled: true, before: 0, afterCancel: 0,
      headers: ['Empfänger', 'Betreff', 'Automatisch frühestens'],
      rowCells: [['▸Trainer <Test> <trainer@example.test>', 'Buchungsübersicht', '20.12.2026, 16:00 Uhr'],
        ['▸Verwalter <manager@example.test>', 'Neue Anfrage', '21.12.2026, 00:00 Uhr']],
      initiallyCollapsed: true, initiallyAria: 'false', expanded: true,
      content: 'Hallo Trainer! Kategorie: Spiel / U12-1. Hinweis: <Test>',
      collapsedAgain: true, dialogWideEnough: true, noInjectedHtml: true,
      errorDisabled: true, emptyDisabled: true, afterConfirm: 1,
    });
    const trainerVehicle = await evaluate(`(async () => {
      document.querySelector('#booking-dialog').close();
      const form = document.querySelector('#booking-form');
      form.dataset.userRole = 'trainer';
      window.savedVehicle = null;
      document.querySelector('[data-booking-option][data-resource-mode="bus"]').click();
      const teamRequired = form.elements.team_id.required;
      const startTime = form.querySelector('[data-booking-time="start"]');
      startTime.value = '10:00';
      startTime.dispatchEvent(new Event('change', { bubbles: true }));
      form.elements.team_id.value = '2';
      form.elements.team_id.dispatchEvent(new Event('change', { bubbles: true }));
      form.elements.combined_title.value = 'Fahrt zum Training';
      form.elements.combined_title.dispatchEvent(new Event('input', { bubbles: true }));
      form.requestSubmit();
      const message = form.querySelector('[data-booking-error]').textContent;
      const noSubmit = !window.savedVehicle;
      const picker = form.querySelector('.vehicle-row .suggestion-input-wrap');
      picker.querySelector('.suggestion-picker-trigger').click();
      picker.querySelector('.suggestion-picker-option').click();
      form.requestSubmit();
      for (let i = 0; i < 80 && !window.savedVehicle; i++) await new Promise(resolve => setTimeout(resolve, 25));
      if (!window.savedVehicle) throw new Error('Trainer vehicle request was not submitted');
      return { teamRequired, message, noSubmit, team: savedVehicle.team_id, id: savedVehicle['resource_ids[]'] };
    })()`);
    assert.deepEqual(trainerVehicle, { teamRequired: true, message: 'Wähle ein Fahrzeug aus.',
      noSubmit: true, team: '2', id: '2' });
    const recurrenceDefaults = await evaluate(`(async () => {
      const dialog = document.querySelector('#booking-dialog');
      const form = document.querySelector('#booking-form');
      const change = (field, value) => {
        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));
      };
      const waitForOpen = async () => {
        for (let i = 0; i < 80 && !dialog.open; i++) await new Promise(resolve => setTimeout(resolve, 25));
        if (!dialog.open) throw new Error('Booking editor did not open');
      };
      const date = form.querySelector('[data-booking-date]');
      const until = form.elements.until;
      const results = [];
      for (const role of ['manager', 'trainer']) {
        dialog.close();
        form.dataset.userRole = role;
        document.querySelector('[data-booking-option][data-resource-mode="pitch"]').click();
        change(date, '2028-01-01');
        results.push(until.value);
        change(date, '2028-07-31');
        results.push(until.value);
        change(date, '2028-08-01');
        results.push(until.value);
        change(date, '2029-12-31');
        results.push(until.value);
        change(until, '2030-03-15');
        change(date, '2029-04-01');
        results.push(until.value);
      }
      dialog.close();
      form.dataset.userRole = 'manager';
      window.mockBookingDetails = {
        ...window.mockBookingDetails,
        start: '2028-07-15T10:00:00+02:00', end: '2028-07-15T11:30:00+02:00',
        recurrence_rule: { frequency: 'weekly', interval: 1, limit_type: 'until', until: '2028-09-10', weekdays: [] },
      };
      document.querySelector('.booking-card').click();
      document.querySelector('[data-edit-event]').click();
      await waitForOpen();
      const existing = until.value;
      change(date, '2028-08-01');
      const existingAfterDateChange = until.value;
      dialog.close();
      window.mockRequestDetails = { ...window.mockBookingDetails };
      let dashboard = document.querySelector('#request-dashboard');
      if (!dashboard) {
        dashboard = document.createElement('div');
        dashboard.id = 'request-dashboard';
        document.body.append(dashboard);
      }
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.requestEdit = '';
      button.dataset.occurrenceId = '42';
      button.dataset.requestSeries = 'true';
      dashboard.append(button);
      button.click();
      await waitForOpen();
      const request = until.value;
      change(date, '2028-08-01');
      const requestAfterDateChange = until.value;
      return { results, existing, existingAfterDateChange, request, requestAfterDateChange };
    })()`);
    assert.deepEqual(recurrenceDefaults.results, [
      '2028-07-31', '2028-07-31', '2028-12-31', '2029-12-31', '2030-03-15',
      '2028-07-31', '2028-07-31', '2028-12-31', '2029-12-31', '2030-03-15',
    ]);
    assert.equal(recurrenceDefaults.existing, '2028-09-10');
    assert.equal(recurrenceDefaults.existingAfterDateChange, '2028-09-10');
    assert.equal(recurrenceDefaults.request, '2028-09-10');
    assert.equal(recurrenceDefaults.requestAfterDateChange, '2028-09-10');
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
    const adminResult = await evaluate(`(async () => {
      const dialog = document.querySelector('#user-edit-dialog');
      const form = dialog.querySelector('form');
      const controls = form.querySelector('[data-profile-team-controls]');
      const values = () => new FormData(form).getAll('team_ids[]');
      const open = id => document.querySelector('[data-edit-user][data-user-id="' + id + '"]').click();
      const close = async () => {
        const closed = new Promise(resolve => dialog.addEventListener('close', resolve, { once: true }));
        dialog.close();
        await closed;
      };
      open(101);
      const role = form.querySelector('#user-edit-role');
      const status = form.querySelector('#user-edit-status');
      const self = { teams: values(), roleDisabled: role.disabled, statusDisabled: status.disabled };
      controls.querySelector('select').value = '2';
      controls.querySelector('select').dispatchEvent(new Event('change', { bubbles: true }));
      await close();
      open(102);
      const other = { teams: values(), roleDisabled: role.disabled, statusDisabled: status.disabled,
        notifications: form.elements.booking_notifications_enabled.checked };
      controls.querySelector('[data-profile-team-add]').click();
      const duplicate = controls.querySelectorAll('select')[1];
      duplicate.value = '2';
      duplicate.dispatchEvent(new Event('change', { bubbles: true }));
      const duplicateRejected = !controls.querySelector('[data-profile-team-error]').hidden && duplicate.value === '';
      duplicate.parentElement.querySelector('button').click();
      controls.querySelector('button[aria-label="Mannschaft entfernen"]').click();
      controls.querySelector('[data-profile-team-add]').click();
      const select = controls.querySelector('select');
      select.value = '1';
      select.dispatchEvent(new Event('change', { bubbles: true }));
      const updated = values();
      await close();
      open(102);
      const restored = values();
      await close();
      open(103);
      const empty = { teams: values(), rows: controls.querySelectorAll('select').length,
        valid: form.checkValidity(), statusDisabled: status.disabled };
      const order = [...form.querySelectorAll('input[id], [data-profile-team-controls], select[id]')]
        .map(element => element.id || 'teams')
        .filter(id => ['user-edit-username', 'user-edit-name', 'user-edit-email',
          'user-edit-booking-notifications', 'teams', 'user-edit-role', 'user-edit-status'].includes(id));
      return { self, other, duplicateRejected, updated, restored, empty, order };
    })()`);
    assert.deepEqual(adminResult.self, { teams: ['1', '3'], roleDisabled: true, statusDisabled: true });
    assert.deepEqual(adminResult.other, { teams: ['2'], roleDisabled: false, statusDisabled: false, notifications: false });
    assert.equal(adminResult.duplicateRejected, true);
    assert.deepEqual(adminResult.updated, ['1']);
    assert.deepEqual(adminResult.restored, ['2']);
    assert.deepEqual(adminResult.empty, { teams: [], rows: 0, valid: true, statusDisabled: true });
    assert.deepEqual(adminResult.order, ['user-edit-username', 'user-edit-name', 'user-edit-email',
      'user-edit-booking-notifications', 'teams', 'user-edit-role', 'user-edit-status']);
    const creation = await evaluate(`(async () => {
      document.querySelector('#user-edit-dialog').close();
      const results = [];
      for (const kind of ['invite', 'create']) {
        const dialog = document.querySelector('#' + kind + '-user-dialog');
        document.querySelector('[data-user-create="' + kind + '"]').click();
        const form = dialog.querySelector('form');
        const picker = form.querySelector('[data-profile-team-controls]');
        const order = [...form.querySelectorAll('input[id], [data-profile-team-controls], select[id]')]
          .map(element => element.id || 'teams')
          .filter(id => [kind + '-user-username', kind + '-user-name', kind + '-user-email',
            kind + '-user-booking-notifications', 'teams', kind + '-user-role', kind + '-user-status'].includes(id));
        form.elements.username.value = 'new-user';
        form.elements.name.value = 'Neuer Trainer';
        if (kind === 'invite') form.elements.email.value = 'new@example.test';
        else {
          form.elements.password.value = 'Sicheres-Testpasswort-123';
          form.elements.password_confirm.value = 'Sicheres-Testpasswort-123';
        }
        const notificationsField = form.elements.booking_notifications_enabled;
        const defaultNotifications = notificationsField ? notificationsField.checked : null;
        if (notificationsField) notificationsField.checked = false;
        picker.querySelector('[data-profile-team-add]').click();
        const select = picker.querySelector('select');
        select.value = '2';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        const data = new FormData(form);
        const result = {
          open: dialog.open, order, defaultNotifications, valid: form.checkValidity(),
          teams: data.getAll('team_ids[]'), notifications: data.has('booking_notifications_enabled'),
          marker: data.get('booking_notifications_present'), status: form.querySelector('#' + kind + '-user-status').value,
          email: data.get('email'), username: data.get('username'),
          fits: dialog.getBoundingClientRect().right <= innerWidth,
        };
        const closed = new Promise(resolve => dialog.addEventListener('close', resolve, { once: true }));
        dialog.querySelector('[data-dialog-close]').click();
        await closed;
        document.querySelector('[data-user-create="' + kind + '"]').click();
        result.reset = form.elements.username.value === '' && (!notificationsField || notificationsField.checked)
          && new FormData(form).getAll('team_ids[]').length === 0;
        dialog.close();
        results.push(result);
      }
      return results;
    })()`);
    for (const [index, kind] of ['invite', 'create'].entries()) {
      assert.deepEqual(creation[index], {
        open: true,
        order: [kind + '-user-username', kind + '-user-name', ...(kind === 'invite'
          ? [kind + '-user-email', kind + '-user-booking-notifications'] : []),
          'teams', kind + '-user-role', kind + '-user-status'],
        defaultNotifications: kind === 'invite' ? true : null, valid: true, teams: ['2'], notifications: false,
        marker: kind === 'invite' ? '1' : null,
        status: kind === 'invite' ? 'Eingeladen' : 'Aktiv', email: kind === 'invite' ? 'new@example.test' : null,
        username: 'new-user', fits: true, reset: true,
      });
    }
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
