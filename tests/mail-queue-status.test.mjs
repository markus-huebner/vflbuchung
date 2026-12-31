import assert from 'node:assert/strict';
import test from 'node:test';
import { initMailQueueStatus } from '../www/assets/js/mail-queue-status.mjs';

test('refreshes the manual-send count after scheduled mail delivery', async () => {
  const count = { textContent: '2' };
  const button = { disabled: false };
  const responses = [1, 0];
  const requests = [];
  let poll;
  const document = {
    querySelector(selector) {
      return selector === '[data-pending-mail-count]' ? count
        : selector === '[data-mail-send-button]' ? button
          : null;
    },
  };
  const window = {
    fetch: async (url) => {
      requests.push(url);
      return { ok: true, json: async () => ({ pending_mail_count: responses.shift() }) };
    },
    setInterval(callback, delay) {
      poll = { callback, delay };
    },
    console: { error() {} },
  };

  const refresh = initMailQueueStatus(document, window);
  await refresh();
  assert.equal(count.textContent, '1');
  assert.equal(button.disabled, false);
  assert.equal(poll.delay, 30_000);

  await poll.callback();
  assert.equal(count.textContent, '0');
  assert.equal(button.disabled, true);
  assert.deepEqual(requests, ['/?api=mail-count', '/?api=mail-count']);
});
