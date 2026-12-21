import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initTeamUserPicker } from '../www/htdocs/assets/js/team-user-picker.mjs';

function field(initial = {}) {
  const listeners = {};
  return {
    ...initial,
    addEventListener(type, callback) { listeners[type] = callback; },
    trigger(type) { listeners[type](); },
  };
}

test('filtering fifty people preserves assignments and allows reviewing selected people', () => {
  const controls = { hidden: true };
  const search = field({ value: '' });
  const selectedOnly = field({ checked: false });
  const count = { textContent: '' };
  const empty = { hidden: true };
  const entries = Array.from({ length: 50 }, (_, index) => {
    const checkbox = field({ checked: index === 0 || index === 49, disabled: false });
    return {
      hidden: false,
      dataset: { searchText: index === 49 ? 'Özlem Müller trainer49' : `Person ${index + 1} trainer${index + 1}` },
      checkbox,
      querySelector: () => checkbox,
    };
  });
  const root = {
    querySelector: selector => ({
      '[data-team-user-controls]': controls,
      '[data-team-user-search]': search,
      '[data-team-user-selected-only]': selectedOnly,
      '[data-team-user-count]': count,
      '[data-team-user-empty]': empty,
    })[selector],
    querySelectorAll: () => entries,
  };
  const picker = initTeamUserPicker(root);
  assert.equal(controls.hidden, false);
  assert.equal(count.textContent, '2 zugeordnet · 50 angezeigt');
  search.value = 'o\u0308ZLEM';
  search.trigger('input');
  assert.equal(entries.filter(entry => !entry.hidden).length, 1);
  assert.equal(entries[49].hidden, false);
  assert.equal(entries[0].checkbox.checked, true);
  assert.equal(entries[0].checkbox.disabled, false);
  selectedOnly.checked = true;
  selectedOnly.trigger('change');
  assert.equal(count.textContent, '2 zugeordnet · 1 angezeigt');
  entries[49].checkbox.checked = false;
  entries[49].checkbox.trigger('change');
  assert.equal(empty.hidden, false);
  assert.equal(count.textContent, '1 zugeordnet · 0 angezeigt');
  picker.resetFilter();
  assert.equal(entries.filter(entry => !entry.hidden).length, 50);
  assert.equal(entries[0].checkbox.checked, true);
  assert.equal(entries[49].checkbox.checked, false);
});
