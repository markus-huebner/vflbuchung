const DEFAULT_DURATION = 90 * 60 * 1000;

function timestamp(value) {
  // Input values are Berlin wall-clock times, not times in the browser's timezone.
  return Date.parse(`${value}:00Z`);
}

function shiftDateTime(value, duration) {
  return new Date(timestamp(value) + duration).toISOString().slice(0, 16);
}

export function initBookingDates(form) {
  const date = form.querySelector('[data-booking-date]');
  const endDate = form.querySelector('[data-booking-end-date]');
  const multiDay = form.querySelector('[data-booking-multi-day]');
  const endDateWrap = form.querySelector('[data-booking-end-date-wrap]');
  const fields = {
    start: {
      time: form.querySelector('[data-booking-time="start"]'),
      combined: form.elements.starts_at,
    },
    end: {
      time: form.querySelector('[data-booking-time="end"]'),
      combined: form.elements.ends_at,
    },
  };
  let duration = DEFAULT_DURATION;

  function read(part) {
    const time = fields[part].time;
    const dateValue = part === 'end' && multiDay.checked ? endDate.value : date.value;
    return dateValue && time.value ? `${dateValue}T${time.value.slice(0, 5)}` : '';
  }

  function write(part, value) {
    const [dateValue, timeValue] = value.split('T');
    if (part === 'start') date.value = dateValue;
    else endDate.value = dateValue;
    fields[part].time.value = timeValue;
    fields[part].combined.value = value;
  }

  function sync() {
    if (!multiDay.checked) endDate.value = date.value;
    endDate.min = date.value;
    endDate.required = multiDay.checked;
    endDate.disabled = !multiDay.checked;
    endDateWrap.hidden = !multiDay.checked;
    const start = read('start');
    const end = read('end');
    const endDateBeforeStart = multiDay.checked && endDate.value && endDate.value < date.value;
    fields.start.combined.value = start;
    fields.end.combined.value = end;
    endDate.setCustomValidity(
      endDateBeforeStart ? 'Das Enddatum muss am oder nach dem Beginn liegen.' : '',
    );
    fields.end.time.setCustomValidity(
      start && end && !endDateBeforeStart && timestamp(end) <= timestamp(start)
        ? 'Das Ende muss nach dem Beginn liegen.'
        : '',
    );
    return { start, end };
  }

  function rememberDuration() {
    const { start, end } = sync();
    if (start && end) {
      const difference = timestamp(end) - timestamp(start);
      if (difference > 0) duration = difference;
    }
  }

  function startChanged() {
    const start = read('start');
    if (start) write('end', shiftDateTime(start, duration));
    sync();
  }

  function setRange(start, end) {
    const explicitEnd = Boolean(end);
    end ||= shiftDateTime(start, DEFAULT_DURATION);
    write('start', start);
    write('end', end);
    multiDay.checked = explicitEnd && end.slice(0, 10) !== start.slice(0, 10);
    duration = DEFAULT_DURATION;
    rememberDuration();
  }

  for (const event of ['input', 'change']) {
    date.addEventListener(event, startChanged);
    endDate.addEventListener(event, rememberDuration);
    multiDay.addEventListener(event, () => {
      if (!multiDay.checked) endDate.value = date.value;
      sync();
    });
    fields.start.time.addEventListener(event, startChanged);
    fields.end.time.addEventListener(event, rememberDuration);
  }

  if (fields.start.combined.value && fields.end.combined.value) {
    setRange(fields.start.combined.value, fields.end.combined.value);
  } else {
    sync();
  }

  return { setRange };
}
