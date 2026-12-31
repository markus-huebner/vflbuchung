import assert from 'node:assert/strict';
import test from 'node:test';
import {
  bookingDefaultDuration,
  defaultGameStartTime,
  initBookingDates,
} from '../www/assets/js/booking-dates.mjs';

class Field extends EventTarget {
  constructor(value = '') {
    super();
    this.value = value;
    this.validationMessage = '';
  }

  setCustomValidity(message) {
    this.validationMessage = message;
  }
}

function fixture(start = '', end = '') {
  const fields = {
    date: new Field(start.slice(0, 10)),
    endDate: new Field(end.slice(0, 10)),
    startTime: new Field(start.slice(11, 16)),
    endTime: new Field(end.slice(11, 16)),
    gameStartTime: new Field('10:30'),
    eventType: new Field('training'),
    multiDay: new Field(),
    endDateWrap: { hidden: true },
  };
  fields.multiDay.checked = false;
  const selectors = {
    '[data-booking-date]': fields.date,
    '[data-booking-end-date]': fields.endDate,
    '[data-booking-multi-day]': fields.multiDay,
    '[data-booking-end-date-wrap]': fields.endDateWrap,
    '[data-booking-time="start"]': fields.startTime,
    '[data-booking-time="end"]': fields.endTime,
  };
  const form = {
    elements: {
      starts_at: new Field(start),
      ends_at: new Field(end),
      game_start_time: fields.gameStartTime,
      event_type: fields.eventType,
    },
    querySelector: selector => selectors[selector],
  };
  const dates = initBookingDates(form);
  function change(field, value, event = 'input') {
    fields[field].value = value;
    fields[field].dispatchEvent(new Event(event));
  }
  return { fields, form, dates, change };
}

test('new bookings default to 90 minutes and populate separate date/time fields', () => {
  const { fields, form, dates } = fixture();
  assert.equal(form.elements.starts_at.value, '');
  assert.equal(form.elements.ends_at.value, '');
  dates.setRange('2026-10-24T15:00');
  assert.equal(fields.date.value, '2026-10-24');
  assert.equal(fields.startTime.value, '15:00');
  assert.equal(fields.endTime.value, '16:30');
  assert.equal(form.elements.starts_at.value, '2026-10-24T15:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T16:30');
});

test('changing the kickoff moves start and end of a match by the same amount', () => {
  const { fields, form, dates, change } = fixture();
  fields.eventType.value = 'match';
  fields.gameStartTime.value = '15:30';
  dates.setRange('2026-10-24T15:00', '2026-10-24T17:30');

  change('gameStartTime', '14:00', 'change');
  assert.equal(form.elements.starts_at.value, '2026-10-24T13:30');
  assert.equal(form.elements.ends_at.value, '2026-10-24T16:00');

  change('startTime', '18:00');
  assert.equal(fields.gameStartTime.value, '14:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T20:30');

  // Correcting a kickoff outside the booking leaves the booking where it is.
  change('gameStartTime', '18:30');
  assert.equal(form.elements.starts_at.value, '2026-10-24T18:00');
  change('gameStartTime', '22:30');
  assert.equal(form.elements.starts_at.value, '2026-10-24T22:00');
  assert.equal(form.elements.ends_at.value, '2026-10-25T00:30');
  assert.equal(fields.multiDay.checked, true);
  assert.equal(fields.endTime.validationMessage, '');

  fields.eventType.value = 'training';
  change('gameStartTime', '10:00');
  assert.equal(form.elements.starts_at.value, '2026-10-24T22:00');
});

test('booking types use the requested default durations', () => {
  assert.equal(bookingDefaultDuration('training'), 90 * 60 * 1000);
  assert.equal(bookingDefaultDuration('match'), 150 * 60 * 1000);
  assert.equal(bookingDefaultDuration('turnier'), 4 * 60 * 60 * 1000);
  assert.equal(bookingDefaultDuration('bus'), 5 * 60 * 60 * 1000);
});

test('default game start is 30 minutes after booking start', () => {
  assert.equal(defaultGameStartTime('10:00'), '10:30');
  assert.equal(defaultGameStartTime('10:17'), '10:47');
  assert.equal(defaultGameStartTime('23:45'), '00:15');
  assert.equal(defaultGameStartTime(''), '');
});

test('configured booking durations and kickoff apply to new bookings', () => {
  const settings = { duration_default: 75, duration_match: 120, duration_turnier: 180, duration_bus: 240 };
  assert.equal(bookingDefaultDuration('training', settings), 75 * 60 * 1000);
  assert.equal(bookingDefaultDuration('match', settings), 120 * 60 * 1000);
  assert.equal(bookingDefaultDuration('turnier', settings), 180 * 60 * 1000);
  assert.equal(bookingDefaultDuration('bus', settings), 240 * 60 * 1000);
  assert.equal(bookingDefaultDuration('external', settings, { external: 105 }), 105 * 60 * 1000);
  assert.equal(defaultGameStartTime('23:45', 20), '00:05');
});

test('changing a new booking type applies its default duration', () => {
  const { fields, form, dates } = fixture();
  dates.setRange('2026-10-24T15:00');
  dates.setDefaultDuration(bookingDefaultDuration('match'));
  assert.equal(fields.endTime.value, '17:30');
  assert.equal(form.elements.ends_at.value, '2026-10-24T17:30');
  dates.setDefaultDuration(bookingDefaultDuration('turnier'));
  assert.equal(fields.endTime.value, '19:00');
  dates.setDefaultDuration(bookingDefaultDuration('bus'));
  assert.equal(fields.endTime.value, '20:00');
});

test('keyboard-entered minute-accurate start times update the end and submitted values', () => {
  const { form, dates, change } = fixture();
  dates.setRange('2026-10-24T15:00');
  change('startTime', '17:07');
  assert.equal(form.elements.starts_at.value, '2026-10-24T17:07');
  assert.equal(form.elements.ends_at.value, '2026-10-24T18:37');
});

test('changing the shared date updates both submitted timestamps', () => {
  const { fields, form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  change('date', '2026-11-03', 'change');
  assert.equal(fields.date.value, '2026-11-03');
  assert.equal(fields.endTime.value, '16:30');
  assert.equal(form.elements.starts_at.value, '2026-11-03T15:00');
  assert.equal(form.elements.ends_at.value, '2026-11-03T16:30');
});

test('multi-day option reveals an end date and submits the selected date and time', () => {
  const { fields, form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  fields.multiDay.checked = true;
  fields.multiDay.dispatchEvent(new Event('change'));
  assert.equal(fields.endDateWrap.hidden, false);
  assert.equal(fields.endDate.disabled, false);
  assert.equal(fields.endDate.required, true);
  change('endDate', '2026-10-26', 'change');
  assert.equal(form.elements.ends_at.value, '2026-10-26T16:30');
  assert.equal(fields.endDate.min, '2026-10-24');
  assert.equal(fields.endTime.validationMessage, '');
});

test('editing a multi-day range keeps its end date and duration when the start changes', () => {
  const { fields, form, change, dates } = fixture('2026-10-24T15:00', '2026-10-26T16:30');
  dates.setRange('2026-10-24T15:00', '2026-10-26T16:30');
  assert.equal(fields.multiDay.checked, true);
  assert.equal(fields.endDate.value, '2026-10-26');
  change('date', '2026-11-03', 'change');
  assert.equal(form.elements.starts_at.value, '2026-11-03T15:00');
  assert.equal(form.elements.ends_at.value, '2026-11-05T16:30');
});

test('a multi-day end date before the start date is invalid', () => {
  const { fields, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  fields.multiDay.checked = true;
  fields.multiDay.dispatchEvent(new Event('change'));
  change('endDate', '2026-10-23', 'change');
  assert.equal(fields.endDate.validationMessage, 'Das Enddatum muss am oder nach dem Beginn liegen.');
  assert.equal(fields.endTime.validationMessage, '');
});

test('a manually changed end time defines the duration for subsequent start changes', () => {
  const { form, dates, change } = fixture();
  dates.setRange('2026-10-24T15:00');
  change('endTime', '17:00');
  change('startTime', '18:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T20:00');
});

test('existing bookings retain their duration when they are moved', () => {
  const { form, change } = fixture('2026-10-24T10:00', '2026-10-24T13:00');
  change('startTime', '11:15');
  assert.equal(form.elements.ends_at.value, '2026-10-24T14:15');
});

test('an existing multi-day booking restores its separate end date', () => {
  const { form, fields, dates } = fixture('2026-10-24T10:00', '2026-10-26T11:30');
  dates.setRange('2026-10-24T10:00', '2026-10-26T11:30');
  assert.equal(fields.date.value, '2026-10-24');
  assert.equal(fields.multiDay.checked, true);
  assert.equal(fields.endDate.value, '2026-10-26');
  assert.equal(form.elements.starts_at.value, '2026-10-24T10:00');
  assert.equal(form.elements.ends_at.value, '2026-10-26T11:30');
});

test('a duration that crosses midnight keeps the end on the shared date and is invalid', () => {
  const { fields, form, dates } = fixture();
  dates.setRange('2026-10-24T23:30');
  assert.equal(form.elements.starts_at.value, '2026-10-24T23:30');
  assert.equal(form.elements.ends_at.value, '2026-10-24T01:00');
  assert.equal(fields.multiDay.checked, false);
  assert.equal(fields.endTime.validationMessage, 'Das Ende muss nach dem Beginn liegen.');
});

test('clearing and restoring the start date does not submit stale values or lose the duration', () => {
  const { form, change } = fixture('2026-10-24T15:00', '2026-10-24T17:00');
  change('date', '');
  assert.equal(form.elements.starts_at.value, '');
  change('date', '2026-11-03');
  assert.equal(form.elements.starts_at.value, '2026-11-03T15:00');
  assert.equal(form.elements.ends_at.value, '2026-11-03T17:00');
});

test('clearing and restoring the start time preserves the last valid duration', () => {
  const { form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  change('startTime', '');
  assert.equal(form.elements.starts_at.value, '');
  change('startTime', '18:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T19:30');
});

test('an invalid end is preserved for correction and blocks submission', () => {
  const { fields, form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  for (const end of ['15:00', '14:00']) {
    change('endTime', end);
    assert.equal(form.elements.ends_at.value, `2026-10-24T${end}`);
    assert.equal(fields.endTime.validationMessage, 'Das Ende muss nach dem Beginn liegen.');
  }
  change('startTime', '17:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T18:30');
  assert.equal(fields.endTime.validationMessage, '');
});

test('clearing the end clears its submitted value without corrupting the next start change', () => {
  const { form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  change('endTime', '');
  assert.equal(form.elements.ends_at.value, '');
  change('startTime', '18:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T19:30');
});

test('input followed by change does not apply the time shift twice', () => {
  const { form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  change('startTime', '16:00');
  change('startTime', '16:00', 'change');
  assert.equal(form.elements.ends_at.value, '2026-10-24T17:30');
});

test('moving a game booking start moves the end but keeps the game time', () => {
  const { fields, change, dates } = fixture('2026-10-24T10:00', '2026-10-24T12:30');
  fields.eventType.value = 'match';
  fields.gameStartTime.value = '10:45';
  dates.setRange('2026-10-24T10:00', '2026-10-24T12:30');
  change('startTime', '11:00');
  change('startTime', '11:00', 'change');
  assert.equal(fields.gameStartTime.value, '10:45');
  assert.equal(fields.endTime.value, '13:30');
});

test('opening another new booking resets a custom duration to 90 minutes', () => {
  const { form, dates, change } = fixture();
  dates.setRange('2026-10-24T15:00');
  change('endTime', '18:00');
  dates.setRange('2026-11-03T10:00');
  assert.equal(form.elements.ends_at.value, '2026-11-03T11:30');
});

test('each booking form maintains its own duration', () => {
  const first = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  const second = fixture('2026-10-24T10:00', '2026-10-24T14:00');
  first.change('endTime', '17:00');
  second.change('startTime', '11:00');
  first.change('startTime', '18:00');
  assert.equal(first.form.elements.ends_at.value, '2026-10-24T20:00');
  assert.equal(second.form.elements.ends_at.value, '2026-10-24T15:00');
});

test('time inputs with zero seconds retain the minute-based API format', () => {
  const { form, change } = fixture('2026-10-24T15:00', '2026-10-24T16:30');
  change('endTime', '17:00:00');
  change('startTime', '18:00:00');
  assert.equal(form.elements.starts_at.value, '2026-10-24T18:00');
  assert.equal(form.elements.ends_at.value, '2026-10-24T20:00');
});

test('date arithmetic is independent of the browser timezone and daylight saving changes', () => {
  const previousTimezone = process.env.TZ;
  try {
    for (const timezone of ['Europe/Berlin', 'America/New_York', 'Pacific/Auckland']) {
      process.env.TZ = timezone;
      const { form, change } = fixture('2027-03-27T10:00', '2027-03-27T11:30');
      change('date', '2027-03-28');
      assert.equal(form.elements.ends_at.value, '2027-03-28T11:30', timezone);
    }
  } finally {
    if (previousTimezone === undefined) delete process.env.TZ;
    else process.env.TZ = previousTimezone;
  }
});
