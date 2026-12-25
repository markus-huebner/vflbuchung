import test from 'node:test';
import assert from 'node:assert/strict';
import { initSpielplusPreview } from '../www/assets/js/spielplus-preview.mjs';

test('dialog saves selections persistently, updates preview and discards cancelled edits', async () => {
  const callbacks = {};
  const element = name => ({
    addEventListener: (event, handler) => { callbacks[`${name}:${event}`] = handler; },
  });
  const inputs = [
    { dataset: { spielplusPitchName: 'Platz 1' }, value: '1', checked: false },
    { dataset: { spielplusPitchName: 'Platz 2' }, value: '2', checked: false },
  ];
  const dialog = Object.assign(element('dialog'), {
    showModal() { this.open = true; },
    close() { this.open = false; callbacks['dialog:close'](); },
    querySelectorAll: () => inputs,
    querySelector: selector => ({
      '[data-spielplus-save]': save,
      '[data-spielplus-cancel]': cancel,
      '[data-spielplus-error]': error,
      '[data-spielplus-warmup]': warmup,
      '[data-spielplus-duration]': duration,
      '[data-spielplus-total]': total,
      '[data-spielplus-internal]': internalName,
      '[data-spielplus-create-team]': createTeam,
      '[data-spielplus-create-dialog]': createDialog,
    })[selector],
  });
  const save = element('save');
  const cancel = element('cancel');
  const edit = element('edit');
  const createTeam = element('createTeam');
  const createCancel = element('createCancel');
  const createSave = element('createSave');
  const createError = {};
  const newTeamName = Object.assign(element('newTeamName'), {
    value: '', setCustomValidity(message) { this.validationMessage = message; },
    reportValidity() { return !this.validationMessage; },
  });
  const createDialog = Object.assign(element('createDialog'), {
    showModal() { this.open = true; },
    close() { this.open = false; callbacks['createDialog:close'](); },
    querySelector: selector => ({
      '[data-spielplus-new-team-name]': newTeamName,
      '[data-spielplus-create-error]': createError,
      '[data-spielplus-create-cancel]': createCancel,
      '[data-spielplus-create-save]': createSave,
    })[selector],
  });
  const error = {};
  const warmup = Object.assign(element('warmup'), { value: '60', validity: { valid: true }, reportValidity: () => true });
  const duration = Object.assign(element('duration'), { value: '90', validity: { valid: true }, reportValidity: () => true });
  const total = {};
  const internalName = {
    value: '', reportValidity: () => true,
    options: [], add(option) { this.options.push(option); },
    get selectedOptions() { return [{ textContent: this.value === '7' ? 'E1' : 'Keine Zuordnung' }]; },
  };
  const otherInternalName = { options: [], add(option) { this.options.push(option); } };
  const internalLabel = { classList: { toggle: (name, value) => { internalLabel[name] = value; } } };
  const warmupLabel = {};
  const durationLabel = {};
  const pitchCell = { classList: { toggle: (name, value) => { pitchCell[name] = value; } } };
  const durationCell = { classList: { toggle: (name, value) => { durationCell[name] = value; } } };
  const list = { replaceChildren: (...items) => { list.items = items; } };
  const preview = { dataset: { spielplusPreviewPitches: 'team1' }, textContent: '' };
  const other = { dataset: { spielplusPreviewPitches: 'team2' }, textContent: 'Unverändert' };
  const status = { textContent: '' };
  const teamCell = { textContent: '' };
  const row = {
    dataset: { spielplusPreviewRow: 'team1', spielplusRowIndex: '0' },
    classList: { toggle: (name, value) => { row.skipped = value; } },
    querySelector: selector => ({ '[data-spielplus-status]': status, '[data-spielplus-game-team]': teamCell })[selector],
    addEventListener: (event, handler) => { callbacks[`row:${event}`] = handler; },
  };
  const games = [
    { value: '2', checked: true, disabled: false, dataset: { spielplusGame: 'team1' },
      closest: () => row, addEventListener() {} },
    { value: '3', checked: false, disabled: false, dataset: { spielplusGame: 'team1' },
      closest: () => row, addEventListener() {} },
  ];
  const start = {};
  const end = {};
  const title = {};
  const truncated = {};
  const details = {
    hidden: true,
    querySelector: selector => ({ '[data-spielplus-start]': start, '[data-spielplus-end]': end,
      '[data-spielplus-title]': title, '[data-spielplus-truncated]': truncated })[selector],
  };
  const toggle = Object.assign(element('toggle'), {
    getAttribute: () => 'spielplus-preview-0',
    setAttribute: (name, value) => { toggle[name] = value; },
    closest: () => row,
  });
  const mapping = {
    dataset: { spielplusMapping: 'team1' },
    closest: () => ({ querySelector: () => ({ value: 'csrf' }) }),
    querySelector: selector => ({
      '[data-spielplus-dialog]': dialog,
      '[data-spielplus-edit]': edit,
      '[data-spielplus-pitch-list]': list,
      '[data-spielplus-pitch-cell]': pitchCell,
      '[data-spielplus-duration-cell]': durationCell,
      '[data-spielplus-warmup-label]': warmupLabel,
      '[data-spielplus-duration-label]': durationLabel,
      '[data-spielplus-internal-label]': internalLabel,
    })[selector],
  };
  const root = {
    createElement: () => ({}),
    getElementById: () => details,
    querySelector: () => null,
    querySelectorAll: selector => ({
      '[data-spielplus-game]': games,
      '[data-spielplus-team-select]': [],
      '[data-spielplus-mapping]': [mapping],
      '[data-spielplus-internal]': [internalName, otherInternalName],
      '[data-spielplus-preview-pitches]': [preview, other],
      '[data-spielplus-preview-row]': [row],
      '[data-spielplus-toggle]': [toggle],
      '[data-spielplus-filter]': [],
    })[selector],
  };
  const previousFetch = globalThis.fetch;
  const previousStorage = globalThis.sessionStorage;
  const previousWindow = globalThis.window;
  let submitted;
  globalThis.fetch = async (url, options) => {
    submitted = options.body;
    return { ok: true, json: async () => ({ success: true, previews: { 0: { start: '17:30', end: '19:15', title: 'E1 / Gegner', truncated: true } } }) };
  };
  try {
    initSpielplusPreview(root);
    assert.equal(total.value, '150');
    warmup.value = '0';
    callbacks['warmup:input']();
    assert.equal(total.value, '90');
    duration.value = '';
    callbacks['duration:input']();
    assert.equal(total.value, '');
    duration.value = '721';
    duration.validity.valid = false;
    callbacks['duration:input']();
    assert.equal(total.value, '');
    duration.validity.valid = true;
    duration.value = '90';
    warmup.value = '60';
    callbacks['warmup:input']();
    callbacks['toggle:click']();
    assert.equal(details.hidden, false);
    assert.equal(toggle['aria-expanded'], 'true');
    callbacks['toggle:click']();
    assert.equal(details.hidden, true);
    assert.equal(toggle['aria-expanded'], 'false');
    const cell = { closest: () => null };
    callbacks['row:dblclick']({ target: cell });
    assert.equal(details.hidden, false);
    assert.equal(toggle['aria-expanded'], 'true');
    callbacks['row:dblclick']({ target: cell });
    assert.equal(details.hidden, true);
    assert.equal(toggle['aria-expanded'], 'false');
    callbacks['row:dblclick']({ target: { closest: () => toggle } });
    assert.equal(details.hidden, true);
    callbacks['row:dblclick']({ target: cell });
    callbacks['toggle:click']();
    assert.equal(details.hidden, true);
    callbacks['edit:click']();
    assert.equal(dialog.open, true);
    callbacks['createTeam:click']();
    assert.equal(createDialog.open, true);
    newTeamName.value = 'Abbruch';
    callbacks['createCancel:click']();
    assert.equal(createDialog.open, false);
    assert.equal(newTeamName.value, '');
    callbacks['createTeam:click']();
    await callbacks['createSave:click']();
    assert.equal(newTeamName.validationMessage, 'Bitte gib einen Mannschaftsnamen ein.');
    newTeamName.value = '  Neue Mannschaft  ';
    callbacks['newTeamName:input']();
    globalThis.fetch = async (url, options) => {
      submitted = options.body;
      assert.equal(url, '/?api=spielplus-team-create');
      return { ok: false, json: async () => ({ error: 'Name existiert bereits' }) };
    };
    await callbacks['createSave:click']();
    assert.equal(createDialog.open, true);
    assert.equal(createError.textContent, 'Name existiert bereits');
    assert.equal(submitted.get('name'), 'Neue Mannschaft');
    globalThis.fetch = async () => ({
      ok: true, json: async () => ({ success: true, team: { id: 8, name: 'Neue Mannschaft' } }),
    });
    await callbacks['createSave:click']();
    assert.equal(createDialog.open, false);
    assert.equal(dialog.open, true);
    assert.equal(internalName.value, '8');
    assert.deepEqual(internalName.options, [{ value: '8', textContent: 'Neue Mannschaft' }]);
    assert.deepEqual(otherInternalName.options, [{ value: '8', textContent: 'Neue Mannschaft' }]);
    globalThis.fetch = async (url, options) => {
      submitted = options.body;
      return { ok: true, json: async () => ({ success: true, previews: { 0: { start: '17:30', end: '19:15', title: 'E1 / Gegner', truncated: true } } }) };
    };
    inputs[0].checked = inputs[1].checked = true;
    warmup.value = '30';
    duration.value = '75';
    callbacks['duration:input']();
    assert.equal(total.value, '105');
    internalName.value = '7';
    await callbacks['save:click']();
    assert.deepEqual(submitted.getAll('resource_ids[]'), ['1', '2']);
    assert.deepEqual(submitted.getAll('selected_games[]'), ['2']);
    assert.equal(submitted.get('team_key'), 'team1');
    assert.equal(submitted.get('warmup'), '30');
    assert.equal(submitted.get('team_id'), '7');
    assert.equal(title.textContent, 'E1 / Gegner');
    assert.equal(internalLabel.textContent, 'E1');
    assert.equal(teamCell.textContent, 'E1');
    assert.equal(row.dataset.spielplusHasTeam, '1');
    assert.equal(internalLabel['spielplus-missing'], false);
    assert.equal(truncated.hidden, false);
    assert.equal(start.textContent, '17:30');
    assert.equal(end.textContent, '19:15');
    assert.deepEqual(list.items.map(item => item.textContent), ['Platz 1', 'Platz 2']);
    assert.equal(pitchCell['spielplus-missing'], false);
    assert.equal(durationCell['spielplus-missing'], false);
    assert.equal(preview.textContent, 'Platz 1, Platz 2');
    assert.equal(status.textContent, '');
    assert.equal(other.textContent, 'Unverändert');
    callbacks['edit:click']();
    inputs[0].checked = false;
    internalName.value = '';
    warmup.value = '10';
    callbacks['warmup:input']();
    assert.equal(total.value, '85');
    callbacks['cancel:click']();
    assert.equal(inputs[0].checked, true);
    assert.equal(internalName.value, '7');
    assert.equal(total.value, '105');
    callbacks['edit:click']();
    globalThis.fetch = async () => ({ ok: false, json: async () => ({ error: 'Fehler beim Speichern' }) });
    inputs[1].checked = false;
    await callbacks['save:click']();
    assert.equal(dialog.open, true);
    assert.equal(error.textContent, 'Fehler beim Speichern');
    assert.equal(error.hidden, false);
    callbacks['dialog:close']();
    assert.equal(inputs[1].checked, true);
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ success: true, previews: {} }) });
    inputs[0].checked = inputs[1].checked = false;
    internalName.value = '';
    await callbacks['save:click']();
    assert.deepEqual(list.items.map(item => item.textContent), ['Keine Zuordnung']);
    assert.equal(pitchCell['spielplus-missing'], true);
    assert.equal(internalLabel.textContent, 'Keine Zuordnung');
    assert.equal(internalLabel['spielplus-missing'], true);
    assert.equal(teamCell.textContent, 'Keine Zuordnung');
    assert.equal(row.dataset.spielplusHasTeam, '0');
    let reloaded = false;
    let storedFilters;
    globalThis.sessionStorage = { setItem: (key, value) => { storedFilters = [key, value]; } };
    globalThis.window = { location: { reload: () => { reloaded = true; } } };
    globalThis.fetch = async (url, options) => {
      submitted = options.body;
      return { ok: true, json: async () => ({ success: true, refresh: true }) };
    };
    await callbacks['save:click']();
    assert.deepEqual(submitted.getAll('selected_games[]'), ['2']);
    assert.deepEqual(storedFilters, ['spielplus-filters', '']);
    assert.equal(reloaded, true);
  } finally {
    globalThis.fetch = previousFetch;
    globalThis.sessionStorage = previousStorage;
    globalThis.window = previousWindow;
  }
});

test('all and team selection synchronize with individual eligible games', () => {
  const control = (key, checked, disabled = false) => ({
    dataset: key ? { spielplusGame: key, spielplusTeamSelect: key } : {},
    checked, disabled,
    addEventListener(event, callback) { this[event] = callback; },
    closest() { return this.row; },
  });
  const all = control(null, false);
  const teamA = control('a', false);
  const teamB = control('b', false);
  const games = [control('a', true), control('a', false), control('b', true), control('a', false, true)];
  for (const game of games) {
    game.status = { textContent: '' };
    game.row = { dataset: { spielplusHasPitches: '1', spielplusHasTeam: '1' }, querySelector: () => game.status, classList: {
      toggle(name, value) { game.row[name] = value; },
    } };
  }
  const root = {
    querySelector: selector => selector === '[data-spielplus-select-all]' ? all : null,
    querySelectorAll: selector => ({
      '[data-spielplus-game]': games,
      '[data-spielplus-team-select]': [teamA, teamB],
      '[data-spielplus-mapping]': [],
      '[data-spielplus-toggle]': [],
      '[data-spielplus-filter]': [],
    })[selector],
  };
  initSpielplusPreview(root);
  assert.equal(all.indeterminate, true);
  assert.equal(teamA.indeterminate, true);
  assert.equal(teamB.checked, true);
  assert.equal(games[0].row['spielplus-selected'], true);
  assert.equal(games[1].row['spielplus-unselected'], true);
  teamA.checked = true;
  teamA.change();
  assert.deepEqual(games.map(game => game.checked), [true, true, true, false]);
  assert.equal(all.checked, true);
  all.checked = false;
  all.change();
  assert.deepEqual(games.map(game => game.checked), [false, false, false, false]);
  assert.equal(teamA.checked, false);
  assert.equal(teamB.checked, false);
  games[0].checked = true;
  games[0].change();
  assert.equal(teamA.indeterminate, true);
  assert.equal(all.indeterminate, true);
  games[0].row.dataset.spielplusHasPitches = '0';
  games[0].change();
  assert.equal(games[0].row['spielplus-skipped'], true);
  assert.equal(games[0].status.textContent, 'Platzzuordnung fehlt');
  games[0].checked = false;
  games[0].change();
  assert.equal(games[0].status.textContent, '');
  games[0].checked = true;
  games[0].change();
  assert.equal(games[0].status.textContent, 'Platzzuordnung fehlt');
  games[0].row.dataset.spielplusHasTeam = '0';
  games[0].change();
  assert.equal(games[0].status.textContent, 'Mannschafts- und Platzzuordnung fehlen');
  games[0].row.dataset.spielplusHasPitches = '1';
  games[0].change();
  assert.equal(games[0].status.textContent, 'Mannschaftszuordnung fehlt');
  games[0].row.dataset.spielplusHasTeam = '1';
  games[0].row.dataset.spielplusChanged = '1';
  games[0].change();
  assert.equal(games[0].row['spielplus-changed'], true);
  assert.equal(games[0].row['spielplus-selected'], false);
  games[0].checked = false;
  games[0].change();
  assert.equal(games[0].row['spielplus-changed'], true);
  assert.equal(games[0].row['spielplus-unselected'], false);
  all.checked = true;
  all.change();
  assert.deepEqual(games.map(game => game.checked), [true, true, true, false]);
});

test('status visibility filters have independent defaults and can be toggled', () => {
  const filters = ['imported', 'postponed', 'away'].map(category => ({
    dataset: { spielplusFilter: category },
    checked: false,
    addEventListener(event, callback) { this[event] = callback; },
  }));
  const table = { classList: {
    toggle(name, enabled) { table[name] = enabled; },
  } };
  const root = {
    querySelector: selector => ({
      '[data-spielplus-table]': table,
    })[selector] ?? null,
    querySelectorAll: selector => selector === '[data-spielplus-filter]' ? filters : [],
  };
  initSpielplusPreview(root);
  assert.equal(table['spielplus-hide-imported'], true);
  assert.equal(table['spielplus-hide-postponed'], true);
  assert.equal(table['spielplus-hide-away'], true);
  filters[0].checked = true;
  filters[0].change();
  assert.equal(table['spielplus-hide-imported'], false);
  filters[1].checked = true;
  filters[1].change();
  assert.equal(table['spielplus-hide-postponed'], false);
  assert.equal(table['spielplus-hide-away'], true);
  filters[2].checked = true;
  filters[2].change();
  assert.equal(table['spielplus-hide-away'], false);
  filters[1].checked = false;
  filters[1].change();
  assert.equal(table['spielplus-hide-postponed'], true);
  assert.equal(table['spielplus-hide-away'], false);
});
