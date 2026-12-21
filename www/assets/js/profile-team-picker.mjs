export function initProfileTeamPicker(root) {
  if (!root) return;
  const fallback = root.querySelector('fieldset:not([data-profile-team-controls])');
  const controls = root.querySelector('[data-profile-team-controls]');
  const rows = root.querySelector('[data-profile-team-rows]');
  const add = root.querySelector('[data-profile-team-add]');
  const empty = root.querySelector('[data-profile-team-empty]');
  const error = root.querySelector('[data-profile-team-error]');
  const dialog = root.closest('dialog');
  const choices = Array.from(fallback.querySelectorAll('input[name="team_ids[]"]')).map(input => ({
    input,
    label: input.nextElementSibling.textContent,
  }));
  const document = root.ownerDocument;

  const sync = () => {
    const selected = new Set(Array.from(rows.querySelectorAll('select'), select => select.value));
    choices.forEach(choice => { choice.input.checked = selected.has(choice.input.value); });
  };
  const addRow = (value = '') => {
    const row = document.createElement('div');
    row.className = 'pitch-row';
    const select = document.createElement('select');
    select.className = 'form-select';
    select.required = true;
    select.setAttribute('aria-label', 'Mannschaft auswählen');
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Mannschaft auswählen';
    select.append(placeholder);
    for (const choice of choices) {
      const option = document.createElement('option');
      option.value = choice.input.value;
      option.textContent = choice.label;
      select.append(option);
    }
    select.value = value;
    let previous = value;
    select.addEventListener('change', () => {
      if (select.value && Array.from(rows.querySelectorAll('select')).some(other => other !== select && other.value === select.value)) {
        select.value = previous;
        error.textContent = 'Diese Mannschaft ist bereits ausgewählt.';
        error.hidden = false;
        return;
      }
      previous = select.value;
      error.hidden = true;
      sync();
    });
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-outline-danger resource-row-remove';
    remove.setAttribute('aria-label', 'Mannschaft entfernen');
    remove.title = 'Mannschaft entfernen';
    remove.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 3v7m4-7v7"/></svg>';
    remove.addEventListener('click', () => {
      row.remove();
      error.hidden = true;
      sync();
    });
    row.append(select, remove);
    rows.append(row);
  };
  const render = () => {
    rows.replaceChildren();
    const selected = choices.filter(choice => choice.input.checked);
    if (selected.length) selected.forEach(choice => addRow(choice.input.value));
    error.hidden = true;
  };
  add.disabled = choices.length === 0;
  empty.hidden = choices.length !== 0;
  add.addEventListener('click', () => addRow());
  dialog.addEventListener('close', render);
  render();
  fallback.hidden = true;
  controls.hidden = false;
  return {
    setSelected(values) {
      const selected = new Set(values.map(String));
      choices.forEach(choice => { choice.input.checked = selected.has(choice.input.value); });
      render();
    },
  };
}
