export function initRecurrencePreview(form) {
  const output = form.querySelector('#recurrence-last-date');
  const status = form.querySelector('#recurrence-preview-status');
  let timer;
  let request;
  let generation = 0;

  function update() {
    generation += 1;
    const current = generation;
    clearTimeout(timer);
    request?.abort();
    output.value = '';
    status.textContent = '';
    if (form.elements.frequency.value === 'none' || form.elements.resource_mode.value !== 'pitch') return;

    const fields = ['starts_at', 'ends_at', 'frequency', 'interval', 'limit_type', 'until', 'count', 'occurrence_id', 'scope'];
    const params = new URLSearchParams({ api: 'recurrence-preview', mode: form.dataset.mode || 'create' });
    for (const name of fields) params.set(name, form.elements[name].value);
    if (!params.get('starts_at') || !params.get('ends_at')
      || (params.get('limit_type') === 'until' && !params.get('until'))
      || (params.get('limit_type') === 'count' && !params.get('count'))
      || !params.get('interval')) {
      status.textContent = 'Bitte vervollständige die Serienangaben.';
      return;
    }

    status.textContent = 'Wird berechnet …';
    timer = setTimeout(async () => {
      request = new AbortController();
      try {
        const response = await fetch(`/?${params}`, {
          headers: { Accept: 'application/json' },
          signal: request.signal,
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Die Vorschau konnte nicht berechnet werden.');
        if (!/^\d{4}-\d{2}-\d{2}$/.test(data.last_date)) {
          throw new Error('Die Vorschau enthält ein ungültiges Datum.');
        }
        if (generation !== current) return;
        const [year, month, day] = data.last_date.split('-');
        output.value = `${day}.${month}.${year}`;
        status.textContent = '';
      } catch (error) {
        if (generation !== current || error.name === 'AbortError') return;
        status.textContent = error.message || 'Die Vorschau konnte nicht berechnet werden.';
      }
    }, 250);
  }

  const changed = event => {
    if (event.target.matches('[data-booking-date], [data-booking-end-date], [data-booking-multi-day], [data-booking-time], [name="frequency"], [name="interval"], [name="limit_type"], [name="until"], [name="count"], [name="scope"]')) {
      update();
    }
  };
  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  return { update };
}
