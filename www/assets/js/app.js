import 'bootstrap/dist/css/bootstrap.min.css';
import '../css/app.css';

import { bookingDefaultDuration, defaultGameStartTime, initBookingDates } from './booking-dates.mjs';
import { initRecurrencePreview } from './recurrence-preview.mjs';
import { initDeletePeriod } from './delete-period.mjs';
import { initCalendarActionsMenu } from './calendar-actions.mjs';
import { formatCalendarDate, initCalendarScrollChaining, initCalendarSwipeNavigation, shiftCalendarDate } from './calendar-navigation.mjs';
import { initDatePicker } from './date-picker.mjs';
import {
  DAY_HOUR_HEIGHT,
  dayHourRange,
  eventDaySegment,
  layoutDayEvents,
} from './calendar-layout.mjs';
import { initTimePicker, TIME_PICKER_STEP } from './time-picker.mjs';
import { createSuggestionPicker } from './suggestion-picker.mjs';
import { calendarCabins, calendarPitches, sortCabins } from './cabin-resources.mjs';
import { initUserSearch } from './user-search.mjs';
import { initTeamUserPicker } from './team-user-picker.mjs';
import { initPasswordDialogs } from './password-dialogs.mjs';
import { initProfileTeamPicker } from './profile-team-picker.mjs';
import { initMailFeedback, isMailForm } from './mail-feedback.mjs';
import { initMailQueueStatus } from './mail-queue-status.mjs';
import { initSpielplusPreview } from './spielplus-preview.mjs';
import { initSystemSettings } from './system-settings.mjs';
import { initPushNotifications } from './push-notifications.mjs';

initSpielplusPreview(document);

const app = window.VereinApp || {};
initPushNotifications(document, window, app);
const bookingSettings = app.bookingSettings || {};
const calendarSettings = app.calendarSettings || {};
const calendarDateStorageKey = 'vflbuchung:calendar-date';
const savedCalendarDate = sessionStorage.getItem(calendarDateStorageKey);
const storedCalendarDate = /^\d{4}-\d{2}-\d{2}$/.test(savedCalendarDate || '')
  ? (() => {
    const [year, month, day] = savedCalendarDate.split('-').map(Number);
    const date = new Date(year, month - 1, day, 12);
    return date.getFullYear() === year && date.getMonth() === month - 1 && date.getDate() === day
      ? date : new Date();
  })()
  : new Date();
const state = {
  date: storedCalendarDate,
  view: calendarSettings.view || 'day',
  resourceType: 'pitch',
  resources: [],
  events: [],
};
const calendarResourceTypeStorageKey = 'vflbuchung:calendar-resource-type';
const dashboardMainShareStorageKey = 'vflbuchung:calendar-dashboard-main-share';
const dashboardMainShareMin = 35;
const dashboardMainShareMax = 85;
const dashboardMainShareDefault = 75;
const savedResourceType = sessionStorage.getItem(calendarResourceTypeStorageKey);
const linkedResourceType = new URLSearchParams(window.location.search).get('calendar');
const availableResourceTypes = ['pitch', 'bus'];
if (document.querySelector('[data-calendar-resource="cabin"]')) availableResourceTypes.push('cabin');
if (availableResourceTypes.includes(linkedResourceType)) {
  state.resourceType = linkedResourceType;
  sessionStorage.setItem(calendarResourceTypeStorageKey, linkedResourceType);
} else if (!linkedResourceType && availableResourceTypes.includes(savedResourceType)) {
  state.resourceType = savedResourceType;
}

const mailFeedback = initMailFeedback(document, window);
initMailQueueStatus(document, window);
const bookingTypesByCode = new Map((app.bookingTypes || []).map((type) => [type.code, type]));

const setupMailTransport = document.querySelector('#setup-mail-transport');
if (setupMailTransport) {
  const smtpFields = document.querySelector('#setup-smtp-fields');
  const smtpAuthFields = document.querySelector('#setup-smtp-auth-fields');
  const smtpPort = document.querySelector('#setup-mail-port');
  const smtpEncryption = document.querySelector('#setup-mail-encryption');
  const smtpUsername = document.querySelector('#setup-mail-username');
  const smtpPassword = document.querySelector('#setup-mail-password');
  let autoPort = '';
  let previousTransport = setupMailTransport.value;
  let lastAuthEncryption = setupMailTransport.value === 'smtp-auth'
    ? smtpEncryption.value || 'tls'
    : 'tls';

  const recommendedPort = () => {
    if (setupMailTransport.value !== 'smtp-auth') return '25';
    return smtpEncryption.value === 'ssl' ? '465' : '587';
  };
  if (smtpPort.value === recommendedPort()) autoPort = smtpPort.value;
  const updateSmtpFields = (updatePort = false) => {
    const smtpEnabled = ['smtp', 'smtp-auth'].includes(setupMailTransport.value);
    const authEnabled = setupMailTransport.value === 'smtp-auth';
    if (updatePort && (!smtpPort.value || smtpPort.value === autoPort)) {
      smtpPort.value = recommendedPort();
      autoPort = smtpPort.value;
    } else if (updatePort) {
      autoPort = '';
    }

    smtpFields.hidden = !smtpEnabled;
    smtpAuthFields.hidden = !authEnabled;
    for (const field of smtpFields.querySelectorAll('input, select')) {
      const authField = field !== smtpPort && field.id !== 'setup-mail-host';
      field.disabled = authField ? !authEnabled : !smtpEnabled;
      field.required = authField
        ? authEnabled && (field !== smtpPassword
          || smtpPassword.dataset.hasSavedPassword !== 'true'
          || smtpUsername.value !== smtpPassword.dataset.savedUsername)
        : smtpEnabled;
    }
  };

  setupMailTransport.addEventListener('change', () => {
    if (previousTransport === 'smtp-auth') lastAuthEncryption = smtpEncryption.value;
    if (setupMailTransport.value === 'smtp-auth' && previousTransport !== 'smtp-auth') {
      smtpEncryption.value = lastAuthEncryption;
    }
    previousTransport = setupMailTransport.value;
    updateSmtpFields(true);
  });
  smtpEncryption.addEventListener('change', () => {
    if (setupMailTransport.value === 'smtp-auth') lastAuthEncryption = smtpEncryption.value;
    updateSmtpFields(true);
  });
  smtpUsername.addEventListener('input', () => updateSmtpFields());
  updateSmtpFields(true);
}

function bookingTypeInfo(code) {
  return bookingTypesByCode.get(code) || null;
}

function ensureBookingTypeOption(code, name) {
  const select = bookingForm?.elements.event_type;
  if (!select || [...select.options].some((option) => option.value === code)) return;
  const option = document.createElement('option');
  option.value = code;
  option.textContent = `${name || code} (archiviert)`;
  option.dataset.archived = 'true';
  select.add(option);
}
const messageBox = document.querySelector('#app-message');
const dialog = document.querySelector('#booking-dialog');
const bookingForm = document.querySelector('#booking-form');
const detailsDialog = document.querySelector('#event-dialog');
const scopeDialog = document.querySelector('#recurrence-scope-dialog');
const actionConfirmDialog = document.querySelector('#action-confirm-dialog');
let selectedEvent = null;
let editingBooking = null;
let editingRequest = null;
let pendingConfirmationForm = null;
let confirmationSequence = 0;
let pendingScopeAction = null;
let resourceHeadingObserver = null;
let calendarDateHighlightTimer = null;
let calendarResizeFrame = null;
let calendarSelection = null;
let recurrencePreview = null;

function announce(message, kind = 'info') {
  if (!messageBox || kind === 'success') return;
  messageBox.className = `alert alert-${kind}`;
  messageBox.textContent = message;
  messageBox.hidden = false;
  window.setTimeout(() => {
    messageBox.hidden = true;
  }, 7000);
}

function highlightCalendarDate() {
  const dateButton = document.querySelector('#calendar-date-picker');
  if (!dateButton) return;

  clearTimeout(calendarDateHighlightTimer);
  dateButton.classList.remove('calendar-date-changed');
  void dateButton.offsetWidth;
  dateButton.classList.add('calendar-date-changed');
  calendarDateHighlightTimer = window.setTimeout(() => {
    dateButton.classList.remove('calendar-date-changed');
  }, 900);
}

function localDate(date) {
  const year = String(date.getFullYear()).padStart(4, '0');
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function berlinDateTimeInput(value) {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Europe/Berlin',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(value));
  const fields = Object.fromEntries(parts.map((part) => [part.type, part.value]));
  return `${fields.year.padStart(4, '0')}-${fields.month}-${fields.day}T${fields.hour}:${fields.minute}`;
}

function weekStart(date) {
  const copy = new Date(date);
  const offset = (copy.getDay() + 6) % 7;
  copy.setDate(copy.getDate() - offset);
  copy.setHours(0, 0, 0, 0);
  return copy;
}

function rangeForView() {
  const start = state.view === 'day' ? new Date(state.date) : weekStart(state.date);
  start.setHours(0, 0, 0, 0);
  const end = new Date(start);
  end.setDate(end.getDate() + (state.view === 'day' ? 1 : 7));
  return { start, end };
}

function persistCalendarDate() {
  sessionStorage.setItem(calendarDateStorageKey, localDate(state.date));
}

async function loadCalendar(focusRequestId = null) {
  const { start, end } = rangeForView();
  state.events = await fetchEvents(start, end, state.resourceType, focusRequestId);
  renderCalendar();
}

async function navigateCalendar(direction) {
  state.date = shiftCalendarDate(state.date, state.view, direction);
  persistCalendarDate();
  try {
    await loadCalendar();
    highlightCalendarDate();
  } catch (error) {
    announce(error.message, 'danger');
  }
}

async function fetchEvents(start, end, resourceType, focusRequestId = null) {
  const params = new URLSearchParams({
    api: 'events',
    type: resourceType,
    start: start.toISOString(),
    end: end.toISOString(),
  });
  if (focusRequestId) params.set('focus_request', focusRequestId);
  const response = await fetch(`/?${params.toString()}`, { headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error('Kalenderdaten konnten nicht geladen werden.');
  return response.json();
}

async function fetchResources() {
  const response = await fetch('/?api=resources', { headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error('Ressourcen konnten nicht geladen werden.');
  const data = await response.json();
  return data.resources;
}

async function loadResources() {
  state.resources = await fetchResources();
  renderResourceChoices();
}

function initDashboardResizer() {
  const layout = document.querySelector('.calendar-dashboard-layout.has-dashboard');
  const resizer = layout?.querySelector('[data-dashboard-resizer]');
  if (!layout || !resizer) return;

  const savedShare = sessionStorage.getItem(dashboardMainShareStorageKey);
  const parsedShare = savedShare === null ? dashboardMainShareDefault : Number(savedShare);
  let mainShare = Number.isFinite(parsedShare)
    ? Math.min(dashboardMainShareMax, Math.max(dashboardMainShareMin, parsedShare))
    : dashboardMainShareDefault;

  const setMainShare = (share, persist = false) => {
    mainShare = Math.min(dashboardMainShareMax, Math.max(dashboardMainShareMin, share));
    layout.style.setProperty('--calendar-main-fr', `${mainShare}fr`);
    layout.style.setProperty('--calendar-dashboard-fr', `${100 - mainShare}fr`);
    resizer.setAttribute('aria-valuenow', String(Math.round(mainShare)));
    if (persist) sessionStorage.setItem(dashboardMainShareStorageKey, String(mainShare));
  };
  setMainShare(mainShare);

  let activePointerId = null;
  let pointerOffset = 0;
  resizer.addEventListener('pointerdown', (event) => {
    if (event.button !== 0) return;
    activePointerId = event.pointerId;
    pointerOffset = event.clientX - resizer.getBoundingClientRect().left;
    resizer.setPointerCapture(event.pointerId);
    event.preventDefault();
  });
  resizer.addEventListener('pointermove', (event) => {
    if (event.pointerId !== activePointerId) return;
    const bounds = layout.getBoundingClientRect();
    const gap = Number.parseFloat(window.getComputedStyle(layout).columnGap) || 0;
    const availableWidth = bounds.width - resizer.getBoundingClientRect().width - (gap * 2);
    if (availableWidth <= 0) return;
    const mainWidth = event.clientX - bounds.left - gap - pointerOffset;
    setMainShare((mainWidth / availableWidth) * 100, true);
  });
  const stopResizing = (event) => {
    if (event.pointerId === activePointerId) activePointerId = null;
  };
  resizer.addEventListener('pointerup', stopResizing);
  resizer.addEventListener('pointercancel', stopResizing);
  resizer.addEventListener('keydown', (event) => {
    let nextShare;
    if (event.key === 'ArrowLeft') nextShare = mainShare - 2;
    else if (event.key === 'ArrowRight') nextShare = mainShare + 2;
    else if (event.key === 'Home') nextShare = dashboardMainShareMin;
    else if (event.key === 'End') nextShare = dashboardMainShareMax;
    else return;
    event.preventDefault();
    setMainShare(nextShare, true);
  });
}

function renderCalendar() {
  const printButton = document.querySelector('[data-calendar-print]');
  document.body.classList.toggle('print-cabin-calendar', state.resourceType === 'cabin' && Boolean(printButton));
  if (printButton) printButton.hidden = state.resourceType !== 'cabin';
  if (document.querySelector('[data-calendar-dashboard-layout]')) {
    const url = new URL(window.location.href);
    if (url.searchParams.get('calendar') !== state.resourceType) {
      url.searchParams.set('calendar', state.resourceType);
      window.history.replaceState(window.history.state, '', url);
    }
  }
  document.querySelectorAll('[data-calendar-view]').forEach((element) => {
    element.hidden = element.dataset.calendarView !== state.resourceType;
  });
  document.querySelectorAll('[data-calendar-legend]').forEach((legend) => {
    legend.hidden = legend.dataset.calendarLegend !== state.resourceType;
  });
  fitCalendarViewport();
  const dayView = document.querySelector(`#${state.resourceType}-day`);
  const weekView = document.querySelector(`#${state.resourceType}-week`);
  if (dayView) dayView.hidden = state.view !== 'day';
  if (weekView) weekView.hidden = state.view !== 'week';
  document.querySelectorAll('[data-calendar-resource]').forEach((option) => {
    option.checked = option.dataset.calendarResource === state.resourceType;
  });
  document.querySelectorAll('[data-view]').forEach((button) => {
    button.checked = button.dataset.view === state.view;
  });
  const label = document.querySelector('#calendar-range');
  if (label) {
    const { start, end } = rangeForView();
    const endLabel = new Date(end);
    endLabel.setDate(endLabel.getDate() - 1);
    const fullLabel = state.view === 'day'
      ? start.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
      : `${start.toLocaleDateString('de-DE', { day: 'numeric', month: 'short' })} – ${endLabel.toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' })}`;
    label.parentElement.querySelector('.calendar-date-reserve').textContent = state.view === 'day'
      ? 'Mo 00.00.0000' : '00.00.–00.00.';
    // Die Woche läuft immer von Montag bis Sonntag; ohne Wochentage bleibt die Toolbar einzeilig.
    label.textContent = state.view === 'day'
      ? formatCalendarDate(start, true) : `${formatCalendarDate(start).slice(3)}–${formatCalendarDate(endLabel).slice(3)}`;
    const picker = document.querySelector('#calendar-date-picker');
    picker.title = fullLabel;
    picker.setAttribute('aria-label', `Datum auswählen: ${fullLabel}`);
  }
  renderPrintCabinTable();

  if (state.view === 'day') {
    renderResourceDay();
  } else {
    renderResourceWeek();
  }
}

function bookingDisplayTitle(event, cabinLabel = '') {
  const heading = [
    String(event.team_name || '').trim(),
    event.event_type === 'match' ? String(event.opponent || '').trim() : '',
  ].filter(Boolean).join(' / ');
  const note = String(event.title ?? event.display_title ?? '').trim();
  const title = [heading, note].filter(Boolean).join('\n');
  return [title, cabinLabel].filter(Boolean).join(' – ');
}

function renderPrintCabinTable() {
  const target = document.querySelector('[data-calendar-print-days]');
  if (!target) return;

  target.replaceChildren();
  const dateFormatter = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric',
  });
  const timeFormatter = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  });
  const events = [...state.events].map(event => {
    const start = new Date(event.start);
    const dateParts = Object.fromEntries(dateFormatter.formatToParts(start).map(({ type, value }) => [type, value]));
    return {
      event,
      start,
      end: new Date(event.end),
      dateKey: `${dateParts.year}-${dateParts.month}-${dateParts.day}`,
    };
  }).sort((a, b) => (
    a.dateKey.localeCompare(b.dateKey)
    || String(a.event.resource_name).localeCompare(String(b.event.resource_name), 'de')
    || a.start.getTime() - b.start.getTime()
  ));
  if (events.length === 0) {
    const emptyMessage = document.createElement('p');
    emptyMessage.className = 'calendar-print-empty';
    emptyMessage.textContent = 'Keine Kabinenbelegungen im gewählten Zeitraum.';
    target.append(emptyMessage);
    return;
  }

  let currentDateKey = '';
  let currentCabin = '';
  let currentBody = null;
  for (const { event, start, end, dateKey } of events) {
    const cabin = event.resource_name || 'Kabine nicht angegeben';
    if (dateKey !== currentDateKey) {
      const day = document.createElement('section');
      const heading = document.createElement('h2');
      const table = document.createElement('table');
      const columns = document.createElement('colgroup');
      currentBody = document.createElement('tbody');
      day.className = 'calendar-print-day';
      heading.className = 'calendar-print-date';
      heading.textContent = dateFormatter.format(start);
      table.className = 'table table-bordered table-sm calendar-print-table';
      table.style.tableLayout = 'fixed';
      for (const width of ['18%', '18%', '44%', '20%']) {
        const column = document.createElement('col');
        column.style.width = width;
        columns.append(column);
      }
      table.append(columns);
      table.append(currentBody);
      day.append(heading);
      day.append(table);
      target.append(day);
      currentDateKey = dateKey;
      currentCabin = '';
    }
    const isNewCabin = cabin !== currentCabin;
    const cabinChanged = currentCabin !== '' && isNewCabin;
    currentCabin = cabin;
    const startDate = dateFormatter.format(start);
    const endDate = dateFormatter.format(end);
    const period = startDate === endDate
      ? `${timeFormatter.format(start)}–${timeFormatter.format(end)}`
      : `${startDate} ${timeFormatter.format(start)} – ${endDate} ${timeFormatter.format(end)}`;
    const type = event.event_type_name
      || bookingTypeInfo(event.event_type)?.name
      || (event.event_type === 'bus' ? 'Fahrzeug' : event.event_type || 'Belegung');
    const title = bookingDisplayTitle(event, event.cabin_label);
    const row = document.createElement('tr');
    if (cabinChanged) row.className = 'calendar-print-cabin-separator';
    for (const value of [
      isNewCabin ? cabin : '',
      period,
      title,
      type,
    ]) {
      const cell = document.createElement('td');
      cell.textContent = value;
      row.append(cell);
    }
    currentBody.append(row);
  }
}

function eventCard(event, compact = false, visibleRange = null) {
  const wrapper = document.createElement('button');
  const typeInfo = bookingTypeInfo(event.event_type);
  wrapper.type = 'button';
  wrapper.className = `booking-card booking-${event.event_type || 'training'}${compact ? ' booking-card-compact' : ''}`;
  wrapper.style.setProperty(
    '--event-color',
    event.event_type_color || typeInfo?.color_hex || '#9e66d6',
  );
  wrapper.style.setProperty(
    '--event-text-color',
    event.event_type_text_color || typeInfo?.text_hex || '#000000',
  );
  wrapper.dataset.assignmentId = event.assignment_id;
  wrapper.dataset.occurrenceId = event.occurrence_id;
  wrapper.classList.toggle('booking-card-recurring', isRecurring(event));
  wrapper.classList.toggle('booking-pending', event.status === 'pending');
  wrapper.classList.toggle('booking-rejected', event.status === 'rejected');
  wrapper.classList.toggle('booking-change-proposal', Boolean(event.is_change_proposal));
  wrapper.classList.toggle('booking-card-highlight', calendarSelection !== null
    && String(event.occurrence_id) === calendarSelection.occurrenceId
    && Boolean(event.is_change_proposal) === calendarSelection.changeProposal);
  fillBookingCard(wrapper, event, visibleRange);
  wrapper.addEventListener('click', () => showEvent(event));
  return wrapper;
}

function isRecurring(event) {
  return Boolean(event?.recurrence_rule && event.recurrence_rule.frequency !== 'none');
}

function fillBookingCard(wrapper, event, visibleRange = null) {
  const kind = event.event_type || 'training';
  const typeLabel = event.event_type_name || bookingTypeInfo(kind)?.name || (kind === 'bus' ? 'Fahrzeug' : kind);
  const formatTime = (value) => new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(value));
  const cabin = state.resourceType === 'cabin'
    ? ''
    : (event.cabins || (event.resource_type === 'cabin' ? event.resource_name : ''));
  const cabinDetails = state.resourceType !== 'cabin' && Array.isArray(event.cabins_detail)
    ? event.cabins_detail
    : [];
  const cabinTexts = cabinDetails.some(cabin => String(cabin.label || '').trim())
    ? cabinDetails.map(cabin => [cabin.name, String(cabin.label || '').trim()].filter(Boolean).join(': ')).join('\n')
    : '';
  wrapper.innerHTML = `<span class="booking-category"></span><strong class="booking-title"></strong><span class="booking-time"></span><span class="booking-game-start"></span><span class="booking-cabin-text"></span><span class="booking-cabin"></span><span class="booking-notes"></span>`;
  const recurrenceMarker = document.createElement('span');
  recurrenceMarker.className = 'booking-recurring-marker';
  recurrenceMarker.textContent = '↻';
  recurrenceMarker.title = 'Regeltermin';
  recurrenceMarker.setAttribute('role', 'img');
  recurrenceMarker.setAttribute('aria-label', 'Regeltermin');
  recurrenceMarker.hidden = !isRecurring(event);
  wrapper.append(recurrenceMarker);
  const category = wrapper.querySelector('.booking-category');
  category.textContent = [
    kind === 'bus' && state.resourceType !== 'cabin' ? '' : typeLabel,
    event.is_change_proposal ? 'Änderung angefragt'
      : event.status === 'pending' ? 'Anfrage'
        : event.status === 'rejected' ? 'Abgelehnt · keine Belegung' : '',
  ].filter(Boolean).join(' · ');
  category.hidden = !category.textContent;
  wrapper.querySelector('strong').textContent = bookingDisplayTitle(
    event, state.resourceType === 'cabin' ? event.cabin_label : '',
  );
  wrapper.querySelector('.booking-time').textContent = visibleRange?.allDay
    ? 'Ganztägig'
    : `${formatTime(visibleRange?.start || event.start)}–${formatTime(visibleRange?.end || event.end)}`;
  const gameStart = wrapper.querySelector('.booking-game-start');
  gameStart.textContent = kind === 'match' && event.game_start_time
    ? `Anstoß ${String(event.game_start_time).slice(0, 5)} Uhr`
    : '';
  gameStart.hidden = !gameStart.textContent;
  const cabinLabel = wrapper.querySelector('.booking-cabin');
  cabinLabel.textContent = cabin;
  cabinLabel.hidden = !cabin;
  const cabinText = wrapper.querySelector('.booking-cabin-text');
  cabinText.textContent = cabinTexts;
  cabinText.hidden = !cabinTexts;
  const notesLabel = wrapper.querySelector('.booking-notes');
  notesLabel.textContent = event.private_notes || '';
  notesLabel.hidden = !notesLabel.textContent.trim();
  wrapper.title = [
    wrapper.querySelector('.booking-category').textContent,
    isRecurring(event) ? 'Regeltermin' : '',
    wrapper.querySelector('strong').textContent,
    wrapper.querySelector('.booking-time').textContent,
    gameStart.textContent,
    cabinTexts ? cabinTexts.replaceAll('\n', ' · ') : cabinLabel.textContent,
    notesLabel.hidden ? '' : `Interne Notiz: ${notesLabel.textContent}`,
  ].filter(Boolean).join(' · ');
  wrapper.setAttribute('aria-label', wrapper.title);
}

function calendarResources() {
  if (state.resourceType === 'cabin' || state.resourceType === 'pitch') {
    const start = state.view === 'day' ? state.date : weekStart(state.date);
    const days = Array.from({ length: state.view === 'day' ? 1 : 7 }, (_, index) => {
      const date = new Date(start);
      date.setDate(date.getDate() + index);
      return date;
    });
    return state.resourceType === 'cabin'
      ? calendarCabins(state.resources, state.events, days)
      : calendarPitches(state.resources, state.events, days);
  }
  return state.resources.filter((resource) => resource.type === state.resourceType);
}

function fitCabinText(card) {
  const text = card.querySelector('.booking-cabin-text');
  if (!text?.textContent) return;
  text.hidden = false;
  const bounds = text.getBoundingClientRect();
  text.hidden = bounds.height > 0 && bounds.bottom > card.getBoundingClientRect().bottom - 1;
}

function renderResourceDay(hourHeight = DAY_HOUR_HEIGHT) {
  const target = document.querySelector(`#${state.resourceType}-day`);
  if (!target) return;
  resourceHeadingObserver?.disconnect();
  target.replaceChildren();

  const resources = calendarResources();
  const grid = document.createElement('div');
  grid.className = 'resource-day-grid';
  grid.style.setProperty('--resource-count', Math.max(resources.length, 1));
  grid.style.setProperty('--calendar-hour-height', `${hourHeight}px`);
  grid.style.width = '100%';
  const axis = document.createElement('div');
  axis.className = 'resource-time-axis';
  const axisHeading = document.createElement('div');
  axisHeading.className = 'resource-time-axis-heading';
  axis.append(axisHeading);
  const { firstHour, lastHour } = dayHourRange(
    state.events, state.date, calendarSettings.start_hour, calendarSettings.end_hour,
  );
  const hourCount = lastHour - firstHour;
  const layouts = resources.map(resource => {
    const events = state.events
      .filter(event => Number(event.resource_id) === Number(resource.id))
      .flatMap(event => {
        const visibleRange = eventDaySegment(event, state.date);
        return visibleRange
          ? [{ ...event, ...visibleRange, originalEvent: event, visibleRange }]
          : [];
      });
    return layoutDayEvents(events, firstHour, lastHour, hourHeight);
  });
  for (let hour = firstHour; hour < lastHour; hour += 1) {
    const label = document.createElement('div');
    label.className = 'resource-hour';
    label.textContent = `${String(hour).padStart(2, '0')}:00`;
    axis.append(label);
  }
  grid.append(axis);

  resources.forEach((resource, index) => {
    const column = document.createElement('section');
    column.className = 'resource-column';
    const heading = document.createElement('h3');
    heading.className = 'resource-column-heading';
    const pitchName = resource.name.match(/^(Platz\s+\d+)(?:\s+(.+))?$/u);
    if (pitchName) {
      for (const text of pitchName.slice(1).filter(Boolean)) {
        const line = document.createElement('span');
        line.className = 'resource-heading-line';
        line.textContent = text;
        heading.append(line);
      }
    } else {
      heading.textContent = resource.name;
    }
    heading.title = resource.name;
    column.append(heading);
    const lane = document.createElement('div');
    lane.className = 'resource-lane';
    lane.style.height = `${hourCount * hourHeight}px`;
    for (let hour = firstHour; hour < lastHour; hour += 1) {
      const line = document.createElement('div');
      line.className = 'resource-hour-line';
      lane.append(line);
    }

    layouts[index]
      .forEach(({ event, top, height, column, columns }) => {
        const card = eventCard(event.originalEvent || event, false, event.visibleRange);
        card.classList.add('resource-event');
        card.style.top = `${top}px`;
        card.style.height = `${height}px`;
        card.style.left = `calc(${column * 100 / columns}% + 3px)`;
        card.style.width = `calc(${100 / columns}% - 6px)`;
        if (card.classList.contains('booking-card-highlight')) lane.classList.add('resource-lane-selected');
        lane.append(card);
      });

    column.append(lane);
    grid.append(column);
  });

  target.append(grid);
  const updateHeadingHeight = () => {
    target.classList.toggle('has-horizontal-overflow', target.scrollWidth > target.clientWidth);
    grid.style.removeProperty('--resource-heading-height');
    const headingHeight = Math.max(
      24,
      ...[...grid.querySelectorAll('.resource-column-heading')].map(heading => heading.offsetHeight),
    );
    grid.style.setProperty('--resource-heading-height', `${headingHeight}px`);
    grid.querySelectorAll('.resource-event').forEach(fitCabinText);
  };
  updateHeadingHeight();
  const headingHeight = Number.parseFloat(grid.style.getPropertyValue('--resource-heading-height'));
  const fittedHourHeight = Math.max(
    DAY_HOUR_HEIGHT,
    (target.clientHeight - headingHeight - 4) / hourCount,
  );
  if (Math.abs(fittedHourHeight - hourHeight) > 0.5) {
    renderResourceDay(fittedHourHeight);
    return;
  }

  resourceHeadingObserver = new ResizeObserver(updateHeadingHeight);
  resourceHeadingObserver.observe(grid);
}

function renderResourceWeek() {
  const target = document.querySelector(`#${state.resourceType}-week`);
  if (!target) return;
  target.replaceChildren();
  const start = weekStart(state.date);
  const days = Array.from({ length: 7 }, (_, index) => {
    const date = new Date(start);
    date.setDate(date.getDate() + index);
    return date;
  });
  const resources = calendarResources();
  const table = document.createElement('table');
  table.className = 'table table-bordered table-sm resource-week-table';
  const columns = document.createElement('colgroup');
  const resourceColumn = document.createElement('col');
  resourceColumn.className = 'resource-week-resource-column';
  columns.append(resourceColumn);
  days.forEach(() => columns.append(document.createElement('col')));
  table.append(columns);
  const head = document.createElement('thead');
  const headingRow = document.createElement('tr');
  const empty = document.createElement('th');
  empty.textContent = { bus: 'Fahrzeug', cabin: 'Kabine', pitch: 'Platz' }[state.resourceType] || 'Ressource';
  headingRow.append(empty);
  days.forEach((date) => {
    const th = document.createElement('th');
    th.textContent = date.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' });
    headingRow.append(th);
  });
  head.append(headingRow);
  table.append(head);
  const body = document.createElement('tbody');
  resources.forEach((resource) => {
    const row = document.createElement('tr');
    const name = document.createElement('th');
    name.textContent = resource.name;
    row.append(name);
    days.forEach((date) => {
      const cell = document.createElement('td');
      state.events
        .filter((event) => Number(event.resource_id) === Number(resource.id))
        .forEach((event) => {
          const visibleRange = eventDaySegment(event, date);
          if (visibleRange) cell.append(eventCard(event, true, visibleRange));
        });
      row.append(cell);
    });
    body.append(row);
  });
  table.append(body);
  target.append(table);
  target.classList.toggle('has-horizontal-overflow', target.scrollWidth > target.clientWidth);
  const rowHeight = resources.length > 0
    ? Math.max(90, (target.clientHeight - head.offsetHeight - 4) / resources.length)
    : 90;
  table.style.setProperty('--resource-week-row-height', `${rowHeight}px`);
}

function fitCalendarViewport() {
  const frame = document.querySelector('.calendar-frame');
  if (!frame) return;
  const legend = frame.querySelector('.calendar-legend');
  const shell = frame.closest('.page-shell');
  const style = window.getComputedStyle(frame);
  const bottomPadding = shell ? Number.parseFloat(window.getComputedStyle(shell).paddingBottom) : 0;
  const borders = Number.parseFloat(style.borderTopWidth) + Number.parseFloat(style.borderBottomWidth);
  const minimumHeight = 8 * Number.parseFloat(window.getComputedStyle(document.documentElement).fontSize);
  const height = Math.max(
    minimumHeight,
    window.innerHeight - (frame.getBoundingClientRect().top + window.scrollY)
      - (legend?.getBoundingClientRect().height ?? 0) - borders - bottomPadding,
  );
  frame.style.setProperty('--calendar-scroll-height', `${height}px`);
}

function initCalendarViewportResize() {
  const frame = document.querySelector('.calendar-frame');
  if (!frame) return;
  const scheduleResize = () => {
    if (calendarResizeFrame !== null) window.cancelAnimationFrame(calendarResizeFrame);
    calendarResizeFrame = window.requestAnimationFrame(() => {
      calendarResizeFrame = null;
      fitCalendarViewport();
      const target = document.querySelector(`#${state.resourceType}-${state.view}`);
      const scrollTop = target?.scrollTop ?? 0;
      if (state.view === 'day') renderResourceDay();
      else renderResourceWeek();
      const updatedTarget = document.querySelector(`#${state.resourceType}-${state.view}`);
      if (updatedTarget) updatedTarget.scrollTop = scrollTop;
    });
  };
  window.addEventListener('resize', scheduleResize);
  const observer = new ResizeObserver(scheduleResize);
  observer.observe(frame);
  document.querySelectorAll(
    '.navbar-club, .calendar-heading-toolbar, .calendar-legend, #app-message, .page-shell > .alert',
  ).forEach((element) => {
    observer.observe(element);
  });
}

function showEvent(event) {
  if (!detailsDialog) return;
  detailsDialog.querySelector('[data-event-error]').hidden = true;
  selectedEvent = event;
  const set = (selector, value) => {
    const element = detailsDialog.querySelector(selector);
    if (element) element.textContent = value || '—';
  };
  const isBus = event.event_type === 'bus';
  const setFieldsVisible = (selector, visible) => {
    detailsDialog.querySelectorAll(selector).forEach((element) => {
      element.hidden = !visible;
    });
  };
  const hasValue = value => Boolean(String(value || '').trim());
  set('[data-event-title]', bookingDisplayTitle(event, state.resourceType === 'cabin' ? event.cabin_label : ''));
  set('[data-event-resources]', event.resource_names || event.resource_name);
  const resourceLabel = detailsDialog.querySelector('[data-event-resource-label]');
  if (resourceLabel) {
    resourceLabel.textContent = state.resourceType === 'cabin' ? 'Kabine' : (isBus ? 'Fahrzeug' : 'Plätze');
  }
  const dateFormatter = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin',
    dateStyle: 'medium',
  });
  const timeFormatter = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  });
  const start = new Date(event.start);
  const end = new Date(event.end);
  const startDate = dateFormatter.format(start);
  const endDate = dateFormatter.format(end);
  set('[data-event-date]', startDate === endDate ? startDate : `${startDate} – ${endDate}`);
  set('[data-event-time]', `${timeFormatter.format(start)}–${timeFormatter.format(end)} Uhr`);
  setFieldsVisible('[data-game-start-time-field], [data-game-start-time-display]', event.event_type === 'match');
  set('[data-game-start-time-display]', event.game_start_time
    ? `${String(event.game_start_time).slice(0, 5)} Uhr` : '');
  const cabins = event.cabins_detail;
  set('[data-event-cabins]', Array.isArray(cabins)
    ? cabins.map(cabin => [cabin.name, cabin.label].filter(value => String(value || '').trim()).join(': ')).join('\n') || 'Keine Kabine'
    : event.cabins || 'Keine Kabine');
  set(
    '[data-event-type]',
    event.event_type_name || bookingTypeInfo(event.event_type)?.name || (isBus ? 'Fahrzeug' : event.event_type),
  );
  const eventType = detailsDialog.querySelector('[data-event-type]');
  if (eventType) eventType.hidden = isBus && state.resourceType !== 'cabin';
  const pending = event.status === 'pending';
  const rejected = event.status === 'rejected';
  const changeProposal = Boolean(event.is_change_proposal);
  set('[data-event-status]', changeProposal ? 'Änderung angefragt'
    : pending ? 'Anfrage (offen)' : rejected ? 'Abgelehnt – keine Belegung' : 'Bestätigt');
  const editButton = detailsDialog.querySelector('[data-edit-event]');
  if (editButton) editButton.hidden = changeProposal || pending || rejected || event.occurrence_status === 'pending';
  const ownTextButton = detailsDialog.querySelector('[data-edit-own-text]');
  const ownTextForm = detailsDialog.querySelector('[data-own-text-form]');
  const ownTextSave = detailsDialog.querySelector('[data-own-text-save]');
  const changeButton = detailsDialog.querySelector('[data-request-confirmed-change]');
  const ownCancelForm = detailsDialog.querySelector('[data-own-cancel-form]');
  if (ownTextSave) ownTextSave.hidden = true;
  if (changeButton) changeButton.hidden = changeProposal || !event.can_edit_own_text;
  if (ownCancelForm) {
    ownCancelForm.hidden = changeProposal || !event.can_edit_own_text;
    if (event.can_edit_own_text) ownCancelForm.elements.occurrence_id.value = event.occurrence_id;
  }
  if (ownTextButton && ownTextForm) {
    ownTextButton.hidden = changeProposal || !event.can_edit_own_text;
    ownTextForm.hidden = true;
    if (event.can_edit_own_text && !changeProposal) {
      ownTextForm.reset();
      ownTextForm.elements.occurrence_id.value = event.occurrence_id;
      ownTextForm.elements.original_title.value = event.title || '';
      ownTextForm.elements.original_team_name.value = event.team_name || '';
      ownTextForm.elements.original_private_notes.value = event.private_notes || '';
      ownTextForm.elements.original_opponent.value = event.opponent || '';
      ownTextForm.elements.event_type.value = event.event_type;
      ownTextForm.elements.combined_title.value = event.title || '';
      ownTextForm.elements.private_notes.value = event.private_notes || '';
      ownTextForm.querySelector('label[for="own-text-title"]').textContent = isBus ? 'Fahrtzweck' : 'Hinweis';
      ownTextForm.elements.combined_title.required = isBus || !event.team_name;
      validateRequiredNonWhitespace(ownTextForm.elements.combined_title);
      ownTextForm.querySelector('[data-own-text-scope]').hidden = !isRecurring(event);
      const cabinRows = createCabinLabelRows(Array.isArray(event.cabins_detail) ? event.cabins_detail : [], 'own-text-cabin');
      const cabinFieldset = ownTextForm.querySelector('[data-own-text-cabins]');
      if (cabinFieldset) {
        cabinFieldset.querySelector('[data-own-text-cabin-rows]').replaceChildren(...cabinRows);
        cabinFieldset.hidden = cabinRows.length === 0;
      }
    }
  }
  const approveForm = detailsDialog.querySelector('[data-event-approve]');
  const rejectForm = detailsDialog.querySelector('[data-event-reject]');
  [approveForm, rejectForm].forEach((form) => {
    if (!form) return;
    form.hidden = !pending || changeProposal;
    form.elements.assignment_id.value = event.assignment_id;
  });
  set('[data-event-notes]', event.private_notes);
  detailsDialog.querySelectorAll('[data-event-bus-field]').forEach((element) => {
    element.hidden = !isBus;
  });
  detailsDialog.querySelectorAll('[data-event-pitch-field]').forEach((element) => {
    element.hidden = isBus;
  });
  setFieldsVisible('[data-event-notes-field]', hasValue(event.private_notes));
  const rule = event.recurrence_rule;
  let recurrence = 'Keine';
  if (rule && rule.frequency !== 'none') {
    const frequencies = { daily: 'Täglich', weekly: 'Wöchentlich', monthly: 'Monatlich', yearly: 'Jährlich' };
    const units = { daily: 'Tage', weekly: 'Wochen', monthly: 'Monate', yearly: 'Jahre' };
    const weekdays = { MO: 'Mo', TU: 'Di', WE: 'Mi', TH: 'Do', FR: 'Fr', SA: 'Sa', SU: 'So' };
    recurrence = Number(rule.interval || 1) === 1
      ? frequencies[rule.frequency] : `Alle ${rule.interval} ${units[rule.frequency]}`;
    if (rule.frequency === 'weekly' && rule.weekdays?.length) {
      recurrence += ` · ${rule.weekdays.map((day) => weekdays[day]).join(', ')}`;
    }
    if (rule.limit_type === 'count') {
      recurrence += ` · ${rule.count} Termine`;
    } else if (rule.limit_type === 'until') {
      const [year, month, day] = rule.until.split('-');
      recurrence += ` · bis ${day}.${month}.${year}`;
    }
  }
  set('[data-event-recurrence]', recurrence);
  const cancel = detailsDialog.querySelector('[data-cancel-form] input[name="assignment_id"]');
  if (cancel) cancel.value = event.assignment_id;
  const cancelScope = detailsDialog.querySelector('[data-cancel-form] input[name="scope"]');
  if (cancelScope) cancelScope.value = 'one';
  const cancelForm = detailsDialog.querySelector('[data-cancel-form]');
  if (cancelForm) {
    cancelForm.hidden = changeProposal || pending || rejected || Boolean(event.is_attached_cabin);
    cancelForm.dataset.mailNotification = String(Boolean(event.cancel_sends_mail));
  }
  const cancelCabinForm = detailsDialog.querySelector('[data-cancel-cabin-form]');
  if (cancelCabinForm) {
    cancelCabinForm.dataset.mailNotification = String(Boolean(event.cancel_sends_mail));
    cancelCabinForm.hidden = changeProposal || pending || rejected || event.occurrence_status === 'pending' || !event.is_attached_cabin;
    cancelCabinForm.elements.occurrence_id.value = event.occurrence_id;
    cancelCabinForm.elements.cabin_id.value = event.cabin_id || '';
    cancelCabinForm.elements.scope.value = 'one';
  }
  detailsDialog.showModal();
}

function requestRecurrenceScope(action, form = null) {
  pendingScopeAction = { action, form };
  const verb = action === 'edit' ? 'Änderung' : 'Löschung';
  scopeDialog.querySelector('[data-scope-message]').textContent =
    `Dieser Termin gehört zu einer Regelterminserie. Soll die ${verb} nur diesen Termin oder diesen und alle zukünftigen Termine betreffen?`;
  detailsDialog.close();
  scopeDialog.showModal();
}

function prepareBookingTeam(form, teamName = '') {
  const select = form.elements.team_id;
  select.querySelectorAll('[data-existing-team]').forEach(option => option.remove());
  const team = [...select.options].find(option => option.value && option.textContent === teamName);
  if (team) {
    select.value = team.value;
  } else if (teamName) {
    const option = document.createElement('option');
    option.value = 'existing';
    option.textContent = teamName;
    option.dataset.existingTeam = 'true';
    select.append(option);
    select.value = option.value;
  } else {
    select.value = '';
  }
}

function syncBookingText(form) {
  form.elements.title.value = form.elements.combined_title.value.trim();
  const select = form.elements.team_id;
  if (select && form.elements.team_name) {
    form.elements.team_name.value = select.value ? select.selectedOptions[0].textContent : '';
  }
}

function validateRequiredNonWhitespace(field) {
  const hasNonWhitespace = /[^\s\p{Z}]/u.test(field.value);
  const message = field.form?.elements.event_type?.value === 'bus'
    ? 'Bitte gib einen Fahrtzweck an.' : 'Bitte gib eine Mannschaft oder einen Hinweis an.';
  field.setCustomValidity(!field.required || hasNonWhitespace ? '' : message);
}

function updateBookingTitleRequirement(form) {
  form.elements.combined_title.required = form.elements.event_type.value === 'bus' || !form.elements.team_id.value;
  validateRequiredNonWhitespace(form.elements.combined_title);
}

function setCombinedTitle(form, value) {
  const field = form.elements.combined_title;
  field.value = value;
  field.dataset.initialValue = value;
  validateRequiredNonWhitespace(field);
}

function initRequiredNonWhitespace(form) {
  const field = form.querySelector('[data-required-non-whitespace]');
  if (!field) return;
  const validate = () => validateRequiredNonWhitespace(field);
  field.addEventListener('input', validate);
  field.addEventListener('change', validate);
  validate();
}

function createCabinLabelRows(cabins, idPrefix) {
  return cabins.filter((cabin) => Number(cabin.id) > 0).map((cabin) => {
    const row = document.createElement('div');
    row.className = 'own-cabin-label-row';
    const inputId = `${idPrefix}-${cabin.id}`;
    const label = document.createElement('label');
    label.className = 'own-cabin-label-name';
    label.htmlFor = inputId;
    label.textContent = cabin.name;
    const original = document.createElement('input');
    original.type = 'hidden';
    original.name = `original_cabin_labels[${cabin.id}]`;
    original.value = cabin.label || '';
    const input = document.createElement('input');
    input.className = 'form-control';
    input.id = inputId;
    input.name = `cabin_labels[${cabin.id}]`;
    input.placeholder = 'Belegung, z. B. Verein, Heim oder Gast';
    input.setAttribute('autocomplete', 'off');
    input.maxLength = 500;
    input.value = cabin.label || '';
    row.append(label, original, createSuggestionPicker(input, ['Heim', 'Gast', 'Schiedsrichter'], {
      id: `${inputId}-menu`, label: 'Belegungsvorschlag auswählen',
    }));
    return row;
  });
}

function renderResourceChoices() {
  const target = document.querySelector('#resource-choices');
  if (!target) return;
  target.replaceChildren();
  const createRemoveButton = (row, label) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-outline-danger resource-row-remove';
    button.setAttribute('aria-label', label);
    button.title = label;
    button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 3v7m4-7v7"/></svg>';
    button.addEventListener('click', () => row.remove());
    return button;
  };
  const type = bookingForm?.elements.event_type?.value || 'training';

  const isBus = type === 'bus';
  const mode = isBus ? 'bus' : (bookingForm?.elements.resource_mode?.value || 'pitch');
  const resourceType = isBus ? 'bus' : mode;
  const available = [...state.resources];
  for (const resource of [...(editingBooking?.resources || []), ...(editingRequest?.resources || [])]) {
    if (!available.some((item) => Number(item.id) === Number(resource.id))) {
      available.push({ ...resource, name: `${resource.name} (inaktiv)` });
    }
  }
  const resources = available.filter((resource) => resource.type === resourceType);
  const selectedIds = new Set(editingBooking?.resource_ids || editingRequest?.resource_ids || []);
  const allowCabins = bookingForm?.dataset.allowCabins === 'true' && (!editingRequest || editingRequest.can_approve);
  const group = document.createElement('fieldset');
  group.className = 'resource-choice-group';
  if (mode === 'pitch') group.classList.add('pitch-choice-group');
  if (isBus) group.classList.add('bus-choice-group');
  const legend = document.createElement('legend');
  legend.className = 'form-label';
  legend.textContent = mode === 'pitch'
    ? 'Plätze (mindestens einer)'
    : 'Fahrzeug';
  group.append(legend);

  if (resources.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'small text-secondary mb-0';
    empty.textContent = 'Es sind keine aktiven Ressourcen vorhanden.';
    group.append(empty);
  }

  if (mode === 'pitch') {
    const suggested = state.resources.filter(resource => resource.type === 'pitch');
    const existing = (editingBooking || editingRequest)?.resources?.filter(resource => resource.type === 'pitch') || [];
    const known = [...suggested, ...existing.filter(resource => !suggested.some(item => Number(item.id) === Number(resource.id)))];
    const trainer = bookingForm.dataset.userRole === 'trainer';
    const marker = document.createElement('input');
    marker.type = 'hidden';
    marker.name = 'pitch_rows_present';
    marker.value = '1';
    const rows = document.createElement('div');
    rows.className = 'pitch-rows';
    let nextRow = 0;
    const addRow = (resource = null) => {
      const index = nextRow++;
      const row = document.createElement('div');
      row.className = 'pitch-row';
      const id = document.createElement('input');
      id.type = 'hidden';
      id.name = `pitch_rows[${index}][id]`;
      const name = document.createElement('input');
      name.className = 'form-control';
      name.name = `pitch_rows[${index}][name]`;
      name.placeholder = trainer ? 'Platz auswählen' : 'Platz auswählen oder eingeben';
      name.setAttribute('aria-label', name.placeholder);
      name.setAttribute('autocomplete', 'off');
      name.maxLength = 120;
      name.required = true;
      name.readOnly = trainer;
      name.value = resource?.name || '';
      const syncPitchId = () => {
        const pitch = known.find(item => item.name === name.value.trim());
        id.value = pitch ? String(pitch.id) : (trainer ? '' : 'custom');
      };
      name.addEventListener('input', syncPitchId);
      name.addEventListener('change', syncPitchId);
      syncPitchId();
      const remove = createRemoveButton(row, 'Platz entfernen');
      row.append(id, createSuggestionPicker(name, suggested.map(pitch => pitch.name), {
        id: `booking-pitch-name-${index}-menu`, label: 'Vorhandene Plätze auswählen',
      }), remove);
      rows.append(row);
    };
    const selected = existing.filter(resource => selectedIds.has(Number(resource.id)));
    if (selected.length) selected.forEach(addRow);
    else addRow(!editingBooking && !editingRequest && suggested.length === 1 ? suggested[0] : null);
    const add = document.createElement('button');
    add.type = 'button';
    add.className = 'btn btn-outline-secondary';
    add.textContent = 'Platz hinzufügen';
    add.addEventListener('click', () => addRow());
    group.append(marker, rows, add);
  } else if (isBus) {
    const suggested = state.resources.filter(resource => resource.type === 'bus');
    const existing = (editingBooking || editingRequest)?.resources?.filter(resource => resource.type === 'bus') || [];
    const known = [...suggested, ...existing.filter(resource => !suggested.some(item => Number(item.id) === Number(resource.id)))];
    const selected = existing.find(resource => selectedIds.has(Number(resource.id)))
      || (!editingBooking && !editingRequest && suggested.length === 1 ? suggested[0] : null);
    const row = document.createElement('div');
    row.className = 'pitch-row vehicle-row';
    const id = document.createElement('input');
    id.type = 'hidden';
    id.name = 'resource_ids[]';
    id.dataset.vehicleId = '';
    const name = document.createElement('input');
    name.className = 'form-control';
    name.placeholder = 'Fahrzeug auswählen';
    name.setAttribute('aria-label', name.placeholder);
    name.readOnly = true;
    name.value = selected?.name || '';
    const syncVehicleId = () => {
      const vehicle = known.find(item => item.name === name.value.trim());
      id.value = vehicle ? String(vehicle.id) : '';
    };
    name.addEventListener('input', syncVehicleId);
    name.addEventListener('change', syncVehicleId);
    syncVehicleId();
    row.append(id, createSuggestionPicker(name, suggested.map(vehicle => vehicle.name), {
      id: 'booking-vehicle-name-menu', label: 'Vorhandene Fahrzeuge auswählen',
    }));
    group.append(row);
  }
  if (mode === 'pitch' && allowCabins) {
    const cabins = sortCabins(state.resources.filter((resource) => resource.type === 'cabin'));
    const cabinGroup = document.createElement('fieldset');
    cabinGroup.className = 'resource-choice-group cabin-choice-group';
    const cabinLegend = document.createElement('legend');
    cabinLegend.className = 'form-label';
    cabinLegend.textContent = 'Kabinen (optional)';
    cabinGroup.append(cabinLegend);
    const marker = document.createElement('input');
    marker.type = 'hidden';
    marker.name = 'cabin_rows_present';
    marker.value = '1';
    const rows = document.createElement('div');
    rows.className = 'cabin-rows';
    let nextRow = 0;
    const addRow = (existing = null) => {
      const index = nextRow++;
      const row = document.createElement('div');
      row.className = 'cabin-row';
      const id = document.createElement('input');
      id.type = 'hidden';
      id.name = `cabin_rows[${index}][id]`;
      const name = document.createElement('input');
      name.className = 'form-control';
      name.name = `cabin_rows[${index}][name]`;
      name.placeholder = 'Kabine auswählen oder eingeben';
      name.setAttribute('aria-label', 'Kabine auswählen oder eingeben');
      name.setAttribute('autocomplete', 'off');
      name.maxLength = 120;
      name.required = true;
      name.value = existing?.name || '';
      const syncCabinId = () => {
        const cabin = cabins.find((item) => item.name === name.value.trim());
        id.value = cabin ? String(cabin.id) : 'custom';
      };
      name.addEventListener('input', syncCabinId);
      name.addEventListener('change', syncCabinId);
      syncCabinId();
      const label = document.createElement('input');
      label.className = 'form-control';
      label.name = `cabin_rows[${index}][label]`;
      label.placeholder = 'Belegung, z. B. Verein, Heim oder Gast';
      label.setAttribute('aria-label', 'Text zur Kabinenbelegung');
      label.setAttribute('autocomplete', 'off');
      label.maxLength = 500;
      label.value = existing?.label || '';
      const remove = createRemoveButton(row, 'Kabine entfernen');
      row.append(
        id,
        createSuggestionPicker(name, cabins.map((cabin) => cabin.name), {
          id: `booking-cabin-name-${index}-menu`, label: 'Vorhandene Kabinen auswählen',
        }),
        createSuggestionPicker(label, ['Heim', 'Gast', 'Schiedsrichter'], {
          id: `booking-cabin-label-${index}-menu`, label: 'Belegungsvorschlag auswählen',
        }),
        remove,
      );
      rows.append(row);
    };
    const add = document.createElement('button');
    add.type = 'button';
    add.className = 'btn btn-outline-secondary';
    add.textContent = 'Kabine hinzufügen';
    add.addEventListener('click', () => addRow());
    (editingBooking?.cabins_detail || []).forEach(addRow);
    cabinGroup.append(marker, rows, add);
    target.append(group, cabinGroup);
  } else if (mode === 'pitch' && editingBooking?.is_trainer_change
    && Array.isArray(editingBooking.cabins_detail) && editingBooking.cabins_detail.length) {
    const cabinGroup = document.createElement('fieldset');
    cabinGroup.className = 'resource-choice-group cabin-choice-group own-cabin-labels';
    const cabinLegend = document.createElement('legend');
    cabinLegend.className = 'form-label';
    cabinLegend.textContent = 'Kabinen';
    cabinGroup.append(cabinLegend, ...createCabinLabelRows(editingBooking.cabins_detail, 'booking-cabin-label'));
    target.append(group, cabinGroup);
  } else {
    target.append(group);
  }
}

function updateBookingFields() {
  const eventType = bookingForm?.elements.event_type?.value || 'training';
  const resourceMode = bookingForm?.elements.resource_mode?.value || 'pitch';
  const requestEdit = Boolean(editingRequest);
  const editing = Boolean(editingBooking) || requestEdit;
  const teamChoice = bookingForm?.querySelector('[data-booking-team]');
  if (teamChoice) {
    teamChoice.hidden = false;
    bookingForm.elements.team_id.disabled = false;
    bookingForm.elements.team_id.required = bookingForm.dataset.userRole === 'trainer'
      && Number(bookingForm.dataset.teamCount) > 0 && ['training', 'match', 'turnier', 'bus'].includes(eventType)
      && (!editing || Boolean((editingRequest || editingBooking)?.team_name));
    updateBookingTitleRequirement(bookingForm);
    bookingForm.querySelector('#booking-title-label').textContent = eventType === 'bus' ? 'Fahrtzweck' : 'Hinweis';
  }
  const opponentChoice = bookingForm?.querySelector('[data-booking-opponent]');
  if (opponentChoice) {
    const show = resourceMode === 'pitch' && eventType === 'match';
    const opponent = bookingForm.elements.opponent;
    opponentChoice.hidden = !show;
    opponent.disabled = !show || Boolean(editingBooking?.is_trainer_change && editingBooking.original_event_type !== 'match');
    opponent.required = false;
  }
  const eventTypeChoice = document.querySelector('#booking-event-type-choice');
  if (eventTypeChoice) eventTypeChoice.hidden = resourceMode !== 'pitch';
  document.querySelectorAll('[data-event-type-field]').forEach((element) => {
    element.hidden = !element.dataset.eventTypeField.split(',').includes(eventType);
  });
  const gameStartTime = bookingForm?.elements.game_start_time;
  if (gameStartTime) {
    const isMatch = eventType === 'match';
    gameStartTime.disabled = !isMatch;
    gameStartTime.required = isMatch;
    if (isMatch && !gameStartTime.value) {
      gameStartTime.value = defaultGameStartTime(
        bookingForm.querySelector('[data-booking-time="start"]').value,
        bookingSettings.game_offset ?? 30,
      );
    }
    syncGameStartTimeValidity();
  }
  const recurrence = document.querySelector('#recurrence-fields');
  if (recurrence) recurrence.hidden = eventType === 'bus';
  bookingForm?.querySelectorAll('[data-edit-only]').forEach((element) => {
    element.hidden = !editing;
  });
  if (bookingForm) {
    const isTrainer = bookingForm.dataset.userRole === 'trainer';
    const labels = {
      pitch: 'Platzbelegung',
      bus: isTrainer ? 'Fahrzeug' : 'Fahrzeugbuchung',
    };
    const action = editingBooking?.is_trainer_change ? 'Änderung anfragen'
      : editing ? 'ändern' : (isTrainer ? 'anfragen' : 'anlegen');
    bookingForm.dataset.mode = requestEdit ? 'request-edit' : editingBooking ? 'edit' : 'create';
    bookingForm.querySelector('#booking-dialog-title').textContent =
      `${labels[resourceMode]} ${action}`;
    const submit = bookingForm.querySelector('[data-booking-submit]');
    const pendingNotice = bookingForm.querySelector('[data-pending-change-notice]');
    if (pendingNotice) {
      pendingNotice.hidden = !editingBooking?.pending_change;
      if (editingBooking?.pending_change) {
        pendingNotice.textContent = editingBooking.pending_change.scope === bookingForm.elements.scope.value
          && editingBooking.pending_change.kind === 'change'
          ? 'Eine offene Änderungsanfrage ist vorgemerkt. Änderungen aktualisieren diese Anfrage.'
          : 'Für diesen Termin besteht bereits eine offene Anfrage. Eine neue Anfrage ersetzt sie.';
      }
    }
    const saved = bookingForm.dataset.saved === 'true';
    const approve = bookingForm.querySelector('[data-request-approve]');
    if (approve) approve.hidden = !editingRequest?.can_approve;
    submit.textContent = saved ? 'Gespeichert' : 'Speichern';
    submit.disabled = saved;
    bookingForm.querySelector('[data-booking-close]').textContent = saved ? 'Schließen' : 'Abbrechen';
    bookingForm.elements.combined_title.maxLength = 180;
  }
  updateRecurrenceFields();
}

function syncGameStartTimeValidity() {
  const gameStartTime = bookingForm?.elements.game_start_time;
  if (!gameStartTime) return;
  const isMatch = bookingForm.elements.event_type.value === 'match';
  const startDate = bookingForm.querySelector('[data-booking-date]')?.value || '';
  const multiDay = bookingForm.querySelector('[data-booking-multi-day]')?.checked;
  const endDate = multiDay
    ? bookingForm.querySelector('[data-booking-end-date]')?.value || ''
    : startDate;
  const startTime = bookingForm.querySelector('[data-booking-time="start"]')?.value || '';
  const endTime = bookingForm.querySelector('[data-booking-time="end"]')?.value || '';
  const timePattern = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
  if (!isMatch || !startDate || !endDate || !timePattern.test(startTime)
    || !timePattern.test(endTime) || !timePattern.test(gameStartTime.value)) {
    gameStartTime.setCustomValidity('');
    return;
  }
  const start = `${startDate}T${startTime}`;
  const gameStart = `${startDate}T${gameStartTime.value}`;
  const end = `${endDate}T${endTime}`;
  gameStartTime.setCustomValidity(
    gameStart >= start && gameStart < end
      ? ''
      : 'Der Anstoß muss innerhalb des gebuchten Zeitraums liegen.',
  );
}

function updateRecurrenceFields() {
  const frequency = bookingForm?.elements.frequency?.value || 'none';
  const limitType = bookingForm?.elements.limit_type?.value || 'until';
  const units = { daily: 'Tage', weekly: 'Wochen', monthly: 'Monate', yearly: 'Jahre' };
  const interval = document.querySelector('[data-recurrence-interval]');
  interval?.toggleAttribute('hidden', frequency === 'none');
  if (interval && units[frequency]) {
    interval.querySelector('label').textContent = `Alle … ${units[frequency]}`;
  }
  document.querySelector('[data-recurrence-options]')?.toggleAttribute('hidden', frequency === 'none');
  document.querySelector('#weekday-choices')?.toggleAttribute('hidden', frequency !== 'weekly');
  const date = bookingForm?.querySelector('[data-booking-date]')?.value || '';
  const parsed = new Date(`${date}T12:00:00Z`);
  const validDate = /^\d{4}-\d{2}-\d{2}$/.test(date) && !Number.isNaN(parsed.getTime())
    && parsed.toISOString().slice(0, 10) === date;
  const until = bookingForm?.elements.until;
  if (until && until.dataset.modified !== 'true' && validDate) {
    until.value = `${date.slice(0, 4)}-${date.slice(5) < '08-01' ? '07-31' : '12-31'}`;
  }
  const weekday = document.querySelector('#recurrence-weekday');
  if (weekday) {
    weekday.value = validDate
      ? new Intl.DateTimeFormat('de-DE', { weekday: 'long', timeZone: 'UTC' }).format(parsed)
      : '';
  }
  const legacy = document.querySelector('[data-legacy-weekdays]');
  if (legacy) {
    const days = (editingRequest || editingBooking)?.recurrence_rule?.weekdays || [];
    const labels = { MO: 'Mo', TU: 'Di', WE: 'Mi', TH: 'Do', FR: 'Fr', SA: 'Sa', SU: 'So' };
    legacy.hidden = days.length < 2;
    legacy.textContent = days.length < 2 ? '' : `Bestehende Serie: ${days.map((day) => labels[day]).join(', ')}. Bei unveränderter Wiederholungsregel bleiben diese Wochentage erhalten.`;
  }
  document.querySelectorAll('[data-recurrence-limit]').forEach((element) => {
    element.hidden = element.dataset.recurrenceLimit !== limitType;
  });
  recurrencePreview?.update();
}

function bookingError(message = '', kind = 'danger') {
  if (kind === 'success') return;
  const error = bookingForm.querySelector('[data-booking-error]');
  error.className = `alert alert-${kind} mb-0`;
  error.setAttribute('role', kind === 'danger' ? 'alert' : 'status');
  error.setAttribute('aria-live', kind === 'danger' ? 'assertive' : 'polite');
  error.textContent = message;
  error.hidden = !message;
  if (message) error.scrollIntoView({ block: 'center' });
}

function showSpielplusPrompt(show) {
  const prompt = bookingForm?.querySelector('[data-spielplus-confirm]');
  const submit = bookingForm?.querySelector('[data-booking-submit]');
  const approve = bookingForm?.querySelector('[data-request-approve]');
  if (!prompt || !submit) return;
  prompt.hidden = !show;
  submit.hidden = show;
  if (approve) approve.hidden = show || !editingRequest?.can_approve;
}

function resetSpielplusPrompt() {
  bookingForm.dataset.spielplusDecisionReady = '';
  const create = bookingForm?.querySelector('[data-spielplus-create]');
  const referee = bookingForm?.querySelector('[data-spielplus-referee]');
  if (create) create.checked = false;
  if (referee) referee.checked = false;
  showSpielplusPrompt(false);
}

async function submitBooking(event) {
  event.preventDefault();
  const approveRequest = Boolean(editingRequest?.approve);
  if (editingRequest) editingRequest.approve = false;
  if (bookingForm.dataset.saved === 'true') return;
  validateRequiredNonWhitespace(bookingForm.elements.combined_title);
  if (!bookingForm.reportValidity()) return;
  const eventType = bookingForm.elements.event_type.value;
  const resourceType = eventType === 'bus' ? 'bus' : bookingForm.elements.resource_mode.value;
  const isRequestEdit = Boolean(editingRequest);
  const editing = Boolean(editingBooking) || isRequestEdit;
  syncBookingText(bookingForm);
  const selectedResource = resourceType === 'bus'
    ? bookingForm.querySelector('[data-vehicle-id]')?.value
    : bookingForm.querySelector('.pitch-row');
  if (!selectedResource) {
    bookingError(resourceType === 'pitch'
      ? 'Wähle mindestens einen Platz aus.'
      : 'Wähle ein Fahrzeug aus.', 'danger');
    return;
  }
  if (resourceType === 'pitch' && bookingForm.dataset.userRole === 'trainer'
    && [...bookingForm.querySelectorAll('.pitch-row input[type="hidden"]')].some(input => !input.value)) {
    bookingError('Bitte wähle für jede Zeile einen vorhandenen Platz aus.', 'danger');
    return;
  }
  if (isRequestEdit && !approveRequest
    && bookingForm.querySelector('.cabin-row')) {
    bookingError('Kabinen können nur beim Freigeben zugeordnet werden.', 'danger');
    return;
  }
  const submit = bookingForm.querySelector('[data-booking-submit]');
  const shouldAskSpielplus = ['admin', 'manager'].includes(bookingForm.dataset.userRole)
    && String(app.bookingSettings?.spielplus_contact_email || '').trim() !== ''
    && eventType === 'match'
    && bookingForm.elements.opponent.value.trim() !== ''
    && (editingRequest
      ? approveRequest
      : !editingBooking
        || String(editingBooking.team_name || '').trim() !== String(bookingForm.elements.team_name.value || '').trim()
        || String(editingBooking.opponent || '').trim() !== bookingForm.elements.opponent.value.trim()
        || String(editingBooking.game_start_time || '').slice(0, 5)
          !== String(bookingForm.elements.game_start_time.value || '').slice(0, 5));
  if (bookingForm.dataset.spielplusDecisionReady !== 'true' && shouldAskSpielplus) {
    if (!Array.isArray(app.spielplusTeams)) {
      try {
        const response = await fetch('/?api=spielplus-team-settings', {
          headers: { Accept: 'application/json' },
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Die Mannschaftsvorgaben konnten nicht geladen werden.');
        app.spielplusTeams = result.teams;
      } catch (error) {
        bookingError(error.message || 'Die Mannschaftsvorgaben konnten nicht geladen werden.', 'danger');
        return;
      }
    }
    if (editingRequest) editingRequest.approve = approveRequest;
    const teamSelect = bookingForm.elements.team_id;
    const selectedTeam = app.spielplusTeams.find((team) => (
      (teamSelect.value && teamSelect.value !== 'existing' && String(team.id) === teamSelect.value)
      || (team.name === bookingForm.elements.team_name.value)
    ));
    bookingForm.querySelector('[data-spielplus-create]').checked = Boolean(selectedTeam?.spielplus_matches);
    bookingForm.querySelector('[data-spielplus-referee]').checked = Boolean(selectedTeam?.official_referee);
    const prompt = bookingForm.querySelector('[data-spielplus-confirm]');
    if (prompt) prompt.hidden = false;
    submit.hidden = true;
    const approve = bookingForm.querySelector('[data-request-approve]');
    if (approve) approve.hidden = true;
    bookingForm.querySelector('[data-spielplus-continue]')?.focus?.();
    return;
  }
  bookingForm.dataset.spielplusDecisionReady = '';
  const spielplusPrompt = bookingForm.querySelector('[data-spielplus-confirm]');
  if (spielplusPrompt) spielplusPrompt.hidden = true;
  submit.hidden = false;
  bookingError();
  bookingForm.dataset.saved = '';
  submit.disabled = true;
  try {
    const formData = new FormData(bookingForm);
    if (!editing) {
      formData.set('show_all_requests', app.showAllRequests ? '1' : '0');
    }
    const trainerChange = Boolean(editingBooking?.is_trainer_change);
    const api = isRequestEdit ? 'request-edit'
      : trainerChange ? 'confirmed-change-request' : editingBooking ? 'booking-edit' : 'booking-create';
    if (isRequestEdit) {
      formData.set('occurrence_id', editingRequest.occurrence_id);
      formData.set('approve', approveRequest ? '1' : '0');
    }
    if (trainerChange) {
      formData.set('change_snapshot', editingBooking.change_snapshot);
      formData.set('pending_version', editingBooking.pending_version);
      formData.set('original_title', editingBooking.title || '');
      formData.set('original_team_name', editingBooking.team_name || '');
      formData.set('original_private_notes', editingBooking.private_notes || '');
      formData.set('structured_text', '1');
      formData.set('original_opponent', editingBooking.opponent || '');
    }
    const response = await fetch(`/?api=${api}`, {
      method: 'POST', body: formData, headers: { Accept: 'application/json' },
    });
    const result = await response.json();
    if (!response.ok) {
      bookingError(result.error || 'Die Buchung konnte nicht gespeichert werden.');
      return;
    }
    const wasApproved = isRequestEdit && result.approved > 0;
    const label = wasApproved ? 'Die Anfrage wurde freigegeben.'
      : isRequestEdit ? 'Die Anfrage wurde geändert.'
      : trainerChange ? (result.pending ? 'Die Änderungsanfrage wurde übermittelt.'
        : result.existing_pending ? 'Die Texte wurden gespeichert; die offene Anfrage bleibt bestehen.'
          : 'Die Texte wurden gespeichert.')
      : editingBooking ? `Änderungen für ${result.updated} Termin(e) gespeichert.`
      : result.pending ? 'Anfrage wurde übermittelt.' : 'Buchung wurde angelegt.';
    const mailFailed = Boolean(result.mail_errors?.length);
    const message = [label, mailFailed ? 'Hinweis: Benachrichtigungen konnten nicht vorgemerkt werden.' : '']
      .filter(Boolean).join(' ');
    if (message) bookingError(message, mailFailed ? 'warning' : 'success');
    bookingForm.dataset.saved = 'true';
    updateBookingFields();
    const hasRequestList = Boolean(document.querySelector('#request-list'));
    const shouldRefreshRequestDashboard = hasRequestList;
    if (result.pending && Number.isInteger(result.request_page) && result.request_page > 0) {
      const returnUrl = new URL(window.location.href);
      returnUrl.searchParams.set('requests_page', String(result.request_page));
      window.history.replaceState(window.history.state, '', returnUrl);
    }
    if (message) announce(message, mailFailed ? 'warning' : 'success');
    dialog.close();
    try {
      if (shouldRefreshRequestDashboard) {
        if (result.pending && result.occurrence_id) {
          const dashboard = await refreshRequestDashboard();
          const button = [...(dashboard?.querySelectorAll('[data-dashboard-jump]') || [])]
            .find((entry) => entry.dataset.occurrenceId === String(result.occurrence_id));
          if (button) {
            await showRequestInCalendar(button);
            return;
          }
        } else {
          const updates = [refreshRequestDashboard(), loadCalendar()];
          await Promise.all(updates);
          return;
        }
      }
      await loadCalendar();
    } catch (error) {
      const refreshMessage = [label, `Die Anzeige konnte nicht aktualisiert werden: ${error.message}`]
        .filter(Boolean).join(' ');
      bookingError(refreshMessage, 'warning');
      announce(refreshMessage, 'warning');
    }
  } catch (error) {
    bookingError(error.message || 'Die Buchung konnte nicht gespeichert werden.');
  } finally {
    if (bookingForm.dataset.saved !== 'true') submit.disabled = false;
  }
}

async function saveResourceOrder(group, previousRows) {
  const isTeamOrder = group.dataset.resourceOrderGroup === 'teams';
  const status = document.querySelector(isTeamOrder ? '#team-order-status' : '#resource-order-status');
  const formData = new FormData();
  formData.append('_csrf', group.dataset.csrfToken || app.csrfToken || '');
  if (!isTeamOrder) formData.append('category', group.dataset.resourceOrderGroup || '');
  group.querySelectorAll('[data-resource-row]').forEach((row) => {
    formData.append(isTeamOrder ? 'team_ids[]' : 'resource_ids[]', row.dataset.resourceId);
  });

  group.setAttribute('aria-busy', 'true');
  if (status) {
    status.className = 'small text-secondary';
    status.textContent = 'Reihenfolge wird gespeichert …';
  }
  try {
    const response = await fetch(`/?api=${isTeamOrder ? 'team-reorder' : 'resource-reorder'}`, { method: 'POST', body: formData });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Die Reihenfolge konnte nicht gespeichert werden.');
    if (status) status.textContent = isTeamOrder
      ? 'Reihenfolge gespeichert.'
      : 'Reihenfolge gespeichert. Sie wird auch im Kalender verwendet.';
  } catch (error) {
    previousRows.forEach((row) => group.append(row));
    if (status) {
      status.className = 'small text-danger';
      status.textContent = error.message || 'Die Reihenfolge konnte nicht gespeichert werden.';
    }
  } finally {
    group.removeAttribute('aria-busy');
  }
}

function initTeamInlineForms() {
  const form = document.querySelector('#teams-table-form');
  if (!form) return;
  const buttons = [...document.querySelectorAll('[data-teams-save]')];
  const newRows = document.querySelector('[data-team-new-rows]');
  const template = document.querySelector('#team-new-row-template');
  const rows = [];
  const register = (row) => {
    const original = JSON.parse(row.dataset.original);
    const fields = [...row.querySelectorAll('[data-team-field]')];
    rows.push({
      row, fields,
      changed: () => fields.some((field) => (
        field.type === 'checkbox' ? field.checked : field.value
      ) !== original[field.dataset.teamField]),
    });
    fields.forEach((field) => {
      field.addEventListener('input', update);
      field.addEventListener('change', update);
    });
  };
  const update = () => {
    const newEntries = rows.filter(({ row }) => row.hasAttribute('data-team-new'));
    newEntries.forEach((entry) => {
      entry.fields.find((field) => field.dataset.teamField === 'name').required = entry.changed();
    });
    const last = newEntries.at(-1);
    if (last?.changed()) {
      const index = Number(last.row.dataset.teamIndex) + 1;
      const row = template.content.querySelector('[data-team-new]').cloneNode(true);
      row.dataset.teamIndex = String(index);
      row.querySelectorAll('[data-team-field]').forEach((field) => {
        field.name = field.name.replace('__INDEX__', String(index));
      });
      newRows.append(row);
      register(row);
    }
    const changed = rows.some((row) => row.changed());
    buttons.forEach((button) => { button.disabled = !changed; });
  };
  document.querySelectorAll('[data-team-row]').forEach(register);
  form.addEventListener('submit', () => {
    rows.filter((row) => !row.changed()).forEach(({ fields }) => {
      fields.forEach((field) => { field.disabled = true; });
    });
  });
  window.addEventListener('pageshow', () => {
    rows.forEach(({ fields }) => fields.forEach((field) => { field.disabled = false; }));
    update();
  });
  update();
}

function initResourceOrdering() {
  document.querySelectorAll('[data-resource-order-group]').forEach((group) => {
    const area = group.closest('[data-resource-order-area]');
    let dragState = null;

    group.addEventListener('dragstart', (event) => {
      if (group.getAttribute('aria-busy') === 'true') {
        event.preventDefault();
        return;
      }
      const handle = event.target.closest('[data-resource-drag-handle]');
      const row = handle?.closest('[data-resource-row]');
      if (!row || row.parentElement !== group) {
        event.preventDefault();
        return;
      }
      dragState = {
        row,
        previousRows: Array.from(group.querySelectorAll('[data-resource-row]')),
      };
      row.classList.add('resource-row-dragging');
      area.classList.add('resource-order-active');
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', row.dataset.resourceId);
    });

    area.addEventListener('dragover', (event) => {
      if (!dragState) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'move';
      const reference = Array.from(group.querySelectorAll('[data-resource-row]'))
        .filter((row) => row !== dragState.row)
        .find((row) => {
          const rect = row.getBoundingClientRect();
          return event.clientY < rect.top + rect.height / 2;
        }) || null;
      if (dragState.row.nextElementSibling !== reference) group.insertBefore(dragState.row, reference);
    });

    area.addEventListener('drop', (event) => {
      if (!dragState) return;
      event.preventDefault();
      const { row, previousRows } = dragState;
      row.classList.remove('resource-row-dragging');
      area.classList.remove('resource-order-active');
      dragState = null;
      const rows = Array.from(group.querySelectorAll('[data-resource-row]'));
      if (rows.some((current, index) => current !== previousRows[index])) {
        void saveResourceOrder(group, previousRows);
      }
    });

    group.addEventListener('dragend', () => {
      if (!dragState) return;
      dragState.row.classList.remove('resource-row-dragging');
      area.classList.remove('resource-order-active');
      dragState.previousRows.forEach((row) => group.append(row));
      dragState = null;
    });

    group.querySelectorAll('[data-resource-drag-handle]').forEach((handle) => {
      handle.addEventListener('keydown', (event) => {
        if (!['ArrowUp', 'ArrowDown'].includes(event.key) || group.getAttribute('aria-busy') === 'true') return;
        const row = handle.closest('[data-resource-row]');
        const rows = Array.from(group.querySelectorAll('[data-resource-row]'));
        const index = rows.indexOf(row);
        const targetIndex = event.key === 'ArrowUp' ? index - 1 : index + 1;
        if (index < 0 || targetIndex < 0 || targetIndex >= rows.length) return;
        event.preventDefault();
        const previousRows = rows;
        if (event.key === 'ArrowUp') {
          group.insertBefore(row, rows[targetIndex]);
        } else {
          group.insertBefore(row, rows[targetIndex].nextElementSibling);
        }
        void saveResourceOrder(group, previousRows);
      });
    });
  });
}

function selectRequestRow(button) {
  document.querySelectorAll('.request-row-selected').forEach((row) => {
    row.classList.remove('request-row-selected');
  });
  const row = button.matches?.('.request-row') ? button : button.closest?.('.request-row');
  row?.classList.add('request-row-selected');
  row?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

async function showRequestInCalendar(button, requestRow = null) {
  selectRequestRow(requestRow || button);
  document.querySelectorAll('.booking-card-highlight').forEach((booking) => {
    booking.classList.remove('booking-card-highlight');
  });
  document.querySelectorAll('.resource-lane-selected').forEach((lane) => {
    lane.classList.remove('resource-lane-selected');
  });
  const date = berlinDateTimeInput(button.dataset.start).split('T')[0];
  state.date = new Date(`${date}T12:00:00`);
  persistCalendarDate();
  state.view = 'day';
  state.resourceType = button.dataset.resourceType;
  calendarSelection = {
    occurrenceId: button.dataset.occurrenceId,
    changeProposal: button.dataset.changeProposal === 'true',
  };
  sessionStorage.setItem(calendarResourceTypeStorageKey, state.resourceType);
  try {
    await loadCalendar(button.dataset.status === 'rejected' ? button.dataset.occurrenceId : null);
    const bookings = [...document.querySelectorAll('.booking-card')]
      .filter((card) => card.dataset.occurrenceId === button.dataset.occurrenceId
        && card.classList.contains('booking-change-proposal') === (button.dataset.changeProposal === 'true'));
    if (bookings.length === 0) throw new Error('Der angefragte Eintrag ist im Kalender nicht verfügbar.');
    bookings.forEach((booking) => {
      booking.classList.add('booking-card-highlight');
      booking.closest('.resource-lane')?.classList.add('resource-lane-selected');
    });
    bookings[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
    bookings[0].focus({ preventScroll: true });
  } catch (error) {
    announce(error.message, 'danger');
  }
}

async function showLinkedBooking(occurrenceId) {
  const params = new URLSearchParams({
    api: 'booking-link-details',
    occurrence_id: occurrenceId,
  });
  const response = await fetch(`/?${params}`, { headers: { Accept: 'application/json' } });
  const result = await response.json();
  if (!response.ok) throw new Error(result.error || 'Der verlinkte Termin konnte nicht geladen werden.');
  if (!result.request) {
    announce('Der verlinkte Termin ist nicht mehr verfügbar.', 'warning');
    return;
  }

  const isRequest = result.request.is_request !== false;
  const requestRow = isRequest
    ? [...document.querySelectorAll('#request-dashboard .request-row')]
      .find((row) => row.dataset.occurrenceIds?.split(',').includes(String(occurrenceId))
        || (result.request.group_id && row.dataset.groupId === String(result.request.group_id)))
    : null;
  if (requestRow) selectRequestRow(requestRow);
  const statusLabels = {
    confirmed: 'genehmigt',
    rejected: 'abgelehnt',
    withdrawn: 'zurückgezogen',
    skipped: 'ausgelassen',
  };
  if (isRequest && result.request.status !== 'pending') {
    const status = statusLabels[result.request.status] || 'geändert';
    announce(`Diese Buchungsanfrage wurde inzwischen ${status}.`, 'warning');
  }

  await showRequestInCalendar({
    dataset: {
      occurrenceId: String(result.request.occurrence_id),
      resourceType: result.request.resource_type,
      start: result.request.start,
      status: result.request.status,
    },
  }, requestRow);
}

async function refreshRequestDashboard() {
  const currentDashboard = document.querySelector('#request-dashboard');
  if (!currentDashboard?.hasAttribute('data-request-dashboard')) return null;

  const url = new URL(window.location.href);
  url.searchParams.set('api', 'request-dashboard');
  const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
  const result = await response.json();
  if (!response.ok) throw new Error(result.error || 'Buchungsanfragen konnten nicht aktualisiert werden.');
  if (typeof result.html !== 'string') {
    throw new Error('Die aktualisierte Anfragenliste konnte nicht geladen werden.');
  }

  const template = document.createElement('template');
  template.innerHTML = result.html;
  const nextDashboard = template.content.querySelector('#request-dashboard');
  if (!nextDashboard) throw new Error('Die aktualisierte Anfragenliste ist unvollständig.');

  const selectedOccurrenceId = currentDashboard.querySelector(
    '.request-row-selected [data-occurrence-id]',
  )?.dataset.occurrenceId;
  nextDashboard.scrollTop = currentDashboard.scrollTop;
  currentDashboard.replaceWith(nextDashboard);
  if (selectedOccurrenceId) {
    const selectedButton = [...nextDashboard.querySelectorAll('[data-occurrence-id]')]
      .find((button) => button.dataset.occurrenceId === selectedOccurrenceId);
    selectedButton?.closest('.request-row')?.classList.add('request-row-selected');
  }
  return nextDashboard;
}

function initUserMenu() {
  document.querySelectorAll('#user-menu, #settings-menu').forEach((menu) => {
    menu.addEventListener('keydown', event => {
      if (event.key === 'Escape' && menu.open) {
        event.preventDefault();
        menu.open = false;
        menu.querySelector('summary').focus();
      }
    });
    document.addEventListener('pointerdown', event => {
      if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('focusout', event => {
      if (event.relatedTarget && !menu.contains(event.relatedTarget)) menu.open = false;
    });
  });
}

function selectBookingTypeColor(picker, colorCode) {
  if (!picker) return false;
  const colorInput = picker.querySelector('[data-booking-color-value]');
  const currentColor = picker.querySelector('[data-booking-color-current]');
  const currentSwatch = currentColor?.querySelector('span');
  const option = [...picker.querySelectorAll('[data-booking-color-option]')]
    .find((item) => item.dataset.colorCode === colorCode);
  if (!colorInput || !currentColor || !currentSwatch || !option) return false;

  colorInput.value = option.dataset.colorCode;
  currentSwatch.style.setProperty('--booking-type-color', option.dataset.colorHex);
  currentColor.setAttribute('aria-label', `Kalenderfarbe: ${option.dataset.colorLabel}`);
  picker.querySelectorAll('[data-booking-color-option]').forEach((item) => {
    item.setAttribute('aria-pressed', item === option ? 'true' : 'false');
  });
  return true;
}

function initBookingTypeColorPickers() {
  document.querySelectorAll('[data-booking-color-picker]').forEach((picker) => {
    const currentColor = picker.querySelector('[data-booking-color-current]');
    const dropdown = picker.querySelector('details');
    const optionsPanel = picker.querySelector('.booking-type-color-options');
    const options = [...picker.querySelectorAll('[data-booking-color-option]')];

    const positionOptions = () => {
      if (!dropdown?.open || !currentColor || !optionsPanel) return;

      const triggerRect = currentColor.getBoundingClientRect();
      const panelWidth = optionsPanel.offsetWidth;
      const panelHeight = optionsPanel.offsetHeight;
      const left = Math.max(8, Math.min(triggerRect.left, window.innerWidth - panelWidth - 8));
      let top = triggerRect.bottom + 4;
      if (top + panelHeight > window.innerHeight - 8) {
        top = Math.max(8, triggerRect.top - panelHeight - 4);
      }

      optionsPanel.style.left = `${left}px`;
      optionsPanel.style.top = `${top}px`;
    };

    dropdown?.addEventListener('toggle', () => {
      if (dropdown.open) {
        optionsPanel.style.visibility = 'hidden';
        requestAnimationFrame(() => {
          positionOptions();
          optionsPanel.style.visibility = 'visible';
        });
      } else {
        optionsPanel.style.visibility = 'hidden';
      }
    });
    picker.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && dropdown?.open) {
        dropdown.open = false;
        currentColor?.focus();
      }
    });
    document.addEventListener('pointerdown', (event) => {
      if (dropdown?.open && !picker.contains(event.target)) dropdown.open = false;
    });
    window.addEventListener('resize', () => {
      if (dropdown?.open) dropdown.open = false;
    });
    window.addEventListener('scroll', () => {
      if (dropdown?.open) dropdown.open = false;
    }, true);

    options.forEach((option) => {
      option.addEventListener('click', () => {
        if (!selectBookingTypeColor(picker, option.dataset.colorCode)) return;
        if (dropdown) dropdown.open = false;
        currentColor.focus();
      });
    });
  });
}

function initBookingTypeEditor() {
  const dialog = document.querySelector('#booking-type-edit-dialog');
  const form = document.querySelector('#booking-type-edit-form');
  document.querySelectorAll('[data-booking-type-edit]').forEach((button) => {
    button.addEventListener('click', () => {
      const codeField = form?.querySelector('[name="code"]');
      const nameField = form?.querySelector('[name="name"]');
      const trainerRequestableField = form?.querySelector('[name="trainer_requestable"]');
      const colorPicker = form?.querySelector('[data-booking-color-picker]');
      if (!dialog || !codeField || !nameField || !trainerRequestableField || !colorPicker) return;

      codeField.value = button.dataset.bookingTypeCode;
      nameField.value = button.dataset.bookingTypeName;
      trainerRequestableField.checked = button.dataset.bookingTypeTrainerRequestable === '1';
      if (!selectBookingTypeColor(colorPicker, button.dataset.bookingTypeColor)) return;
      dialog.showModal();
      nameField.focus();
    });
  });
}

function initHeaderName() {
  const container = document.querySelector('.navbar-club > .container-fluid');
  const name = container?.querySelector('.user-account-name');
  if (!name) return;

  const update = () => {
    name.classList.remove('is-hidden-for-space');
    const range = document.createRange();
    range.selectNodeContents(name);
    const lines = new Set(Array.from(range.getClientRects(), (rect) => rect.top));
    const containerRect = container.getBoundingClientRect();
    const navigationRect = container.querySelector('.navbar-nav').getBoundingClientRect();
    name.classList.toggle('is-hidden-for-space', lines.size > 2 || navigationRect.right > containerRect.right);
  };
  new ResizeObserver(update).observe(container);
  new MutationObserver(update).observe(name, { childList: true, characterData: true, subtree: true });
  document.fonts.ready.then(update);
  update();
}

function initControls() {
  document.querySelectorAll('[data-username-suggestion]').forEach((button) => {
    button.addEventListener('click', () => {
      const username = document.querySelector('#register-username');
      if (!username) return;
      username.value = button.dataset.usernameSuggestion;
      username.focus();
    });
  });
  initHeaderName();
  initUserMenu();
  initUserSearch();
  initPasswordDialogs();
  initProfileTeamPicker(document.querySelector('#own-profile-dialog [data-profile-team-picker]'));
  const userTeamPicker = initProfileTeamPicker(document.querySelector('#user-edit-dialog [data-profile-team-picker]'));
  for (const kind of ['invite', 'create']) {
    const userDialog = document.querySelector(`#${kind}-user-dialog`);
    if (!userDialog) continue;
    const picker = initProfileTeamPicker(userDialog.querySelector('[data-profile-team-picker]'));
    document.querySelector(`[data-user-create="${kind}"]`)?.addEventListener('click', event => {
      event.preventDefault();
      event.currentTarget.closest('details')?.removeAttribute('open');
      userDialog.showModal();
      userDialog.querySelector('[name="username"]')?.focus();
    });
    userDialog.addEventListener('close', () => {
      userDialog.querySelector('form')?.reset();
      picker?.setSelected([]);
      userDialog.querySelector('.dialog-body > .alert')?.remove();
      if (userDialog.hasAttribute('data-open-on-load')) {
        const url = new URL(window.location.href);
        url.searchParams.delete('form');
        window.history.replaceState(window.history.state, '', url);
        userDialog.removeAttribute('data-open-on-load');
      }
    });
    if (userDialog.hasAttribute('data-open-on-load')) {
      userDialog.removeAttribute('open');
      userDialog.showModal();
    }
  }
  initBookingTypeColorPickers();
  initBookingTypeEditor();
  initCalendarActionsMenu();
  initDashboardResizer();
  initCalendarScrollChaining(document.querySelector('.calendar-frame'));
  initCalendarSwipeNavigation(document.querySelector('.calendar-frame'), {
    onPrevious: () => { void navigateCalendar(-1); },
    onNext: () => { void navigateCalendar(1); },
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('#request-dashboard')) return;
    const button = event.target.closest('#request-dashboard [data-dashboard-jump]');
    if (button) {
      void showRequestInCalendar(button);
      return;
    }

    const row = event.target.closest('#request-dashboard .request-row');
    if (!row || event.target.closest(
      'a, button, form, input, select, textarea, summary, .request-row-actions, [contenteditable="true"]',
    )) return;
    const summary = row.querySelector(':scope > .request-summary[data-dashboard-jump]');
    if (summary) void showRequestInCalendar(summary);
  });
  const bookingDates = bookingForm ? initBookingDates(bookingForm) : null;
  recurrencePreview = bookingForm ? initRecurrencePreview(bookingForm) : null;
  if (bookingForm) initRequiredNonWhitespace(bookingForm);
  const datePicker = initDatePicker();
  initTimePicker(document);
  document.querySelector('#calendar-date-picker')?.addEventListener('click', (event) => {
    datePicker.open({
      value: localDate(state.date),
      trigger: event.currentTarget,
      title: 'Kalenderdatum auswählen',
      onSelect: (value) => {
        state.date = new Date(`${value}T12:00:00`);
        persistCalendarDate();
        void loadCalendar().catch((error) => announce(error.message, 'danger'));
      },
    });
  });
  initResourceOrdering();
  initTeamInlineForms();
  const resourceCreateType = document.querySelector('[data-resource-create-type]');
  const resourceCreateStandard = document.querySelector('[data-resource-create-standard]');
  const syncCreateStandard = () => {
    if (resourceCreateType && resourceCreateStandard) {
      resourceCreateStandard.hidden = resourceCreateType.value !== 'cabin';
    }
  };
  resourceCreateType?.addEventListener('change', syncCreateStandard);
  syncCreateStandard();
  const resourceDeleteDialog = document.querySelector('#resource-delete-dialog');
  document.querySelectorAll('[data-resource-delete]').forEach((button) => {
    button.addEventListener('click', () => {
      const idField = resourceDeleteDialog?.querySelector('input[name="id"]');
      const nameField = resourceDeleteDialog?.querySelector('#resource-delete-name');
      if (!resourceDeleteDialog || !idField || !nameField) return;
      idField.value = button.dataset.resourceId;
      nameField.textContent = button.dataset.resourceName;
      resourceDeleteDialog.showModal();
    });
  });
  const resourceEditDialog = document.querySelector('#resource-edit-dialog');
  const resourceEditForm = document.querySelector('#resource-edit-form');
  document.querySelectorAll('[data-resource-edit]').forEach((button) => {
    button.addEventListener('click', () => {
      const idField = resourceEditForm?.querySelector('[name="id"]');
      const nameField = resourceEditForm?.querySelector('[name="name"]');
      const standardGroup = resourceEditForm?.querySelector('[data-resource-edit-standard]');
      const standardField = resourceEditForm?.querySelector('#resource-edit-standard');
      if (!resourceEditDialog || !idField || !nameField || !standardGroup || !standardField) return;
      idField.value = button.dataset.resourceId;
      nameField.value = button.dataset.resourceName;
      standardGroup.hidden = button.dataset.resourceType !== 'cabin';
      standardField.checked = button.dataset.standardCabin === '1';
      resourceEditDialog.showModal();
    });
  });
  const teamCreateDialog = document.querySelector('#team-create-dialog');
  const teamCreatePickerRoot = teamCreateDialog?.querySelector('[data-team-user-picker]');
  if (teamCreatePickerRoot) initTeamUserPicker(teamCreatePickerRoot);
  if (teamCreateDialog?.hasAttribute('data-open-on-load')) {
    teamCreateDialog.showModal();
    teamCreateDialog.querySelector('[name="name"]')?.focus();
    teamCreateDialog.addEventListener('close', () => {
      if (!teamCreateDialog.hasAttribute('data-open-on-load')) return;
      const url = new URL(window.location.href);
      url.searchParams.delete('form');
      window.history.replaceState(window.history.state, '', url);
      teamCreateDialog.removeAttribute('data-open-on-load');
    });
  }
  const teamEditDialog = document.querySelector('#team-edit-dialog');
  const teamEditForm = document.querySelector('#team-edit-form');
  const teamEditPickerRoot = teamEditForm?.querySelector('[data-team-user-picker]');
  const teamEditPicker = teamEditPickerRoot ? initTeamUserPicker(teamEditPickerRoot) : null;
  const editTeamButtons = [...document.querySelectorAll('[data-team-edit]')];
  const openTeamEditor = (button, restore = null) => {
    const idField = teamEditForm?.querySelector('[name="id"]');
    const nameField = teamEditDialog?.querySelector('#team-edit-name');
    if (!teamEditDialog || !idField || !nameField) return;
    idField.value = button.dataset.teamId;
    nameField.textContent = button.dataset.teamName;
    const userIds = (restore ? restore.user_ids : JSON.parse(button.dataset.teamUserIds || '[]')).map(String);
    teamEditForm.querySelectorAll('[name="user_ids[]"]').forEach((input) => {
      input.checked = userIds.includes(input.value);
    });
    teamEditPicker?.resetFilter();
    teamEditDialog.showModal();
    teamEditForm.querySelector('[name="user_ids[]"]')?.focus();
  };
  editTeamButtons.forEach((button) => {
    button.addEventListener('click', () => openTeamEditor(button));
  });
  if (teamEditDialog?.dataset?.restore) {
    const restore = JSON.parse(teamEditDialog.dataset.restore);
    const button = editTeamButtons.find((item) => item.dataset.teamId === String(restore.id));
    if (button) openTeamEditor(button, restore);
  }
  const teamDeleteDialog = document.querySelector('#team-delete-dialog');
  document.querySelectorAll('[data-team-delete]').forEach((button) => {
    button.addEventListener('click', () => {
      const idField = teamDeleteDialog?.querySelector('[name="id"]');
      const nameField = teamDeleteDialog?.querySelector('#team-delete-name');
      if (!teamDeleteDialog || !idField || !nameField) return;
      idField.value = button.dataset.teamId;
      nameField.textContent = button.dataset.teamName;
      teamDeleteDialog.showModal();
    });
  });
  const deleteUserDialog = document.querySelector('#delete-user-dialog');
  document.querySelectorAll('[data-delete-user]').forEach((button) => {
    button.addEventListener('click', () => {
      const idField = deleteUserDialog?.querySelector('#delete-user-id');
      const nameField = deleteUserDialog?.querySelector('#delete-user-name');
      if (!deleteUserDialog || !idField || !nameField) return;
      idField.value = button.dataset.userId;
      nameField.textContent = button.dataset.userName;
      deleteUserDialog.showModal();
    });
  });
  const userEditDialog = document.querySelector('#user-edit-dialog');
  const userEditForm = document.querySelector('#user-edit-form');
  document.querySelectorAll('[data-edit-user]').forEach((button) => {
    button.addEventListener('click', () => {
      const idField = userEditForm?.querySelector('[name="id"]');
      const nameField = userEditForm?.querySelector('[name="name"]');
      const emailField = userEditForm?.querySelector('[name="email"]');
      const notificationsField = userEditForm?.querySelector('[name="booking_notifications_enabled"]');
      const pushNotificationsField = userEditForm?.querySelector('[name="push_notifications_enabled"]');
      const betaUserField = userEditForm?.querySelector('[name="is_beta_user"]');
      const usernameField = userEditForm?.querySelector('#user-edit-username');
      const roleField = userEditForm?.querySelector('[name="role"]');
      const statusField = userEditForm?.querySelector('[name="status"]');
      const lockedRole = userEditForm?.querySelector('#user-edit-locked-role');
      const lockedStatus = userEditForm?.querySelector('#user-edit-locked-status');
      const selfRoleHint = userEditForm?.querySelector('#user-edit-self-role-hint');
      const selfStatusHint = userEditForm?.querySelector('#user-edit-self-status-hint');
      const passwordStatusHint = userEditForm?.querySelector('#user-edit-password-status-hint');
      if (!userEditDialog || !idField || !nameField
        || !emailField || !notificationsField || !usernameField || !roleField || !statusField || !lockedRole || !lockedStatus) return;

      idField.value = button.dataset.userId;
      nameField.value = button.dataset.userName;
      const teamIds = JSON.parse(button.dataset.userTeamIds || '[]').map(String);
      userTeamPicker?.setSelected(teamIds);
      emailField.value = button.dataset.userEmail;
      notificationsField.checked = button.dataset.userBookingNotifications === 'true';
      if (pushNotificationsField) pushNotificationsField.checked = button.dataset.userPushNotifications === 'true';
      if (betaUserField) betaUserField.checked = button.dataset.userBeta === 'true';
      usernameField.value = button.dataset.userUsername;
      roleField.value = button.dataset.userRole;
      const isSelf = button.dataset.userSelf === 'true';
      const requiresPassword = button.dataset.userStatus === 'inactive' && button.dataset.userHasPassword !== 'true';
      roleField.disabled = isSelf;
      lockedRole.disabled = !isSelf;
      lockedRole.value = button.dataset.userRole;
      statusField.disabled = isSelf || requiresPassword;
      lockedStatus.disabled = !statusField.disabled;
      lockedStatus.value = button.dataset.userStatus;
      statusField.querySelectorAll('option').forEach((option) => {
        option.hidden = (option.value === 'active' && button.dataset.userStatus === 'invited')
          || (option.value === 'invited' && button.dataset.userStatus !== 'invited');
      });
      if (selfRoleHint) selfRoleHint.hidden = !isSelf;
      if (selfStatusHint) selfStatusHint.hidden = !isSelf;
      if (passwordStatusHint) passwordStatusHint.hidden = !requiresPassword;
      statusField.value = button.dataset.userStatus;
      userEditDialog.showModal();
      nameField.focus();
    });
  });
  const resourceOptions = [...document.querySelectorAll('[data-calendar-resource]')];
  const viewControls = document.querySelector('#calendar-view-controls');
  const cabinPdfDialog = document.querySelector('#cabin-pdf-dialog');
  document.querySelector('[data-calendar-print]')?.addEventListener('click', () => {
    cabinPdfDialog?.showModal();
  });
  cabinPdfDialog?.querySelectorAll('[data-cabin-pdf-close]').forEach((button) => {
    button.addEventListener('click', () => cabinPdfDialog.close());
  });
  cabinPdfDialog?.querySelectorAll('[data-cabin-pdf-format]').forEach((button) => {
    button.addEventListener('click', () => {
      const { start, end } = rangeForView();
      const params = new URLSearchParams({
        pdf: 'cabin-calendar',
        format: button.dataset.cabinPdfFormat,
        start: start.toISOString(),
        end: end.toISOString(),
      });
      cabinPdfDialog.close();
      window.location.assign(`/?${params.toString()}`);
    });
  });
  resourceOptions.forEach((option) => {
    option.addEventListener('change', async () => {
      if (!option.checked || option.dataset.calendarResource === state.resourceType) return;
      const previous = state.resourceType;
      resourceOptions.forEach((choice) => { choice.disabled = true; });
      if (viewControls) viewControls.disabled = true;
      try {
        state.resourceType = option.dataset.calendarResource;
        await loadCalendar();
        sessionStorage.setItem(calendarResourceTypeStorageKey, state.resourceType);
      } catch (error) {
        state.resourceType = previous;
        resourceOptions.forEach((choice) => {
          choice.checked = choice.dataset.calendarResource === previous;
        });
        announce(error.message, 'danger');
      } finally {
        resourceOptions.forEach((choice) => { choice.disabled = false; });
        if (viewControls) viewControls.disabled = false;
      }
    });
  });
  document.querySelectorAll('[data-view]').forEach((button) => {
    button.addEventListener('change', async () => {
      if (!button.checked) return;
      const previous = state.view;
      resourceOptions.forEach((choice) => { choice.disabled = true; });
      if (viewControls) viewControls.disabled = true;
      try {
        state.view = button.dataset.view;
        await loadCalendar();
      } catch (error) {
        state.view = previous;
        document.querySelectorAll('[data-view]').forEach((choice) => {
          choice.checked = choice.dataset.view === previous;
        });
        announce(error.message, 'danger');
      } finally {
        resourceOptions.forEach((choice) => { choice.disabled = false; });
        if (viewControls) viewControls.disabled = false;
      }
    });
  });
  document.querySelector('#calendar-prev')?.addEventListener('click', () => {
    void navigateCalendar(-1);
  });
  document.querySelector('#calendar-next')?.addEventListener('click', () => {
    void navigateCalendar(1);
  });
  document.querySelector('#calendar-today')?.addEventListener('click', async () => {
    state.date = new Date();
    persistCalendarDate();
    try {
      await loadCalendar();
      highlightCalendarDate();
    } catch (error) {
      announce(error.message, 'danger');
    }
  });
  const bookingMenu = document.querySelector('#booking-create-menu');
  document.querySelectorAll('[data-booking-option]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!bookingForm || !dialog) return;
      editingBooking = null;
      editingRequest = null;
      bookingError();
      bookingForm.elements.event_type.querySelectorAll('option[data-archived]').forEach((option) => option.remove());
      bookingForm.reset();
      bookingForm.elements.until.dataset.modified = '';
      prepareBookingTeam(bookingForm);
      if (bookingForm.dataset.userRole === 'trainer' && Number(bookingForm.dataset.teamCount) === 1) {
        bookingForm.elements.team_id.selectedIndex = 1;
      }
      bookingForm.dataset.saved = '';
      bookingForm.elements.occurrence_id.value = '';
      bookingForm.elements.title.value = '';
      bookingForm.elements.team_name.value = '';
      bookingForm.elements.event_type.value = button.dataset.eventType;
      bookingForm.elements.resource_mode.value = button.dataset.resourceMode;
      setCombinedTitle(bookingForm, '');
      const start = new Date();
      start.setMinutes(Math.ceil(start.getMinutes() / TIME_PICKER_STEP) * TIME_PICKER_STEP, 0, 0);
      bookingDates.setRange(
        `${localDate(state.date)}T${berlinDateTimeInput(start).split('T')[1]}`,
        undefined,
        bookingDefaultDuration(button.dataset.eventType, bookingSettings, app.bookingDurations),
      );
      updateBookingFields();
      renderResourceChoices();
      bookingMenu.open = false;
      dialog.showModal();
    });
  });
  async function openPendingRequestEditor(button, canApprove, occurrenceId = button.dataset.occurrenceId, fromDetails = false) {
    if (!bookingForm || !dialog || !bookingDates) return;
    button.disabled = true;
    try {
      const requestScope = button.dataset.requestSeries === 'true' ? 'all' : 'one';
      const response = await fetch(`/?api=request-details&occurrence_id=${encodeURIComponent(occurrenceId)}&scope=${requestScope}`, {
        headers: { Accept: 'application/json' },
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Die Anfrage konnte nicht geladen werden.');
      editingBooking = null;
      editingRequest = { ...data, can_approve: canApprove, approve: false };
      bookingError();
      bookingForm.reset();
      bookingForm.dataset.saved = '';
      ensureBookingTypeOption(data.event_type, bookingTypeInfo(data.event_type)?.name);
      for (const name of ['occurrence_id', 'event_type', 'resource_mode', 'title', 'team_name', 'opponent',
        'private_notes']) {
        bookingForm.elements[name].value = data[name] ?? '';
      }
      bookingForm.elements.game_start_time.value = String(data.game_start_time || '').slice(0, 5);
      prepareBookingTeam(bookingForm, data.team_name || '');
      setCombinedTitle(bookingForm, data.title || '');
      bookingForm.elements.frequency.value = data.recurrence_rule?.frequency || 'none';
      bookingForm.elements.interval.value = data.recurrence_rule?.interval || 1;
      bookingForm.elements.limit_type.value = data.recurrence_rule?.limit_type || 'until';
      bookingForm.elements.until.value = data.recurrence_rule?.until || '';
      bookingForm.elements.until.dataset.modified = data.recurrence_rule?.until ? 'true' : '';
      bookingForm.elements.count.value = data.recurrence_rule?.limit_type === 'count'
        ? data.scope_counts[requestScope] : 10;
      bookingForm.elements.count.dataset.modified = '';
      bookingForm.elements.scope.value = requestScope;
      bookingDates.setRange(berlinDateTimeInput(data.start), berlinDateTimeInput(data.end));
      updateBookingFields();
      renderResourceChoices();
      if (fromDetails) detailsDialog.close();
      dialog.showModal();
    } catch (error) {
      if (fromDetails) {
        const message = detailsDialog.querySelector('[data-event-error]');
        message.textContent = error.message || 'Die Anfrage konnte nicht geladen werden.';
        message.hidden = false;
      } else {
        announce(error.message, 'danger');
      }
    } finally {
      button.disabled = false;
    }
  }

  document.addEventListener('click', (event) => {
    const button = event.target.closest(
      '#request-dashboard [data-request-edit], #request-dashboard [data-request-approve]',
    );
    if (!button) return;
    const canApprove = button.matches('[data-request-approve]');
    selectRequestRow(button);
    void openPendingRequestEditor(button, canApprove);
  });
  bookingForm?.querySelector('[data-request-approve]')?.addEventListener('click', () => {
    if (!editingRequest?.can_approve) return;
    if (!bookingForm.reportValidity()) return;
    editingRequest.approve = true;
    bookingForm.requestSubmit();
  });
  bookingForm?.querySelector('[data-spielplus-cancel]')?.addEventListener('click', () => {
    if (editingRequest) editingRequest.approve = false;
    resetSpielplusPrompt();
  });
  bookingForm?.querySelector('[data-spielplus-continue]')?.addEventListener('click', () => {
    bookingForm.dataset.spielplusDecisionReady = 'true';
    showSpielplusPrompt(false);
    bookingForm.requestSubmit(bookingForm.querySelector('[data-booking-submit]'));
  });
  detailsDialog?.querySelector('[data-event-approve]')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = event.currentTarget.querySelector('button[type="submit"]');
    await openPendingRequestEditor(button, true, selectedEvent.occurrence_id, true);
  });
  bookingForm?.querySelector('#event-type-select')?.addEventListener('change', () => {
    if (!editingBooking && !editingRequest) {
      bookingDates?.setDefaultDuration(bookingDefaultDuration(bookingForm.elements.event_type.value, bookingSettings, app.bookingDurations));
      const titleField = bookingForm.elements.combined_title;
      if (!titleField.value.trim() || titleField.value === titleField.dataset.initialValue) {
        setCombinedTitle(bookingForm, '');
      }
    }
    updateBookingFields();
  });
  bookingForm?.elements.team_id?.addEventListener('change', updateBookingFields);
  const ownTextForm = detailsDialog?.querySelector('[data-own-text-form]');
  if (ownTextForm) {
    initRequiredNonWhitespace(ownTextForm);
    ownTextForm.addEventListener('submit', () => syncBookingText(ownTextForm));
  }
  document.addEventListener('click', (event) => {
    if (bookingMenu?.open && !bookingMenu.contains(event.target)) bookingMenu.open = false;
  });
  bookingMenu?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && bookingMenu.open) {
      bookingMenu.open = false;
      bookingMenu.querySelector('summary')?.focus();
    }
  });
  bookingForm?.elements.frequency?.addEventListener('change', updateRecurrenceFields);
  bookingForm?.elements.limit_type?.addEventListener('change', updateRecurrenceFields);
  for (const event of ['input', 'change']) {
    bookingForm?.elements.until?.addEventListener(event, () => {
      bookingForm.elements.until.dataset.modified = 'true';
    });
  }
  bookingForm?.querySelector('[data-booking-date]')?.addEventListener('input', updateRecurrenceFields);
  bookingForm?.querySelector('[data-booking-date]')?.addEventListener('change', updateRecurrenceFields);
  bookingForm?.addEventListener('submit', submitBooking);
  bookingForm?.addEventListener('reset', () => {
    bookingForm.dataset.spielplusDecisionReady = '';
    const prompt = bookingForm.querySelector('[data-spielplus-confirm]');
    if (prompt) prompt.hidden = true;
    const submit = bookingForm.querySelector('[data-booking-submit]');
    if (submit) submit.hidden = false;
  });
  bookingForm?.addEventListener('input', () => {
    syncGameStartTimeValidity();
    if (bookingForm.dataset.saved !== 'true') bookingError();
  });
  bookingForm?.addEventListener('change', () => {
    syncGameStartTimeValidity();
    if (bookingForm.dataset.saved !== 'true') bookingError();
  });
  bookingForm?.addEventListener('click', (event) => {
    if (event.target.closest('[data-resource-choice]') && bookingForm.dataset.saved !== 'true') bookingError();
  });
  bookingForm?.elements.count?.addEventListener('input', (event) => {
    event.currentTarget.dataset.modified = 'true';
  });
  bookingForm?.elements.scope?.addEventListener('change', () => {
    if (editingBooking?.recurrence_rule?.limit_type === 'count'
      && bookingForm.elements.count.dataset.modified !== 'true') {
      bookingForm.elements.count.value = editingBooking.scope_counts[bookingForm.elements.scope.value];
    }
  });
  document.addEventListener('submit', async (event) => {
    const form = event.target.closest('form[data-confirm-action], form[data-spielplus-approval]');
    if (!form) return;
    if (form.dataset.confirmed === 'true') {
      delete form.dataset.confirmed;
      return;
    }
    if (form.dataset.confirmAction === 'delete'
      && form.matches('[data-cancel-form], [data-cancel-cabin-form]')
      && isRecurring(selectedEvent)
      && form.dataset.scopeConfirmed !== 'true') {
      event.preventDefault();
      requestRecurrenceScope('delete', form);
      return;
    }
    const approvalForm = form.matches('[data-spielplus-approval]');
    const approvalCancellation = approvalForm && form.dataset.requestKind === 'cancel';
    const approvalRemovesOpponent = approvalForm && form.dataset.requestKind === 'change'
      && form.dataset.originalEventType === 'match'
      && String(form.dataset.originalOpponent || '').trim() !== ''
      && (form.dataset.eventType !== 'match' || String(form.dataset.opponent || '').trim() === '');
    const canNotifyApproval = approvalForm
      && ((form.dataset.eventType === 'match' && String(form.dataset.opponent || '').trim() !== '')
        || (form.dataset.originalEventType === 'match'
          && String(form.dataset.originalOpponent || '').trim() !== ''))
      && String(bookingSettings.spielplus_contact_email || '').trim() !== '';
    if (approvalForm && !canNotifyApproval) return;

    delete form.dataset.scopeConfirmed;
    event.preventDefault();
    if (!actionConfirmDialog) {
      announce('Der Bestätigungsdialog ist nicht verfügbar.', 'danger');
      return;
    }

    const action = form.dataset.confirmAction;
    const cancellationWrap = actionConfirmDialog.querySelector('[data-spielplus-cancel-wrap]');
    const cancellationCheckbox = actionConfirmDialog.querySelector('[data-spielplus-cancel-checkbox]');
    const approvalWrap = actionConfirmDialog.querySelector('[data-spielplus-approval-wrap]');
    const approvalCreateCheckbox = actionConfirmDialog.querySelector('[data-spielplus-approval-create]');
    const approvalRefereeCheckbox = actionConfirmDialog.querySelector('[data-spielplus-approval-referee]');
    const cancellationField = form.elements.namedItem('spielplus_cancel');
    const approvalEventType = approvalForm ? form.dataset.eventType : selectedEvent?.event_type;
    const approvalOpponent = approvalForm ? form.dataset.opponent : selectedEvent?.opponent;
    const canNotifySpielplus = (form.matches('[data-cancel-form]') || approvalCancellation)
      && approvalEventType === 'match'
      && String(approvalOpponent || '').trim() !== ''
      && String(bookingSettings.spielplus_contact_email || '').trim() !== '';
    const showCancellationChoice = (canNotifySpielplus && (form.matches('[data-cancel-form]') || approvalCancellation))
      || (canNotifyApproval && approvalRemovesOpponent);
    if (cancellationWrap) cancellationWrap.hidden = !showCancellationChoice;
    if (cancellationCheckbox) cancellationCheckbox.checked = false;
    if (cancellationField) cancellationField.value = '0';
    const showApprovalChoices = canNotifyApproval && !approvalCancellation && !approvalRemovesOpponent;
    if (approvalWrap) approvalWrap.hidden = !showApprovalChoices;
    if (approvalCreateCheckbox) approvalCreateCheckbox.checked = false;
    if (approvalRefereeCheckbox) approvalRefereeCheckbox.checked = false;
    if (showApprovalChoices || (approvalForm && showCancellationChoice)) {
      if (!Array.isArray(app.spielplusTeams)) {
        try {
          const response = await fetch('/?api=spielplus-team-settings', {
            headers: { Accept: 'application/json' },
          });
          const result = await response.json();
          if (!response.ok) throw new Error(result.error || 'Die Mannschaftsvorgaben konnten nicht geladen werden.');
          app.spielplusTeams = result.teams;
        } catch (error) {
          announce(error.message || 'Die Mannschaftsvorgaben konnten nicht geladen werden.', 'danger');
          return;
        }
      }
      const selectedTeamName = showCancellationChoice && approvalForm
        ? form.dataset.originalTeamName : form.dataset.teamName;
      const selectedTeam = app.spielplusTeams.find((team) => team.name === selectedTeamName);
      if (showApprovalChoices && approvalCreateCheckbox) {
        approvalCreateCheckbox.checked = Boolean(selectedTeam?.spielplus_matches);
      }
      if (showApprovalChoices && approvalRefereeCheckbox) {
        approvalRefereeCheckbox.checked = Boolean(selectedTeam?.official_referee);
      }
      if (approvalForm && showCancellationChoice && cancellationCheckbox) {
        cancellationCheckbox.checked = Boolean(selectedTeam?.spielplus_matches);
      }
    }
    const rejecting = action === 'reject';
    const sendDigest = action === 'send-digest';
    const spielplusReset = action === 'spielplus-reset';
    actionConfirmDialog.classList.toggle('confirm-mail-dialog', sendDigest);
    const requestDeletion = form.action.includes('booking-delete');
    const ownCancellation = action === 'own-cancel';
    const ownCancellationRequest = ownCancellation && selectedEvent?.event_type === 'match';
    const seriesRequest = form.elements.namedItem('request_scope')?.value === 'series';
    const bookingTypeRemoval = form.action.includes('booking-type-remove');
    const bookingTypeName = form.dataset.confirmItemName || 'Buchungsart';
    const title = spielplusReset ? 'Importeinstellungen löschen?'
      : sendDigest ? 'Mails versenden?'
      : approvalCancellation || approvalRemovesOpponent ? 'Spiel stornieren und SpielPlus aktualisieren?'
      : showApprovalChoices ? 'SpielPlus-Angaben bestätigen?'
      : rejecting
      ? 'Buchungsanfrage ablehnen?'
      : ownCancellationRequest ? 'Stornierungsanfrage stellen?'
      : ownCancellation ? 'Buchung stornieren?'
      : bookingTypeRemoval
        ? `Buchungsart "${bookingTypeName}" entfernen?`
        : requestDeletion ? 'Buchungsanfrage löschen?' : 'Buchung löschen?';
    const message = spielplusReset
      ? 'Alle gespeicherten Mannschafts- und Platzzuordnungen sowie Zeiten für den SpielPlus-Import werden gelöscht. Buchungen und allgemeine Vorgaben bleiben erhalten. Dieser Vorgang kann nicht rückgängig gemacht werden.'
      : sendDigest ? 'Diese E-Mails sind aktuell für den Versand vorgemerkt:'
      : approvalCancellation ? 'Das Spiel wird nach der Freigabe storniert. Soll die Absage auch an die SpielPlus-verantwortliche Person übermittelt werden?'
      : approvalRemovesOpponent ? 'Die Spieländerung wird freigegeben. Soll das bisherige Spiel auch aus SpielPlus ausgetragen werden?'
      : showApprovalChoices ? 'Sollen das Spiel und die Schiedsrichtervorgabe für SpielPlus vorgemerkt werden?'
      : rejecting
      ? seriesRequest ? 'Möchten Sie alle offenen Termine dieser Serienanfrage wirklich ablehnen?'
        : 'Möchten Sie diese Buchungsanfrage wirklich ablehnen?'
      : ownCancellationRequest ? 'Die Stornierung wird den Verwaltern zur Freigabe vorgelegt.'
      : ownCancellation ? 'Die Buchung wird sofort storniert. Die Verwalter erhalten eine Information.'
      : bookingTypeRemoval
        ? `Möchten Sie "${bookingTypeName}" wirklich entfernen? Bei vorhandenen Terminen wird die Buchungsart archiviert.`
      : requestDeletion
          ? seriesRequest ? 'Möchten Sie alle offenen Termine dieser Serienanfrage wirklich löschen?'
            : 'Möchten Sie diese Buchungsanfrage wirklich löschen?'
          : 'Möchten Sie diese Buchung wirklich löschen?';
    actionConfirmDialog.querySelector('[data-confirm-title]').textContent = title;
    actionConfirmDialog.querySelector('[data-confirm-message]').textContent = message;
    const reasonWrap = actionConfirmDialog.querySelector('[data-confirm-reason-wrap]');
    const reasonInput = actionConfirmDialog.querySelector('[data-confirm-reason]');
    reasonWrap.hidden = !rejecting;
    reasonInput.required = rejecting;
    reasonInput.setAttribute('aria-required', String(rejecting));
    reasonInput.setCustomValidity('');
    reasonInput.value = '';
    const confirmButton = actionConfirmDialog.querySelector('[data-confirm-submit]');
    confirmButton.textContent = sendDigest ? 'Jetzt versenden' : showApprovalChoices || approvalCancellation || approvalRemovesOpponent ? 'Freigeben' : rejecting
      ? 'Ablehnen' : ownCancellationRequest ? 'Anfragen' : ownCancellation ? 'Stornieren' : bookingTypeRemoval ? 'Entfernen' : 'Löschen';
    confirmButton.classList.toggle('btn-danger', !sendDigest && !showApprovalChoices
      && !approvalCancellation && !approvalRemovesOpponent);
    confirmButton.classList.toggle('btn-success', showApprovalChoices || approvalCancellation || approvalRemovesOpponent);
    confirmButton.classList.toggle('btn-primary', sendDigest);
    confirmButton.disabled = sendDigest;
    const summary = actionConfirmDialog.querySelector('[data-confirm-mail-summary]');
    summary.hidden = !sendDigest;
    summary.replaceChildren();
    pendingConfirmationForm = form;
    const sequence = ++confirmationSequence;
    actionConfirmDialog.showModal();
    if (sendDigest) {
      summary.textContent = 'Die Zusammenfassung wird geladen …';
      fetch('/?api=booking-notifications-preview', { headers: { Accept: 'application/json' } })
        .then(async response => {
          const result = await response.json();
          if (!response.ok) throw new Error(result.error || 'Die Zusammenfassung konnte nicht geladen werden.');
          if (!Array.isArray(result.emails)) throw new Error('Die Zusammenfassung ist unvollständig.');
          if (sequence !== confirmationSequence || !actionConfirmDialog.open) return;
          summary.replaceChildren();
          if (result.emails.length === 0) {
            summary.textContent = 'Es sind keine E-Mails zum Versand vorgemerkt.';
            return;
          }
          const count = document.createElement('p');
          count.textContent = `${result.emails.length} E-Mail(s)`;
          summary.append(count);
          const table = document.createElement('table');
          table.className = 'table table-sm confirm-mail-table';
          const head = table.createTHead();
          const headerRow = head.insertRow();
          ['Empfänger', 'Betreff', 'Automatisch frühestens'].forEach(label => {
            const heading = document.createElement('th');
            heading.scope = 'col';
            heading.textContent = label;
            headerRow.append(heading);
          });
          const body = table.createTBody();
          result.emails.forEach((email, index) => {
            const row = body.insertRow();
            row.className = 'confirm-mail-row';
            const recipient = row.insertCell();
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'confirm-mail-toggle';
            toggle.setAttribute('aria-expanded', 'false');
            const detailsId = `confirm-mail-details-${index}`;
            toggle.setAttribute('aria-controls', detailsId);
            const icon = document.createElement('span');
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '▸';
            const name = document.createElement('span');
            name.textContent = `${email.recipient_name} <${email.recipient_email}>`;
            toggle.append(icon, name);
            recipient.append(toggle);
            row.insertCell().textContent = email.subject;
            row.insertCell().textContent = `${email.scheduled_at} Uhr`;
            const details = body.insertRow();
            details.id = detailsId;
            details.hidden = true;
            const cell = details.insertCell();
            cell.colSpan = 3;
            const content = document.createElement('pre');
            content.className = 'confirm-mail-content';
            content.textContent = email.body;
            cell.append(content);
            row.addEventListener('click', () => {
              details.hidden = !details.hidden;
              toggle.setAttribute('aria-expanded', String(!details.hidden));
              icon.textContent = details.hidden ? '▸' : '▾';
            });
          });
          summary.append(table);
          const note = document.createElement('p');
          note.className = 'small text-secondary mb-0';
          note.textContent = 'Die Zeiten zeigen die früheste automatische Verarbeitung. E-Mails können sich noch ändern oder aufteilen; der manuelle Versand erfolgt sofort.';
          summary.append(note);
          confirmButton.disabled = false;
        })
        .catch(error => {
          if (sequence !== confirmationSequence || !actionConfirmDialog.open) return;
          summary.textContent = error.message || 'Die Zusammenfassung konnte nicht geladen werden.';
        });
    }
    if (rejecting) reasonInput.focus();
  });
  actionConfirmDialog?.querySelector('[data-confirm-reason]')?.addEventListener('input', (event) => {
    event.currentTarget.setCustomValidity('');
  });
  actionConfirmDialog?.querySelector('[data-confirm-submit]')?.addEventListener('click', () => {
    if (!pendingConfirmationForm || actionConfirmDialog.querySelector('[data-confirm-submit]').disabled) return;
    const form = pendingConfirmationForm;
    if (form.dataset.confirmAction === 'reject') {
      const reasonInput = actionConfirmDialog.querySelector('[data-confirm-reason]');
      const reason = reasonInput.value.trim();
      const reasonField = form.elements.namedItem('reason');
      if (reason === '') {
        reasonInput.setCustomValidity('Bitte gib eine Begründung für die Ablehnung an.');
        reasonInput.reportValidity();
        return;
      }
      if (!(reasonField instanceof HTMLInputElement)) {
        announce('Das Begründungsfeld für die Ablehnung ist nicht verfügbar.', 'danger');
        return;
      }
      reasonField.value = reason;
    }
    if (form.matches('[data-cancel-form]')) {
      const spielplusField = form.elements.namedItem('spielplus_cancel');
      const spielplusCheckbox = actionConfirmDialog.querySelector('[data-spielplus-cancel-checkbox]');
      if (spielplusField) spielplusField.value = spielplusCheckbox?.checked ? '1' : '0';
    }
    if (form.matches('[data-spielplus-approval]')) {
      const spielplusField = form.elements.namedItem('spielplus_cancel');
      const cancellationChoice = actionConfirmDialog.querySelector('[data-spielplus-cancel-checkbox]');
      const removesGame = form.dataset.requestKind === 'cancel'
        || (form.dataset.originalEventType === 'match'
          && String(form.dataset.originalOpponent || '').trim() !== ''
          && (form.dataset.eventType !== 'match' || String(form.dataset.opponent || '').trim() === ''));
      if (spielplusField && removesGame) {
        spielplusField.value = cancellationChoice?.checked ? '1' : '0';
      }
    }
    if (form.matches('[data-spielplus-approval][data-request-kind="change"]')) {
      const createField = form.elements.namedItem('spielplus_create');
      const refereeField = form.elements.namedItem('official_referee');
      if (createField) {
        createField.value = actionConfirmDialog.querySelector('[data-spielplus-approval-create]')?.checked ? '1' : '0';
      }
      if (refereeField) {
        refereeField.value = actionConfirmDialog.querySelector('[data-spielplus-approval-referee]')?.checked ? '1' : '0';
      }
    }
    pendingConfirmationForm = null;
    actionConfirmDialog.close();
    form.dataset.confirmed = 'true';
    form.requestSubmit();
  });
  actionConfirmDialog?.querySelector('[data-confirm-cancel]')?.addEventListener('click', () => {
    confirmationSequence++;
    pendingConfirmationForm = null;
    actionConfirmDialog.close();
  });
  actionConfirmDialog?.addEventListener('cancel', () => {
    confirmationSequence++;
    pendingConfirmationForm = null;
  });
  document.addEventListener('submit', event => {
    if (!event.defaultPrevented && isMailForm(event.target)) mailFeedback?.wait();
  });
  const openBookingEditor = async (scope) => {
    if (!selectedEvent || !bookingForm) return;
    const trainerChange = bookingForm.dataset.userRole === 'trainer';
    const button = detailsDialog.querySelector(trainerChange ? '[data-request-confirmed-change]' : '[data-edit-event]');
    const occurrenceId = selectedEvent.occurrence_id;
    button.disabled = true;
    editingRequest = null;
    try {
      const response = await fetch(`/?api=booking-details&occurrence_id=${occurrenceId}&scope=${encodeURIComponent(scope)}`, {
        headers: { Accept: 'application/json' },
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Die Buchung konnte nicht geladen werden.');
      if (selectedEvent.occurrence_id !== occurrenceId) return;
      const proposal = trainerChange && data.pending_change?.kind === 'change'
        && data.pending_change.scope === scope ? data.pending_change.payload : null;
      editingBooking = {
        ...data, original_event_type: data.event_type, original_resource_mode: data.resource_mode,
        is_trainer_change: trainerChange,
      };
      if (proposal) {
        editingBooking.event_type = proposal.event_type;
        editingBooking.resource_mode = proposal.resource_mode;
        editingBooking.resource_ids = proposal.resource_ids;
        editingBooking.game_start_time = proposal.game_start_time;
        editingBooking.team_name = Object.prototype.hasOwnProperty.call(proposal, 'team_name')
          ? proposal.team_name : data.team_name;
        editingBooking.opponent = Object.prototype.hasOwnProperty.call(proposal, 'opponent')
          ? proposal.opponent : data.opponent;
        editingBooking.recurrence_rule = proposal.frequency === 'none' ? null : proposal;
      }
      bookingError();
      bookingForm.reset();
      bookingForm.dataset.saved = '';
      ensureBookingTypeOption(editingBooking.event_type, bookingTypeInfo(editingBooking.event_type)?.name || selectedEvent.event_type_name);
      for (const name of ['occurrence_id', 'event_type', 'resource_mode', 'title', 'team_name', 'opponent',
        'private_notes']) {
        bookingForm.elements[name].value = editingBooking[name] ?? '';
      }
      bookingForm.elements.game_start_time.value =
        String(proposal?.game_start_time ?? editingBooking.game_start_time ?? '').slice(0, 5);
      prepareBookingTeam(bookingForm, editingBooking.team_name || '');
      setCombinedTitle(bookingForm, data.title || '');
      bookingDates.setRange(proposal?.starts_at || berlinDateTimeInput(data.start),
        proposal?.ends_at || berlinDateTimeInput(data.end));
      const rule = editingBooking.recurrence_rule;
      bookingForm.elements.frequency.value = rule?.frequency || 'none';
      bookingForm.elements.interval.value = rule?.interval || 1;
      bookingForm.elements.limit_type.value = rule?.limit_type || 'until';
      bookingForm.elements.until.value = rule?.until || '';
      bookingForm.elements.until.dataset.modified = rule?.until ? 'true' : '';
      bookingForm.elements.count.value = rule?.limit_type === 'count'
        ? (proposal?.count || data.scope_counts[scope]) : 10;
      bookingForm.elements.count.dataset.modified = '';
      bookingForm.elements.scope.value = scope;
      updateBookingFields();
      renderResourceChoices();
      detailsDialog.close();
      dialog.showModal();
    } catch (error) {
      if (!detailsDialog.open) detailsDialog.showModal();
      const message = detailsDialog.querySelector('[data-event-error]');
      message.textContent = error.message;
      message.hidden = false;
    } finally {
      button.disabled = false;
    }
  };
  detailsDialog?.querySelector('[data-edit-event]')?.addEventListener('click', () => {
    if (isRecurring(selectedEvent)) {
      requestRecurrenceScope('edit');
    } else {
      void openBookingEditor('one');
    }
  });
  detailsDialog?.querySelector('[data-edit-own-text]')?.addEventListener('click', (event) => {
    const form = detailsDialog.querySelector('[data-own-text-form]');
    form.hidden = false;
    event.currentTarget.hidden = true;
    detailsDialog.querySelector('[data-own-text-save]').hidden = false;
    detailsDialog.querySelector('[data-request-confirmed-change]').hidden = true;
    detailsDialog.querySelector('[data-own-cancel-form]').hidden = true;
    form.elements.combined_title.focus();
  });
  detailsDialog?.querySelector('[data-request-confirmed-change]')?.addEventListener('click', () => {
    if (isRecurring(selectedEvent)) requestRecurrenceScope('edit');
    else void openBookingEditor('one');
  });
  scopeDialog?.querySelectorAll('[data-scope-choice]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!pendingScopeAction) return;
      const { action, form } = pendingScopeAction;
      const scope = button.dataset.scopeChoice;
      pendingScopeAction = null;
      scopeDialog.close();
      if (action === 'edit') {
        void openBookingEditor(scope);
      } else if (form) {
        form.elements.scope.value = scope;
        form.dataset.scopeConfirmed = 'true';
        form.requestSubmit();
      }
    });
  });
  scopeDialog?.querySelectorAll('[data-scope-cancel]').forEach((button) => {
    button.addEventListener('click', () => {
      pendingScopeAction = null;
      scopeDialog.close();
      detailsDialog.showModal();
    });
  });
  scopeDialog?.addEventListener('cancel', (event) => {
    event.preventDefault();
    pendingScopeAction = null;
    scopeDialog.close();
    detailsDialog.showModal();
  });
  document.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', event => {
      event.preventDefault();
      button.closest('dialog')?.close();
    });
  });
}

initControls();
initDeletePeriod();
initSystemSettings();
initCalendarViewportResize();
loadResources()
  .then(async () => {
    await loadCalendar();
    const requestId = new URLSearchParams(window.location.search).get('request_id');
    if (requestId) {
      await showLinkedBooking(requestId);
    }
  })
  .catch((error) => announce(error.message, 'danger'));
