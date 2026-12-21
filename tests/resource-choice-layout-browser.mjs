import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const temp = mkdtempSync(join(tmpdir(), 'vfl-resource-layout-'));
try {
  const css = readFileSync(new URL('../www/htdocs/assets/build/app.css', import.meta.url), 'utf8');
  const html = `<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
    <style>${css}</style>
    <div id="fixture"></div><pre id="result"></pre>
    <script>
      const fixture = document.querySelector('#fixture');
      const picker = '<div class="suggestion-input-wrap"><input class="form-control"><button class="suggestion-picker-trigger"></button></div>';
      const remove = '<button class="btn btn-outline-danger resource-row-remove" aria-label="Entfernen"><svg viewBox="0 0 24 24"><path d="M4 7h16"/></svg></button>';
      const results = [];
      for (const width of [250, 380, 421, 520]) {
        fixture.style.width = width + 'px';
        fixture.innerHTML = '<div class="pitch-rows"><div class="pitch-row"><input type="hidden">' + picker + remove + '</div></div>'
          + '<div class="cabin-rows"><div class="cabin-row"><input type="hidden">' + picker + picker + remove + '</div></div>';
        const rect = element => {
          const r = element.getBoundingClientRect();
          return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width };
        };
        const pitch = fixture.querySelector('.pitch-row');
        const cabin = fixture.querySelector('.cabin-row');
        const pitchInput = pitch.querySelector('.form-control');
        const editableBackground = getComputedStyle(pitchInput).backgroundColor;
        pitchInput.readOnly = true;
        const readonlyBackground = getComputedStyle(pitchInput).backgroundColor;
        pitchInput.disabled = true;
        const disabledBackground = getComputedStyle(pitchInput).backgroundColor;
        const otherReadonly = document.createElement('input');
        otherReadonly.className = 'form-control';
        otherReadonly.readOnly = true;
        fixture.append(otherReadonly);
        const otherReadonlyBackground = getComputedStyle(otherReadonly).backgroundColor;
        results.push({
          width,
          editableBackground, readonlyBackground, disabledBackground, otherReadonlyBackground,
          pitch: [rect(pitch.children[1]), rect(pitch.children[2])],
          cabin: [rect(cabin.children[1]), rect(cabin.children[2]), rect(cabin.children[3])],
        });
      }
      document.querySelector('#result').textContent = JSON.stringify(results);
    </script>`;
  const fixture = join(temp, 'fixture.html');
  writeFileSync(fixture, html);
  for (const viewport of [500, 1000]) {
    const output = execFileSync('C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', [
      '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
      `--user-data-dir=${join(temp, `profile-${viewport}`)}`, `--window-size=${viewport},900`,
      '--dump-dom', pathToFileURL(fixture).href,
    ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], timeout: 30000 });
    const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
    assert.ok(match, 'Chrome must return layout measurements');
    for (const { width, pitch, cabin, editableBackground, readonlyBackground, disabledBackground, otherReadonlyBackground } of JSON.parse(match[1])) {
      assert.equal(readonlyBackground, editableBackground, 'Trainer pitch selection must look enabled');
      assert.notEqual(disabledBackground, editableBackground, 'Disabled pitch fields must remain distinguishable');
      assert.equal(otherReadonlyBackground, disabledBackground, 'Other readonly fields must remain unchanged');
      assert.equal(pitch[0].top, pitch[1].top, `Pitch button must stay beside the field at ${width}px`);
      assert.ok(pitch[0].right <= pitch[1].left, `Pitch controls must not overlap at ${width}px`);
      assert.equal(cabin[0].top, cabin[2].top, `Cabin button must stay beside the cabin field at ${width}px`);
      assert.ok(cabin[0].right <= cabin[2].left, `Cabin controls must not overlap at ${width}px`);
      assert.ok(Math.abs(cabin[0].width - cabin[1].width) < 0.1, `Cabin fields must have equal width at ${width}px`);
      if (width <= 420) {
        assert.ok(cabin[1].top >= cabin[0].bottom, `Cabin text must wrap below at ${width}px`);
      } else {
        assert.equal(cabin[0].top, cabin[1].top, `Cabin fields must share a row at ${width}px`);
        assert.ok(cabin[0].right <= cabin[1].left && cabin[1].right <= cabin[2].left);
      }
      assert.ok(pitch[0].width >= 100 && cabin[0].width >= 100 && cabin[1].width >= 100);
    }
  }
  console.log('Resource choice layout browser checks passed.');
} finally {
  rmSync(temp, { recursive: true, force: true });
}
