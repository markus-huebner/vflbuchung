import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { test } from 'node:test';
import assert from 'node:assert/strict';

test('team actions populate dialogs with the selected team and its assignments', () => {
  const source = readFileSync('www/htdocs/assets/js/app.js', 'utf8');
  const snippet = source.slice(
    source.indexOf("  const teamEditDialog = document.querySelector('#team-edit-dialog');"),
    source.indexOf("  const deleteUserDialog = document.querySelector('#delete-user-dialog');"),
  );
  const fields = {
    '[name="id"]': { value: '' },
    '[name="name"]': { value: '', focus() {} },
    '[name="is_active"]': { checked: false },
  };
  const users = [{ value: '1', checked: true }, { value: '2', checked: false }];
  const form = { querySelector: key => fields[key], querySelectorAll: () => users };
  const editDialog = { opened: false, showModal() { this.opened = true; } };
  const deleteId = { value: '' };
  const deleteName = { textContent: '' };
  const deleteDialog = {
    opened: false, showModal() { this.opened = true; },
    querySelector: key => key === '[name="id"]' ? deleteId : deleteName,
  };
  const callbacks = [];
  const button = {
    dataset: { teamId: '4', teamName: 'U19 <A>', teamActive: '1', teamUserIds: '[2]' },
    addEventListener: (_, callback) => callbacks.push(callback),
  };
  const document = {
    querySelector: key => ({
      '#team-edit-dialog': editDialog, '#team-edit-form': form, '#team-delete-dialog': deleteDialog,
    })[key],
    querySelectorAll: () => [button],
  };
  runInNewContext(snippet, { document });
  callbacks[0]();
  assert.equal(fields['[name="id"]'].value, '4');
  assert.equal(fields['[name="name"]'].value, 'U19 <A>');
  assert.equal(fields['[name="is_active"]'].checked, true);
  assert.deepEqual(users.map(user => user.checked), [false, true]);
  assert.equal(editDialog.opened, true);
  callbacks[1]();
  assert.equal(deleteId.value, '4');
  assert.equal(deleteName.textContent, 'U19 <A>');
  assert.equal(deleteDialog.opened, true);
  button.dataset = { teamId: '5', teamName: 'U17', teamActive: '0', teamUserIds: '[1]' };
  callbacks[0]();
  assert.equal(fields['[name="id"]'].value, '5');
  assert.equal(fields['[name="is_active"]'].checked, false);
  assert.deepEqual(users.map(user => user.checked), [true, false]);
});

test('a failed edit reopens the dialog with the submitted values', () => {
  const source = readFileSync('www/htdocs/assets/js/app.js', 'utf8');
  const snippet = source.slice(
    source.indexOf("  const teamEditDialog = document.querySelector('#team-edit-dialog');"),
    source.indexOf("  const teamDeleteDialog = document.querySelector('#team-delete-dialog');"),
  );
  const fields = {
    '[name="id"]': { value: '' },
    '[name="name"]': { value: '', focus() {} },
    '[name="is_active"]': { checked: true },
  };
  const users = [{ value: '1', checked: false }, { value: '2', checked: false }];
  const form = { querySelector: key => fields[key], querySelectorAll: () => users };
  const dialog = {
    dataset: { restore: JSON.stringify({ id: '4', name: 'Änderung', is_active: false, user_ids: ['2'] }) },
    opened: false,
    showModal() { this.opened = true; },
  };
  const button = {
    dataset: { teamId: '4', teamName: 'Alt', teamActive: '1', teamUserIds: '[1]' },
    addEventListener() {},
  };
  const document = {
    querySelector: key => key === '#team-edit-dialog' ? dialog : form,
    querySelectorAll: () => [button],
  };
  runInNewContext(snippet, { document });
  assert.equal(dialog.opened, true);
  assert.equal(fields['[name="name"]'].value, 'Änderung');
  assert.equal(fields['[name="is_active"]'].checked, false);
  assert.deepEqual(users.map(user => user.checked), [false, true]);
});
