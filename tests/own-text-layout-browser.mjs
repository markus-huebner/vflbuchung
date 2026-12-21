import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const temp = mkdtempSync(join(tmpdir(), 'vfl-own-text-layout-'));
try {
  const markup = execFileSync('docker', [
    'compose', 'exec', '-T', 'web', 'php', '-r',
    "require 'www/vendor/autoload.php'; echo App\\Views::calendar(['role'=>'trainer'], 'test', []);",
  ], { encoding: 'utf8' });
  const css = readFileSync(new URL('../www/htdocs/assets/build/app.css', import.meta.url), 'utf8');
  const html = `<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>${css}</style>${markup}<pre id="result"></pre>
    <script>
      const dialog = document.querySelector('#event-dialog');
      dialog.showModal();
      const form = dialog.querySelector('[data-own-text-form]');
      const save = dialog.querySelector('[data-own-text-save]');
      const close = dialog.querySelector('.dialog-footer [data-dialog-close]');
      form.hidden = false;
      save.hidden = false;
      const measurements = [];
      for (const width of [280, 380, 700]) {
        dialog.style.width = width + 'px';
        const a = save.getBoundingClientRect();
        const b = close.getBoundingClientRect();
        measurements.push({ width, saveTop: a.top, saveRight: a.right, closeTop: b.top, closeLeft: b.left,
          form: save.form?.id });
      }
      document.querySelector('#result').textContent = JSON.stringify(measurements);
    </script>`;
  const fixture = join(temp, 'fixture.html');
  writeFileSync(fixture, html);
  const output = execFileSync('C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', [
    '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
    `--user-data-dir=${join(temp, 'profile')}`, '--window-size=1000,900',
    '--dump-dom', pathToFileURL(fixture).href,
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], timeout: 30000 });
  const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
  assert.ok(match, 'Chrome must return button measurements');
  for (const result of JSON.parse(match[1])) {
    assert.equal(result.form, 'own-text-form', 'The footer save button must submit the text form');
    assert.equal(result.saveTop, result.closeTop, `Buttons must share a row at ${result.width}px`);
    assert.ok(result.saveRight <= result.closeLeft, 'Buttons must not overlap');
  }
  console.log('Text editing button layout checks passed.');
} finally {
  rmSync(temp, { recursive: true, force: true });
}
