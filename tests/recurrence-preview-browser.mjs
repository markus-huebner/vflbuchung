import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const php = input => execFileSync('docker', ['compose', 'exec', '-T', '--user', 'www-data', 'web', 'php'], {
  input, encoding: 'utf8',
});
const session = php(`<?php
require '/var/www/app/www/vendor/autoload.php';
$config = App\\Config::fromEnvironment();
if ($config->get('APP_ENV') !== 'debug') { throw new RuntimeException('Run only in the debug environment.'); }
$pdo = App\\Database::connect($config);
$user = $pdo->query("SELECT id, password_hash FROM users WHERE status = 'active' AND role IN ('admin', 'manager', 'trainer') AND password_hash IS NOT NULL ORDER BY id LIMIT 1")->fetch();
if ($user === false) { throw new RuntimeException('An active calendar account is required.'); }
App\\Security::startSession();
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['_auth_password_hash'] = $user['password_hash'];
echo session_id();
session_write_close();`).trim();
assert.match(session, /^[a-zA-Z0-9,-]+$/);
const profile = await mkdtemp(join(tmpdir(), 'vfl-recurrence-preview-'));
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
    clearTimeout(request.timer);
    if (message.error) request.reject(new Error(JSON.stringify(message.error)));
    else request.resolve(message.result);
  });
  const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++nextId;
    const timer = setTimeout(() => { pending.delete(id); reject(new Error(`CDP timeout: ${method}`)); }, 20000);
    pending.set(id, { resolve, reject, timer });
    ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
  });
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const command = (method, params) => send(method, params, sessionId);
  const evaluate = async expression => {
    const result = await command('Runtime.evaluate', { expression, returnByValue: true });
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || 'Evaluation failed');
    return result.result.value;
  };
  const waitFor = async expression => {
    for (let attempt = 0; attempt < 100; attempt++) {
      if (await evaluate(expression)) return;
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    throw new Error(`Browser condition timed out: ${expression}`);
  };
  await command('Runtime.enable');
  await command('Network.enable');
  await command('Network.setCookie', {
    name: 'verein_session', value: session, url: 'http://localhost:8100', httpOnly: true, sameSite: 'Lax',
  });
  await command('Page.navigate', { url: 'http://localhost:8100/?calendar=pitch' });
  await waitFor(`window.VereinApp?.isLoggedIn && document.querySelector('[data-booking-option][data-resource-mode="pitch"]')`);
  await evaluate(`document.querySelector('[data-booking-option][data-resource-mode="pitch"]').click()`);
  await waitFor(`document.querySelector('#booking-dialog').open`);
  await evaluate(`(() => {
    const change = (selector, value) => {
      const element = document.querySelector(selector);
      element.value = value;
      element.dispatchEvent(new Event('change', { bubbles: true }));
    };
    change('[data-booking-date]', '2032-01-31');
    change('[data-booking-time="start"]', '10:00');
    change('[data-booking-time="end"]', '11:30');
    change('#frequency', 'monthly');
    change('#limit-type', 'count');
    change('#count', '3');
  })()`);
  await waitFor(`document.querySelector('#recurrence-last-date').value === '31.05.2032'`);
  assert.equal(await evaluate(`document.querySelector('#recurrence-last-date').readOnly`), true);
  await evaluate(`(() => {
    const count = document.querySelector('#count'); count.value = '2';
    count.dispatchEvent(new Event('input', { bubbles: true }));
  })()`);
  await waitFor(`document.querySelector('#recurrence-last-date').value === '31.03.2032'`);
  await evaluate(`(() => {
    const type = document.querySelector('#limit-type'); type.value = 'until'; type.dispatchEvent(new Event('change', { bubbles: true }));
    const until = document.querySelector('#until'); until.value = '2032-04-15'; until.dispatchEvent(new Event('change', { bubbles: true }));
  })()`);
  await waitFor(`document.querySelector('#recurrence-last-date').value === '31.03.2032' && document.querySelector('#recurrence-preview-status').textContent === ''`);
  console.log('Recurrence preview browser checks passed.');
  await send('Browser.close');
} finally {
  if (ws) ws.close();
  if (chrome.exitCode === null) {
    chrome.kill();
    await Promise.race([once(chrome, 'exit'), new Promise(resolve => setTimeout(resolve, 3000))]);
  }
  await rm(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 250 });
  php(`<?php session_name('verein_session'); session_id('${session}'); session_start(); session_destroy();`);
}
