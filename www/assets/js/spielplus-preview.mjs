export function initSpielplusPreview(root) {
  const table = root.querySelector('[data-spielplus-table]');
  const filters = Array.from(root.querySelectorAll('[data-spielplus-filter]'));
  const savedFilters = globalThis.sessionStorage?.getItem('spielplus-filters');
  if (savedFilters !== null && savedFilters !== undefined) {
    const active = savedFilters.split(',');
    filters.forEach(filter => { filter.checked = active.includes(filter.dataset.spielplusFilter); });
    globalThis.sessionStorage.removeItem('spielplus-filters');
  }
  for (const filter of filters) {
    const updateFilter = () => table.classList.toggle(`spielplus-hide-${filter.dataset.spielplusFilter}`, !filter.checked);
    filter.addEventListener('change', updateFilter);
    updateFilter();
  }
  const all = root.querySelector('[data-spielplus-select-all]');
  const games = Array.from(root.querySelectorAll('[data-spielplus-game]')).filter(game => !game.disabled);
  for (const button of root.querySelectorAll('[data-spielplus-toggle]')) {
    const togglePreview = () => {
      const preview = root.getElementById(button.getAttribute('aria-controls'));
      preview.hidden = !preview.hidden;
      button.setAttribute('aria-expanded', String(!preview.hidden));
    };
    button.addEventListener('click', togglePreview);
    button.closest('tr').addEventListener('dblclick', event => {
      if (!event.target.closest('button, input, select, textarea, a, label')) togglePreview();
    });
  }
  const teamSelections = Array.from(root.querySelectorAll('[data-spielplus-team-select]'));
  const updateSelection = () => {
    const updateCheckbox = (checkbox, items) => {
      const selected = items.filter(item => item.checked).length;
      checkbox.disabled = items.length === 0;
      checkbox.checked = items.length > 0 && selected === items.length;
      checkbox.indeterminate = selected > 0 && selected < items.length;
    };
    const selectable = games.filter(game => !game.disabled);
    if (all) updateCheckbox(all, selectable);
    for (const game of games) {
      const row = game.closest('tr');
      const missingPitches = row.dataset.spielplusHasPitches !== '1';
      const missingTeam = row.dataset.spielplusHasTeam !== '1';
      const missing = missingPitches || missingTeam;
      const changed = row.dataset.spielplusChanged === '1';
      row.classList.toggle('spielplus-skipped', game.disabled || (game.checked && missing));
      row.classList.toggle('spielplus-changed', changed && !(game.checked && missing));
      row.classList.toggle('spielplus-selected', !changed && game.checked && !missing);
      row.classList.toggle('spielplus-unselected', !changed && !game.checked && !game.disabled);
      row.querySelector('[data-spielplus-status]').textContent = !game.checked ? ''
        : missingTeam && missingPitches ? 'Mannschafts- und Platzzuordnung fehlen'
          : missingTeam ? 'Mannschaftszuordnung fehlt' : missingPitches ? 'Platzzuordnung fehlt' : '';
    }
    for (const team of teamSelections) {
      updateCheckbox(team, selectable.filter(game => game.dataset.spielplusGame === team.dataset.spielplusTeamSelect));
    }
  };
  all?.addEventListener('change', () => {
    games.filter(game => !game.disabled).forEach(game => { game.checked = all.checked; });
    updateSelection();
  });
  for (const team of teamSelections) {
    team.addEventListener('change', () => {
      games.filter(game => !game.disabled && game.dataset.spielplusGame === team.dataset.spielplusTeamSelect)
        .forEach(game => { game.checked = team.checked; });
      updateSelection();
    });
  }
  games.forEach(game => game.addEventListener('change', updateSelection));
  updateSelection();

  for (const mapping of root.querySelectorAll('[data-spielplus-mapping]')) {
    const key = mapping.dataset.spielplusMapping;
    const dialog = mapping.querySelector('[data-spielplus-dialog]');
    const inputs = Array.from(dialog.querySelectorAll('input[type="checkbox"]'));
    const save = dialog.querySelector('[data-spielplus-save]');
    const cancel = dialog.querySelector('[data-spielplus-cancel]');
    const error = dialog.querySelector('[data-spielplus-error]');
    const warmup = dialog.querySelector('[data-spielplus-warmup]');
    const duration = dialog.querySelector('[data-spielplus-duration]');
    const total = dialog.querySelector('[data-spielplus-total]');
    const internalName = dialog.querySelector('[data-spielplus-internal]');
    const createTeam = dialog.querySelector('[data-spielplus-create-team]');
    const createDialog = dialog.querySelector('[data-spielplus-create-dialog]');
    const newTeamName = createDialog.querySelector('[data-spielplus-new-team-name]');
    const createError = createDialog.querySelector('[data-spielplus-create-error]');
    const createCancel = createDialog.querySelector('[data-spielplus-create-cancel]');
    const createSave = createDialog.querySelector('[data-spielplus-create-save]');
    let saved = inputs.map(input => input.checked);
    let savedWarmup = warmup.value;
    let savedDuration = duration.value;
    let savedName = internalName.value;

    const updateTotal = () => {
      total.value = warmup.validity.valid && duration.validity.valid && warmup.value !== '' && duration.value !== ''
        ? String(Number(warmup.value) + Number(duration.value)) : '';
    };
    warmup.addEventListener('input', updateTotal);
    duration.addEventListener('input', updateTotal);
    updateTotal();

    const update = previews => {
      const names = inputs.filter(input => input.checked).map(input => input.dataset.spielplusPitchName);
      const list = mapping.querySelector('[data-spielplus-pitch-list]');
      mapping.querySelector('[data-spielplus-pitch-cell]').classList.toggle('spielplus-missing', names.length === 0);
      list.replaceChildren(...(names.length ? names : ['Keine Zuordnung']).map(name => {
        const item = root.createElement('li');
        item.textContent = name;
        return item;
      }));
      for (const preview of root.querySelectorAll('[data-spielplus-preview-pitches]')) {
        if (preview.dataset.spielplusPreviewPitches === key) {
          preview.textContent = names.length ? names.join(', ') : 'Noch nicht zugeordnet';
        }
      }
      for (const row of root.querySelectorAll('[data-spielplus-preview-row]')) {
        if (row.dataset.spielplusPreviewRow === key) {
          row.dataset.spielplusHasPitches = names.length ? '1' : '0';
          row.dataset.spielplusHasTeam = internalName.value ? '1' : '0';
          const teamCell = row.querySelector('[data-spielplus-game-team]');
          if (teamCell) teamCell.textContent = internalName.value ? internalName.selectedOptions[0].textContent : 'Keine Zuordnung';
          const preview = previews[row.dataset.spielplusRowIndex];
          if (preview) {
            const details = root.getElementById(`spielplus-preview-${row.dataset.spielplusRowIndex}`);
            details.querySelector('[data-spielplus-start]').textContent = preview.start;
            details.querySelector('[data-spielplus-end]').textContent = preview.end;
            details.querySelector('[data-spielplus-title]').textContent = preview.title;
            details.querySelector('[data-spielplus-truncated]').hidden = !preview.truncated;
          }
        }
      }
      mapping.querySelector('[data-spielplus-warmup-label]').textContent = savedWarmup;
      mapping.querySelector('[data-spielplus-duration-label]').textContent = savedDuration;
      mapping.querySelector('[data-spielplus-duration-cell]').classList.toggle('spielplus-missing', savedDuration === '');
      const internalLabel = mapping.querySelector('[data-spielplus-internal-label]');
      internalLabel.textContent = internalName.selectedOptions[0]?.textContent ?? 'Keine Zuordnung';
      internalLabel.classList.toggle('spielplus-missing', internalName.value === '');
      updateSelection();
    };

    mapping.querySelector('[data-spielplus-edit]').addEventListener('click', () => {
      error.hidden = true;
      dialog.showModal();
    });
    dialog.addEventListener('close', () => {
      inputs.forEach((input, index) => { input.checked = saved[index]; });
      warmup.value = savedWarmup;
      duration.value = savedDuration;
      updateTotal();
      internalName.value = savedName;
      error.hidden = true;
    });
    dialog.addEventListener('cancel', event => {
      if (save.disabled) event.preventDefault();
    });
    cancel.addEventListener('click', () => dialog.close());
    createTeam.addEventListener('click', () => createDialog.showModal());
    createDialog.addEventListener('close', () => {
      newTeamName.value = '';
      newTeamName.setCustomValidity('');
      createError.hidden = true;
    });
    createDialog.addEventListener('cancel', event => {
      if (createSave.disabled) event.preventDefault();
    });
    createCancel.addEventListener('click', () => createDialog.close());
    newTeamName.addEventListener('input', () => newTeamName.setCustomValidity(''));
    newTeamName.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        if (!createSave.disabled) createSave.click();
      }
    });
    createSave.addEventListener('click', async () => {
      const name = newTeamName.value.trim();
      if (!name) {
        newTeamName.setCustomValidity('Bitte gib einen Mannschaftsnamen ein.');
        newTeamName.reportValidity();
        return;
      }
      newTeamName.setCustomValidity('');
      const data = new FormData();
      data.append('_csrf', mapping.closest('form').querySelector('input[name="_csrf"]').value);
      data.append('name', name);
      createError.hidden = true;
      createSave.disabled = true;
      createCancel.disabled = true;
      try {
        const response = await fetch('/?api=spielplus-team-create', { method: 'POST', body: data });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Die Mannschaft konnte nicht angelegt werden.');
        for (const select of root.querySelectorAll('[data-spielplus-internal]')) {
          const option = root.createElement('option');
          option.value = String(result.team.id);
          option.textContent = result.team.name;
          select.add(option);
        }
        internalName.value = String(result.team.id);
        createDialog.close();
      } catch (exception) {
        createError.textContent = exception instanceof Error ? exception.message : 'Die Mannschaft konnte nicht angelegt werden.';
        createError.hidden = false;
      } finally {
        createSave.disabled = false;
        createCancel.disabled = false;
      }
    });
    save.addEventListener('click', async () => {
      if (!internalName.reportValidity() || !warmup.reportValidity() || !duration.reportValidity()) return;
      const data = new FormData();
      data.append('_csrf', mapping.closest('form').querySelector('input[name="_csrf"]').value);
      data.append('team_key', key);
      data.append('warmup', warmup.value);
      data.append('duration', duration.value);
      data.append('team_id', internalName.value);
      inputs.filter(input => input.checked).forEach(input => data.append('resource_ids[]', input.value));
      games.filter(game => game.checked).forEach(game => data.append('selected_games[]', game.value));
      error.hidden = true;
      save.disabled = true;
      cancel.disabled = true;
      try {
        const response = await fetch('/?api=spielplus-mapping', { method: 'POST', body: data });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Die Zuordnung konnte nicht gespeichert werden.');
        if (result.refresh) {
          globalThis.sessionStorage?.setItem('spielplus-filters', filters.filter(filter => filter.checked)
            .map(filter => filter.dataset.spielplusFilter).join(','));
          window.location.reload();
          return;
        }
        saved = inputs.map(input => input.checked);
        savedWarmup = warmup.value;
        savedDuration = duration.value;
        savedName = internalName.value.trim();
        update(result.previews);
        dialog.close();
      } catch (exception) {
        error.textContent = exception instanceof Error ? exception.message : 'Die Zuordnung konnte nicht gespeichert werden.';
        error.hidden = false;
      } finally {
        save.disabled = false;
        cancel.disabled = false;
      }
    });
  }
}
