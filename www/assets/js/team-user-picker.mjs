export function initTeamUserPicker(root) {
  const controls = root.querySelector('[data-team-user-controls]');
  const search = root.querySelector('[data-team-user-search]');
  const selectedOnly = root.querySelector('[data-team-user-selected-only]');
  const count = root.querySelector('[data-team-user-count]');
  const empty = root.querySelector('[data-team-user-empty]');
  const entries = [...root.querySelectorAll('[data-team-user-entry]')].map(row => ({
    row,
    checkbox: row.querySelector('input[type="checkbox"]'),
    text: row.dataset.searchText.normalize('NFC').toLocaleLowerCase('de'),
  }));
  const update = () => {
    const query = search.value.trim().normalize('NFC').toLocaleLowerCase('de');
    let visible = 0;
    let selected = 0;
    entries.forEach(({ row, checkbox, text }) => {
      if (checkbox.checked) selected += 1;
      row.hidden = (selectedOnly.checked && !checkbox.checked) || !text.includes(query);
      if (!row.hidden) visible += 1;
    });
    count.textContent = `${selected} zugeordnet · ${visible} angezeigt`;
    empty.hidden = entries.length === 0 || visible !== 0;
  };
  search.addEventListener('input', update);
  selectedOnly.addEventListener('change', update);
  entries.forEach(({ checkbox }) => checkbox.addEventListener('change', update));
  controls.hidden = false;
  update();
  return {
    update,
    resetFilter() {
      search.value = '';
      selectedOnly.checked = false;
      update();
    },
  };
}
