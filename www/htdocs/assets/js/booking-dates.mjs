const DEFAULT_DURATION = 90 * 60 * 1000;

export function bookingDefaultDuration(eventType, settings = {}, durations = {}) {
  if (Object.hasOwn(durations, eventType)) return durations[eventType] * 60 * 1000;
  return ({
    match: (settings.duration_match ?? 150) * 60 * 1000,
    turnier: (settings.duration_turnier ?? 240) * 60 * 1000,
    bus: (settings.duration_bus ?? 300) * 60 * 1000,
  })[eventType] ?? (settings.duration_default ?? 90) * 60 * 1000;
}

export function defaultGameStartTime(startTime, offset = 30) {
  if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(startTime)) return '';
  const [hours, minutes] = startTime.split(':').map(Number);
  const totalMinutes = (hours * 60 + minutes + offset) % (24 * 60);
  return `${String(Math.floor(totalMinutes / 60)).padStart(2, '0')}:${String(totalMinutes % 60).padStart(2, '0')}`;
}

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
  const gameStartTime = form.elements.game_start_time;
  let duration = DEFAULT_DURATION;
  let previousStartTime = fields.start.time.value;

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

  function startTimeChanged() {
    const currentStartTime = fields.start.time.value;
    const validTime = value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value);
    if (gameStartTime && form.elements.event_type?.value === 'match'
      && validTime(previousStartTime) && validTime(currentStartTime) && gameStartTime.value) {
      const minutes = value => {
        const [hours, mins] = value.split(':').map(Number);
        return hours * 60 + mins;
      };
      const shift = minutes(currentStartTime) - minutes(previousStartTime);
      if (shift !== 0 && validTime(gameStartTime.value)) {
        const shifted = (minutes(gameStartTime.value) + shift + 1440) % 1440;
        gameStartTime.value = `${String(Math.floor(shifted / 60)).padStart(2, '0')}:${String(shifted % 60).padStart(2, '0')}`;
      }
    }
    if (validTime(currentStartTime)) previousStartTime = currentStartTime;
    startChanged();
  }

  function setRange(start, end, defaultDuration = DEFAULT_DURATION) {
    const explicitEnd = Boolean(end);
    end ||= shiftDateTime(start, defaultDuration);
    write('start', start);
    write('end', end);
    multiDay.checked = explicitEnd && end.slice(0, 10) !== start.slice(0, 10);
    duration = defaultDuration;
    previousStartTime = fields.start.time.value;
    rememberDuration();
  }

  function setDefaultDuration(value) {
    duration = value;
    const start = read('start');
    if (start) write('end', shiftDateTime(start, duration));
    sync();
  }

  for (const event of ['input', 'change']) {
    date.addEventListener(event, startChanged);
    endDate.addEventListener(event, rememberDuration);
    multiDay.addEventListener(event, () => {
      if (!multiDay.checked) endDate.value = date.value;
      sync();
    });
    fields.start.time.addEventListener(event, startTimeChanged);
    fields.end.time.addEventListener(event, rememberDuration);
  }

  if (fields.start.combined.value && fields.end.combined.value) {
    setRange(fields.start.combined.value, fields.end.combined.value);
  } else {
    sync();
  }

  return { setRange, setDefaultDuration };
}
