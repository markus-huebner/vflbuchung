import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';

const php = `
require '/var/www/app/www/vendor/autoload.php';
$resource = ['id' => 1, 'type' => 'pitch', 'name' => 'Platz A', 'is_active' => 1];
$user = ['id' => 2, 'name' => 'Anna Beispiel',
    'email' => 'sehrlangeemailadresse@example.test', 'username' => 'anna', 'team_name' => 'U17 <Heim>',
    'role' => 'trainer', 'status' => 'active', 'has_password' => 1, 'is_beta_user' => true,
    'login_activity_available' => true, 'last_login_at' => '2026-12-25 07:30:00',
    'teams' => [['id' => 5, 'name' => 'U17 <Heim>', 'is_active' => 1], ['id' => 6, 'name' => 'U15', 'is_active' => 1]],
    'assigned_teams' => [['id' => 5, 'name' => 'U17 <Heim>']]];
$user2 = ['id' => 4, 'name' => 'Jörg Müller',
    'email' => null, 'username' => 'joerg', 'team_name' => null, 'role' => 'manager',
    'status' => 'inactive', 'has_password' => 1,
    'login_activity_available' => true, 'last_login_at' => null];
$registration = ['id' => 3, 'name' => 'Ben Test',
    'email' => 'ben@example.test', 'username' => 'ben', 'requested_role' => 'trainer'];
$type = ['code' => 'training', 'name' => 'Training', 'color' => 'green-medium',
    'is_active' => 1, 'trainer_requestable' => 1];
$settings = ['duration_default' => 90, 'duration_match' => 150, 'duration_turnier' => 240,
    'duration_bus' => 300, 'game_offset' => 30, 'spielplus_contact_name' => 'Anna',
    'spielplus_contact_email' => 'anna@example.test', 'import_young' => 90, 'import_other' => 120,
    'import_warmup' => 60, 'digest_time' => '16:00', 'urgency_hours' => 48, 'retention_days' => 180,
    'view' => 'day', 'start_hour' => 10, 'end_hour' => 21];
$settingsAreas = [];
foreach (['booking', 'spielplus', 'notifications', 'calendar'] as $group) {
    $settingsAreas[$group] = App\\Views::settingsLayout($group,
        App\\Views::functionalSettings($group, $settings, 'csrf',
            $group === 'booking' ? ['external' => 'Extern'] : [], ['external' => 105]));
}
$settingsAreas['system'] = App\\Views::settingsLayout('system', App\\Views::systemSettings(
    App\\Config::fromEnvironment('/dev/null', '/dev/null'), [], 'csrf'));
echo json_encode([
    'resource' => App\\Views::resources([$resource], [['code' => 'pitch', 'name' => 'Platz']], 'csrf', '', '', 'pitch'),
    'user' => App\\Views::users([$user, $user2], 'csrf', 1),
    'selfUser' => App\\Views::users([$user, $user2], 'csrf', 2),
    'layout' => App\\Views::layout('Test', App\\Views::users([$user, $user2], 'csrf', 2), $user, 'csrf', 'http://localhost'),
    'emptyUsers' => App\\Views::users([], 'csrf', 1),
    'registration' => App\\Views::registrations([$registration], 'csrf', 'admin'),
    'booking' => App\\Views::bookingTypes([$type], 'csrf'),
    'settingsAreas' => $settingsAreas,
], JSON_THROW_ON_ERROR);
`;
const fixtures = JSON.parse(execFileSync('docker', ['compose', 'exec', '-T', 'web', 'php', '-r', php], { encoding: 'utf8' }));
const css = readFileSync('www/assets/build/app.css', 'utf8');
const profile = await mkdtemp(join(tmpdir(), 'vfl-settings-layout-'));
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
    if (response.exceptionDetails) {
      throw new Error(response.exceptionDetails.exception?.description || response.exceptionDetails.text);
    }
    return response.result.value;
  };
  const checkUserActionWidths = async context => {
    const rows = await evaluate(`Array.from(document.querySelectorAll('.user-row-actions'), actions =>
      Array.from(actions.querySelectorAll(':scope > button'), button =>
        ({ text: button.textContent.trim(), label: button.getAttribute('aria-label'),
          title: button.getAttribute('title'), icon: button.querySelector('svg[aria-hidden="true"]') !== null,
          width: button.getBoundingClientRect().width, left: button.getBoundingClientRect().left })))`);
    for (const buttons of rows) {
      assert.deepEqual(buttons.map(button => button.label),
        ['Benutzer ändern', 'Passwort ändern', ...(buttons.length === 3 ? ['Benutzer löschen'] : [])],
        `${context}: action labels`);
      assert.ok(buttons.every(button => button.text === '' && button.icon && button.title === button.label),
        `${context}: actions must show accessible icons`);
      assert.ok(buttons.every(button => Math.abs(button.width - buttons[0].width) < 1),
        `${context}: user actions must have equal widths: ${JSON.stringify(buttons)}`);
    }
    if (rows.length > 1) {
      for (let i = 0; i < Math.min(rows[0].length, rows[1].length); i++) {
        assert.ok(Math.abs(rows[0][i].left - rows[1][i].left) < 1,
          `${context}: matching actions must align vertically`);
      }
    }
  };
  const checkDesktopRightAlignment = async context => {
    const result = await evaluate(`(() => {
      const heading = document.querySelector('.user-actions-heading');
      const rows = [...document.querySelectorAll('.user-actions-cell')].map(cell => {
        const actions = cell.querySelector('.user-row-actions');
        const visible = [...actions.querySelectorAll(':scope > button')];
        return { right: actions.getBoundingClientRect().right, justify: getComputedStyle(actions).justifyContent,
          count: visible.length,
          actionRight: Math.max(...visible.map(button => button.getBoundingClientRect().right)) };
      });
      return { headerAlign: getComputedStyle(heading).textAlign, rows };
    })()`);
    assert.equal(result.headerAlign, 'right', `${context}: action heading must be right aligned`);
    for (const row of result.rows) {
      assert.ok(['end', 'flex-end', 'flow-end'].includes(row.justify), `${context}: action grid must align right`);
      if (row.count === 3) assert.ok(Math.abs(row.right - row.actionRight) < 1, `${context}: actions must align right`);
    }
  };
  for (const width of [320, 700, 701, 1200]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width <= 700 });
    for (const [group, content] of Object.entries(fixtures.settingsAreas)) {
      await command('Page.setDocumentContent', {
        frameId: frameTree.frame.id,
        html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style><main class="page-shell">${content}</main>`,
      });
      const layout = await evaluate(`(() => {
        const nav = document.querySelector('.settings-layout-nav');
        const content = document.querySelector('.settings-layout-content');
        const links = [...nav.querySelectorAll('a')];
        const navRect = nav.getBoundingClientRect();
        const contentRect = content.getBoundingClientRect();
        const inputs = [...content.querySelectorAll('input:not([type="hidden"]), select')]
          .map(input => input.getBoundingClientRect()).filter(rect => rect.width > 0);
        return { overflow: document.documentElement.scrollWidth > innerWidth,
          left: navRect.right <= contentRect.left, above: navRect.bottom <= contentRect.top,
          count: links.length, active: nav.querySelector('[aria-current="page"]').textContent,
          oneColumn: inputs.length > 0 && inputs.every((rect, index) => index === 0 || rect.top >= inputs[index - 1].bottom),
          usable: links.every(link => { const r = link.getBoundingClientRect(); return r.width > 0 && r.left >= 0 && r.right <= innerWidth; }) };
      })()`);
      assert.equal(layout.overflow, false, `${width}px: settings must fit the viewport`);
      assert.equal(width <= 700 ? layout.above : layout.left, true, `${width}px: settings navigation placement`);
      assert.equal(layout.count, 5);
      assert.equal(layout.active, { booking: 'Buchungen', spielplus: 'SpielPlus', notifications: 'Benachrichtigungen',
        calendar: 'Kalender', system: 'Systemeinstellungen' }[group]);
      assert.equal(layout.usable, true);
      assert.equal(layout.oneColumn, true, `${width}px ${group}: fields must be arranged in one column`);
    }
  }
  const selectors = {
    resource: '.resource-actions-cell',
    user: '.user-actions-cell',
    registration: '.registration-actions-cell',
    booking: '.booking-type-actions-cell',
  };
  for (const width of [320, 375, 700, 701, 800, 900]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: true });
    for (const [name, selector] of Object.entries(selectors)) {
      if (width > 700 && name !== 'user') continue;
      const content = fixtures[name];
      const html = `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style><main class="page-shell">${content}</main>`;
      await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html });
      const metrics = await evaluate(`(() => {
        const cell = document.querySelector('${selector}');
        const actions = cell.firstElementChild;
        const buttons = Array.from(actions.children).map(child => child.matches('button') ? child : child.querySelector('button, summary'));
        const rects = buttons.map(button => {
          const rect = button.getBoundingClientRect();
          return { y: rect.y, right: rect.right, scroll: button.scrollWidth, client: button.clientWidth };
        });
        const label = getComputedStyle(cell, '::before');
        return { label: label.display, labelContent: label.content, rects,
          width: document.documentElement.scrollWidth, viewport: innerWidth };
      })()`);
      assert.ok(metrics.label === 'none' || metrics.labelContent === 'none', `${name}: action label must be hidden at ${width}px`);
      assert.equal(metrics.rects.length, name === 'registration' ? 2 : 3);
      assert.ok(metrics.rects.every(rect => rect.y === metrics.rects[0].y && rect.scroll <= rect.client),
        `${name}: actions must fit in one row at ${width}px`);
      assert.ok(metrics.width <= metrics.viewport, `${name}: horizontal overflow at ${width}px`);
      if (name === 'resource') {
        assert.equal(await evaluate("document.querySelector('.resource-name-cell > span').textContent.trim()"), '↕ Platz A');
        assert.equal(await evaluate("getComputedStyle(document.querySelector('.resource-name-cell'), '::before').content"), '"Name"');
      }
      if (name === 'user') {
        assert.equal(await evaluate("getComputedStyle(document.querySelector('.user-management-table thead')).display"), 'none');
        const compact = await evaluate(`(() => {
          const row = document.querySelector('.user-management-table tbody tr');
          const fields = [...row.querySelectorAll('.user-mobile-cell > div')];
          const height = row.getBoundingClientRect().height;
          fields.forEach(field => { field.style.paddingTop = '.45rem'; field.style.paddingBottom = '.45rem'; });
          const previousHeight = row.getBoundingClientRect().height;
          fields.forEach(field => { field.style.paddingTop = ''; field.style.paddingBottom = ''; });
          return { height, previousHeight, labels: fields.map(field => field.dataset.label),
            buttons: [...row.querySelectorAll('.user-row-actions > button')]
              .map(button => button.getBoundingClientRect().height) };
        })()`);
        assert.deepEqual(compact.labels, [
          'Name', 'Mannschaften', 'Benutzername', 'E-Mail', 'Rolle', 'Status', 'Letzter Login',
        ]);
        assert.ok(compact.previousHeight - compact.height >= 50, `${width}px: user row must save at least 50px`);
        assert.ok(compact.buttons.every(height => height >= 40), `${width}px: action buttons must remain usable`);
        assert.equal(await evaluate(`(() => {
          const field = document.querySelector('.user-mobile-name [data-label="Mannschaften"]');
          return getComputedStyle(field, '::before').fontSize === getComputedStyle(field).fontSize;
        })()`), true, `${width}px: labels and values must have the same font size`);
        assert.equal(await evaluate("document.querySelector('.user-mobile-name [data-label=\"Mannschaften\"]').textContent"), 'U17 <Heim>');
        assert.equal(await evaluate("getComputedStyle(document.querySelector('.user-mobile-name [data-label=\"Mannschaften\"]')).display"), 'grid');
        assert.equal(await evaluate("document.querySelectorAll('.user-mobile-name [data-label=\"Mannschaften\"]')[1].textContent"), '—');
        assert.equal(await evaluate("document.querySelector('.user-mobile-name [data-label=\"Mannschaften\"] > *')"), null);
        assert.equal(await evaluate("document.querySelector('.user-mobile-login-activity [data-label=\"Letzter Login\"]').textContent"), '25.12.2026, 08:30');
        assert.equal(await evaluate("document.querySelectorAll('.user-mobile-login-activity [data-label=\"Letzter Login\"]')[1].textContent"), 'Noch nicht erfasst');
        assert.equal(await evaluate("document.querySelector('.user-management-table thead').textContent.includes('Logins (7 Tage)')"), false);
        await checkUserActionWidths(`${width}px, closed`);
        assert.equal(await evaluate("getComputedStyle(document.querySelector('.user-mobile-account > div'), '::before').content"), '"Benutzername"');
      }
    }
  }
  await command('Emulation.setDeviceMetricsOverride', { width: 1200, height: 900, deviceScaleFactor: 1, mobile: false });
  for (const name of Object.keys(selectors)) {
    const content = fixtures[name];
    const html = `<!doctype html><style>${css}</style><main class="page-shell">${content}</main>`;
    await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html });
    assert.equal(await evaluate("getComputedStyle(document.querySelector('table thead')).display"), 'table-header-group',
      `${name}: desktop table heading must remain visible`);
  }
  assert.equal(await evaluate("getComputedStyle(document.querySelector('.booking-type-actions')).display"), 'flex');
  await command('Page.setDocumentContent', {
    frameId: frameTree.frame.id,
    html: `<!doctype html><style>${css}</style><main class="page-shell">${fixtures.registration}</main>`,
  });
  assert.equal(await evaluate("getComputedStyle(document.querySelector('.registration-actions')).display"), 'flex');
  for (const width of [901, 1200]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><style>${css}</style><main class="page-shell">${fixtures.user}</main>`,
    });
    const team = await evaluate(`(() => {
      const th = [...document.querySelectorAll('.user-management-table thead th')].find(cell =>
        cell.classList.contains('user-desktop-cell') && cell.textContent === 'Mannschaften');
      const lastLogin = [...document.querySelectorAll('.user-management-table thead th')].find(cell =>
        cell.classList.contains('user-desktop-cell') && cell.textContent === 'Letzter Login');
      const cells = [...document.querySelectorAll('.user-management-table tbody tr:first-child td')];
      const visible = cells.filter(cell => getComputedStyle(cell).display !== 'none');
      return { header: getComputedStyle(th).display, lastLoginHeader: getComputedStyle(lastLogin).display,
        lastLogin: visible.find(cell => cell.textContent === '25.12.2026, 08:30')?.textContent,
        value: visible.find(cell => cell.textContent.includes('U17 <Heim>'))?.textContent,
        empty: document.querySelectorAll('.user-mobile-name [data-label="Mannschaften"]')[1].textContent };
    })()`);
    assert.equal(team.header, 'table-cell');
    assert.equal(team.lastLoginHeader, 'table-cell');
    assert.equal(team.lastLogin, '25.12.2026, 08:30');
    assert.match(team.value, /U17 <Heim>/);
    assert.equal(team.empty, '—');
    await checkUserActionWidths(`${width}px, closed`);
    await checkDesktopRightAlignment(`${width}px, closed`);
  }
  for (const width of [320, 900, 901, 1200]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width <= 900 });
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style><main class="page-shell">${fixtures.selfUser}</main>`,
    });
    await checkUserActionWidths(`${width}px, own account, closed`);
    if (width > 900) await checkDesktopRightAlignment(`${width}px, own account, closed`);
    const positions = await evaluate(`(() => {
      const actions = document.querySelector('.user-row-actions');
      const buttons = [...actions.querySelectorAll('button')].map(button => button.getBoundingClientRect());
      const grid = getComputedStyle(actions).gridTemplateColumns.split(' ').map(parseFloat);
      return { left: actions.getBoundingClientRect().left, buttons: buttons.map(rect => rect.left), grid,
        gap: parseFloat(getComputedStyle(actions).columnGap) };
    })()`);
    assert.ok(Math.abs(positions.buttons[1] - positions.buttons[0] - positions.grid[0] - positions.gap) < 1,
      `${width}px: own-account actions must retain their columns`);
  }
  await command('Page.setDocumentContent', {
    frameId: frameTree.frame.id, html: fixtures.layout.replace('</head>', `<style>${css}</style></head>`),
  });
  const passwordModule = readFileSync('www/assets/js/password-dialogs.mjs', 'utf8');
  await evaluate(`import('data:text/javascript;base64,${Buffer.from(passwordModule).toString('base64')}').then(module => module.initPasswordDialogs())`);
  const adminDialog = await evaluate(`(() => {
    document.querySelectorAll('[data-user-password]')[1].click();
    const dialog = document.querySelector('#user-password-dialog');
    return { open: dialog.open, id: dialog.querySelector('[name="id"]').value,
      name: dialog.querySelector('[data-password-user-name]').textContent, action: dialog.querySelector('form').getAttribute('action') };
  })()`);
  assert.deepEqual(adminDialog, { open: true, id: '4', name: 'Jörg Müller', action: '/?action=user-password' });
  await evaluate("document.querySelector('#user-password-dialog').close()");
  const ownDialog = await evaluate(`(() => {
    const menu = document.querySelector('#user-menu');
    menu.open = true;
    menu.querySelector('[data-own-password]').click();
    const dialog = document.querySelector('#own-password-dialog');
    return { open: dialog.open, menuOpen: menu.open, action: dialog.querySelector('form').getAttribute('action'),
      current: dialog.querySelector('[name="current_password"]').required,
      id: dialog.querySelector('[name="id"]') };
  })()`);
  assert.deepEqual(ownDialog, { open: true, menuOpen: false, action: '/?action=profile-password', current: true, id: null });
  const passwordButtons = await evaluate(`Array.from(document.querySelectorAll('#own-password-dialog .dialog-footer button'), button => ({
    text: button.textContent.trim(), left: button.getBoundingClientRect().left, right: button.getBoundingClientRect().right
  }))`);
  await evaluate("document.querySelector('#own-password-dialog').close()");
  const profileDialog = await evaluate(`(() => {
    const menu = document.querySelector('#user-menu');
    menu.open = true;
    menu.querySelector('[data-own-profile]').click();
    const dialog = document.querySelector('#own-profile-dialog');
    return { open: dialog.open, menuOpen: menu.open, action: dialog.querySelector('form').getAttribute('action'),
      name: dialog.querySelector('[name="name"]').value,
      teams: [...dialog.querySelectorAll('[name="team_ids[]"]')].map(input =>
        [input.value, input.labels[0].textContent, input.checked]),
      username: dialog.querySelector('#profile-username').readOnly };
  })()`);
  assert.deepEqual(profileDialog, { open: true, menuOpen: false, action: '/?action=profile-update',
    name: 'Anna Beispiel', teams: [['5', 'U17 <Heim>', true], ['6', 'U15', false]], username: true });
  const profileButtons = await evaluate(`Array.from(document.querySelectorAll('#own-profile-dialog .dialog-footer button'), button => ({
    text: button.textContent.trim(), left: button.getBoundingClientRect().left, right: button.getBoundingClientRect().right
  }))`);
  assert.deepEqual(profileButtons, passwordButtons, 'Profile and password dialog buttons must be identically placed');
  await evaluate("document.querySelector('#own-profile-dialog [name=name]').value = 'Nicht gespeichert'; document.querySelector('#own-profile-dialog').close()");
  await new Promise(resolve => setTimeout(resolve, 50));
  assert.equal(await evaluate("document.querySelector('#own-profile-dialog [name=name]').value"), 'Anna Beispiel');
  const pushDialog = await evaluate(`(() => {
    const menu = document.querySelector('#user-menu');
    menu.open = true;
    menu.querySelector('[data-own-push]').click();
    const dialog = document.querySelector('#own-push-dialog');
    return { open: dialog.open, menuOpen: menu.open, action: dialog.querySelector('form').getAttribute('action'),
      beta: menu.querySelector('[data-own-push] .badge').textContent,
      enabled: dialog.querySelector('[name="push_notifications_enabled"]').checked,
      deviceButtons: dialog.querySelectorAll('[data-push-controls] button').length,
      checking: dialog.querySelector('[data-push-toggle]').disabled };
  })()`);
  assert.deepEqual(pushDialog, { open: true, menuOpen: false, action: '/?action=push-settings-update',
    beta: 'Beta', enabled: true, deviceButtons: 1, checking: true });
  await evaluate("document.querySelector('#own-push-dialog [name=push_notifications_enabled]').checked = false; document.querySelector('#own-push-dialog').close()");
  await new Promise(resolve => setTimeout(resolve, 50));
  assert.equal(await evaluate("document.querySelector('#own-push-dialog [name=push_notifications_enabled]').checked"), true);
  const devicesModule = readFileSync('www/assets/js/push-devices.mjs', 'utf8');
  await evaluate(`(async () => {
    window.testDeviceCalls = [];
    window.testDeviceRows = [
      { id: 101, label: 'Chrome <Android>', registered_at: '2026-12-27T18:00:00Z' },
      { id: 102, label: 'Unbekanntes Gerät / Browser', registered_at: null },
    ];
    window.fetch = async (url, options) => {
      if (url === '/?api=push-devices') return Response.json({ devices: window.testDeviceRows });
      if (url === '/?api=push-device-remove') {
        window.testDeviceCalls.push([options.body.get('_csrf'), options.body.get('id')]);
        window.testDeviceRows = window.testDeviceRows.filter(row => row.id !== Number(options.body.get('id')));
        return Response.json({ success: true });
      }
      throw new Error('Unexpected request: ' + url);
    };
    const module = await import('data:text/javascript;base64,${Buffer.from(devicesModule).toString('base64')}');
    window.testDevices = module.initPushDevices(document, window, { csrfToken: 'csrf' }, async id => {
      window.testDeviceCalls.push(['removed', id]);
    });
    await window.testDevices.refresh();
    window.testDevices.setCurrent(101);
  })()`);
  const listedDevices = await evaluate(`Array.from(document.querySelectorAll('[data-push-devices-list] li'), item => ({
    text: item.textContent, markup: item.querySelector('android') !== null
  }))`);
  assert.equal(listedDevices.length, 2);
  assert.match(listedDevices[0].text, /Chrome <Android>.*Dieses Gerät/);
  assert.equal(listedDevices[0].markup, false);
  assert.match(listedDevices[1].text, /Datum unbekannt/);
  await evaluate(`document.querySelectorAll('[data-push-devices-list] li')[1].querySelector('button').click()`);
  assert.equal(await evaluate("document.querySelectorAll('[data-push-devices-list] li')[1].textContent.includes('Wirklich entfernen')"), true);
  await evaluate(`document.querySelectorAll('[data-push-devices-list] li')[1].querySelectorAll('button')[1].click()`);
  for (let attempt = 0; attempt < 20; attempt++) {
    if (await evaluate("document.querySelectorAll('[data-push-devices-list] li').length") === 1) break;
    await new Promise(resolve => setTimeout(resolve, 20));
  }
  assert.deepEqual(await evaluate('window.testDeviceCalls'), [['csrf', '102'], ['removed', 102]]);
  assert.equal(await evaluate("document.querySelectorAll('[data-push-devices-list] li').length"), 1);
  const devicesUrl = `data:text/javascript;base64,${Buffer.from(devicesModule).toString('base64')}`;
  const pushModule = readFileSync('www/assets/js/push-notifications.mjs', 'utf8')
    .replace("'./push-devices.mjs'", JSON.stringify(devicesUrl));
  await evaluate(`(async () => {
    window.testPushRegistered = true;
    window.testPushUnsubscribed = false;
    const subscription = {
      endpoint: 'https://fcm.googleapis.com/fcm/send/test',
      async unsubscribe() { window.testPushUnsubscribed = true; return true; }
    };
    const registration = { pushManager: { async getSubscription() {
      return window.testPushUnsubscribed ? null : subscription;
    } } };
    const browser = {
      isSecureContext: true, PushManager: {}, Notification: { permission: 'granted' },
      navigator: { serviceWorker: { async getRegistration() { return registration; } } },
      async fetch(url) {
        if (url === '/?api=push-status') return Response.json({ registered: window.testPushRegistered,
          device_id: window.testPushRegistered ? 101 : null });
        if (url === '/?api=push-devices') return Response.json({ devices: window.testPushRegistered
          ? [{ id: 101, label: 'Chrome · Android', registered_at: null }] : [] });
        if (url === '/?api=push-device-remove') { window.testPushRegistered = false; return Response.json({ success: true }); }
        throw new Error('Unexpected request: ' + url);
      }
    };
    const module = await import('data:text/javascript;base64,${Buffer.from(pushModule).toString('base64')}');
    module.initPushNotifications(document, browser, { csrfToken: 'csrf' });
  })()`);
  for (let attempt = 0; attempt < 20; attempt++) {
    if (await evaluate("document.querySelector('[data-push-devices-list] li')?.textContent.includes('Dieses Gerät')")) break;
    await new Promise(resolve => setTimeout(resolve, 20));
  }
  assert.equal(await evaluate("document.querySelector('[data-push-toggle]').textContent"), 'Auf diesem Gerät deaktivieren');
  await evaluate("document.querySelector('[data-push-devices-list] li button').click()");
  await evaluate("document.querySelectorAll('[data-push-devices-list] li button')[1].click()");
  for (let attempt = 0; attempt < 20; attempt++) {
    if (await evaluate("window.testPushUnsubscribed && document.querySelector('[data-push-toggle]').textContent === 'Auf diesem Gerät aktivieren'")) break;
    await new Promise(resolve => setTimeout(resolve, 20));
  }
  assert.equal(await evaluate('window.testPushUnsubscribed'), true);
  assert.equal(await evaluate("document.querySelector('[data-push-toggle]').textContent"), 'Auf diesem Gerät aktivieren');
  const searchModule = readFileSync('www/assets/js/user-search.mjs', 'utf8');
  for (const width of [320, 1200]) {
    await command('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 700 });
    await command('Page.setDocumentContent', {
      frameId: frameTree.frame.id,
      html: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style><main class="page-shell">${fixtures.user}</main>`,
    });
    assert.equal(await evaluate("document.querySelector('[data-user-search]').hidden"), true);
    await evaluate(`import('data:text/javascript;base64,${Buffer.from(searchModule).toString('base64')}').then(module => module.initUserSearch())`);
    const search = async text => evaluate(`(() => {
      const input = document.querySelector('#user-search');
      input.value = ${JSON.stringify(text)};
      input.dispatchEvent(new Event('input', { bubbles: true }));
      return {
        visible: Array.from(document.querySelectorAll('[data-user-search-row]'))
          .filter(row => getComputedStyle(row).display !== 'none')
          .map(row => row.querySelector('[data-edit-user]').dataset.userId),
        status: document.querySelector('[data-user-search-status]').textContent,
      };
    })()`);
    assert.equal(await evaluate("document.querySelector('[data-user-search]').hidden"), false);
    for (const query of [' ANn ', 'BEISPIEL', 'anna', 'EMAILADRESSE@']) {
      assert.deepEqual((await search(query)).visible, ['2'], `${query}: first user's fields should match`);
    }
    for (const query of ['JÖRG', 'mu\u0308ller', 'OERG']) {
      assert.deepEqual((await search(query)).visible, ['4'], `${query}: second user's fields should match`);
    }
    for (const query of ['manager', 'deaktiviert', 'unbekannt']) {
      const result = await search(query);
      assert.deepEqual(result.visible, []);
      assert.equal(result.status, 'Keine passenden Benutzer gefunden.');
    }
    const cleared = await search('');
    assert.deepEqual(cleared.visible, ['2', '4']);
    assert.equal(cleared.status, '');
    assert.equal(await evaluate("document.querySelectorAll('[data-user-search-row] [data-edit-user]').length"), 2);
  }
  await command('Page.setDocumentContent', {
    frameId: frameTree.frame.id,
    html: `<!doctype html><main>${fixtures.emptyUsers}</main>`,
  });
  assert.equal(await evaluate("document.querySelector('[data-user-search]') === null"), true);
  assert.equal(await evaluate("document.body.textContent.includes('Es sind noch keine Benutzer angelegt.')"), true);
  console.log('Settings layouts fit mobile widths and retain usable actions.');
} finally {
  if (ws) ws.close();
  chrome.kill();
  await once(chrome, 'exit').catch(() => {});
  await rm(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
}
