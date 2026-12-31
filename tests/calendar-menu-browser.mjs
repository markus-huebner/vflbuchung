import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { once } from 'node:events';
import { readFileSync } from 'node:fs';

const profile = await mkdtemp(join(tmpdir(), 'vfl-calendar-menu-'));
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
  const exceptions = [];
  const fixtures = new Map();
  let activeRole = null;
  const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++nextId;
    const timeout = setTimeout(() => { pending.delete(id); reject(new Error(`CDP timeout: ${method}`)); }, 20000);
    pending.set(id, {
      resolve: value => { clearTimeout(timeout); resolve(value); },
      reject: error => { clearTimeout(timeout); reject(error); },
    });
    ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  ws.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.id) {
      const request = pending.get(message.id);
      if (request) {
        pending.delete(message.id);
        if (message.error) request.reject(new Error(JSON.stringify(message.error)));
        else request.resolve(message.result);
      }
    } else if (message.method === 'Runtime.exceptionThrown') {
      exceptions.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
    } else if (message.method === 'Fetch.requestPaused') {
      const url = new URL(message.params.request.url);
      if (message.params.resourceType === 'Document') {
        activeRole = url.searchParams.get('menu-test');
        void send('Fetch.fulfillRequest', {
          requestId: message.params.requestId,
          responseCode: 200,
          responseHeaders: [{ name: 'Content-Type', value: 'text/html; charset=utf-8' }],
          body: Buffer.from(fixtures.get(activeRole)).toString('base64'),
        }, message.sessionId).catch(error => exceptions.push(error.message));
      } else if (activeRole && activeRole !== 'public' && url.searchParams.get('type') === 'cabin') {
        void send('Fetch.fulfillRequest', {
          requestId: message.params.requestId, responseCode: 200,
          responseHeaders: [{ name: 'Content-Type', value: 'application/json' }],
          body: Buffer.from('[]').toString('base64'),
        }, message.sessionId).catch(error => exceptions.push(error.message));
      } else {
        void send('Fetch.continueRequest', { requestId: message.params.requestId }, message.sessionId)
          .catch(error => exceptions.push(error.message));
      }
    }
  });
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const command = (method, params) => send(method, params, sessionId);
  await command('Page.enable');
  await command('Runtime.enable');
  await command('Fetch.enable', {
    patterns: [
      { urlPattern: 'http://localhost:8100/?menu-test=*', resourceType: 'Document' },
      { urlPattern: 'http://localhost:8100/?api=events*' },
    ],
  });
  const evaluate = async expression => {
    const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || 'Evaluation failed');
    return result.result.value;
  };
  const waitFor = async expression => {
    for (let attempt = 0; attempt < 150; attempt += 1) {
      if (await evaluate(expression)) return;
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    throw new Error(`Browser condition timed out: ${expression}`);
  };
  const resize = width => command('Emulation.setDeviceMetricsOverride', {
    width, height: 900, deviceScaleFactor: 1, mobile: width <= 700,
  });
  const checkHourGrid = async (type) => {
    const metrics = await evaluate(`(() => {
      const root = document.querySelector('#${type}-day');
      const hours = Array.from(root.querySelectorAll('.resource-time-axis .resource-hour'));
      return {
        labels: hours.map(hour => hour.textContent),
        rowHeight: parseFloat(getComputedStyle(hours[0]).height),
        laneHeight: root.querySelector('.resource-lane').getBoundingClientRect().height,
        lineHeight: parseFloat(getComputedStyle(root.querySelector('.resource-hour-line')).height),
        viewportHeight: root.clientHeight,
        headingHeight: root.querySelector('.resource-time-axis-heading').getBoundingClientRect().height,
      };
    })()`);
    const first = Number(metrics.labels[0].slice(0, 2));
    const last = first + metrics.labels.length;
    assert.ok(first <= 10 && last >= 21, 'The day view must include the default 10:00–21:00 range');
    assert.deepEqual(metrics.labels, Array.from({ length: last - first }, (_, index) => `${String(first + index).padStart(2, '0')}:00`));
    const hourHeight = Math.max(64 * 0.8, (metrics.viewportHeight - metrics.headingHeight - 4) / (last - first));
    assert.ok(Math.abs(metrics.rowHeight - hourHeight) < 0.05, JSON.stringify(metrics));
    assert.ok(Math.abs(metrics.lineHeight - hourHeight) < 0.05);
    assert.ok(Math.abs(metrics.laneHeight - (last - first) * hourHeight) < 0.1);
  };
  const checkCalendarHeight = async () => {
    await checkCalendarBottom();
    const previousHeight = await evaluate(`document.querySelector('[data-calendar-view]:not([hidden]) > :not([hidden])').clientHeight`);
    await evaluate(`document.querySelector('.calendar-legend').style.paddingBottom = '80px'`);
    await checkCalendarBottom();
    const smallerHeight = await evaluate(`document.querySelector('[data-calendar-view]:not([hidden]) > :not([hidden])').clientHeight`);
    assert.ok(smallerHeight < previousHeight, 'A taller legend must reduce the scroll surface, not extend the page');
    await evaluate(`document.querySelector('.calendar-legend').style.paddingBottom = ''`);
    await checkCalendarBottom();
    assert.equal(
      await evaluate(`document.querySelector('[data-calendar-view]:not([hidden]) > :not([hidden])').clientHeight`),
      previousHeight,
      'A smaller legend must return all available height to the calendar',
    );
  };
  const checkCalendarBottom = async () => {
    await waitFor(`(() => {
      const frame = document.querySelector('.calendar-frame');
      const padding = parseFloat(getComputedStyle(frame.closest('.page-shell')).paddingBottom);
      return Math.abs(frame.getBoundingClientRect().bottom + scrollY + padding - innerHeight) < 1;
    })()`);
  };
  const checkDateControl = async () => {
    const metrics = await evaluate(`(() => {
      const picker = document.querySelector('#calendar-date-picker');
      const label = document.querySelector('#calendar-range');
      const reserve = document.querySelector('.calendar-date-reserve');
      const navigation = document.querySelector('.calendar-navigation');
      const original = label.textContent;
      const originalReserve = reserve.textContent;
      const sizes = ['Do 01.01.2026', 'Mo 31.12.2026', '01.01.–07.01.', '28.12.–03.01.'].map((value, index) => {
        reserve.textContent = index < 2 ? 'Mo 00.00.0000' : '00.00.–00.00.';
        label.textContent = value;
        const rect = picker.getBoundingClientRect();
        return { width: rect.width, height: rect.height, clipped: label.scrollWidth > label.clientWidth };
      });
      label.textContent = original;
      reserve.textContent = originalReserve;
      return {
        sizes,
        original,
        navigationFits: navigation.scrollWidth <= navigation.clientWidth,
        previousHeight: document.querySelector('#calendar-prev').getBoundingClientRect().height,
        nextHeight: document.querySelector('#calendar-next').getBoundingClientRect().height,
        rootSize: parseFloat(getComputedStyle(document.documentElement).fontSize),
        arrow: picker.textContent.includes('⌄'),
      };
    })()`);
    assert.match(metrics.original, /^(?:(?:So|Mo|Di|Mi|Do|Fr|Sa) \d{2}\.\d{2}\.\d{4}|\d{2}\.\d{2}\.–\d{2}\.\d{2}\.)$/);
    assert.equal(metrics.navigationFits, true, 'Calendar navigation must fit without horizontal scrolling');
    assert.equal(metrics.arrow, false);
    assert.equal(metrics.sizes[0].width, metrics.sizes[1].width, 'Day widths must remain stable');
    assert.equal(metrics.sizes[2].width, metrics.sizes[3].width, 'Week widths must remain stable');
    for (const size of metrics.sizes) {
      assert.equal(size.height, metrics.previousHeight);
      assert.equal(size.height, metrics.nextHeight);
      assert.equal(size.clipped, false);
      assert.ok(size.width < 15 * metrics.rootSize, 'Date control must remain compact');
    }
  };
  const open = async () => {
    await evaluate(`if (!document.querySelector('#calendar-actions-menu').open) document.querySelector('#calendar-actions-menu > summary').click()`);
    await waitFor(`document.querySelector('#calendar-actions-menu').open`);
  };
  const checkAccountMenu = async role => {
    if (role === 'public') {
      assert.equal(await evaluate(`document.querySelector('#user-menu')`), null);
      assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('.navbar-nav a')).map(link => link.getAttribute('href'))`), ['/?page=login']);
      return;
    }
    assert.equal(await evaluate(`document.querySelector('#user-menu').open`), false);
    assert.equal(await evaluate(`document.querySelector('.user-account-name').textContent`), 'Menu Test');
    assert.equal(await evaluate(`document.querySelector('.user-account-name').closest('#user-menu')`), null);
    const nameVisible = await evaluate(`getComputedStyle(document.querySelector('.user-account-name')).display !== 'none'`);
    if (await evaluate(`innerWidth === 1200`)) assert.equal(nameVisible, true, `${role}: name visible on desktop`);
    if (nameVisible) {
      assert.equal(await evaluate(`document.querySelector('.user-account-name').getBoundingClientRect().right <= document.querySelector('#user-menu').getBoundingClientRect().left`), true);
      await evaluate(`document.querySelector('.user-account-name').click()`);
      assert.equal(await evaluate(`document.querySelector('#user-menu').open`), false);
    }
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('#user-menu > summary')).borderTopWidth`), '0px');
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('#user-menu > summary'), '::after').display`), 'none');
    assert.equal(await evaluate(`document.querySelector('#user-menu > summary svg circle') !== null`), true);
    await evaluate(`document.querySelector('#user-menu > summary').click()`);
    await waitFor(`document.querySelector('#user-menu').open`);
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('#user-menu > summary'), '::after').display`), 'none');
    assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('#user-menu .user-actions-menu-items > button')).map(button => button.textContent.trim())`), ['Mein Profil', 'Passwort ändern']);
    assert.equal(await evaluate(`document.querySelector('#settings-menu') !== null`), role === 'admin' || role === 'manager');
    assert.equal(await evaluate(`document.querySelector('#user-menu form').getAttribute('method')`), 'post');
    assert.equal(await evaluate(`document.querySelector('#user-menu form input[name="_csrf"]').value`), 'test-csrf');
    assert.equal(await evaluate(`(() => { const r=document.querySelector('#user-menu .user-actions-menu-items').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
    await evaluate(`document.querySelector('#user-menu > summary').focus()`);
    await command('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
    await waitFor(`!document.querySelector('#user-menu').open`);
    assert.equal(await evaluate(`document.activeElement === document.querySelector('#user-menu > summary')`), true);
    await evaluate(`document.querySelector('#user-menu > summary').click(); document.querySelector('main').dispatchEvent(new PointerEvent('pointerdown', {bubbles:true}));`);
    assert.equal(await evaluate(`document.querySelector('#user-menu').open`), false);
    if (role === 'admin' || role === 'manager') {
      assert.equal(await evaluate(`document.querySelector('#settings-menu > summary').getAttribute('aria-label')`), 'Einstellungen');
      assert.equal(await evaluate(`getComputedStyle(document.querySelector('#settings-menu > summary'), '::after').display`), 'none');
      assert.equal(await evaluate(`document.querySelector('#user-menu').getBoundingClientRect().right <= document.querySelector('#settings-menu').getBoundingClientRect().left`), true);
      assert.equal(await evaluate(`document.querySelector('.user-account').lastElementChild.id`), 'settings-menu');
      await evaluate(`document.querySelector('#settings-menu > summary').click()`);
      await waitFor(`document.querySelector('#settings-menu').open`);
      assert.equal(await evaluate(`getComputedStyle(document.querySelector('#settings-menu > summary'), '::after').display`), 'none');
      assert.deepEqual(
        await evaluate(`Array.from(document.querySelectorAll('#settings-menu a')).map(link => link.getAttribute('href'))`),
        role === 'admin'
          ? ['/?page=users', '/?page=registrations', '/?page=resources&category=pitch', '/?page=resources&category=bus', '/?page=resources&category=cabin', '/?page=teams', '/?page=booking-types', '/?page=spielplus', '/?page=booking-mails', '/?page=functional-settings&group=booking', '/?page=functional-settings&group=spielplus', '/?page=functional-settings&group=notifications', '/?page=functional-settings&group=calendar', '/?page=system-settings']
          : ['/?page=registrations', '/?page=teams', '/?page=spielplus', '/?page=booking-mails'],
      );
      assert.deepEqual(
        await evaluate(`Array.from(document.querySelectorAll('#settings-menu section h2')).map(heading => heading.textContent)`),
        ['Benutzer', 'Ressourcen', 'Termine'],
      );
      assert.equal(await evaluate(`document.querySelector('#settings-menu .user-actions-menu-items').lastElementChild.matches('.settings-submenu')`), role === 'admin');
      if (role === 'admin') {
        assert.equal(await evaluate(`document.querySelector('#settings-menu .settings-submenu > summary').textContent.trim()`), 'Einstellungen');
        assert.equal(await evaluate(`document.querySelector('#settings-menu .settings-submenu').open`), false);
        await evaluate(`document.querySelector('#settings-menu .settings-submenu > summary').click()`);
        await waitFor(`document.querySelector('#settings-menu .settings-submenu').open`);
      }
      assert.equal(await evaluate(`!!document.querySelector('#settings-resources + a ~ a[href="/?page=booking-types"]')`), role === 'admin');
      assert.equal(await evaluate(`document.querySelector('#settings-menu [data-delete-period-open]') !== null`), true);
      assert.equal(await evaluate(`(() => { const r=document.querySelector('#settings-menu .user-actions-menu-items').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
      if (role === 'admin') {
        // The submenu keeps its native state; collapse it for the next check on this page.
        await evaluate(`document.querySelector('#settings-menu .settings-submenu > summary').click()`);
        await waitFor(`!document.querySelector('#settings-menu .settings-submenu').open`);
      }
      await evaluate(`document.querySelector('#settings-menu > summary').focus()`);
      await command('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
      await waitFor(`!document.querySelector('#settings-menu').open`);
      assert.equal(await evaluate(`document.activeElement === document.querySelector('#settings-menu > summary')`), true);
      await evaluate(`document.querySelector('#settings-menu > summary').click(); document.querySelector('main').dispatchEvent(new PointerEvent('pointerdown', {bubbles:true}));`);
      assert.equal(await evaluate(`document.querySelector('#settings-menu').open`), false);
    }
  };
  const checkBrand = async (wrapped, label) => {
    const metrics = await evaluate(`(() => {
      const brand = document.querySelector('.navbar-brand');
      const title = document.querySelector('.navbar-brand-title');
      const logo = document.querySelector('.navbar-brand-logo').getBoundingClientRect();
      const navigation = document.querySelector('.navbar-nav').getBoundingClientRect();
      const range = document.createRange();
      range.selectNodeContents(title);
      const lines = [...range.getClientRects()];
      const rect = title.getBoundingClientRect();
      return {
        text: title.textContent,
        lines: lines.length,
        logoRight: logo.right,
        titleLeft: rect.left,
        brandRight: brand.getBoundingClientRect().right,
        navigationLeft: navigation.left,
        navigationRight: navigation.right,
        viewport: innerWidth,
        document: document.documentElement.scrollWidth,
      };
    })()`);
    assert.equal(metrics.text, 'Platz- und Busbelegung');
    if (wrapped !== null) assert.equal(metrics.lines > 1, wrapped, `${label}: title wrapping ${JSON.stringify(metrics)}`);
    assert.ok(metrics.logoRight <= metrics.titleLeft && metrics.brandRight <= metrics.navigationLeft, `${label}: header elements must not overlap`);
    assert.ok(metrics.navigationRight <= metrics.viewport && metrics.document <= metrics.viewport, `${label}: header must fit the viewport`);
  };
  for (const type of ['pitch', 'bus']) {
    await resize(320);
    await command('Page.navigate', { url: `http://localhost:8100/?calendar=${type}` });
    await waitFor(`new URL(location.href).searchParams.get('calendar') === '${type}' && document.querySelector('[data-calendar-view="${type}"]')?.hidden === false && document.querySelector('#${type}-day .resource-time-axis') && document.querySelector('[data-calendar-resource="${type}"]:checked')`);
    assert.equal(await evaluate(`document.documentElement.scrollWidth <= 320`), true);
    assert.equal(await evaluate(`document.querySelectorAll('[data-calendar-link]').length`), 0);
  }
  await evaluate(`document.querySelector('.navbar-brand').click()`);
  await waitFor(`new URL(location.href).searchParams.get('calendar') === 'pitch' && document.querySelector('[data-calendar-view="pitch"]')?.hidden === false && document.querySelector('[data-calendar-resource="pitch"]:checked')`);
  await command('Page.navigate', { url: 'http://localhost:8100/?calendar=bus' });
  await waitFor(`new URL(location.href).searchParams.get('calendar') === 'bus' && document.querySelector('[data-calendar-view="bus"]')?.hidden === false`);
  await evaluate(`document.querySelector('.navbar-brand img').click()`);
  await waitFor(`new URL(location.href).searchParams.get('calendar') === 'pitch' && document.querySelector('[data-calendar-view="pitch"]')?.hidden === false && document.querySelector('[data-calendar-resource="pitch"]:checked')`);
  await command('Page.navigate', { url: 'http://localhost:8100/?calendar=cabin' });
  await waitFor(`new URL(location.href).searchParams.get('calendar') === 'pitch' && document.querySelector('[data-calendar-view="pitch"]')?.hidden === false`);
  assert.equal(await evaluate(`document.querySelector('[data-calendar-resource="cabin"]')`), null);
  await open();
  await evaluate(`document.querySelector('[data-calendar-resource="pitch"]').click()`);
  await waitFor(`!document.querySelector('[data-calendar-view="pitch"]').hidden && !document.querySelector('#calendar-actions-menu').open`);
  assert.equal(await evaluate(`new URL(location.href).searchParams.get('calendar')`), 'pitch');
  await command('Page.reload');
  await waitFor(`document.querySelector('[data-calendar-view="pitch"]')?.hidden === false && document.querySelector('[data-calendar-resource="pitch"]:checked')`);
  for (const role of ['public', 'trainer', 'manager', 'admin']) {
    const user = role === 'public' ? 'null' : `['role'=>'${role}','name'=>'Menu Test']`;
    fixtures.set(role, execFileSync('docker', ['exec', '-i', 'php_apache_web', 'php'], {
      input: `<?php require '/var/www/app/www/vendor/autoload.php'; $user=${user}; echo App\\Views::layout('Menu test', App\\Views::calendar($user,'test-csrf',[]), $user, 'test-csrf', 'http://localhost:8100');`,
      encoding: 'utf8',
    }));
    await resize(390);
    await command('Page.navigate', { url: `http://localhost:8100/?menu-test=${role}` });
    await waitFor(`document.querySelector('#calendar-range')?.textContent && document.querySelector('#calendar-actions')?.parentElement.matches('.calendar-heading-toolbar')`);
    assert.equal(await evaluate(`new URL(location.href).searchParams.get('calendar')`), await evaluate(`document.querySelector('[data-calendar-resource]:checked').dataset.calendarResource`));
    assert.equal(await evaluate(`new URL(location.href).searchParams.get('menu-test')`), role);
    await checkHourGrid(await evaluate(`document.querySelector('[data-calendar-resource]:checked').dataset.calendarResource`));
    await checkCalendarHeight();
    await checkDateControl();
    const width = await evaluate(`(() => {
      const shell = document.querySelector('main');
      const style = getComputedStyle(shell);
      return {
        viewport: innerWidth,
        document: document.documentElement.scrollWidth,
        available: shell.getBoundingClientRect().width - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
        calendar: document.querySelector('.calendar-main-content').getBoundingClientRect().width,
      };
    })()`);
    console.log(`${role}: mobile widths ${JSON.stringify(width)}`);
    assert.ok(Math.abs(width.calendar - width.available) <= 1, `${role}: calendar must use the available mobile width`);
    assert.ok(width.document <= 390 && width.viewport <= 390, `${role}: mobile layout must not exceed the 390px device width`);
    assert.equal(await evaluate(`document.querySelector('#calendar-actions-menu').open`), false);
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('[data-calendar-actions-panel]')).display`), 'none');
    assert.equal(await evaluate(`document.querySelectorAll('#calendar-actions-menu [data-calendar-resource]').length`), role === 'public' ? 2 : 3);
    assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('#calendar-resource-controls [data-calendar-resource]'), option => option.dataset.calendarResource)`), role === 'public' ? ['pitch', 'bus'] : ['pitch', 'cabin', 'bus']);
    assert.equal(await evaluate(`document.querySelectorAll('#calendar-actions-menu [data-calendar-resource]:checked').length`), 1);
    assert.equal(await evaluate(`document.querySelector('#calendar-resource-controls').closest('#calendar-actions-menu') !== null`), true);
    assert.equal(await evaluate(`document.querySelector('#calendar-resource-switcher')`), null);
    assert.equal(await evaluate(`document.querySelectorAll('#calendar-resource-controls input[type="radio"]').length`), role === 'public' ? 2 : 3);
    assert.equal(await evaluate(`document.querySelectorAll('#calendar-view-controls input[type="radio"]').length`), 2);
    assert.equal(await evaluate(`document.querySelectorAll('#calendar-view-controls input:checked').length`), 1);
    await checkAccountMenu(role);
    assert.equal(await evaluate(`document.querySelectorAll('[data-booking-option]').length`), role === 'public' ? 0 : 2);
    assert.equal(await evaluate(`document.querySelectorAll('#booking-create-menu').length`), role === 'public' ? 0 : 1);
    assert.equal(await evaluate(`document.querySelector('#calendar-actions-menu').querySelectorAll('[data-booking-option]').length`), 0);
    if (role !== 'public') {
      assert.equal(await evaluate(`document.querySelector('#booking-create-menu').parentElement.id`), 'calendar-actions');
      assert.equal(await evaluate(`document.querySelector('#booking-create-menu > summary .booking-create-plus').textContent`), '+');
      assert.equal(await evaluate(`getComputedStyle(document.querySelector('.booking-create-label')).display`), 'none');
      assert.equal(await evaluate(`document.querySelector('#booking-create-menu > summary').getAttribute('aria-label')`), role === 'trainer' ? 'Buchungsanfrage stellen' : 'Buchung anlegen');
      assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('#booking-create-menu [data-booking-option]'), option => option.textContent.trim())`),
        role === 'trainer' ? ['Platz anfragen', 'Fahrzeug anfragen'] : ['Platzbuchung', 'Fahrzeugbuchung']);
      assert.equal(await evaluate(`document.querySelector('#booking-create-menu').open`), false);
    }
    await open();
    assert.equal(await evaluate(`(() => { const r=document.querySelector('[data-calendar-actions-panel]').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
    assert.equal(await evaluate(`document.querySelector('[data-calendar-view-group]') !== null`), true);
    assert.equal(await evaluate(`document.querySelector('#full-day-toggle')`), null);
    assert.equal(await evaluate(`document.querySelector('[data-calendar-settings-group]')`), null);
    const rows = await evaluate(`Array.from(document.querySelectorAll('[data-calendar-actions-panel] .calendar-menu-row, [data-calendar-actions-panel] .booking-create-option, [data-calendar-actions-panel] .calendar-option')).filter(element => element.getBoundingClientRect().height > 0).map(element => { const style=getComputedStyle(element); return [style.minHeight, style.padding, style.borderRadius, style.fontSize]; })`);
    assert.ok(rows.length >= 3);
    for (const row of rows) assert.deepEqual(row, rows[0], `${role}: all menu rows must share one presentation`);
    await evaluate(`document.querySelector('[data-calendar-resource="bus"]').click()`);
    await waitFor(`!document.querySelector('[data-calendar-view="bus"]').hidden && document.querySelector('[data-calendar-resource="bus"]:checked') && !document.querySelector('[data-calendar-resource="bus"]').disabled && !document.querySelector('#calendar-actions-menu').open`);
    assert.equal(await evaluate(`new URL(location.href).searchParams.get('calendar')`), 'bus');
    await checkHourGrid('bus');
    await checkCalendarHeight();
    assert.equal(await evaluate(`document.querySelectorAll('[data-calendar-resource]:checked').length`), 1);
    await open();
    await evaluate(`document.querySelector('[data-view="week"]').click()`);
    await waitFor(`!document.querySelector('#bus-week').hidden && !document.querySelector('#calendar-view-controls').disabled`);
    await checkCalendarHeight();
    const weekWidths = await evaluate(`(() => {
      const table = document.querySelector('#bus-week table');
      return {
        table: table.getBoundingClientRect().width,
        days: [...table.querySelectorAll('thead th')].slice(1).map(cell => cell.getBoundingClientRect().width),
      };
    })()`);
    assert.ok(weekWidths.table >= 960, 'Week columns must not collapse on a narrow screen');
    assert.ok(weekWidths.days.every(width => width >= 100), 'Every weekday must retain a readable column width');
    assert.ok(Math.max(...weekWidths.days) - Math.min(...weekWidths.days) < 1, 'Weekday columns must stay equally wide');
    assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('[data-view]:checked'), item => item.value)`), ['week']);
    assert.equal(await evaluate(`document.querySelector('#full-day-toggle-wrap')`), null);
    assert.equal(await evaluate(`document.querySelector('#calendar-actions-menu').open`), false);
    if (role !== 'public') {
      await open();
      await evaluate(`document.querySelector('[data-calendar-resource="cabin"]').click()`);
      await waitFor(`!document.querySelector('[data-calendar-view="cabin"]').hidden && !document.querySelector('#cabin-week').hidden && !document.querySelector('#calendar-actions-menu').open`);
      assert.equal(await evaluate(`new URL(location.href).searchParams.get('calendar')`), 'cabin');
      assert.equal(await evaluate(`document.querySelector('#cabin-week table thead th').textContent`), 'Kabine');
      assert.equal(await evaluate(`sessionStorage.getItem('vflbuchung:calendar-resource-type')`), 'cabin');
      await open();
      await evaluate(`document.querySelector('[data-view="day"]').click()`);
      await waitFor(`!document.querySelector('#cabin-day').hidden && !document.querySelector('#calendar-view-controls').disabled`);
      await checkHourGrid('cabin');
      await command('Page.reload');
      await waitFor(`document.querySelector('[data-calendar-resource="cabin"]:checked') && !document.querySelector('[data-calendar-view="cabin"]').hidden && document.querySelector('#cabin-day .resource-time-axis')`);
      assert.equal(await evaluate(`document.querySelector('[data-calendar-legend="cabin"]').hidden`), false);
      await evaluate(`document.querySelector('[data-calendar-print]').click()`);
      assert.equal(await evaluate(`document.querySelector('#cabin-pdf-dialog').open`), true);
      assert.deepEqual(await evaluate(`Array.from(document.querySelectorAll('[data-cabin-pdf-format]'), button => button.dataset.cabinPdfFormat)`), ['standard', 'tournament']);
      await evaluate(`document.querySelector('[data-cabin-pdf-close]').click()`);
      assert.equal(await evaluate(`document.querySelector('#cabin-pdf-dialog').open`), false);
      await open();
      await evaluate(`document.querySelector('[data-calendar-resource="bus"]').click()`);
      await waitFor(`!document.querySelector('[data-calendar-view="bus"]').hidden && !document.querySelector('#calendar-actions-menu').open`);
      await open();
      await evaluate(`document.querySelector('[data-view="week"]').click()`);
      await waitFor(`!document.querySelector('#bus-week').hidden && !document.querySelector('#calendar-view-controls').disabled`);
    }
    if (role !== 'public') {
      for (const mode of ['pitch', 'bus']) {
        await evaluate(`document.querySelector('#booking-create-menu > summary').click()`);
        await waitFor(`document.querySelector('#booking-create-menu').open && !document.querySelector('#calendar-actions-menu').open`);
        assert.equal(await evaluate(`(() => { const r=document.querySelector('.booking-create-options').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
        await evaluate(`document.querySelector('[data-booking-option][data-resource-mode="${mode}"]').click()`);
        await waitFor(`document.querySelector('#booking-dialog').open && !document.querySelector('#booking-create-menu').open`);
        assert.equal(await evaluate(`document.querySelector('#booking-form').elements.resource_mode.value`), mode);
        assert.equal(await evaluate(`Boolean(document.activeElement.closest('#booking-dialog'))`), true);
        if (mode === 'pitch') {
          await resize(1200);
          const multiDayFields = await evaluate(`(() => {
            const form = document.querySelector('#booking-form');
            const toggle = form.querySelector('[data-booking-multi-day]');
            const endDate = form.querySelector('[data-booking-end-date]');
            const endDateWrap = form.querySelector('[data-booking-end-date-wrap]');
            const startDate = form.querySelector('[data-booking-date]');
            const singleLabel = form.querySelector('[data-booking-date-label-single]');
            const multiLabel = form.querySelector('[data-booking-date-label-multi]');
            const initial = [toggle.checked, endDateWrap.hidden, endDate.disabled];
            const fields = [
              form.querySelector('[data-booking-start-date-wrap]'),
              form.querySelector('[data-booking-time-wrap="start"]'),
              endDateWrap,
              form.querySelector('[data-booking-time-wrap="end"]'),
            ];
            const singleDayLabels = [
              getComputedStyle(singleLabel).display !== 'none',
              getComputedStyle(multiLabel).display === 'none',
            ];
            toggle.click();
            const visible = !endDateWrap.hidden && !endDate.disabled && endDate.required;
            const multiDayLabels = [
              getComputedStyle(singleLabel).display === 'none',
              getComputedStyle(multiLabel).display !== 'none',
            ];
            const boxes = fields.map(field => field.getBoundingClientRect());
            const sameRow = boxes.every(box => Math.abs(box.top - boxes[0].top) < 1);
            const ordered = boxes.every((box, index) => index === 0 || boxes[index - 1].right <= box.left + 1);
            const nextDate = new Date(startDate.value + 'T12:00:00Z');
            nextDate.setUTCDate(nextDate.getUTCDate() + 2);
            const expected = nextDate.toISOString().slice(0, 10);
            endDate.value = expected;
            endDate.dispatchEvent(new Event('input', { bubbles: true }));
            endDate.dispatchEvent(new Event('change', { bubbles: true }));
            const submitted = form.elements.ends_at.value.slice(0, 10);
            toggle.click();
            const reset = endDateWrap.hidden && endDate.disabled
              && form.elements.ends_at.value.slice(0, 10) === startDate.value;
            return [initial, visible, submitted === expected, reset, singleDayLabels, multiDayLabels, sameRow, ordered];
          })()`);
          assert.deepEqual(multiDayFields, [[false, true, true], true, true, true, [true, true], [true, true], true, true]);
          await resize(390);
          const bookingDefaults = await evaluate(`(() => {
            const form = document.querySelector('#booking-form');
            const type = form.elements.event_type;
            const startTime = form.querySelector('[data-booking-time="start"]');
            const gameStart = form.elements.game_start_time;
            gameStart.value = '';
            startTime.value = '10:00';
            startTime.dispatchEvent(new Event('input', { bubbles: true }));
            const durationMinutes = () => (
              Date.parse(form.elements.ends_at.value + ':00Z')
              - Date.parse(form.elements.starts_at.value + ':00Z')
            ) / 60000;
            const setType = value => {
              type.value = value;
              type.dispatchEvent(new Event('change', { bubbles: true }));
              return durationMinutes();
            };
            const matchDuration = setType('match');
            const matchField = [
              gameStart.value,
              gameStart.required,
              !gameStart.disabled,
              gameStart.labels[0]?.textContent.trim(),
            ];
            const gamePicker = gameStart.closest('[data-time-picker]');
            const gamePickerReady = gameStart.type === 'text'
              && gamePicker?.querySelector('[data-time-picker-trigger]')?.getAttribute('aria-controls') === 'game-start-time-menu'
              && gamePicker?.querySelector('[role="menu"]')?.children.length === 52;
            gameStart.value = '09:45';
            gameStart.dispatchEvent(new Event('input', { bubbles: true }));
            const beforeRangeInvalid = !gameStart.validity.valid;
            gameStart.value = '13:30';
            gameStart.dispatchEvent(new Event('input', { bubbles: true }));
            const endBoundaryInvalid = !gameStart.validity.valid;
            gameStart.value = '10:45';
            gameStart.dispatchEvent(new Event('input', { bubbles: true }));
            startTime.value = '11:00';
            startTime.dispatchEvent(new Event('input', { bubbles: true }));
            const shiftedGameStart = gameStart.value;
            const shiftedRangeValid = gameStart.validity.valid;
            const tournamentDuration = setType('turnier');
            const busDuration = setType('bus');
            const trainingDuration = setType('training');
            return [matchDuration, matchField, gamePickerReady, beforeRangeInvalid, endBoundaryInvalid,
              shiftedGameStart, shiftedRangeValid, tournamentDuration, busDuration, trainingDuration];
          })()`);
          assert.deepEqual(bookingDefaults, [150, ['10:30', true, true, 'Anstoß'], true, true, true,
            '11:45', true, 240, 300, 90]);
          const firstTimeColumn = await evaluate(`(() => {
            const form = document.querySelector('#booking-form');
            const type = form.elements.event_type;
            type.value = 'match';
            type.dispatchEvent(new Event('change', { bubbles: true }));
            const picker = form.elements.game_start_time.closest('[data-time-picker]');
            picker.querySelector('[data-time-picker-trigger]').click();
            const menu = picker.querySelector('[role="menu"]');
            const menuRect = menu.getBoundingClientRect();
            const firstColumn = Array.from(menu.children).filter((_, index) => index % 4 === 0);
            return {
              viewport: innerWidth,
              menu: [menuRect.left, menuRect.right],
              firstColumn: firstColumn.map(option => {
                const rect = option.getBoundingClientRect();
                return [rect.left, rect.right, rect.left >= menuRect.left && rect.right <= menuRect.right];
              }),
            };
          })()`);
          assert.ok(firstTimeColumn.firstColumn.every(([, , visible]) => visible),
            JSON.stringify(firstTimeColumn));
          const timePickerWidths = [];
          for (const width of [320, 390, 700, 768, 900, 1200]) {
            await resize(width);
            timePickerWidths.push(await evaluate(`(() => {
              const picker = document.querySelector('#game-start-time').closest('[data-time-picker]');
              const menu = picker.querySelector('[role="menu"]');
              const rect = menu.getBoundingClientRect();
              const dialogRect = document.querySelector('#booking-dialog').getBoundingClientRect();
              const firstOption = menu.children[0];
              const firstRect = firstOption.getBoundingClientRect();
              const centerX = firstRect.left + firstRect.width / 2;
              const hit = document.elementFromPoint(centerX, firstRect.top + firstRect.height / 2);
              return {
                viewport: innerWidth, menu: [rect.left, rect.right],
                dialog: [dialogRect.left, dialogRect.right],
                firstOption: [firstRect.left, firstRect.right],
                firstColumnVisible: centerX >= Math.max(0, dialogRect.left)
                  && centerX <= Math.min(innerWidth, dialogRect.right)
                  && (hit === firstOption || firstOption.contains(hit)),
                overflow: getComputedStyle(document.querySelector('#booking-dialog')).overflow,
              };
            })()`));
          }
          assert.ok(timePickerWidths.every(({ firstColumnVisible }) => firstColumnVisible),
            JSON.stringify(timePickerWidths));
          await resize(390);
          const pitchFields = await evaluate(`(() => {
            const form = document.querySelector('#booking-form');
            const row = form.querySelector('.pitch-row');
            const input = row.querySelector('[name$="[name]"]');
            const picker = input.closest('.suggestion-input-wrap');
            picker.querySelector('.suggestion-picker-trigger').click();
            const option = picker.querySelector('[role="menu"] button');
            option.click();
            const selected = new FormData(form).get('pitch_rows[0][id]');
            return [input.readOnly, /^\\d+$/.test(selected), input.value === option.textContent];
          })()`);
          assert.deepEqual(pitchFields, [role === 'trainer', true, true]);
          if (role !== 'trainer') {
            const customPitch = await evaluate(`(() => {
              const form = document.querySelector('#booking-form');
              Array.from(form.querySelectorAll('button')).find(button => button.textContent === 'Platz hinzufügen').click();
              const input = form.querySelectorAll('.pitch-row [name$="[name]"]')[1];
              input.value = 'Turnierplatz';
              input.dispatchEvent(new Event('input', { bubbles: true }));
              return new FormData(form).get('pitch_rows[1][id]');
            })()`);
            assert.equal(customPitch, 'custom');
          }
        }
        if (mode === 'pitch' && ['manager', 'admin'].includes(role)) {
          const cabinFields = await evaluate(`(() => {
            const form = document.querySelector('#booking-form');
            const add = Array.from(form.querySelectorAll('button')).find(button => button.textContent === 'Kabine hinzufügen');
            add.click();
            add.click();
            const rows = form.querySelectorAll('.cabin-row');
            const first = rows[0].querySelector('[name$="[name]"]');
            const namePicker = first.closest('.suggestion-input-wrap');
            namePicker.querySelector('.suggestion-picker-trigger').click();
            const nameMenuOpen = !namePicker.querySelector('[role="menu"]').hidden;
            namePicker.querySelector('[role="menu"] button').click();
            const firstLabel = rows[0].querySelector('[name$="[label]"]');
            const labelPicker = firstLabel.closest('.suggestion-input-wrap');
            labelPicker.querySelector('.suggestion-picker-trigger').click();
            const labels = Array.from(labelPicker.querySelectorAll('[role="menu"] button'), button => button.textContent);
            labelPicker.querySelector('[role="menu"] button').click();
            const second = rows[1].querySelector('[name$="[name]"]');
            second.value = 'Gästekabine';
            second.dispatchEvent(new Event('input'));
            rows[1].querySelector('[name$="[label]"]').value = 'Gast';
            const data = new FormData(form);
            return [rows.length, nameMenuOpen, labels, /^\\d+$/.test(data.get('cabin_rows[0][id]')),
              data.get('cabin_rows[0][label]'), data.get('cabin_rows[1][id]'),
              data.get('cabin_rows[1][name]'), data.get('cabin_rows[1][label]')];
          })()`);
          assert.deepEqual(cabinFields, [2, true, ['Heim', 'Gast', 'Schiedsrichter'], true, 'Heim', 'custom', 'Gästekabine', 'Gast']);
        }
        await evaluate(`document.querySelector('#booking-dialog').close()`);
      }
    }
    await resize(1200);
    await waitFor(`document.querySelector('#calendar-actions').parentElement.matches('.calendar-heading-toolbar')`);
    await checkBrand(false, `${role}: desktop`);
    await checkDateControl();
    await checkCalendarHeight();
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('#calendar-actions-menu')).display`), 'block');
    assert.equal(await evaluate(`document.querySelector('[data-calendar-resource="bus"]:checked') !== null`), true);
    assert.equal(await evaluate(`document.querySelector('[data-view="week"]').checked`), true);
    assert.notEqual(await evaluate(`getComputedStyle(document.querySelector('.calendar-actions-label')).display`), 'none');
    if (role !== 'public') {
      assert.notEqual(await evaluate(`getComputedStyle(document.querySelector('.booking-create-label')).display`), 'none');
      assert.equal(await evaluate(`document.querySelector('.booking-create-label').textContent`), role === 'trainer' ? 'Anfrage' : 'Buchung');
    }
    assert.equal(await evaluate(`document.querySelectorAll('[data-view]').length`), 2);
    await checkAccountMenu(role);
    await open();
    assert.equal(await evaluate(`document.querySelector('#calendar-resource-controls').closest('#calendar-actions-menu') !== null && document.querySelector('#calendar-view-controls').closest('#calendar-actions-menu') !== null`), true);
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('[data-calendar-view-group]')).display`), 'grid');
    await evaluate(`document.querySelector('#calendar-view-controls [data-view="day"]').click()`);
    await waitFor(`!document.querySelector('#bus-day').hidden && !document.querySelector('#calendar-view-controls').disabled && !document.querySelector('#calendar-actions-menu').open`);
    await open();
    await evaluate(`document.querySelector('#calendar-view-controls [data-view="week"]').click()`);
    await waitFor(`!document.querySelector('#bus-week').hidden && !document.querySelector('#calendar-view-controls').disabled && !document.querySelector('#calendar-actions-menu').open`);
    if (role !== 'public') {
      await evaluate(`document.querySelector('#booking-create-menu > summary').click()`);
      await waitFor(`document.querySelector('#booking-create-menu').open && !document.querySelector('#calendar-actions-menu').open`);
      await open();
      await waitFor(`!document.querySelector('#booking-create-menu').open`);
    }
    await resize(320);
    await waitFor(`document.querySelector('#calendar-actions').parentElement.matches('.calendar-heading-toolbar')`);
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('.calendar-actions-label')).display`), 'none');
    assert.equal(await evaluate(`document.querySelectorAll('[data-view]').length`), 2);
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('[data-calendar-view-group]')).display`), 'grid');
    assert.equal(await evaluate(`document.querySelector('#calendar-view-controls [data-view="week"]').checked`), true);
    if (role === 'admin') {
      await checkBrand(true, `${role}: narrow header`);
      assert.equal(await evaluate(`getComputedStyle(document.querySelector('.user-account-name')).display !== 'none'`), true, 'short name stays visible beside the two-line title');
      await evaluate(`document.querySelector('.user-account-name').textContent = 'Ein besonders langer Benutzername'`);
      await waitFor(`getComputedStyle(document.querySelector('.user-account-name')).display === 'none'`);
      await checkBrand(null, `${role}: narrow header with long name`);
      await evaluate(`document.querySelector('.user-account-name').textContent = 'Menu Test'`);
      await waitFor(`getComputedStyle(document.querySelector('.user-account-name')).display !== 'none'`);
    }
    await checkCalendarHeight();
    await checkDateControl();
    assert.equal(await evaluate(`document.documentElement.scrollWidth <= 320 && innerWidth <= 320`), true, `${role}: 320px width regression`);
    await checkAccountMenu(role);
    await open();
    assert.equal(await evaluate(`(() => { const r=document.querySelector('[data-calendar-actions-panel]').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
    await evaluate(`document.querySelector('#calendar-actions-menu > summary').focus()`);
    await command('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
    await waitFor(`!document.querySelector('#calendar-actions-menu').open`);
    if (role !== 'public') {
      await evaluate(`document.querySelector('#booking-create-menu > summary').click()`);
      await waitFor(`document.querySelector('#booking-create-menu').open`);
      assert.equal(await evaluate(`(() => { const r=document.querySelector('.booking-create-options').getBoundingClientRect(); return r.left>=0 && r.right<=innerWidth; })()`), true);
      await evaluate(`document.querySelector('#booking-create-menu > summary').focus()`);
      await command('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
      await waitFor(`!document.querySelector('#booking-create-menu').open`);
    }
    console.log(`${role}: separate plus/calendar menus, radio switching, booking choices and phone/desktop widths passed.`);
  }
  const appSource = readFileSync(new URL('../www/assets/js/app.js', import.meta.url), 'utf8');
  const daySource = appSource.slice(appSource.indexOf('function calendarResources('), appSource.indexOf('function renderResourceWeek('));
  for (const width of [320, 390, 1200]) {
    await resize(width);
    for (const type of ['pitch', 'cabin', 'bus']) {
      const sizes = await evaluate(`(() => {
        const day = document.querySelector('#${type}-day');
        const week = document.querySelector('#${type}-week');
        const column = document.createElement('div');
        column.className = 'resource-column';
        day.append(column);
        const table = document.createElement('table');
        table.className = 'resource-week-table';
        const col = document.createElement('col');
        col.className = 'resource-week-resource-column';
        table.append(col);
        week.append(table);
        const result = {
          day: getComputedStyle(column).minWidth,
          week: getComputedStyle(table).minWidth,
        };
        column.remove();
        table.remove();
        return result;
      })()`);
      assert.equal(sizes.day, type === 'bus' ? '96px' : '57.6px');
      assert.equal(sizes.week, type === 'bus' ? '960px' : '576px');
    }
  }
  for (const width of [280, 390, 1200]) {
    for (const [resourceType, fontSize] of [['pitch', 16], ['pitch', 24], ['bus', 16], ['bus', 24]]) {
      const minimumRem = resourceType === 'pitch' ? 3.6 : 6;
      const headings = await evaluate(`(() => {
        ${daySource}
        const DAY_HOUR_HEIGHT = 51.2;
        const DEFAULT_DAY_START_HOUR = 10;
        const DEFAULT_DAY_END_HOUR = 21;
        const dayHourRange = () => ({ firstHour: DEFAULT_DAY_START_HOUR, lastHour: DEFAULT_DAY_END_HOUR });
        const layoutDayEvents = () => [];
        const calendarSettings = {};
        const calendarPitches = resources => resources.filter(resource => resource.type === 'pitch');
        let resourceHeadingObserver;
        const names = ['Platz 1 Süd', 'Platz 1 Nord', 'Platz 2', 'Platz 3', 'Platz 4 Ost', 'Platz 4 West', 'Platz 5'];
        const state = {
          resourceType: '${resourceType}', view: 'day', date: new Date(), events: [],
          resources: names.map((name, id) => ({ name, id, type: '${resourceType}' })),
        };
        const previousFontSize = document.documentElement.style.fontSize;
        document.documentElement.style.fontSize = '${fontSize}px';
        const target = document.createElement('div');
        const existingTarget = document.querySelector('#${resourceType}-day');
        existingTarget.id = 'original-calendar-day';
        target.id = '${resourceType}-day';
        target.className = 'resource-day-scroll';
        target.style.cssText = 'position:fixed;top:0;left:0;width:${width}px;height:300px';
        document.body.append(target);
        try {
          renderResourceDay();
          return {
            clientWidth: target.clientWidth,
            scrollable: target.scrollWidth > target.clientWidth,
            columns: [...target.querySelectorAll('.resource-column')].map(column => column.getBoundingClientRect().width),
            touchAction: getComputedStyle(target).touchAction,
            headings: Array.from(target.querySelectorAll('h3'), heading => ({
              name: heading.title,
              width: heading.getBoundingClientRect().width,
              height: heading.getBoundingClientRect().height,
              lines: Array.from(heading.children, line => ({
                text: line.textContent,
                width: line.getBoundingClientRect().width,
                height: line.getBoundingClientRect().height,
                top: line.getBoundingClientRect().top,
              })),
            })),
          };
        } finally {
          resourceHeadingObserver?.disconnect();
          target.remove();
          existingTarget.id = '${resourceType}-day';
          document.documentElement.style.fontSize = previousFontSize;
        }
      })()`);
      // Desktop emulation reserves room for the vertical scrollbar inside the given width.
      const available = headings.clientWidth;
      assert.ok(available <= width && available >= width - 20, `Unexpected scroll surface width: ${available}`);
      assert.equal(headings.scrollable, available < 48 + 7 * minimumRem * fontSize);
      const expectedWidth = Math.max(minimumRem * fontSize, (available - 48) / 7);
      assert.ok(headings.columns.every(column => Math.abs(column - expectedWidth) < 1),
        `${resourceType}: columns must use their minimum or fill the available width: ${headings.columns}`);
      // With horizontal overflow, vertical drags are driven by calendar-navigation.mjs.
      assert.equal(headings.touchAction, headings.scrollable ? 'pan-x' : 'pan-y');
      const heights = headings.headings.map(heading => heading.height);
      assert.ok(Math.max(...heights) - Math.min(...heights) < 1, 'Heading rows must stay aligned');
      for (const heading of headings.headings) {
        assert.ok(heading.width >= minimumRem * fontSize - 1, 'Resource columns must retain their minimum width');
        const expected = heading.name.match(/^(Platz \d+)(?: (.+))?$/).slice(1).filter(Boolean);
        assert.deepEqual(heading.lines.map(line => line.text), expected);
        for (const line of heading.lines) {
          assert.ok(line.width <= heading.width - fontSize * .5 + 1, width + 'px: ' + heading.name + ' must fit');
        }
        if (heading.lines.length === 2) {
          assert.ok(heading.lines[1].top >= heading.lines[0].top + heading.lines[0].height - 1);
        }
      }
    }
  }
  console.log('Calendar headings: minimum widths, single-line pitch numbers, suffix lines, aligned rows and horizontal scrolling passed.');
  const weekSource = appSource.slice(appSource.indexOf('function renderResourceWeek('), appSource.indexOf('function fitCalendarViewport('));
  for (const resourceType of ['pitch', 'bus']) {
    for (const width of [280, 390, 1200]) {
      const minimumWidth = resourceType === 'pitch' ? 576 : 960;
      const layout = await evaluate(`(() => {
        ${appSource.slice(appSource.indexOf('function calendarResources('), appSource.indexOf('function fitCabinText('))}
        ${weekSource}
        const weekStart = date => date;
        const calendarPitches = resources => resources.filter(resource => resource.type === 'pitch');
        const state = {
          resourceType: '${resourceType}', date: new Date('2026-10-26T12:00:00'), events: [],
          resources: [{ id: 1, name: 'Platz 1 Nord', type: '${resourceType}' }],
        };
        const existingTarget = document.querySelector('#${resourceType}-week');
        existingTarget.id = 'original-calendar-week';
        const target = document.createElement('div');
        target.id = '${resourceType}-week';
        target.className = 'resource-week-scroll';
        target.style.cssText = 'position:fixed;top:0;left:0;width:${width}px;height:300px';
        document.body.append(target);
        try {
          renderResourceWeek();
          return {
            width: target.querySelector('table').getBoundingClientRect().width,
            scrollable: target.scrollWidth > target.clientWidth,
            days: [...target.querySelectorAll('thead th')].slice(1).map(cell => cell.getBoundingClientRect().width),
          };
        } finally {
          target.remove();
          existingTarget.id = '${resourceType}-week';
        }
      })()`);
      assert.ok(Math.abs(layout.width - Math.max(width, minimumWidth)) < 1,
        `${resourceType}: week table must use its minimum or fill the available width`);
      assert.equal(layout.scrollable, width < minimumWidth);
      assert.ok(Math.max(...layout.days) - Math.min(...layout.days) < 1, 'Weekday widths must stay equal');
    }
  }
  const cardSource = appSource.slice(appSource.indexOf('function bookingDisplayTitle('), appSource.indexOf('function renderPrintCabinTable('))
    + appSource.slice(appSource.indexOf('function eventCard('), appSource.indexOf('function calendarResources('))
    + appSource.slice(appSource.indexOf('function fitCabinText('), appSource.indexOf('function renderResourceDay('));
  await evaluate(`(() => {
    const bookingTypeInfo = () => null;
    const state = { resourceType: 'pitch' };
    const calendarSelection = null;
    ${cardSource}
    const stage = document.createElement('div');
    stage.id = 'card-density-fixture';
    stage.style.cssText = 'position:fixed;top:0;left:0;width:280px;pointer-events:none';
    const sample = {
      assignment_id: 1, occurrence_id: 1, event_type: 'training', event_type_name: 'Training', status: 'confirmed',
      title: 'Testbuchung', start: '2026-10-26T10:00:00+01:00', end: '2026-10-26T11:00:00+01:00',
      recurrence_rule: { frequency: 'weekly' },
    };
    for (const [id, width, height, week, recurring] of [
      ['large-day', 240, 120, false, true],
      ['narrow-day', 109, 120, false, true],
      ['short-day', 240, 51, false, true],
      ['boundary-day', 110, 52, false, true],
      ['narrow-week', 109, null, true, true],
      ['large-week', 240, null, true, true],
      ['single-day', 240, 120, false, false],
    ]) {
      const holder = document.createElement('div');
      holder.style.cssText = 'position:relative;width:280px;min-height:160px';
      const card = eventCard({ ...sample, recurrence_rule: recurring ? sample.recurrence_rule : null }, week);
      card.id = id;
      if (!week) card.classList.add('resource-event');
      card.style.boxSizing = 'content-box';
      card.style.width = width + 'px';
      if (height !== null) card.style.height = height + 'px';
      holder.append(card);
      stage.append(holder);
    }
    document.body.append(stage);
    return true;
  })()`);
  const cardVisibility = async id => evaluate(`(() => {
    const card = document.getElementById(${JSON.stringify(id)});
    return {
      category: getComputedStyle(card.querySelector('.booking-category')).display,
      series: getComputedStyle(card.querySelector('.booking-recurring-marker')).display,
      title: card.querySelector('.booking-title').textContent,
      time: card.querySelector('.booking-time').textContent,
      description: card.getAttribute('aria-label'),
      tooltip: card.title,
      height: card.getBoundingClientRect().height,
    };
  })()`);
  for (const id of ['large-day', 'boundary-day', 'large-week']) {
    const card = await cardVisibility(id);
    assert.notEqual(card.category, 'none', `${id}: category must remain visible when space is sufficient`);
    assert.notEqual(card.series, 'none', `${id}: recurrence must remain visible when space is sufficient`);
  }
  for (const id of ['narrow-day', 'short-day', 'narrow-week']) {
    const card = await cardVisibility(id);
    assert.equal(card.category, 'none', `${id}: category must be hidden when space is limited`);
    assert.equal(card.series, 'none', `${id}: recurrence must be hidden when space is limited`);
    assert.equal(card.title, 'Testbuchung');
    assert.ok(card.time.length > 0);
    assert.match(card.description, /Training.*Regeltermin/);
    assert.equal(card.tooltip, card.description);
    assert.ok(card.height > 0, `${id}: size containment must not collapse the card`);
  }
  assert.equal((await cardVisibility('single-day')).series, 'none');
  await evaluate(`document.getElementById('large-day').style.width = '109px'`);
  assert.equal((await cardVisibility('large-day')).category, 'none');
  await evaluate(`document.getElementById('large-day').style.width = '240px'`);
  assert.notEqual((await cardVisibility('large-day')).category, 'none');
  await evaluate(`document.getElementById('large-day').style.height = '51px'`);
  assert.equal((await cardVisibility('large-day')).series, 'none');
  await evaluate(`document.getElementById('large-day').style.height = '120px'`);
  assert.notEqual((await cardVisibility('large-day')).series, 'none');
  await evaluate(`document.getElementById('narrow-week').style.width = '240px'`);
  assert.notEqual((await cardVisibility('narrow-week')).category, 'none');
  await evaluate(`document.getElementById('card-density-fixture').remove()`);
  console.log('Calendar cards: narrow/short hiding, exact size boundaries, accessible descriptions and automatic restoration passed.');
  assert.deepEqual(exceptions, []);
  await send('Browser.close');
} finally {
  ws?.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await Promise.race([once(chrome, 'exit'), new Promise(resolve => setTimeout(resolve, 3000))]);
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
}
