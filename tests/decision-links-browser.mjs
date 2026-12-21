import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const php = `
require '/var/www/app/www/vendor/autoload.php';
$base = [
    'pending_assignment_ids' => '', 'is_series_summary' => 0, 'occurrence_count' => 1,
    'team_name' => '', 'opponent' => null, 'private_notes' => '', 'cabins' => '',
    'rejection_reason' => '', 'requester_name' => 'Trainer', 'requester_email' => 'trainer@example.test',
];
$requests = [
    array_merge($base, ['assignment_id' => 101, 'occurrence_id' => 41, 'occurrence_ids' => '41',
        'group_id' => 1, 'assignment_status' => 'confirmed', 'occurrence_status' => 'confirmed',
        'resource_names' => 'Platz 1', 'resource_type' => 'pitch', 'event_type' => 'training',
        'title' => 'Freigegeben', 'starts_at' => '2031-02-20 09:00:00', 'ends_at' => '2031-02-20 10:30:00',
        'target_starts_at' => '2031-02-20 09:00:00']),
    array_merge($base, ['assignment_id' => 102, 'occurrence_id' => 42, 'occurrence_ids' => '42',
        'group_id' => 2, 'assignment_status' => 'rejected', 'occurrence_status' => 'rejected',
        'resource_names' => 'Bus 1', 'resource_type' => 'bus', 'event_type' => 'bus',
        'title' => 'Abgelehnt', 'starts_at' => '2031-02-21 09:00:00', 'ends_at' => '2031-02-21 10:30:00',
        'target_starts_at' => '2031-02-21 09:00:00', 'rejection_reason' => 'Test']),
    array_merge($base, ['assignment_id' => 103, 'occurrence_id' => 43, 'occurrence_ids' => '43',
        'group_id' => 3, 'assignment_status' => 'pending', 'occurrence_status' => 'pending',
        'resource_names' => 'Platz 1', 'resource_type' => 'pitch', 'event_type' => 'training',
        'title' => 'Offen', 'starts_at' => '2031-02-22 09:00:00', 'ends_at' => '2031-02-22 10:30:00']),
];
echo App\\Views::calendar(['id' => 7, 'role' => 'trainer', 'teams' => [], 'assigned_teams' => []],
    'csrf', [], $requests, true);
`;
const html = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' });
const managerHtml = execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', `
require '/var/www/app/www/vendor/autoload.php';
$base = ['pending_assignment_ids' => '101', 'is_series_summary' => 0, 'occurrence_count' => 1,
  'team_name' => '', 'opponent' => null, 'private_notes' => '', 'cabins' => '',
  'rejection_reason' => '', 'requester_name' => 'Trainer', 'title' => 'Anfrage',
  'starts_at' => '2031-02-20 09:00:00', 'ends_at' => '2031-02-20 10:30:00'];
$requests = [
  array_merge($base, ['assignment_id' => 101, 'occurrence_id' => 41, 'occurrence_ids' => '41', 'group_id' => 1,
    'assignment_status' => 'pending', 'resource_names' => 'Platz 1', 'resource_type' => 'pitch', 'event_type' => 'training']),
  array_merge($base, ['assignment_id' => 102, 'occurrence_id' => 42, 'occurrence_ids' => '42', 'group_id' => 2,
    'assignment_status' => 'pending', 'resource_names' => 'Bus 1', 'resource_type' => 'bus', 'event_type' => 'bus']),
  array_merge($base, ['assignment_id' => 103, 'occurrence_id' => 43, 'occurrence_ids' => '43', 'group_id' => 3,
    'assignment_status' => 'rejected', 'resource_names' => 'Platz 1', 'resource_type' => 'pitch', 'event_type' => 'training',
    'rejection_reason' => 'Platz gesperrt']),
];
$change = ['id' => 17, 'occurrence_id' => 41, 'requester_id' => 7, 'kind' => 'change', 'scope' => 'one',
  'status' => 'pending', 'version' => 'v1', 'title' => 'Anfrage', 'team_name' => '', 'requester_name' => 'Trainer',
  'original' => ['starts_at' => '2031-02-20 09:00:00', 'ends_at' => '2031-02-20 10:30:00'],
  'original_type_name' => 'Training', 'original_resource_names' => ['Platz 1'], 'snapshot' => ['occurrences' => [['id' => 41]]],
  'payload' => ['starts_at' => '2031-02-21T14:00', 'ends_at' => '2031-02-21T15:30', 'event_type' => 'training', 'frequency' => 'none'],
  'proposed_type_name' => 'Training', 'resource_names' => ['Platz 1']];
echo App\\Views::dashboard(['id' => 8, 'role' => 'manager'], $requests, 'csrf', embedded: true, changeRequests: [$change]);
`], { encoding: 'utf8' });
const css = readFileSync('www/htdocs/assets/build/app.css', 'utf8');
const bundle = readFileSync('www/htdocs/assets/build/app.js', 'utf8');
const profile = await mkdtemp(join(tmpdir(), 'vfl-decision-links-'));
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

  for (const [id, status, resourceType] of [[41, 'confirmed', 'pitch'], [42, 'rejected', 'bus']]) {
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
    await command('Page.navigate', { url: `http://localhost:8100/?requests=all&request_id=${id}` });
    for (let attempt = 0; attempt < 100; attempt++) {
      if (await evaluate(`location.search.includes('request_id=${id}') && document.readyState === 'complete'`)) break;
      await new Promise(resolve => setTimeout(resolve, 50));
    }
    const { frameTree } = await command('Page.getFrameTree');
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>${html}`,
    });
    await evaluate(`(() => {
      window.VereinApp = { role: 'trainer', isLoggedIn: true, bookingTypes: [] };
      window.testRequests = [];
      const pitch = { id: 1, name: 'Platz 1', type: 'pitch', is_active: 1 };
      const bus = { id: 2, name: 'Bus 1', type: 'bus', is_active: 1 };
      const events = {
        41: { assignment_id: 101, occurrence_id: 41, group_id: 1, resource_id: 1,
          resource_name: 'Platz 1', resource_type: 'pitch', event_type: 'training', title: 'Freigegeben',
          start: '2031-02-20T10:00:00+01:00', end: '2031-02-20T11:30:00+01:00',
          status: 'confirmed', occurrence_status: 'confirmed', private_notes: '', cabins_detail: [] },
        42: { assignment_id: 102, occurrence_id: 42, group_id: 2, resource_id: 2,
          resource_name: 'Bus 1', resource_type: 'bus', event_type: 'bus', title: 'Abgelehnt',
          start: '2031-02-21T10:00:00+01:00', end: '2031-02-21T11:30:00+01:00',
          status: 'rejected', occurrence_status: 'rejected', private_notes: '', cabins_detail: [] },
      };
      window.fetch = async url => {
        const params = new URL(url, location.origin).searchParams;
        const api = params.get('api');
        window.testRequests.push({ api, focus: params.get('focus_request') });
        if (api === 'resources') return Response.json({ resources: [pitch, bus] });
        if (api === 'booking-link-details') {
          const event = events[params.get('occurrence_id')];
          return Response.json({ request: { occurrence_id: event.occurrence_id, group_id: event.group_id,
            start: event.start, resource_type: event.resource_type, status: event.status } });
        }
        if (api === 'events') {
          if (params.get('focus_request') === '42') return Response.json([events[42]]);
          return Response.json(params.get('type') === 'pitch' ? [events[41]] : []);
        }
        throw new Error('Unexpected API request: ' + api);
      };
    })()`);
    await evaluate(`eval(${JSON.stringify(bundle)})`);
    const overview = await evaluate(`(() => {
      const rows = [...document.querySelectorAll('#request-list .request-row')];
      return rows.map(row => ({
        status: row.querySelector('[data-request-summary] [role="img"]').getAttribute('aria-label'),
        detailsVisible: row.querySelector('.request-row-details') ? !row.querySelector('.request-row-details').hidden : null,
        hasJump: Boolean(row.querySelector(':scope > [data-dashboard-jump]')),
        hasCalendarIcon: Boolean(row.querySelector('.request-calendar-jump')),
      }));
    })()`);
    assert.deepEqual(overview, [
      { status: 'Bestätigt', detailsVisible: null, hasJump: true, hasCalendarIcon: true },
      { status: 'Abgelehnt', detailsVisible: true, hasJump: true, hasCalendarIcon: true },
      { status: 'Offen', detailsVisible: true, hasJump: true, hasCalendarIcon: true },
    ]);
    assert.match(await evaluate(`document.querySelector('[data-request-key="booking-42"]').innerText`), /Begründung: Test/);
    const reasonGap = await evaluate(`(() => {
      const row = document.querySelector('[data-request-key="booking-42"]');
      return row.querySelector('.request-row-content').getBoundingClientRect().top
        - row.querySelector('.request-summary-date').getBoundingClientRect().bottom;
    })()`);
    assert.ok(reasonGap >= -1 && reasonGap <= 1, `Rejection reason should follow the date on the next line, gap: ${reasonGap}px`);
    assert.equal(await evaluate(`document.querySelectorAll('[data-request-toggle]').length`), 0);
    const requestRowsHeight = await evaluate(`(() => {
      const source = document.querySelector('[data-request-key="booking-42"]');
      const list = document.querySelector('#request-list');
      const fixture = document.createElement('div');
      fixture.style.cssText = 'position:absolute;visibility:hidden;width:' + list.clientWidth + 'px';
      for (let index = 0; index < 10; index++) fixture.append(source.cloneNode(true));
      document.body.append(fixture);
      const tenRows = fixture.getBoundingClientRect().height;
      fixture.lastElementChild.remove();
      fixture.lastElementChild.remove();
      const eightRows = fixture.getBoundingClientRect().height;
      fixture.remove();
      return { eightRows, tenRows };
    })()`);
    assert.ok(requestRowsHeight.eightRows <= 600,
      `Eight request rows with short hints should fit within 600px, got ${requestRowsHeight.eightRows}px.`);
    assert.ok(requestRowsHeight.tenRows > 600,
      `Ten request rows with short hints should take more than 600px, got ${requestRowsHeight.tenRows}px.`);
    await evaluate(`(async () => {
      for (let attempt = 0; attempt < 100; attempt++) {
        if (document.querySelector('.booking-card-highlight')) {
          await new Promise(resolve => setTimeout(resolve, 300));
          return;
        }
        await new Promise(resolve => setTimeout(resolve, 50));
      }
      throw new Error('The linked calendar item was not highlighted.');
    })()`);
    const result = await evaluate(`(async () => {
      for (let attempt = 0; attempt < 100; attempt++) {
        if (document.querySelector('.booking-card-highlight')) break;
        await new Promise(resolve => setTimeout(resolve, 50));
      }
      const row = document.querySelector('.request-row-selected');
      const card = document.querySelector('.booking-card-highlight');
      if (!row || !card) throw new Error('The request and calendar item were not selected: ' + JSON.stringify({
        url: location.search, row: Boolean(row), card: Boolean(card),
        cards: [...document.querySelectorAll('.booking-card')].map(card => ({
          id: card.dataset.occurrenceId, classes: card.className,
        })),
        message: document.querySelector('#app-message')?.textContent,
        requests: window.testRequests,
      }));
      card.click();
      const dialog = document.querySelector('#event-dialog');
      return {
        row: row.dataset.occurrenceIds, card: card.dataset.occurrenceId,
        rejected: card.classList.contains('booking-rejected'),
        category: card.querySelector('.booking-category').textContent,
        lane: Boolean(card.closest('.resource-lane-selected')),
        resourceType: document.querySelector('[data-calendar-resource]:checked')?.value,
        status: dialog.querySelector('[data-event-status]').textContent,
        editable: Boolean(dialog.querySelector('[data-edit-event]:not([hidden]), [data-cancel-form]:not([hidden])')),
        focused: window.testRequests.some(request => request.api === 'events' && request.focus === '${id}'),
      };
    })()`);
    assert.equal(result.row, String(id));
    assert.equal(result.card, String(id));
    assert.equal(result.lane, true);
    assert.equal(result.rejected, status === 'rejected');
    assert.equal(result.focused, status === 'rejected');
    assert.equal(result.resourceType, resourceType);
    assert.equal(result.status, status === 'rejected' ? 'Abgelehnt – keine Belegung' : 'Bestätigt');
    if (status === 'rejected') {
      assert.match(result.category, /Abgelehnt.*keine Belegung/);
      assert.equal(result.editable, false);
    }
    const survivesResize = await evaluate(`(async () => {
      window.dispatchEvent(new Event('resize'));
      await new Promise(resolve => setTimeout(resolve, 200));
      const card = document.querySelector('.booking-card-highlight');
      return card?.dataset.occurrenceId === '${id}' && Boolean(card.closest('.resource-lane-selected'));
    })()`);
    assert.equal(survivesResize, true, 'The selection must survive calendar rerendering.');
    await evaluate(`document.querySelector('#event-dialog').close()`);
    for (const target of [41, 42]) {
      const location = await evaluate(`(() => {
        const summary = document.querySelector('[data-request-key="booking-${target}"] [data-request-summary]');
        summary.scrollIntoView({ block: 'center' });
        const box = summary.getBoundingClientRect();
        return { x: box.left + 20, y: box.top + box.height / 2 };
      })()`);
      const previousEvents = await evaluate(`window.testRequests.filter(request => request.api === 'events').length`);
      await command('Input.dispatchMouseEvent', { type: 'mousePressed', button: 'left', clickCount: 1, ...location });
      await command('Input.dispatchMouseEvent', { type: 'mouseReleased', button: 'left', clickCount: 1, ...location });
      const selected = await evaluate(`(async () => {
        for (let attempt = 0; attempt < 100; attempt++) {
          if (window.testRequests.filter(request => request.api === 'events').length > ${previousEvents}
              && document.querySelector('.booking-card-highlight')?.dataset.occurrenceId === '${target}'
              && document.querySelector('.request-row-selected')?.dataset.requestKey === 'booking-${target}') return true;
          await new Promise(resolve => setTimeout(resolve, 50));
        }
        return false;
      })()`);
      assert.equal(selected, true, 'A single click must select the request and its calendar item.');
    }
    for (const target of [41, 42]) {
      const selectedByIcon = await evaluate(`(async () => {
        const row = document.querySelector('[data-request-key="booking-${target}"]');
        const previous = window.testRequests.filter(request => request.api === 'events').length;
        row.querySelector('.request-calendar-jump').click();
        for (let attempt = 0; attempt < 100; attempt++) {
          if (window.testRequests.filter(request => request.api === 'events').length > previous
              && document.querySelector('.booking-card-highlight')?.dataset.occurrenceId === '${target}'
              && row.classList.contains('request-row-selected')) return true;
          await new Promise(resolve => setTimeout(resolve, 50));
        }
        return false;
      })()`);
      assert.equal(selectedByIcon, true, 'The calendar icon must navigate to its request immediately.');
    }
    const rowClickNavigates = await evaluate(`(async () => {
      const row = document.querySelector('[data-request-key="booking-${id}"]');
      const previousEvents = window.testRequests.filter(request => request.api === 'events').length;
      row.dispatchEvent(new MouseEvent('click', { bubbles: true }));
      for (let attempt = 0; attempt < 100; attempt++) {
        if (window.testRequests.filter(request => request.api === 'events').length > previousEvents
            && document.querySelector('.booking-card-highlight')?.dataset.occurrenceId === '${id}'
            && row.classList.contains('request-row-selected')) return true;
        await new Promise(resolve => setTimeout(resolve, 50));
      }
      return false;
    })()`);
    assert.equal(rowClickNavigates, true, 'Clicking anywhere on a request row must navigate to its calendar item.');
    if (status === 'rejected') {
      const clearsOnNavigation = await evaluate(`(async () => {
        document.querySelector('#calendar-next').click();
        for (let attempt = 0; attempt < 100; attempt++) {
          const events = window.testRequests.filter(request => request.api === 'events');
          if (events.length >= 3 && !events.at(-1).focus && !document.querySelector('.booking-rejected')) return true;
          await new Promise(resolve => setTimeout(resolve, 25));
        }
        return false;
      })()`);
      assert.equal(clearsOnNavigation, true, 'Rejected requests must not remain as calendar occupancy.');
    }
    await command('Emulation.setDeviceMetricsOverride', {
      width: 320, height: 740, deviceScaleFactor: 1, mobile: true,
    });
    const mobile = await evaluate(`(() => {
      const row = document.querySelector('[data-request-key="booking-43"]');
      const box = row.getBoundingClientRect();
      const controls = [row.querySelector('[data-request-summary]'), row.querySelector('.request-calendar-jump'),
        ...row.querySelectorAll('.request-row-actions button')];
      const fits = controls.every(control => {
        const bounds = control.getBoundingClientRect();
        return bounds.width > 0 && bounds.left >= box.left - 1 && bounds.right <= box.right + 1;
      });
      const [edit, remove] = row.querySelectorAll('.request-row-actions button');
      return fits && Math.abs(edit.getBoundingClientRect().top - remove.getBoundingClientRect().top) < 1;
    })()`);
    assert.equal(mobile, true, 'Visible request actions must fit side by side in a narrow overview.');
    const managerLayout = await evaluate(`(() => {
      document.querySelector('#request-dashboard').outerHTML = ${JSON.stringify(managerHtml)};
      const rows = [...document.querySelectorAll('#request-dashboard .request-row')];
      const actions = rows.filter(row => row.querySelectorAll('.request-row-actions button').length === 2);
      return {
        count: actions.length,
        sideBySide: actions.every(row => {
          const [first, second] = [...row.querySelectorAll('.request-row-actions button')].map(button => button.getBoundingClientRect());
          return first.width > 0 && second.width > 0 && Math.abs(first.top - second.top) < 1;
        }),
        reason: rows.find(row => row.dataset.requestKey === 'booking-43').innerText.includes('Platz gesperrt'),
        detailGaps: rows.map(row => row.querySelector('.request-row-content').getBoundingClientRect().top
          - row.querySelector('.request-summary-date').getBoundingClientRect().bottom),
      };
    })()`);
    assert.equal(managerLayout.count, 3);
    assert.equal(managerLayout.sideBySide, true);
    assert.equal(managerLayout.reason, true);
    assert.ok(managerLayout.detailGaps.every(gap => gap >= -1 && gap <= 1),
      `Manager details should follow the date on the next line, gaps: ${managerLayout.detailGaps}`);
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
