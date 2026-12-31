import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { calendarCabins, calendarPitches, sortCabins } from '../www/assets/js/cabin-resources.mjs';
import { createSuggestionPicker } from '../www/assets/js/suggestion-picker.mjs';

const source = readFileSync(new URL('../www/assets/js/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../www/assets/css/app.css', import.meta.url), 'utf8');
const views = readFileSync(new URL('../www/app/Views.php', import.meta.url), 'utf8');
const application = readFileSync(new URL('../www/app/Application.php', import.meta.url), 'utf8');
const cabinPdf = readFileSync(new URL('../www/app/CabinCalendarPdf.php', import.meta.url), 'utf8');
const bookingService = readFileSync(new URL('../www/app/BookingService.php', import.meta.url), 'utf8');
const userService = readFileSync(new URL('../www/app/UserService.php', import.meta.url), 'utf8');
const bookingNotificationService = readFileSync(new URL('../www/app/BookingNotificationService.php', import.meta.url), 'utf8');
const authService = readFileSync(new URL('../www/app/AuthService.php', import.meta.url), 'utf8');
const bookingTypesService = readFileSync(new URL('../www/app/BookingTypeService.php', import.meta.url), 'utf8');
const bookingTypeLookup = code => ({
  training: { name: 'Training', color_hex: '#27834a', text_hex: '#ffffff' },
  match: { name: 'Spiel', color_hex: '#2865a6', text_hex: '#ffffff' },
  external: { name: 'Extern', color_hex: '#bf6a18', text_hex: '#ffffff' },
  yellow: { name: 'Gelb', color_hex: '#f4d03f', text_hex: '#000000' },
}[code] || null);
const bookingTypeColorPickerSource = source.slice(
  source.indexOf('function selectBookingTypeColor('),
  source.indexOf('function initControls()'),
);
const showEventSource = source.slice(source.indexOf('function showEvent('), source.indexOf('function requestRecurrenceScope('));
const bookingDisplayTitleSource = source.slice(source.indexOf('function bookingDisplayTitle('), source.indexOf('function renderPrintCabinTable()'));
const eventCardSource = source.slice(source.indexOf('function eventCard('), source.indexOf('function isRecurring('));
const bookingCardSource = source.slice(source.indexOf('function isRecurring('), source.indexOf('function showEvent('));
const printCabinTableSource = source.slice(
  source.indexOf('function renderPrintCabinTable()'),
  source.indexOf('function eventCard('),
);
const bookingTitleSource = source.slice(source.indexOf('function prepareBookingTeam('), source.indexOf('function renderResourceChoices('));
const bookingFeedbackSource = source.slice(source.indexOf('function bookingError('), source.indexOf('async function submitBooking('));
const recurrenceFieldsSource = source.slice(source.indexOf('function updateRecurrenceFields('), source.indexOf('function bookingError('));
const submitBookingSource = source.slice(source.indexOf('async function submitBooking('), source.indexOf('async function saveResourceOrder('));
const pendingRequestEditorSource = source.slice(
  source.indexOf('async function openPendingRequestEditor('),
  source.indexOf("const canApprove = button.matches('[data-request-approve]')"),
);
const requestEditorBindingsSource = source.slice(
  source.indexOf("const canApprove = button.matches('[data-request-approve]')"),
  source.indexOf("bookingForm?.querySelector('[data-request-approve]')?.addEventListener"),
);
const bookingEditorSource = source.slice(
  source.indexOf('const openBookingEditor = async'),
  source.indexOf("detailsDialog?.querySelector('[data-edit-event]')"),
);

test('recurrence fields follow the selected frequency and limit', () => {
  const label = { textContent: '' };
  const visibility = () => ({
    hidden: false,
    toggleAttribute(name, hidden) {
      assert.equal(name, 'hidden');
      this.hidden = hidden;
    },
  });
  const interval = { ...visibility(), querySelector: () => label };
  const options = visibility();
  const weekdays = visibility();
  const weekday = { value: '' };
  const legacy = { hidden: true, textContent: '' };
  const date = { value: '2026-10-24' };
  const limits = [
    { dataset: { recurrenceLimit: 'until' }, hidden: false },
    { dataset: { recurrenceLimit: 'count' }, hidden: false },
  ];
  const bookingForm = {
    elements: { frequency: { value: 'none' }, limit_type: { value: 'until' } },
    querySelector: () => date,
  };
  const document = {
    querySelector(selector) {
      return {
        '[data-recurrence-interval]': interval,
        '[data-recurrence-options]': options,
        '#weekday-choices': weekdays,
        '#recurrence-weekday': weekday,
        '[data-legacy-weekdays]': legacy,
      }[selector];
    },
    querySelectorAll: () => limits,
  };
  const context = vm.createContext({ bookingForm, document, editingRequest: null, editingBooking: null, recurrencePreview: null });
  vm.runInContext(recurrenceFieldsSource, context);

  for (const [frequency, expected] of [
    ['daily', 'Alle … Tage'], ['weekly', 'Alle … Wochen'],
    ['monthly', 'Alle … Monate'], ['yearly', 'Alle … Jahre'],
  ]) {
    bookingForm.elements.frequency.value = frequency;
    context.updateRecurrenceFields();
    assert.equal(label.textContent, expected);
    assert.equal(interval.hidden, false);
    assert.equal(options.hidden, false);
    assert.equal(weekdays.hidden, frequency !== 'weekly');
    assert.equal(weekday.value, 'Samstag');
    assert.deepEqual(limits.map(field => field.hidden), [false, true]);
  }
  date.value = '2026-10-26';
  context.updateRecurrenceFields();
  assert.equal(weekday.value, 'Montag');
  date.value = '';
  context.updateRecurrenceFields();
  assert.equal(weekday.value, '');
  context.editingBooking = { recurrence_rule: { weekdays: ['MO', 'WE'] } };
  context.updateRecurrenceFields();
  assert.equal(legacy.hidden, false);
  assert.match(legacy.textContent, /Mo, Mi/);
  bookingForm.elements.limit_type.value = 'count';
  context.updateRecurrenceFields();
  assert.deepEqual(limits.map(field => field.hidden), [true, false]);
  bookingForm.elements.frequency.value = 'none';
  context.updateRecurrenceFields();
  assert.equal(interval.hidden, true);
  assert.equal(options.hidden, true);
});

function setup() {
  const fields = new Map();
  const groupedFields = new Map();
  const busFields = [{ hidden: false }, { hidden: false }];
  const pitchFields = [{ hidden: false }, { hidden: false }];
  const ownScope = { hidden: false };
  const ownCabinRows = { children: [], replaceChildren(...rows) { this.children = rows; } };
  const ownCabins = { hidden: true, querySelector: () => ownCabinRows };
  const ownForm = {
    hidden: true,
    dataset: { teamCount: '2' },
    elements: Object.fromEntries([
      'occurrence_id', 'original_title', 'original_team_name', 'original_private_notes',
      'original_opponent', 'event_type', 'team_id', 'opponent', 'combined_title', 'private_notes', 'scope',
    ].map(name => [name, { value: '' }])),
    reset() { this.elements.scope.value = 'one'; },
    querySelector: (selector) => (selector === '[data-own-text-cabins]' ? ownCabins : ownScope),
  };
  const dialog = {
    querySelector(selector) {
      if (selector === '[data-own-text-form]') return ownForm;
      if (!fields.has(selector)) {
        fields.set(selector, {
          textContent: '', value: '', hidden: false, dataset: {},
          elements: { occurrence_id: {}, cabin_id: {}, scope: {}, assignment_id: { value: '' } },
        });
      }
      return fields.get(selector);
    },
    querySelectorAll(selector) {
      if (selector === '[data-event-bus-field]') return busFields;
      if (selector === '[data-event-pitch-field]') return pitchFields;
      if (!groupedFields.has(selector)) groupedFields.set(selector, [{ hidden: false }, { hidden: false }]);
      return groupedFields.get(selector);
    },
    showModal() { this.open = true; },
  };
  const context = vm.createContext({
    detailsDialog: dialog,
    selectedEvent: null,
    state: { resourceType: 'pitch' },
    bookingTypeInfo: bookingTypeLookup,
    isRecurring: event => Boolean(event?.recurrence_rule && event.recurrence_rule.frequency !== 'none'),
    prepareBookingTeam(form, teamName) { form.elements.team_id.value = teamName; },
    updateBookingTitleRequirement(form) {
      form.elements.combined_title.required = form.elements.event_type.value === 'bus' || !form.elements.team_id.value;
    },
    validateRequiredNonWhitespace() {},
    createCabinLabelRows: (cabins, idPrefix) => cabins.filter(cabin => Number(cabin.id) > 0)
      .map(cabin => ({ id: `${idPrefix}-${cabin.id}`, label: cabin.label })),
    Intl,
    Date,
  });
  vm.runInContext(`${bookingDisplayTitleSource}; ${showEventSource}`, context);
  return {
    show: (event) => context.showEvent(event),
    setResourceType: (resourceType) => { context.state.resourceType = resourceType; },
    text: (name) => dialog.querySelector(`[data-event-${name}]`).textContent,
    hidden: (name) => (
      groupedFields.get(`[data-event-${name}]`)?.[0]
      || dialog.querySelector(`[data-event-${name}]`)
    ).hidden,
    dialog, busFields, pitchFields,
  };
}

function setupBookingCard() {
  const elements = new Map();
  const markers = [];
  const stylesApplied = {};
  const wrapper = {
    attributes: {},
    dataset: {},
    classList: { toggle() {} },
    style: { setProperty(name, value) { stylesApplied[name] = value; } },
    setAttribute(name, value) { this.attributes[name] = value; },
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, { textContent: '', hidden: false });
      return elements.get(selector);
    },
    append(element) { markers.push(element); },
    addEventListener() {},
  };
  const context = vm.createContext({
    Intl,
    Date,
    calendarSelection: null,
    state: { resourceType: 'pitch' },
    bookingTypeInfo: bookingTypeLookup,
    document: {
      createElement(tagName) {
        const attributes = {};
        return {
          tagName,
          attributes,
          dataset: {},
          classList: { toggle() {} },
          style: { setProperty(name, value) { stylesApplied[name] = value; } },
          setAttribute(name, value) { attributes[name] = value; },
          querySelector: (selector) => {
            if (!elements.has(selector)) elements.set(selector, { textContent: '', hidden: false });
            return elements.get(selector);
          },
          append(element) { markers.push(element); },
          addEventListener() {},
        };
      },
    },
  });
  vm.runInContext(`${bookingDisplayTitleSource}; ${eventCardSource}; ${bookingCardSource}; eventCard; fillBookingCard`, context);
  return {
    fill: (event) => context.fillBookingCard(wrapper, event),
    setResourceType: (resourceType) => { context.state.resourceType = resourceType; },
    create: (event, compact = false) => context.eventCard(event, compact),
    text: (selector) => wrapper.querySelector(selector).textContent,
    hidden: (selector) => wrapper.querySelector(selector).hidden,
    styles: () => stylesApplied,
    marker: () => markers[markers.length - 1],
    description: () => wrapper.attributes['aria-label'],
    title: () => wrapper.title,
  };
}

function setupPrintCabinTable(events) {
  const target = {
    children: [],
    replaceChildren() { this.children.length = 0; },
    append(child) { this.children.push(child); },
  };
  const document = {
    querySelector: selector => selector === '[data-calendar-print-days]' ? target : null,
    createElement(tagName) {
      return {
        tagName,
        children: [],
        style: {},
        _textContent: '',
        get textContent() { return this._textContent + this.children.map(child => child.textContent).join(''); },
        set textContent(value) { this._textContent = value; },
        append(child) { this.children.push(child); },
      };
    },
  };
  const context = vm.createContext({
    Date,
    Intl,
    bookingTypeInfo: bookingTypeLookup,
    document,
    state: { events },
  });
  vm.runInContext(`${bookingDisplayTitleSource}; ${printCabinTableSource}`, context);
  return {
    render: () => context.renderPrintCabinTable(),
    days: () => target.children.map(day => {
      const [heading, table] = day.children;
      const [columns, body] = table.children;
      return {
        heading: heading.textContent,
        tableChildren: table.children.map(child => child.tagName),
        tableLayout: table.style.tableLayout,
        columnWidths: columns.children.map(column => column.style.width),
        separatorRows: body.children.reduce((rows, row, index) => {
          if (row.className === 'calendar-print-cabin-separator') rows.push(index);
          return rows;
        }, []),
        rows: body.children.map(row => row.children.map(cell => cell.textContent)),
      };
    }),
    emptyMessage: () => target.children[0]?.textContent,
  };
}

function setupBookingFeedback() {
  const box = {
    textContent: '',
    hidden: true,
    className: '',
    attributes: {},
    setAttribute(name, value) { this.attributes[name] = value; },
    scrollIntoView() {},
  };
  const context = vm.createContext({
    bookingForm: { querySelector: () => box },
  });
  vm.runInContext(`${bookingFeedbackSource}; bookingError`, context);
  return { show: (message, kind) => context.bookingError(message, kind), box };
}

function setupBookingSubmission({ kind = 'booking-edit', success = true, requestList = false, refreshFails = false, mailErrors = [], pending = false, approveRequest = false } = {}) {
  const feedback = [];
  const announcements = [];
  const requests = [];
  const navigation = [];
  const storage = new Map();
  const mailFeedbackEvents = [];
  const submit = { disabled: false };
  let refreshes = 0;
  let dashboardRefreshes = 0;
  const location = { href: 'https://calendar.example/?page=dashboard', assign: url => navigation.push(url) };
  const form = {
    dataset: { userRole: 'trainer' },
    elements: {
      combined_title: { value: 'Team' },
      event_type: { value: 'training' },
      resource_mode: { value: 'pitch' },
    },
    reportValidity: () => true,
    querySelectorAll: () => [],
    querySelector: selector => selector === '[data-booking-submit]' ? submit
      : selector === '.cabin-row' ? null : {},
  };
  const dialog = new EventTarget();
  dialog.open = true;
  dialog.close = () => {
    dialog.open = false;
    dialog.dispatchEvent(new Event('close'));
  };
  const context = vm.createContext({
    bookingForm: form,
    dialog,
    editingBooking: kind === 'booking-edit' ? { occurrence_id: 42 } : null,
    editingRequest: kind === 'request-edit' ? { occurrence_id: 42, approve: approveRequest } : null,
    state: { date: new Date(2026, 9, 24) },
    localDate: date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`,
    validateRequiredNonWhitespace() {},
    syncVehicleTitle() {},
    syncBookingText() {},
    updateBookingFields() {},
    app: {},
    mailFeedback: {
      wait: () => mailFeedbackEvents.push('wait'),
      close: () => mailFeedbackEvents.push('close'),
      success: text => mailFeedbackEvents.push(text),
    },
    FormData: class { set() {} },
    URL,
    document: { querySelector: () => requestList ? {} : null },
    sessionStorage: { setItem: (key, value) => storage.set(key, value) },
    bookingError: (message, type) => feedback.push({ message, type }),
    announce: (message, type) => { if (type !== 'success') announcements.push({ message, type }); },
    fetch: async url => {
      requests.push(url);
      return {
        ok: success,
        json: async () => success
          ? { updated: 2, approved: approveRequest ? 1 : 0, mail_errors: mailErrors, pending, occurrence_id: 42, request_page: 2 }
          : { error: 'Speichern fehlgeschlagen.' },
      };
    },
    loadCalendar: async () => {
      refreshes += 1;
      if (refreshFails) throw new Error('offline');
    },
    refreshRequestDashboard: async () => {
      dashboardRefreshes += 1;
      return { querySelectorAll: () => [] };
    },
    showRequestInCalendar: async () => {},
    window: {
      location,
      history: { state: null, replaceState: (_state, _title, url) => { location.href = new URL(url, location.href).toString(); } },
    },
  });
  vm.runInContext(`${submitBookingSource}; submitBooking`, context);
  return {
    submit: () => context.submitBooking({ preventDefault() {} }),
    dialog, form, button: submit, feedback, announcements, requests, navigation, storage, mailFeedbackEvents,
    refreshes: () => refreshes, dashboardRefreshes: () => dashboardRefreshes,
  };
}

test('successful booking edits close the dialog', async () => {
  const ui = setupBookingSubmission();
  await ui.submit();
  assert.deepEqual(ui.requests, ['/?api=booking-edit']);
  assert.equal(ui.form.dataset.saved, 'true');
  assert.equal(ui.dialog.open, false);
});

test('creation and request edits also close after saving', async () => {
  for (const kind of ['booking-create', 'request-edit']) {
    const ui = setupBookingSubmission({ kind });
    await ui.submit();
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.form.dataset.saved, 'true');
    assert.equal(ui.refreshes(), 1);
    assert.deepEqual(ui.requests, [`/?api=${kind}`]);
  }
});

test('staff match saves ask about SpielPlus with the selected team defaults', async () => {
  const submit = { hidden: false, disabled: false };
  const create = { checked: false };
  const referee = { checked: false };
  const prompt = { hidden: true };
  const form = {
    dataset: { userRole: 'manager', saved: '' },
    elements: {
      combined_title: { value: 'U12' },
      event_type: { value: 'match' },
      resource_mode: { value: 'pitch' },
      opponent: { value: 'FC Beispiel' },
      team_name: { value: 'U12' },
      team_id: { value: '3' },
      game_start_time: { value: '10:30' },
    },
    reportValidity: () => true,
    querySelectorAll: () => [],
    querySelector(selector) {
      return ({
        '[data-booking-submit]': submit,
        '.pitch-row': {},
        '[data-spielplus-create]': create,
        '[data-spielplus-referee]': referee,
        '[data-spielplus-confirm]': prompt,
        '[data-request-approve]': null,
        '[data-spielplus-continue]': { focus() {} },
      })[selector] ?? null;
    },
  };
  const context = vm.createContext({
    bookingForm: form,
    editingBooking: null,
    editingRequest: null,
    app: {
      bookingSettings: { spielplus_contact_email: 'spielplus@example.test' },
      spielplusTeams: [{ id: 3, name: 'U12', spielplus_matches: true, official_referee: false }],
    },
    validateRequiredNonWhitespace() {},
    syncBookingText() {},
    bookingError() {},
  });
  vm.runInContext(`${submitBookingSource}; submitBooking`, context);
  await context.submitBooking({ preventDefault() {} });
  assert.equal(prompt.hidden, false);
  assert.equal(submit.hidden, true);
  assert.equal(create.checked, true);
  assert.equal(referee.checked, false);
});

test('booking saves do not display a mail wait or success dialog', async () => {
  const creation = setupBookingSubmission({ kind: 'booking-create', pending: true });
  await creation.submit();
  assert.deepEqual(creation.mailFeedbackEvents, []);
  const approval = setupBookingSubmission({ kind: 'request-edit', approveRequest: true });
  await approval.submit();
  assert.deepEqual(approval.mailFeedbackEvents, []);
  const mailFailure = setupBookingSubmission({ kind: 'booking-create', mailErrors: ['failed'] });
  await mailFailure.submit();
  assert.deepEqual(mailFailure.mailFeedbackEvents, []);
  assert.equal(mailFailure.announcements[0].type, 'warning');
  const saveFailure = setupBookingSubmission({ kind: 'booking-create', success: false });
  await saveFailure.submit();
  assert.deepEqual(saveFailure.mailFeedbackEvents, []);
});

test('failed saves keep the editor open and allow correction', async () => {
  const ui = setupBookingSubmission({ success: false });
  await ui.submit();
  assert.equal(ui.dialog.open, true);
  assert.notEqual(ui.form.dataset.saved, 'true');
  assert.equal(ui.button.disabled, false);
  assert.equal(ui.refreshes(), 0);
  assert.equal(ui.feedback.at(-1).message, 'Speichern fehlgeschlagen.');
  assert.deepEqual(ui.announcements, []);
});

test('successful edits close even if refresh or notification delivery fails', async () => {
  const ui = setupBookingSubmission({ refreshFails: true, mailErrors: ['mail failed'] });
  await ui.submit();
  assert.equal(ui.dialog.open, false);
  assert.equal(ui.form.dataset.saved, 'true');
  assert.equal(ui.announcements[0].type, 'warning');
  assert.match(ui.announcements[0].message, /Benachrichtigungen konnten nicht vorgemerkt werden/);
  assert.equal(ui.announcements.at(-1).type, 'warning');
  assert.match(ui.announcements.at(-1).message, /Anzeige konnte nicht aktualisiert werden: offline/);
  await ui.submit();
  assert.equal(ui.requests.length, 1);
});

test('request changes refresh the calendar and list without navigating away', async () => {
  for (const kind of ['booking-edit', 'request-edit', 'booking-create']) {
    const ui = setupBookingSubmission({ kind, requestList: true, pending: kind === 'booking-create' });
    await ui.submit();
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.refreshes(), 1);
    assert.equal(ui.dashboardRefreshes(), 1);
    assert.equal(ui.navigation.length, 0);
  }
});

test('request edits and approvals refresh in place', async () => {
  for (const approveRequest of [false, true]) {
    const ui = setupBookingSubmission({ kind: 'request-edit', requestList: true, approveRequest });
    await ui.submit();
    assert.equal(ui.navigation.length, 0);
    assert.equal(ui.dashboardRefreshes(), 1);
    assert.equal(ui.refreshes(), 1);
  }
});

test('approving a request suppresses the success message but still reports mail failures', async () => {
  const approved = setupBookingSubmission({ kind: 'request-edit', requestList: true, approveRequest: true });
  await approved.submit();
  assert.equal(approved.announcements.length, 0);

  const mailFailed = setupBookingSubmission({
    kind: 'request-edit', requestList: true, approveRequest: true, mailErrors: ['mail failed'],
  });
  await mailFailed.submit();
  assert.equal(mailFailed.announcements.at(-1).type, 'warning');
  assert.equal(mailFailed.announcements.at(-1).message,
    'Die Anfrage wurde freigegeben. Hinweis: Benachrichtigungen konnten nicht vorgemerkt werden.');
});

const pitch = {
  assignment_id: 12, occurrence_id: 3,
  status: 'confirmed', occurrence_status: 'confirmed',
  event_type: 'training', team_name: 'U19', title: 'Training',
  resource_name: 'Platz 1', resource_names: 'Platz 1, Platz 2',
  cabins: 'Kabine 1, Kabine 2',
  start: '2026-10-24T13:00:00Z', end: '2026-10-24T14:30:00Z',
  private_notes: 'Zeile 1\n<script>Kein HTML</script>', recurrence_rule: null,
};

test('booking feedback omits success alerts but still shows warnings inside the dialog', () => {
  const feedback = setupBookingFeedback();
  feedback.show('Buchung wurde angelegt.', 'success');
  assert.equal(feedback.box.textContent, '');
  assert.equal(feedback.box.hidden, true);
  assert.equal(feedback.box.className, '');

  feedback.show('E-Mail-Versand fehlgeschlagen.', 'warning');
  assert.equal(feedback.box.textContent, 'E-Mail-Versand fehlgeschlagen.');
  assert.equal(feedback.box.hidden, false);
  assert.equal(feedback.box.className, 'alert alert-warning mb-0');
  assert.equal(feedback.box.attributes.role, 'status');
  assert.equal(feedback.box.attributes['aria-live'], 'polite');

  assert.match(submitBookingSource, /bookingError\(resourceType/);
  assert.match(submitBookingSource, /if \(bookingForm\.dataset\.saved === 'true'\) return/);
  assert.match(submitBookingSource, /bookingForm\.dataset\.saved = 'true'/);
  assert.match(submitBookingSource, /announce\([\s\S]*?dialog\.close\(\);/);
});

test('application branding shows the VfL crest and new name', () => {
  assert.match(views, /class="navbar-brand fw-semibold" href="\/\?calendar=pitch"><img class="navbar-brand-logo" src="\/assets\/images\/vfl-kaufering-wappen\.png" alt="Wappen des VfL Kaufering"><span class="navbar-brand-title">Platz- und Busbelegung<\/span><\/a>/);
  assert.match(views, /<title>' \. Security::escape\(\$title\) \. ' · VfL Kaufering<\/title>/);
  assert.match(styles, /\.navbar-brand-logo\s*\{[^}]*object-fit:\s*contain;/s);
});

test('recurring bookings include a repeat marker for space-aware display', () => {
  const recurringCard = setupBookingCard();
  recurringCard.fill({ ...pitch, recurrence_rule: { frequency: 'weekly' } });
  assert.equal(recurringCard.text('.booking-category'), 'Training');
  assert.equal(recurringCard.marker().textContent, '↻');
  assert.equal(recurringCard.marker().hidden, false);
  assert.equal(recurringCard.marker().attributes['aria-label'], 'Regeltermin');

  const singleCard = setupBookingCard();
  singleCard.fill(pitch);
  assert.equal(singleCard.text('.booking-category'), 'Training');
  assert.equal(singleCard.marker().hidden, true);
});

test('pitch booking cards display the game start time and include it in their accessible description', () => {
  const card = setupBookingCard();
  for (const compact of [false, true]) {
    const element = card.create({
      ...pitch,
      event_type: 'match',
      game_start_time: '14:30:00',
    }, compact);
    assert.equal(card.text('.booking-game-start'), 'Anstoß 14:30 Uhr');
    assert.equal(card.hidden('.booking-game-start'), false);
    assert.match(element.attributes['aria-label'], /Anstoß 14:30 Uhr/);
  }
  card.fill(pitch);
  assert.equal(card.text('.booking-game-start'), '');
  assert.equal(card.hidden('.booking-game-start'), true);
});

test('vehicle calendar cards omit the redundant category but retain request status', () => {
  const confirmedCard = setupBookingCard();
  confirmedCard.fill({ ...pitch, event_type: 'bus', resource_type: 'bus', resource_name: 'Bus 1' });
  assert.equal(confirmedCard.text('.booking-category'), '');
  assert.equal(confirmedCard.hidden('.booking-category'), true);
  assert.doesNotMatch(confirmedCard.description(), /Fahrzeug/);

  const pendingCard = setupBookingCard();
  pendingCard.fill({ ...pitch, event_type: 'bus', status: 'pending' });
  assert.equal(pendingCard.text('.booking-category'), 'Anfrage');
  assert.doesNotMatch(pendingCard.description(), /Fahrzeug/);

  const changeProposalCard = setupBookingCard();
  changeProposalCard.fill({ ...pitch, status: 'pending', is_change_proposal: true });
  assert.equal(changeProposalCard.text('.booking-category'), 'Training · Änderung angefragt');
});

test('cabin calendar cards hide the occupied cabin label and always show the booking type', () => {
  const card = setupBookingCard();
  card.setResourceType('cabin');
  card.fill({
    ...pitch,
    cabins: 'Kabine 1',
    event_type: 'bus',
    resource_type: 'cabin',
    resource_name: 'Kabine 1',
    cabin_label: 'Gastverein',
  });
  assert.equal(card.text('.booking-cabin'), '');
  assert.equal(card.hidden('.booking-cabin'), true);
  assert.equal(card.text('.booking-category'), 'Fahrzeug');
  assert.equal(card.hidden('.booking-category'), false);
  assert.match(card.text('strong'), /Gastverein/);
  assert.match(card.description(), /Gastverein/);
});

test('custom cabins from calendar events appear only for the current cabin view', () => {
  const calendarResourcesSource = source.slice(source.indexOf('function calendarResources()'), source.indexOf('function renderResourceDay('));
  const state = {
    resourceType: 'cabin',
    view: 'day',
    date: new Date(2041, 0, 3, 12),
    resources: [{ id: 1, type: 'cabin', name: 'Kabine 1' }],
    events: [
      { resource_id: 1, resource_name: 'Kabine 1', start: new Date(2041, 0, 3, 10).toISOString(), end: new Date(2041, 0, 3, 11).toISOString() },
      { resource_id: 9, resource_name: 'Gäste', start: new Date(2041, 0, 3, 10).toISOString(), end: new Date(2041, 0, 3, 11).toISOString() },
    ],
  };
  const context = vm.createContext({ state, calendarCabins, calendarPitches });
  vm.runInContext(calendarResourcesSource, context);
  assert.deepEqual(Array.from(context.calendarResources(), item => item.name), ['Kabine 1', 'Gäste']);
  state.resourceType = 'bus';
  assert.equal(context.calendarResources().length, 0);
});

test('compact cards retain category and recurrence information in accessible descriptions', () => {
  const card = setupBookingCard();
  card.fill({ ...pitch, recurrence_rule: { frequency: 'weekly' } });
  assert.match(card.description(), /Training/);
  assert.match(card.description(), /Regeltermin/);
  assert.match(card.description(), /U19/);
  assert.equal(card.title(), card.description());
  card.fill(pitch);
  assert.doesNotMatch(card.description(), /Regeltermin/);
});

test('calendar cards show occupied cabins without a prefix', () => {
  const card = setupBookingCard();
  card.fill(pitch);
  assert.equal(card.text('.booking-cabin'), 'Kabine 1, Kabine 2');
});

test('calendar cards show cabin texts when space allows and retain them in accessible descriptions', () => {
  const card = setupBookingCard();
  for (const compact of [false, true]) {
    const element = card.create({
      ...pitch,
      cabins_detail: [
        { name: 'Kabine 1', label: 'Heim' },
        { name: 'Kabine 2', label: '<Gast & Gäste>' },
        { name: 'Kabine 3', label: '' },
      ],
    }, compact);
    assert.equal(card.text('.booking-cabin-text'), 'Kabine 1: Heim\nKabine 2: <Gast & Gäste>\nKabine 3');
    assert.equal(card.hidden('.booking-cabin-text'), false);
    assert.match(element.attributes['aria-label'], /Kabine 1: Heim · Kabine 2: <Gast & Gäste> · Kabine 3/);
    assert.equal((element.attributes['aria-label'].match(/Kabine 1/g) || []).length, 1);
  }
  card.fill({ ...pitch, cabins_detail: [] });
  assert.equal(card.hidden('.booking-cabin-text'), true);
  card.setResourceType('cabin');
  card.fill({ ...pitch, cabin_label: 'Heim', cabins_detail: [{ name: 'Kabine 1', label: 'Heim' }] });
  assert.equal(card.hidden('.booking-cabin-text'), true);
  assert.match(card.text('strong'), /Heim/);
  assert.match(styles, /@container booking-card \(width < 110px\)\s*\{[^}]*\.booking-card \.booking-cabin-text/s);
  assert.match(styles, /\.booking-cabin-text:not\(\[hidden\]\) \+ \.booking-cabin\s*\{\s*display:\s*none/s);
  assert.match(styles, /\.booking-cabin-text:not\(\[hidden\]\) \+ \.booking-cabin:not\(\[hidden\]\)\s*\{\s*display:\s*block/s);
  assert.match(styles, /\.booking-cabin-text\s*\{\s*white-space:\s*pre-line/s);
  assert.match(source, /text\.hidden = bounds\.height > 0 && bounds\.bottom > card\.getBoundingClientRect\(\)\.bottom - 1/);
});

test('cabin text is hidden when it overflows and restored when the calendar card grows', () => {
  const fitSource = source.slice(source.indexOf('function fitCabinText('), source.indexOf('function renderResourceDay('));
  const context = vm.createContext({});
  vm.runInContext(fitSource, context);
  const label = { textContent: 'Kabine 1: Heim', hidden: false, getBoundingClientRect: () => ({ height: 20, bottom: 105 }) };
  let cardBottom = 100;
  const card = { querySelector: () => label, getBoundingClientRect: () => ({ bottom: cardBottom }) };
  context.fitCabinText(card);
  assert.equal(label.hidden, true);
  cardBottom = 120;
  context.fitCabinText(card);
  assert.equal(label.hidden, false);
  label.getBoundingClientRect = () => ({ height: 0, bottom: 0 });
  context.fitCabinText(card);
  assert.equal(label.hidden, false);
});

test('calendar cards display internal notes as text in both regular and compact cards', () => {
  const card = setupBookingCard();
  for (const compact of [false, true]) {
    const element = card.create(pitch, compact);
    assert.equal(card.text('.booking-notes'), pitch.private_notes);
    assert.equal(card.hidden('.booking-notes'), false);
    assert.match(element.attributes['aria-label'], /Interne Notiz: Zeile 1/);
  }
  card.fill({ ...pitch, private_notes: null });
  assert.equal(card.hidden('.booking-notes'), true);
  assert.doesNotMatch(card.description(), /Interne Notiz/);
  assert.match(application, /\$includePrivate,\s*\$user !== null/);
});

test('calendar cards preserve line breaks in multiline titles', () => {
  const card = setupBookingCard();
  card.fill({ ...pitch, title: 'Training\nHinweis' });
  assert.equal(card.text('strong'), 'U19\nTraining\nHinweis');
  assert.match(bookingCardSource, /<strong class="booking-title"><\/strong>/);
  assert.match(styles, /\.booking-title,\s*\.request-details,\s*\.event-notes,\s*\.event-cabins\s*\{[^}]*white-space:\s*pre-wrap;[^}]*overflow-wrap:\s*anywhere;/s);
});

test('event detail and request titles preserve line breaks', () => {
  const ui = setup();
  ui.show({ ...pitch, team_name: 'U19', title: 'Training\nHinweis' });
  assert.equal(ui.text('title'), 'U19\nTraining\nHinweis');
  assert.match(views, /<h2 class="h5 mb-0 booking-title"[^>]*data-event-title/);
  assert.match(views, /<strong class="request-summary-title">'\s*\. Security::escape\(\$requestTitle/);
  assert.match(styles, /\.request-summary-title\s*\{[^}]*white-space:\s*pre-line/s);
  assert.match(views, /class="request-summary-date">'\s*\. Security::escape\(\$date/);
});

test('calendar separates match teams with a slash and places notes on the next line', () => {
  const card = setupBookingCard();
  card.fill({ ...pitch, event_type: 'match', team_name: 'U19', opponent: 'Gäste', title: 'Hinweis' });
  assert.equal(card.text('strong'), 'U19 / Gäste\nHinweis');
  card.fill({ ...pitch, event_type: 'match', team_name: 'U19', opponent: null, title: 'Hinweis' });
  assert.equal(card.text('strong'), 'U19\nHinweis');
  card.fill({ ...pitch, event_type: 'match', team_name: 'U19', opponent: 'Gäste', title: '' });
  assert.equal(card.text('strong'), 'U19 / Gäste');
  card.fill({ ...pitch, event_type: 'training', team_name: 'U19', title: 'Hinweis' });
  assert.equal(card.text('strong'), 'U19\nHinweis');
});

test('pending bookings and change proposals use the confirmed fill and dashed borders', () => {
  assert.match(
    styles,
    /\.booking-card\.booking-pending,\s*\.booking-card\.booking-change-proposal\s*\{[^}]*background-color:\s*color-mix\(in srgb, var\(--event-color,\s*var\(--club-blue\)\) 12%, white\);[^}]*border-style:\s*dashed/s,
  );

  assert.match(views, /foreach \(\$activeTypes as \$type\)/);
  assert.match(views, /\$bookingLegend \.= '<span class="legend-item" style="--legend-color:' \. \$color/);
  assert.match(views, /data-calendar-legend="pitch"/);
  assert.doesNotMatch(views, /legend-pending|>Anfrage<\/span>/);
  assert.doesNotMatch(views, /--booking-(training|match|external|bus)/);
});

test('booking card text remains readable against light and dark category colors', () => {
  const card = setupBookingCard();
  const element = card.create({
    ...pitch,
    event_type: 'yellow',
    event_type_color: '#f4d03f',
    event_type_text_color: '#000000',
  });

  assert.equal(card.styles()['--event-color'], '#f4d03f');
  assert.equal(card.styles()['--event-text-color'], '#000000');
  assert.match(styles, /\.booking-card\s*\{[^}]*background-color:\s*color-mix\(in srgb, var\(--event-color, var\(--club-blue\)\) 25%, white\);[^}]*color:\s*var\(--club-navy\)/s);
  assert.match(styles, /\.resource-event\.booking-card\s*\{[^}]*color:\s*var\(--club-navy\)/s);
  assert.match(styles, /--club-navy:\s*#16120f/);
  const luminance = rgb => rgb.map(value => {
    const channel = value / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  }).reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
  const textLuminance = luminance([0x16, 0x12, 0x0f]);
  // Black is the darkest possible category color and therefore the worst case after mixing with white.
  const backgroundLuminance = luminance([255 * 0.75, 255 * 0.75, 255 * 0.75]);
  assert.ok((backgroundLuminance + 0.05) / (textLuminance + 0.05) >= 4.5);
});

test('booking type color dropdown updates its selected swatch and accessible label', () => {
  const attributes = {};
  const swatchProperties = {};
  let focused = false;
  const colorInput = { value: 'green' };
  const currentColor = {
    setAttribute(name, value) { attributes[name] = value; },
    querySelector: () => ({ style: { setProperty: (name, value) => { swatchProperties[name] = value; } } }),
    getBoundingClientRect: () => ({ left: 270, top: 20, bottom: 60 }),
    focus() { focused = true; },
  };
  const dropdown = {
    open: false,
    addEventListener(_name, listener) { this.toggle = listener; },
  };
  const optionsPanel = { offsetWidth: 140, offsetHeight: 80, style: {} };
  const options = ['green', 'blue'].map((code, index) => {
    const optionAttributes = {};
    return {
      dataset: {
        colorCode: code,
        colorLabel: index === 0 ? 'Grün' : 'Blau',
        colorHex: index === 0 ? '#27834a' : '#2865a6',
      },
      setAttribute(name, value) { optionAttributes[name] = value; },
      getAttribute(name) { return optionAttributes[name]; },
      addEventListener(_name, listener) { this.click = listener; },
    };
  });
  const picker = {
    querySelector(selector) {
      if (selector === '[data-booking-color-value]') return colorInput;
      if (selector === '[data-booking-color-current]') return currentColor;
      if (selector === '.booking-type-color-options') return optionsPanel;
      return dropdown;
    },
    querySelectorAll: () => options,
    addEventListener() {},
    contains: () => true,
  };
  const context = vm.createContext({
    document: {
      querySelectorAll: () => [picker],
      addEventListener() {},
    },
    window: {
      innerWidth: 320,
      innerHeight: 240,
      addEventListener() {},
    },
    requestAnimationFrame: callback => callback(),
  });
  vm.runInContext(`${bookingTypeColorPickerSource}; initBookingTypeColorPickers()`, context);
  dropdown.open = true;
  dropdown.toggle();

  assert.equal(optionsPanel.style.left, '172px');
  assert.equal(optionsPanel.style.top, '64px');
  assert.equal(optionsPanel.style.visibility, 'visible');
  options[1].click();

  assert.equal(colorInput.value, 'blue');
  assert.equal(swatchProperties['--booking-type-color'], '#2865a6');
  assert.equal(attributes['aria-label'], 'Kalenderfarbe: Blau');
  assert.equal(options[0].getAttribute('aria-pressed'), 'false');
  assert.equal(options[1].getAttribute('aria-pressed'), 'true');
  assert.equal(dropdown.open, false);
  assert.equal(focused, true);
});

test('booking type edit button opens the dialog with the selected type values', () => {
  const attributes = {};
  const swatchProperties = {};
  let dialogOpened = false;
  let nameFocused = false;
  const codeField = { value: '' };
  const nameField = {
    value: '',
    focus() { nameFocused = true; },
  };
  const trainerRequestableField = { checked: true };
  const colorInput = { value: 'green' };
  const currentColor = {
    setAttribute(name, value) { attributes[name] = value; },
    querySelector: () => ({ style: { setProperty: (name, value) => { swatchProperties[name] = value; } } }),
  };
  const optionAttributes = [{}, {}];
  const options = ['green', 'blue'].map((code, index) => ({
    dataset: {
      colorCode: code,
      colorLabel: index === 0 ? 'Grün' : 'Blau',
      colorHex: index === 0 ? '#27834a' : '#2865a6',
    },
    setAttribute(name, value) { optionAttributes[index][name] = value; },
  }));
  const picker = {
    querySelector(selector) {
      if (selector === '[data-booking-color-value]') return colorInput;
      if (selector === '[data-booking-color-current]') return currentColor;
      return null;
    },
    querySelectorAll: () => options,
  };
  const form = {
    querySelector(selector) {
      if (selector === '[name="code"]') return codeField;
      if (selector === '[name="name"]') return nameField;
      if (selector === '[name="trainer_requestable"]') return trainerRequestableField;
      return picker;
    },
  };
  const dialog = { showModal() { dialogOpened = true; } };
  const button = {
    dataset: {
      bookingTypeCode: 'custom-match',
      bookingTypeName: 'Turnier',
      bookingTypeColor: 'blue',
      bookingTypeTrainerRequestable: '0',
    },
    addEventListener(_name, listener) { this.click = listener; },
  };
  const context = vm.createContext({
    document: {
      querySelector: selector => selector === '#booking-type-edit-dialog' ? dialog : form,
      querySelectorAll: selector => selector === '[data-booking-type-edit]' ? [button] : [],
    },
  });
  vm.runInContext(`${bookingTypeColorPickerSource}; initBookingTypeEditor()`, context);
  button.click();

  assert.equal(codeField.value, 'custom-match');
  assert.equal(nameField.value, 'Turnier');
  assert.equal(trainerRequestableField.checked, false);
  assert.equal(colorInput.value, 'blue');
  assert.equal(swatchProperties['--booking-type-color'], '#2865a6');
  assert.equal(attributes['aria-label'], 'Kalenderfarbe: Blau');
  assert.equal(optionAttributes[0]['aria-pressed'], 'false');
  assert.equal(optionAttributes[1]['aria-pressed'], 'true');
  assert.equal(dialogOpened, true);
  assert.equal(nameFocused, true);
  button.dataset.bookingTypeTrainerRequestable = '1';
  button.click();
  assert.equal(trainerRequestableField.checked, true);
});

test('pitch and cabin choices combine suggestions and free text', () => {
  const choicesSource = source.slice(
    source.indexOf('function renderResourceChoices('),
    source.indexOf('function updateBookingFields('),
  );
  assert.match(choicesSource, /group\.classList\.add\('pitch-choice-group'\)/);
  assert.match(choicesSource, /cabinGroup\.className = 'resource-choice-group cabin-choice-group'/);
  assert.match(choicesSource, /'Plätze \(mindestens einer\)'/);
  assert.doesNotMatch(choicesSource, /Plätze \(mindestens einen auswählen\)/);
  assert.doesNotMatch(choicesSource, /Eine Platzbuchung braucht mindestens einen Platz/);
  assert.match(styles, /\.pitch-choice-group\s*\{[^}]*display:\s*block;/s);
  assert.match(choicesSource, /Platz hinzufügen/);
  assert.match(choicesSource, /name\.readOnly = trainer/);
  assert.match(choicesSource, /pitch_rows\[\$\{index\}\]\[name\]/);
  assert.match(choicesSource, /name\.name = `pitch_rows\[\$\{index\}\]\[name\]`;\s*name\.placeholder = trainer \? 'Platz auswählen' : 'Platz auswählen oder eingeben';\s*name\.setAttribute\('aria-label', name\.placeholder\);\s*name\.setAttribute\('autocomplete', 'off'\)/);
  assert.match(choicesSource, /Kabine hinzufügen/);
  assert.match(choicesSource, /createSuggestionPicker\(name, cabins\.map/);
  assert.match(choicesSource, /name\.setAttribute\('autocomplete', 'off'\)/);
  assert.match(choicesSource, /createSuggestionPicker\(label, \['Heim', 'Gast', 'Schiedsrichter'\]/);
  assert.match(choicesSource, /label\.name = `cabin_rows\[\$\{index\}\]\[label\]`;\s*label\.placeholder = 'Belegung, z\. B\. Verein, Heim oder Gast';\s*label\.setAttribute\('aria-label', 'Text zur Kabinenbelegung'\);\s*label\.setAttribute\('autocomplete', 'off'\)/);
  assert.match(choicesSource, /Kabine auswählen oder eingeben/);
  assert.match(choicesSource, /cabin_rows\[\$\{index\}\]\[label\]/);
});

test('vehicle resource choices use the single vehicle suggestion picker', () => {
  const choicesSource = source.slice(
    source.indexOf('function renderResourceChoices('),
    source.indexOf('function updateBookingFields('),
  );
  assert.match(choicesSource, /group\.classList\.add\('bus-choice-group'\)/);
  assert.match(choicesSource, /createSuggestionPicker\(name, suggested\.map\(vehicle => vehicle\.name\)/);
  assert.match(choicesSource, /name\.readOnly = true/);
  assert.match(choicesSource, /id\.name = 'resource_ids\[\]'/);
  assert.match(styles, /\.bus-choice-group\s*\{[^}]*display:\s*block;/s);
});

test('trainers see request wording for vehicle and pitch booking dialog titles', () => {
  assert.match(source, /const isTrainer = bookingForm\.dataset\.userRole === 'trainer'/);
  assert.match(source, /bus:\s*isTrainer \? 'Fahrzeug' : 'Fahrzeugbuchung'/);
  assert.match(source, /editing \? 'ändern' : \(isTrainer \? 'anfragen' : 'anlegen'\)/);
});

test('pitch detail dialog puts category and hint first, followed by date, time, resources and cabins', () => {
  const eventDialog = views.slice(
    views.indexOf('private static function eventDialog'),
    views.indexOf('private static function statusLabel'),
  );
  assert.match(eventDialog, /<p class="event-dialog-category" data-event-type><\/p><h2[^>]*data-event-title/);
  const fieldOrder = [
    'data-event-date', 'data-event-time', 'data-event-resources', 'data-event-cabins',
    'data-event-status', 'data-event-recurrence',
  ].map(field => eventDialog.indexOf(field));
  assert.ok(fieldOrder.every((position, index) => position >= 0 && (index === 0 || position > fieldOrder[index - 1])));
});

test('clicking a pitch shows all booking details as text in Berlin time', () => {
  const ui = setup();
  ui.show(pitch);
  assert.equal(ui.dialog.open, true);
  assert.equal(ui.text('title'), 'U19\nTraining');
  assert.equal(ui.text('resources'), 'Platz 1, Platz 2');
  assert.equal(ui.text('cabins'), pitch.cabins);
  assert.equal(ui.text('resource-label'), 'Plätze');
  assert.equal(ui.text('type'), 'Training');
  assert.equal(ui.text('date'), '24.10.2026');
  assert.equal(ui.text('time'), '15:00–16:30 Uhr');
  assert.equal(ui.text('notes'), pitch.private_notes);
  assert.equal(ui.text('recurrence'), 'Keine');
  assert.ok(ui.busFields.every(field => field.hidden));
  assert.ok(ui.pitchFields.every(field => !field.hidden));
  assert.equal(ui.dialog.querySelector('[data-cancel-form] input[name="assignment_id"]').value, 12);
});

test('read-only booking and proposal details show each cabin with its own text', () => {
  const ui = setup();
  const cabins = [
    { name: 'Kabine 1', label: 'Heim' },
    { name: 'Kabine, Süd', label: '<Gast & Gäste>' },
    { name: 'Kabine 3', label: '' },
  ];
  for (const resourceType of ['pitch', 'cabin']) {
    ui.setResourceType(resourceType);
    for (const isChangeProposal of [false, true]) {
      ui.show({ ...pitch, cabins_detail: cabins, is_change_proposal: isChangeProposal });
      assert.equal(ui.text('cabins'), 'Kabine 1: Heim\nKabine, Süd: <Gast & Gäste>\nKabine 3');
    }
  }
  ui.show({ ...pitch, cabins_detail: [] });
  assert.equal(ui.text('cabins'), 'Keine Kabine');
  assert.match(styles, /\.event-notes,\s*\.event-cabins\s*\{[^}]*white-space:\s*pre-wrap/);
});

test('cancellation forms use the event notification flag', () => {
  const ui = setup();
  for (const sendsMail of [true, false]) {
    ui.show({ ...pitch, cancel_sends_mail: sendsMail });
    for (const selector of ['[data-cancel-form]', '[data-cancel-cabin-form]']) {
      assert.equal(ui.dialog.querySelector(selector).dataset.mailNotification, String(sendsMail));
    }
  }
});

test('deleting a configured match lets staff opt into a queued SpielPlus cancellation', async () => {
  const submitStart = source.indexOf("document.addEventListener('submit', async (event) => {");
  const submitEnd = source.indexOf("actionConfirmDialog?.querySelector('[data-confirm-reason]')?.addEventListener", submitStart);
  const clickStart = source.indexOf("actionConfirmDialog?.querySelector('[data-confirm-submit]')?.addEventListener('click', () => {");
  const clickEnd = source.indexOf("actionConfirmDialog?.querySelector('[data-confirm-cancel]')?.addEventListener", clickStart);
  const checkbox = { checked: false };
  const wrap = { hidden: true };
  const hiddenField = { value: '0' };
  const button = {
    disabled: false,
    addEventListener(_type, listener) { this.listener = listener; },
    classList: { toggle() {} },
  };
  const reasonInput = {
    setAttribute() {},
    setCustomValidity() {},
    focus() {},
  };
  const dialog = {
    open: false,
    classList: { toggle() {} },
    showModal() { this.open = true; },
    close() { this.open = false; },
    querySelector(selector) {
      return ({
        '[data-confirm-title]': { textContent: '' },
        '[data-confirm-message]': { textContent: '' },
        '[data-confirm-reason-wrap]': { hidden: false },
        '[data-confirm-reason]': reasonInput,
        '[data-confirm-submit]': button,
        '[data-confirm-mail-summary]': { hidden: false, replaceChildren() {} },
        '[data-spielplus-cancel-wrap]': wrap,
        '[data-spielplus-cancel-checkbox]': checkbox,
      })[selector] ?? null;
    },
  };
  let submitted = false;
  const form = {
    action: '/?action=booking-cancel',
    dataset: { confirmAction: 'delete' },
    elements: {
      namedItem: name => name === 'spielplus_cancel' ? hiddenField : null,
    },
    matches: selector => selector === '[data-cancel-form]',
    requestSubmit() { submitted = true; },
  };
  const context = vm.createContext({
    actionConfirmDialog: dialog,
    bookingSettings: { spielplus_contact_email: 'spielplus@example.test' },
    selectedEvent: { event_type: 'match', opponent: 'FC Beispiel' },
    pendingConfirmationForm: null,
    confirmationSequence: 0,
    document: { addEventListener(_type, listener) { context.submitListener = listener; } },
    isRecurring: () => false,
    requestRecurrenceScope() {},
    announce() {},
  });
  vm.runInContext(source.slice(submitStart, submitEnd), context);
  await context.submitListener({
    target: { closest: () => form },
    preventDefault() {},
  });
  assert.equal(wrap.hidden, false);
  assert.equal(hiddenField.value, '0');
  checkbox.checked = true;
  vm.runInContext(source.slice(clickStart, clickEnd), context);
  button.listener();
  assert.equal(hiddenField.value, '1');
  assert.equal(submitted, true);
});

test('own confirmed booking exposes text editing with the current values and series scope', () => {
  const ui = setup();
  ui.show({
    ...pitch, can_edit_own_text: true,
    recurrence_rule: { frequency: 'weekly', interval: 1, weekdays: ['MO'], limit_type: 'count', count: 3 },
  });
  const form = ui.dialog.querySelector('[data-own-text-form]');
  assert.equal(ui.dialog.querySelector('[data-edit-own-text]').hidden, false);
  assert.equal(form.hidden, true);
  assert.equal(form.elements.occurrence_id.value, pitch.occurrence_id);
  assert.equal(form.elements.combined_title.value, 'Training');
  assert.equal(form.elements.original_team_name.value, 'U19');
  assert.equal(form.elements.original_private_notes.value, pitch.private_notes);
  assert.equal(form.querySelector('[data-own-text-scope]').hidden, false);
  assert.equal(form.querySelector('[data-own-text-cabins]').hidden, true);
  assert.equal(ui.dialog.querySelector('[data-own-cancel-form]').hidden, false);
  ui.show({ ...pitch, can_edit_own_text: true, cabins_detail: [{ id: 7, name: 'Kabine 1', label: 'Heim' }, { name: 'Ohne ID' }] });
  const cabins = form.querySelector('[data-own-text-cabins]');
  assert.equal(cabins.hidden, false);
  assert.deepEqual(cabins.querySelector().children, [{ id: 'own-text-cabin-7', label: 'Heim' }]);
  ui.show(pitch);
  assert.equal(ui.dialog.querySelector('[data-edit-own-text]').hidden, true);
  assert.equal(form.hidden, true);
});

test('pending requests expose approval actions rather than confirmed-booking actions', () => {
  const ui = setup();
  ui.show({ ...pitch, status: 'pending', occurrence_status: 'pending' });
  assert.equal(ui.text('status'), 'Anfrage (offen)');
  assert.equal(ui.text('type'), 'Training');
  for (const selector of ['[data-edit-event]', '[data-cancel-form]', '[data-cancel-cabin-form]']) {
    assert.equal(ui.dialog.querySelector(selector).hidden, true);
  }
  assert.equal(ui.dialog.querySelector('[data-event-approve]').hidden, false);
  assert.equal(ui.dialog.querySelector('[data-event-reject]').hidden, false);
  assert.equal(ui.dialog.querySelector('[data-event-approve]').elements.assignment_id.value, 12);
  ui.show(pitch);
  assert.equal(ui.text('status'), 'Bestätigt');
  assert.equal(ui.dialog.querySelector('[data-edit-event]').hidden, false);
  assert.equal(ui.dialog.querySelector('[data-cancel-form]').hidden, false);
  assert.equal(ui.dialog.querySelector('[data-event-approve]').hidden, true);
  assert.equal(ui.dialog.querySelector('[data-event-reject]').hidden, true);
  ui.show({ ...pitch, occurrence_status: 'pending' });
  assert.equal(ui.dialog.querySelector('[data-edit-event]').hidden, true);
});

test('change proposal cards show requested details without exposing booking actions', () => {
  const ui = setup();
  ui.show({
    ...pitch,
    status: 'pending',
    occurrence_status: 'confirmed',
    is_change_proposal: true,
    can_edit_own_text: true,
  });
  assert.equal(ui.text('status'), 'Änderung angefragt');
  for (const selector of [
    '[data-edit-event]', '[data-event-approve]', '[data-event-reject]',
    '[data-request-confirmed-change]', '[data-own-cancel-form]', '[data-cancel-form]',
  ]) {
    assert.equal(ui.dialog.querySelector(selector).hidden, true);
  }
});

test('pending requests open the shared booking dialog for editing', () => {
  assert.match(views, /<form id="booking-form"/);
  assert.match(views, /data-request-edit/);
  assert.doesNotMatch(views, /request-edit-form/);
  assert.match(source, /#request-dashboard \[data-request-edit\], #request-dashboard \[data-request-approve\]/);
  assert.match(source, /api=request-details/);
  assert.match(source, /editingRequest = \{ \.\.\.data, can_approve: canApprove, approve: false \}/);
  assert.match(submitBookingSource, /const api = isRequestEdit \? 'request-edit'/);
  assert.match(submitBookingSource, /const shouldRefreshRequestDashboard = hasRequestList;/);
  assert.match(submitBookingSource, /await Promise\.all\(updates\)/);
  assert.match(application, /if \(\$api === 'request-dashboard'/);
  assert.match(source, /url\.searchParams\.set\('api', 'request-dashboard'\)/);
  assert.match(source, /submit\.textContent = saved \? 'Gespeichert' : 'Speichern'/);
  assert.match(application, /if \(\$api === 'request-edit'/);
});

test('calendar request approval opens the same request editor for pitches and vehicles', async () => {
  const start = source.indexOf("detailsDialog?.querySelector('[data-event-approve]')?.addEventListener('submit'");
  const end = source.indexOf("bookingForm?.querySelector('#event-type-select')", start);
  assert.ok(start >= 0 && end > start);
  let handler;
  const calls = [];
  const context = vm.createContext({
    selectedEvent: null,
    detailsDialog: {
      querySelector: () => ({ addEventListener: (_type, callback) => { handler = callback; } }),
    },
    document: { querySelector: () => null },
    announce: () => {},
    openPendingRequestEditor: async (...args) => { calls.push(args); },
  });
  vm.runInContext(source.slice(start, end), context);
  for (const eventType of ['training', 'bus']) {
    context.selectedEvent = { event_type: eventType, occurrence_id: 42 };
    let prevented = false;
    const button = {};
    await handler({ preventDefault: () => { prevented = true; }, currentTarget: { querySelector: () => button } });
    assert.equal(prevented, true);
    assert.equal(calls.at(-1)[0], button);
    assert.equal(calls.at(-1)[1], true);
    assert.equal(calls.at(-1)[2], 42);
    assert.equal(calls.at(-1)[3], true);
  }
  assert.doesNotMatch(views, /id="event-approval-dialog"/);
  assert.match(pendingRequestEditorSource, /if \(fromDetails\) detailsDialog\.close\(\);\s*dialog\.showModal\(\)/);
});

test('the selected request remains highlighted when the list refreshes in place', () => {
  assert.match(requestEditorBindingsSource, /selectRequestRow\(button\)/);
  assert.match(source, /currentDashboard\.querySelector\([\s\S]*?\.request-row-selected \[data-occurrence-id\]/);
  assert.match(source, /selectedButton\?\.closest\('\.request-row'\)\?\.classList\.add\('request-row-selected'\)/);
});

test('clicking a change request highlights its proposal instead of the original booking', () => {
  assert.match(views, /\$change\['status'\] === 'pending'[\s\S]*?data-change-proposal="true"/);
  assert.match(source, /card\.classList\.contains\('booking-change-proposal'\) === \(button\.dataset\.changeProposal === 'true'\)/);
});

test('new trainer requests select the list row and open the matching calendar entry', () => {
  assert.match(bookingService, /'occurrence_id' => \$firstOccurrenceId/);
  assert.match(bookingService, /public function requestPageForOccurrence\(/);
  assert.match(application, /'occurrence_id' => \$result\['occurrence_id'\]/);
  assert.match(application, /requestPageForOccurrence\(/);
  assert.match(application, /'showAllRequests' => \$includeClosedRequests/);
  assert.match(submitBookingSource, /if \(result\.pending && result\.occurrence_id\)/);
  assert.match(submitBookingSource, /refreshRequestDashboard\(\)/);
  assert.match(source, /await showRequestInCalendar\(button\)/);
});

test('prefilling an unchanged booking title clears stale required-field validity', () => {
  assert.match(pendingRequestEditorSource, /prepareBookingTeam\(bookingForm, data\.team_name \|\| ''\)/);
  assert.match(bookingEditorSource, /hasOwnProperty\.call\(proposal, 'team_name'\)/);
  assert.match(bookingEditorSource, /hasOwnProperty\.call\(proposal, 'opponent'\)/);
  assert.match(bookingEditorSource, /prepareBookingTeam\(bookingForm, editingBooking\.team_name \|\| ''\)/);

  const context = vm.createContext({});
  const titleHelpers = vm.runInContext(
    `${bookingTitleSource}; ({ setCombinedTitle, syncBookingText, validateRequiredNonWhitespace })`,
    context,
  );
  const field = {
    value: '',
    required: true,
    dataset: { initialValue: '' },
    validityMessage: '',
    setCustomValidity(message) { this.validityMessage = message; },
  };
  const form = {
    elements: {
      combined_title: field,
      title: { value: 'Unchanged team note' },
      team_name: { value: '' },
      team_id: { value: '' },
    },
  };

  titleHelpers.validateRequiredNonWhitespace(field);
  assert.notEqual(field.validityMessage, '');

  titleHelpers.setCombinedTitle(form, 'Unchanged team note');
  assert.equal(field.validityMessage, '');
  titleHelpers.syncBookingText(form);
  assert.equal(form.elements.title.value, 'Unchanged team note');
});

test('manager change requests show proposed team and opponent values', () => {
  assert.match(views, /array_key_exists\('team_name', \$payload\)/);
  assert.match(views, /array_key_exists\('opponent', \$payload\)/);
});

test('calendar date survives a reload in the current tab', () => {
  assert.match(source, /const calendarDateStorageKey = 'vflbuchung:calendar-date'/);
  assert.match(source, /date: storedCalendarDate/);
  assert.match(source, /function persistCalendarDate\(\)[\s\S]*?sessionStorage\.setItem\(calendarDateStorageKey, localDate\(state\.date\)\)/);
});

test('SpielPlus approval forms carry current team defaults and ask before approving', () => {
  assert.match(views, /data-spielplus-approval/);
  assert.match(views, /data-original-opponent=/);
  assert.match(views, /name="official_referee" value="0"/);
  assert.match(source, /data-spielplus-approval-create/);
  assert.match(source, /data-spielplus-approval-referee/);
  assert.match(source, /api=spielplus-team-settings/);
});

test('team selection controls the optional note and the opponent stays optional', () => {
  const teamChoice = {};
  const opponentChoice = {};
  const titleLabel = {};
  const title = { value: '', setCustomValidity(message) { this.message = message; } };
  const opponent = { value: '' };
  const team = { value: '1' };
  const elements = {
    event_type: { value: 'match' }, resource_mode: { value: 'pitch' },
    team_id: team, opponent, combined_title: title, scope: { value: 'one' },
  };
  const form = {
    elements, dataset: { userRole: 'trainer', teamCount: '2' },
    querySelector(selector) {
      return ({
        '[data-booking-team]': teamChoice,
        '[data-booking-opponent]': opponentChoice,
        '#booking-title-label': titleLabel,
        '#booking-dialog-title': {},
        '[data-booking-submit]': {},
        '[data-booking-close]': {},
      })[selector] || null;
    },
    querySelectorAll: () => [],
  };
  const context = vm.createContext({
    bookingForm: form, editingBooking: null, editingRequest: null,
    document: { querySelector: () => null, querySelectorAll: () => [] },
    validateRequiredNonWhitespace(field) {
      field.setCustomValidity(!field.required || field.value.trim() ? '' : 'required');
    },
    updateRecurrenceFields() {},
  });
  const start = source.indexOf('function updateBookingFields()');
  const end = source.indexOf('function syncGameStartTimeValidity()', start);
  const helperStart = source.indexOf('function updateBookingTitleRequirement(');
  const helperEnd = source.indexOf('function setCombinedTitle(', helperStart);
  vm.runInContext(`${source.slice(helperStart, helperEnd)}; ${source.slice(start, end)}`, context);
  context.updateBookingFields();
  assert.equal(teamChoice.hidden, false);
  assert.equal(title.required, false);
  assert.equal(title.message, '');
  assert.equal(opponentChoice.hidden, false);
  assert.equal(opponent.required, false);

  team.value = '';
  context.updateBookingFields();
  assert.equal(title.required, true);
  assert.equal(title.message, 'required');
  elements.event_type.value = 'training';
  context.updateBookingFields();
  assert.equal(opponent.disabled, true);
  assert.equal(opponentChoice.hidden, true);
  elements.resource_mode.value = 'bus';
  elements.event_type.value = 'bus';
  context.updateBookingFields();
  assert.equal(teamChoice.hidden, false);
  assert.equal(title.required, true);
  assert.equal(titleLabel.textContent, 'Fahrtzweck');
  team.value = '1';
  context.updateBookingFields();
  assert.equal(title.required, true);
});

test('editing selects the saved team, including inactive teams, without splitting the note', () => {
  const options = [
    { value: '', textContent: 'Keine Mannschaft' },
    { value: '12', textContent: 'U19' },
  ];
  const select = {
    options, value: '',
    querySelectorAll: () => options.filter(option => option.dataset?.existingTeam),
    append(option) { options.push(option); },
    get selectedOptions() { return options.filter(option => option.value === this.value); },
  };
  const context = vm.createContext({
    document: {
      createElement: () => ({
        dataset: {},
        remove() { options.splice(options.indexOf(this), 1); },
      }),
    },
  });
  vm.runInContext(bookingTitleSource, context);
  const form = {
    elements: {
      team_id: select, combined_title: { value: 'Hinweis – Details' },
      title: { value: '' }, team_name: { value: '' },
    },
  };
  context.prepareBookingTeam(form, 'U19');
  assert.equal(select.value, '12');
  context.syncBookingText(form);
  assert.equal(form.elements.team_name.value, 'U19');
  assert.equal(form.elements.title.value, 'Hinweis – Details');
  context.prepareBookingTeam(form, 'Alte Mannschaft');
  assert.equal(select.value, 'existing');
  context.syncBookingText(form);
  assert.equal(form.elements.team_name.value, 'Alte Mannschaft');
  context.prepareBookingTeam(form, '');
  assert.equal(select.value, '');
  assert.equal(options.length, 2);
});

test('switching a new booking to match does not prefill the note', () => {
  const listenerStart = source.indexOf("  bookingForm?.querySelector('#event-type-select')?.addEventListener('change', () => {");
  const listenerEnd = source.indexOf("  document.addEventListener('click',", listenerStart);
  const context = vm.createContext({
    bookingForm: {
      elements: {
        event_type: { value: 'match' },
        combined_title: { value: 'U17', dataset: { initialValue: 'U17' } },
      },
      dataset: { userTeam: 'U17' },
      querySelector: () => ({ addEventListener: (_, listener) => listener() }),
    },
    bookingDates: { setDefaultDuration() {} },
    bookingSettings: {},
    app: {},
    detailsDialog: null,
    bookingDefaultDuration: () => 150,
    editingBooking: null,
    editingRequest: null,
    setCombinedTitle(form, value) {
      form.elements.combined_title.value = value;
      form.elements.combined_title.dataset.initialValue = value;
    },
    updateBookingFields() {},
  });

  vm.runInContext(source.slice(listenerStart, listenerEnd), context);
  assert.equal(context.bookingForm.elements.combined_title.value, '');
});

test('switching away from match leaves the default note empty', () => {
  const listenerStart = source.indexOf("  bookingForm?.querySelector('#event-type-select')?.addEventListener('change', () => {");
  const listenerEnd = source.indexOf("  document.addEventListener('click',", listenerStart);
  const context = vm.createContext({
    bookingForm: {
      elements: {
        event_type: { value: 'training' },
        combined_title: { value: 'U17 / ?', dataset: { initialValue: 'U17 / ?' } },
      },
      dataset: { userTeam: 'U17', userRole: 'trainer' },
      querySelector: () => ({ addEventListener: (_, listener) => listener() }),
    },
    bookingDates: { setDefaultDuration() {} },
    bookingSettings: {},
    app: {},
    detailsDialog: null,
    bookingDefaultDuration: () => 90,
    editingBooking: null,
    editingRequest: null,
    setCombinedTitle(form, value) {
      form.elements.combined_title.value = value;
      form.elements.combined_title.dataset.initialValue = value;
    },
    updateBookingFields() {},
  });

  vm.runInContext(source.slice(listenerStart, listenerEnd), context);
  assert.equal(context.bookingForm.elements.combined_title.value, '');
});

test('new bookings start with an empty note and preserve edited notes', () => {
  const menuStart = source.indexOf("  const bookingMenu = document.querySelector('#booking-create-menu');");
  const menuEnd = source.indexOf('  async function openPendingRequestEditor(', menuStart);
  const listenerStart = source.indexOf("  bookingForm?.querySelector('#event-type-select')?.addEventListener('change', () => {");
  const listenerEnd = source.indexOf("  document.addEventListener('click',", listenerStart);

  for (const role of ['trainer', 'manager', 'admin']) {
    let open;
    let change;
    const form = {
      dataset: { userTeam: ' U17 ', userRole: role },
      elements: {
        event_type: { value: '', querySelectorAll: () => [] },
        resource_mode: { value: '' },
        occurrence_id: {}, title: {}, team_name: {}, until: { dataset: {} },
        combined_title: { value: '', dataset: {} },
      },
      reset() {},
      querySelector: () => ({ addEventListener: (_, listener) => { change = listener; } }),
    };
    const button = {
      dataset: { eventType: 'training', resourceMode: 'pitch' },
      addEventListener: (_, listener) => { open = listener; },
    };
    const context = vm.createContext({
      bookingForm: form, dialog: { showModal() {} }, editingBooking: null, editingRequest: null,
      document: { querySelector: () => ({ open: true }), querySelectorAll: () => [button] },
      bookingError() {}, bookingDates: { setRange() {}, setDefaultDuration() {} },
      bookingSettings: {}, app: {}, detailsDialog: null, TIME_PICKER_STEP: 15,
      bookingDefaultDuration: () => 90, state: { date: new Date() },
      localDate: () => '2026-01-01', berlinDateTimeInput: () => '2026-01-01T10:00',
      updateBookingFields() {}, renderResourceChoices() {},
      prepareBookingTeam() {},
      setCombinedTitle(target, value) {
        target.elements.combined_title.value = value;
        target.elements.combined_title.dataset.initialValue = value;
      },
    });
    vm.runInContext(source.slice(menuStart, menuEnd), context);
    vm.runInContext(source.slice(listenerStart, listenerEnd), context);
    for (const type of ['training', 'external', 'tournament', 'bus']) {
      button.dataset.eventType = type;
      open();
      const expected = '';
      assert.equal(form.elements.combined_title.value, expected, `${role}: opening ${type}`);
      form.elements.event_type.value = 'match';
      change();
      assert.equal(form.elements.combined_title.value, '');
      form.elements.event_type.value = type;
      change();
      assert.equal(form.elements.combined_title.value, expected, `${role}: switching to ${type}`);
    }
    form.elements.combined_title.value = 'Individueller Text';
    form.elements.event_type.value = 'match';
    change();
    assert.equal(form.elements.combined_title.value, 'Individueller Text');
    form.dataset.userTeam = '';
    button.dataset.eventType = 'match';
    open();
    assert.equal(form.elements.combined_title.value, '');
    form.elements.event_type.value = 'training';
    change();
    assert.equal(form.elements.combined_title.value, '');
  }
});

test('booking requests are grouped and review opens the editable dialog', () => {
  const requestQuery = bookingService.slice(
    bookingService.indexOf('public function requests('),
    bookingService.indexOf('public function approve('),
  );
  assert.match(requestQuery, /GROUP_CONCAT\(DISTINCT CASE WHEN a\.status = 'pending' THEN a\.id END ORDER BY a\.id SEPARATOR ','\)\s+AS pending_assignment_ids/);
  assert.match(requestQuery, /COUNT\(DISTINCT o\.id\) AS occurrence_count/);
  assert.match(requestQuery, /GROUP BY \{\$requestEntryKey\}/);
  assert.match(requestQuery, /g\.recurrence_rule IS NOT NULL/);
  assert.match(views, /data-request-approve/);
  assert.match(views, /\$request\['is_series_summary'\]/);
  assert.match(views, /Serientermine/);
  assert.match(views, />Ändern<\/button>/);
  assert.match(source, /#request-dashboard \[data-request-edit\], #request-dashboard \[data-request-approve\]/);
  assert.match(source, /data-request-approve/);
});

test('booking-access links select the latest request state and preserve deleted targets', () => {
  assert.match(authService, /INTERVAL 5 DAY/);
  assert.match(bookingService, /public function bookingLinkDetails\(int \$occurrenceId, array \$actor\): \?array/);
  assert.match(bookingService, /public function requestLinkDetails\(int \$occurrenceId, array \$actor\): \?array/);
  assert.match(bookingService, /'is_request' => \$details\['requested_by'\] !== null/);
  assert.match(bookingService, /GROUP_CONCAT\(DISTINCT o\.id ORDER BY o\.id SEPARATOR ','\) AS occurrence_ids/);
  assert.match(bookingService, /notifyApprovers\(\s*'deleted',\s*\$this->occurrenceDetails\(\$firstOccurrenceId\) === null \? null : \$firstOccurrenceId,\s*\$details/);
  assert.match(views, /data-occurrence-ids=/);
  assert.match(application, /Der verlinkte Termin ist nicht mehr verfügbar/);
  assert.match(application, /if \(\$api === 'booking-link-details'/);
  assert.match(application, /'request' => \$this->bookings->bookingLinkDetails\(/);
  const bookingAccessRouteStart = application.indexOf(
    '$occurrenceId = $this->auth->authenticateBookingAccessToken(',
  );
  const bookingAccessRoute = application.slice(
    bookingAccessRouteStart,
    application.indexOf("if (isset($_GET['api']))", bookingAccessRouteStart),
  );
  assert.match(bookingAccessRoute, /bookingTarget\(\$occurrenceId, \$user\)/);
  const bookingTarget = application.slice(
    application.indexOf('private function bookingTarget('),
    application.indexOf('private function loginDestination('),
  );
  assert.match(bookingTarget, /\$target = '\/\?page=dashboard';/);
  assert.match(bookingTarget, /bookingLinkDetails\(\$occurrenceId, \$user\)/);
  assert.match(bookingTarget, /if \(\$booking\['is_request'\]\)/);
  assert.match(bookingTarget, /\$includeClosed = \$booking\['status'\] !== 'pending'/);
  assert.match(bookingTarget, /requests=all/);
  assert.match(bookingTarget, /\$user,\s*\$includeClosed\s*\)/);
  assert.doesNotMatch(bookingTarget, /Diese Buchungsanfrage wurde inzwischen ' \. \$statusLabel/);
  assert.match(source, /async function showLinkedBooking\(occurrenceId\)/);
  assert.match(source, /dataset\.occurrenceIds\?\.split\(','\)/);
  assert.match(source, /if \(!result\.request\)/);
  assert.match(source, /await showLinkedBooking\(requestId\)/);
});

test('linked request status is announced once using the latest state', async () => {
  const snippet = source.slice(source.indexOf('async function showLinkedBooking('), source.indexOf('async function refreshRequestDashboard('));
  for (const [status, message] of [
    ['confirmed', 'genehmigt'], ['rejected', 'abgelehnt'],
    ['withdrawn', 'zurückgezogen'], ['skipped', 'ausgelassen'],
    ['pending', null],
  ]) {
    const messages = [];
    let displayed = false;
    const context = vm.createContext({
      URLSearchParams,
      fetch: async () => ({ ok: true, json: async () => ({
        request: { status, occurrence_id: 7, resource_type: 'pitch', start: '2038-01-10T10:00:00Z' },
      }) }),
      document: { querySelectorAll: () => [] },
      announce: (text) => messages.push(text),
      showRequestInCalendar: async () => { displayed = true; },
    });
    vm.runInContext(snippet, context);
    await context.showLinkedBooking('7');
    assert.deepEqual(messages, message === null ? [] : [`Diese Buchungsanfrage wurde inzwischen ${message}.`]);
    assert.equal(displayed, true);
  }
});

test('ordinary booking email links navigate without a deleted-request warning', async () => {
    const snippet = source.slice(source.indexOf('async function showLinkedBooking('), source.indexOf('async function refreshRequestDashboard('));
    const messages = [];
    let displayed = null;
    const context = vm.createContext({
      URLSearchParams,
      fetch: async () => ({ ok: true, json: async () => ({
        request: {
          is_request: false, status: 'confirmed', occurrence_id: 17,
          resource_type: 'pitch', start: '2038-01-10T10:00:00Z',
        },
      }) }),
      document: { querySelectorAll: () => [] },
      announce: (text) => messages.push(text),
      showRequestInCalendar: async (target) => { displayed = target.dataset; },
    });
    vm.runInContext(snippet, context);
    await context.showLinkedBooking('17');
    assert.deepEqual(messages, []);
    assert.equal(displayed.occurrenceId, '17');
});

test('booking request emails include request details and a consistent club layout', () => {
  assert.match(bookingService, /requester\.email AS requester_email/);
  assert.match(bookingService, /'Ressource',\s*trim\(\(string\) \(\$details\['resource_names'\]/);
  assert.match(bookingService, /\['Mannschaft', trim\(\(string\) \(\$details\['team_name'\]/);
  assert.doesNotMatch(bookingService, /destination|purpose|driver_name/);
  assert.match(bookingService, /notifyRequesterOfRequest\(\$details, 'freigegeben'\)/);
  assert.match(bookingService, /notifyRequesterOfRequest\(\$requestDetails, 'freigegeben'\)/);
  assert.match(bookingService, /notifyRequesterOfRequest\(\$details, 'abgelehnt', \$reason\)/);
  assert.match(bookingService, /notifyRequesterOfRequest\(\$details, 'gelöscht'\)/);
  assert.match(bookingNotificationService, /if \(\$email === '' \|\| !\$queueMail\)/);
  assert.doesNotMatch(bookingService, /notifyGroupRequester/);
  assert.match(bookingService, /\$label\['heading'\]/);
  assert.match(bookingNotificationService, /Mailer::header\(\$heading, \$icon\)/);
});

test('editing a booking request does not notify approvers', () => {
  const requestEditMethod = bookingService.slice(
    bookingService.indexOf('public function editPendingRequest('),
    bookingService.indexOf('private function validateBookingInput('),
  );
  // Approvers only hear about a trainer's edit if the original notification is no longer queued.
  assert.match(requestEditMethod, /\$queuedRequestNotifications === \[\] && !\$approve && \$updated !== \[\] && \$actor\['role'\] === 'trainer'\) \{\s*\$mailErrors = \$this->notifyApprovers\('updated'/);
  assert.match(requestEditMethod, /notifyRequesterOfRequest\(\$requestDetails, 'freigegeben'\)/);
});

test('calendar selection tolerates linked requests without a rendered dashboard row', () => {
  const selectRequestRowSource = source.slice(
    source.indexOf('function selectRequestRow('),
    source.indexOf('async function showRequestInCalendar('),
  );
  const context = vm.createContext({ document: { querySelectorAll: () => [] } });
  assert.doesNotThrow(() => {
    vm.runInContext(`${selectRequestRowSource}; selectRequestRow({ dataset: {} });`, context);
  });
});

test('booking-access authentication replaces an existing session with the email recipient', () => {
  const tokenAuthentication = authService.slice(
    authService.indexOf('public function authenticateBookingAccessToken('),
    authService.indexOf('public function logout('),
  );
  assert.match(tokenAuthentication, /loginAfterEmailVerification\(\(int\) \$access\['user_id'\]\)/);
  assert.match(authService, /private function replaceEmailSession\(\?int \$userId, \?string \$passwordHash = null\): void\s*\{[\s\S]*?\$_SESSION = \[\];\s*session_regenerate_id\(true\)/);
  assert.doesNotMatch(tokenAuthentication, /DELETE FROM booking_access_tokens WHERE token_hash/);
  assert.match(application, /'message' => 'Du bist als ' \. \(\$user\['email'\] \?: \$user\['username'\]\)/);
});

test('only staff can attach cabins when approving requests', () => {
  assert.match(bookingService, /Buchungsanfragen können keine Kabinen belegen/);
  assert.match(application, /request-details/);
  assert.match(application, /editablePendingRequest/);
  assert.match(views, /data-allow-cabins=/);
  assert.doesNotMatch(source, /data-request-edit-hidden/);
  assert.match(source, /editingRequest\?\.resource_ids/);
  assert.match(source, /editingRequest\.approve/);
  assert.match(source, /editingRequest\.can_approve/);
  assert.match(source, /Kabinen können nur beim Freigeben zugeordnet werden/);
  assert.match(source, /data-event-approve.*addEventListener\('submit'/);
});

test('cabin choices are available only for staff reviewing pitch requests', () => {
  const renderSource = source.slice(source.indexOf('function renderResourceChoices()'), source.indexOf('function updateBookingFields()'));
  const createElement = () => ({
    children: [], className: '', dataset: {}, classList: { add() {} },
    setAttribute() {},
    append(...children) { this.children.push(...children); },
    replaceChildren() { this.children = []; },
    addEventListener() {},
  });
  const target = createElement();
  const bookingForm = {
    dataset: { allowCabins: 'true' },
    elements: { event_type: { value: 'training' }, resource_mode: { value: 'pitch' } },
  };
  const context = vm.createContext({
    bookingForm, editingBooking: null, editingRequest: null,
    state: { resources: [{ id: 1, type: 'pitch', name: 'Platz' }, { id: 2, type: 'cabin', name: 'Kabine' }] },
    document: { querySelector: () => target, createElement },
    sortCabins: resources => [...resources],
    createSuggestionPicker: input => input,
  });
  vm.runInContext(renderSource, context);
  for (const [request, expected] of [
    [{ can_approve: true, resource_ids: [1] }, true],
    [{ can_approve: false, resource_ids: [1] }, false],
  ]) {
    context.editingRequest = request;
    context.renderResourceChoices();
    assert.equal(target.children.some(child => child.className.includes('cabin-choice-group')), expected);
  }
  context.bookingForm.elements.event_type.value = 'bus';
  context.editingRequest = { can_approve: true, resource_ids: [] };
  context.renderResourceChoices();
  assert.equal(target.children.some(child => child.className.includes('cabin-choice-group')), false);
});

test('pitch suggestions follow the management order for trainers and managers', () => {
  const renderSource = source.slice(source.indexOf('function renderResourceChoices()'), source.indexOf('function updateBookingFields()'));
  const document = {
    createElement() {
      return {
        ownerDocument: document, children: [], className: '', classList: { add() {}, remove() {} }, style: {},
        listeners: {}, setAttribute() {}, focus() {},
        append(...children) { this.children.push(...children); },
        replaceChildren() { this.children = []; },
        addEventListener(type, callback) { this.listeners[type] = callback; },
      };
    },
    querySelector: () => target,
  };
  const target = document.createElement('div');
  const bookingForm = {
    dataset: { allowCabins: 'false' },
    elements: { event_type: { value: 'training' }, resource_mode: { value: 'pitch' } },
  };
  const resources = [
    { id: 2, type: 'pitch', name: 'Platz 2' },
    { id: 3, type: 'cabin', name: 'Kabine 1' },
    { id: 1, type: 'pitch', name: 'Platz 1' },
  ];
  const context = vm.createContext({
    bookingForm, editingBooking: null, editingRequest: null,
    state: { resources }, document, sortCabins, createSuggestionPicker,
  });
  vm.runInContext(renderSource, context);
  for (const role of ['trainer', 'manager']) {
    bookingForm.dataset.userRole = role;
    context.renderResourceChoices();
    const rows = target.children[0].children.find(child => child.className === 'pitch-rows');
    const picker = rows.children[0].children[1];
    picker.children[1].listeners.click();
    assert.equal(picker.children[2].hidden, false);
    assert.deepEqual(picker.children[2].children.map(option => option.textContent), ['Platz 2', 'Platz 1']);
  }
});

test('pitch and cabin rows have accessible trash buttons that remove only their row', () => {
  const renderSource = source.slice(source.indexOf('function renderResourceChoices()'), source.indexOf('function updateBookingFields()'));
  const createElement = () => ({
    children: [], attributes: {}, className: '', classList: { add() {} }, listeners: {},
    setAttribute(name, value) { this.attributes[name] = value; },
    append(...children) { children.forEach(child => { child.parentElement = this; }); this.children.push(...children); },
    replaceChildren() { this.children = []; },
    addEventListener(type, callback) { this.listeners[type] = callback; },
    remove() { this.parentElement.children.splice(this.parentElement.children.indexOf(this), 1); },
  });
  const target = createElement();
  const pitch = { id: 1, type: 'pitch', name: 'Platz 1' };
  const cabin = { id: 2, type: 'cabin', name: 'Kabine 1' };
  const context = vm.createContext({
    bookingForm: {
      dataset: { allowCabins: 'true', userRole: 'manager' },
      elements: { event_type: { value: 'training' }, resource_mode: { value: 'pitch' } },
    },
    editingBooking: { resources: [pitch], resource_ids: [1], cabins_detail: [cabin] },
    editingRequest: null,
    state: { resources: [pitch, cabin] },
    document: { querySelector: () => target, createElement },
    sortCabins, createSuggestionPicker: input => input,
  });
  vm.runInContext(renderSource, context);
  context.renderResourceChoices();
  const pitchRows = target.children[0].children.find(child => child.className === 'pitch-rows');
  const cabinRows = target.children[1].children.find(child => child.className === 'cabin-rows');
  for (const [rows, otherRows, label] of [
    [pitchRows, cabinRows, 'Platz entfernen'],
    [cabinRows, pitchRows, 'Kabine entfernen'],
  ]) {
    const button = rows.children[0].children.at(-1);
    assert.equal(button.type, 'button');
    assert.equal(button.attributes['aria-label'], label);
    assert.equal(button.title, label);
    assert.match(button.innerHTML, /<svg aria-hidden="true"[^>]*>.*<path/);
    button.listeners.click();
    assert.equal(rows.children.length, 0);
    if (label === 'Platz entfernen') assert.equal(otherRows.children.length, 1);
  }
});

test('admin management links stay inside the role-gated settings menu', () => {
  const layoutSource = views.slice(
    views.indexOf('public static function layout('),
    views.indexOf('private static function actionConfirmationDialog('),
  );
  assert.match(
    layoutSource,
    /id="user-menu"[\s\S]*?if \(in_array\(\$user\['role'\], \['admin', 'manager'\], true\)\) \{[\s\S]*?id="settings-menu"[\s\S]*?page=users">Benutzerverwaltung<\/a>[\s\S]*?page=registrations">Registrierungen<\/a>[\s\S]*?\$user\['role'\] === 'admin'[\s\S]*?category=pitch">Plätze<\/a>[\s\S]*?category=bus">Fahrzeuge<\/a>[\s\S]*?category=cabin">Kabinen<\/a>[\s\S]*?page=booking-types">Buchungsarten<\/a>[\s\S]*?page=spielplus">SpielPlus-Import<\/a>[\s\S]*?data-delete-period-open/,
  );
  assert.doesNotMatch(application, /case 'settings':/);
  assert.match(application, /case 'users':\s*\$user = \$this->requireRole\(\['admin'\]\)/);
  assert.match(application, /case 'resources':\s*\$this->requireRole\(\['admin'\]\)/);
});

test('admins can edit user details without changing the username', () => {
  const userUpdateAction = application.slice(
    application.indexOf("case 'user-update':"),
    application.indexOf("case 'user-role':"),
  );
  const userEditForm = views.slice(
    views.indexOf('private static function userEditDialog('),
    views.indexOf('public static function profile('),
  );
  assert.match(userUpdateAction, /\$this->requireRole\(\['admin'\]\)/);
  assert.match(userUpdateAction, /\$this->users->updateDetails\(/);
  assert.match(userService, /public function updateDetails\(/);
  assert.match(userService, /SET email = :email, name = :name/);
  assert.match(userService, /role = :role, status = :status/);
  assert.match(userService, /Der letzte aktive Administrator kann nicht herabgestuft oder deaktiviert werden/);
  assert.match(userEditForm, /self::profileFields\(/);
  const profileFields = views.slice(views.indexOf('private static function profileFields('));
  assert.match(profileFields, /name="name"/);
  assert.doesNotMatch(views, /name="(?:first_name|last_name)"/);
  assert.match(profileFields, /name="email"/);
  assert.match(userEditForm, /name="role"/);
  assert.match(userEditForm, /name="status"/);
  assert.match(userEditForm, /profileFields\(\[\], \$teams, \[\], 'user-edit'\)/);
  assert.match(profileFields, /\$creating\s*\?\s*' name="username"[^']*'\s*:\s*' readonly tabindex="-1"'/);
  assert.match(views, /data-edit-user/);
  assert.match(views, /aria-label="Benutzer ändern" title="Benutzer ändern" data-edit-user/);
  assert.match(views, /aria-label="Passwort ändern" title="Passwort ändern"/);
  assert.match(views, /aria-label="Benutzer löschen" title="Benutzer löschen" data-delete-user/);
  assert.match(views, /user-mobile-name/);
  assert.match(views, /user-mobile-account/);
  assert.match(views, /user-mobile-role-status/);
  assert.match(views, /user-mobile-cell"><span>Name<\/span><span>Mannschaften<\/span>/);
  assert.match(views, /user-mobile-cell"><span>Benutzername<\/span><span>E-Mail<\/span>/);
  assert.match(views, /user-mobile-cell"><span>Rolle<\/span><span>Status<\/span>/);
  assert.match(styles, /\.user-management-table\s*\{[^}]*width:\s*100%[^}]*table-layout:\s*auto/s);
  assert.match(styles, /\.user-management-table thead\s*\{[^}]*display:\s*none/s);
  assert.match(styles, /\.user-management-table tbody \.user-mobile-cell,\s*\.user-management-table tbody \.user-actions-cell\s*\{[^}]*display:\s*block/s);
  assert.match(styles, /\.user-management-table tbody \.user-mobile-cell > div\s*\{[^}]*display:\s*grid/s);
  assert.match(styles, /\.user-row-actions\s*\{[^}]*display:\s*grid/s);
  assert.match(styles, /\.user-row-actions > button\s*\{[^}]*width:\s*100%/);
  assert.match(styles, /\.user-management-table tbody tr\s*\{[^}]*border:\s*1px solid var\(--club-line\)/s);
  assert.match(source, /document\.querySelector\('#user-edit-dialog'\)[\s\S]*?userEditDialog\.showModal\(\)/);
  assert.match(source, /nameField\.value = button\.dataset\.userName/);
});

test('user editor locks unavailable status and the signed-in administrator role', () => {
  const snippet = source.slice(
    source.indexOf("  const userEditDialog = document.querySelector('#user-edit-dialog');"),
    source.indexOf("  const resourceOptions = [...document.querySelectorAll('[data-calendar-resource]')];"),
  );
  const fields = Object.fromEntries([
    '[name="id"]', '[name="name"]', '[name="email"]', '[name="booking_notifications_enabled"]',
    '[name="is_beta_user"]',
    '#user-edit-username', '[name="role"]',
  ].map(key => [key, { value: '', focus() {} }]));
  const options = ['active', 'invited', 'inactive'].map(value => ({ value, hidden: false, disabled: false }));
  fields['[name="status"]'] = { value: '', querySelectorAll: () => options };
  fields['#user-edit-locked-role'] = { value: '', disabled: true };
  fields['#user-edit-locked-status'] = { value: '', disabled: true };
  fields['#user-edit-self-role-hint'] = { hidden: true };
  fields['#user-edit-self-status-hint'] = { hidden: true };
  fields['#user-edit-password-status-hint'] = { hidden: true };
  const listeners = [];
  const scenarios = [
    { self: 'true', status: 'active', password: 'true', statusLocked: true },
    { self: 'false', status: 'active', password: 'true', statusLocked: false },
    { self: 'false', status: 'inactive', password: 'false', statusLocked: true },
    { self: 'false', status: 'invited', password: 'false', statusLocked: false },
    { self: 'true', status: 'active', password: 'true', statusLocked: true },
  ];
  const buttons = scenarios.map(({ self, status, password }, index) => ({
    dataset: { userId: '1', userName: 'Name', userEmail: '',
      userUsername: 'user', userRole: 'admin', userStatus: status, userSelf: self, userHasPassword: password,
      userTeamIds: '[2,3]', userBookingNotifications: 'false', userBeta: index % 2 === 0 ? 'true' : 'false' },
    addEventListener: (_, listener) => listeners.push(listener),
  }));
  const dialog = { showModal() {} };
  const teams = [{ value: '1', checked: true }, { value: '2', checked: false }, { value: '3', checked: false }];
  const form = { querySelector: key => fields[key], querySelectorAll: () => teams };
  const document = {
    querySelector: key => key === '#user-edit-dialog' ? dialog : form,
    querySelectorAll: () => buttons,
  };
  const userTeamPicker = {
    setSelected: ids => teams.forEach(team => { team.checked = ids.includes(team.value); }),
  };
  vm.runInNewContext(snippet, { document, userTeamPicker });
  listeners.forEach((listener, index) => {
    listener();
    assert.deepEqual(teams.map(team => team.checked), [false, true, true]);
    assert.equal(fields['[name="booking_notifications_enabled"]'].checked, false);
    assert.equal(fields['[name="is_beta_user"]'].checked, index % 2 === 0);
    const scenario = scenarios[index];
    assert.equal(fields['[name="status"]'].disabled, scenario.statusLocked);
    assert.equal(fields['#user-edit-locked-status'].disabled, !scenario.statusLocked);
    assert.equal(fields['#user-edit-locked-status'].value, scenario.status);
    assert.equal(fields['[name="status"]'].value, scenario.status);
    assert.equal(fields['[name="role"]'].disabled, scenario.self === 'true');
    assert.equal(fields['#user-edit-locked-role'].disabled, scenario.self !== 'true');
    assert.equal(fields['#user-edit-locked-role'].value, 'admin');
    assert.equal(fields['#user-edit-self-status-hint'].hidden, scenario.self !== 'true');
    assert.equal(fields['#user-edit-self-role-hint'].hidden, scenario.self !== 'true');
    assert.equal(fields['#user-edit-password-status-hint'].hidden, scenario.password !== 'false' || scenario.status !== 'inactive');
  });
});

test('login view includes a button to return to the calendar', () => {
  const loginView = views.slice(
    views.indexOf('public static function login('),
    views.indexOf('public static function dashboard('),
  );
  assert.match(loginView, /<a class="btn btn-outline-secondary w-100 mt-2" href="\/">Zurück<\/a>/);
});

test('hidden rejection action is not forced visible by a display utility', () => {
  const rejectForm = views.match(/<form method="post" action="\/\?action=booking-reject"([^>]*)data-event-reject[^>]*hidden>/);
  assert.ok(rejectForm);
  assert.doesNotMatch(rejectForm[1], /\bclass="[^"]*\bd-flex\b/);
});

test('rejecting a booking request requires confirmation', () => {
  assert.match(views, /id="action-confirm-dialog"[\s\S]*data-confirm-title[\s\S]*data-confirm-message[\s\S]*data-confirm-reason-wrap[\s\S]*data-confirm-submit/);
  assert.equal([...views.matchAll(/action="\/\?action=booking-reject"[^>]*data-confirm-action="reject"/g)].length, 2);
  assert.equal([...views.matchAll(/<input type="hidden" name="reason" value=""/g)].length, 2);
  assert.match(source, /document\.addEventListener\('submit', async \(event\) => \{\s*const form = event\.target\.closest\('form\[data-confirm-action\], form\[data-spielplus-approval\]'\)/);
  assert.match(source, /actionConfirmDialog\.showModal\(\)/);
  assert.match(source, /reasonInput\.required = rejecting/);
  assert.match(source, /const reason = reasonInput\.value\.trim\(\)/);
  assert.match(source, /reasonField\.value = reason/);
  assert.match(source, /actionConfirmDialog\.querySelector\('\[data-confirm-submit\]'\)[\s\S]*?form\.requestSubmit\(\)/);
  assert.match(bookingService, /public function reject\(array \$assignmentIds, array \$actor, string \$reason\)/);
  assert.match(bookingService, /Bitte gib eine Begründung für die Ablehnung an/);
  assert.doesNotMatch(source, /window\.confirm/);
});

test('request overview sorts by submission time and colors statuses', () => {
  assert.match(bookingService, /ORDER BY MAX\(g\.created_at\) DESC, g\.id DESC/);
  assert.match(views, /'confirmed', 'approved' => \['request-status-confirmed'/);
  assert.match(views, /'rejected' => \['request-status-rejected'/);
  assert.match(views, /default => \['request-status-open'/);
  assert.match(styles, /\.request-status-open\s*\{[^}]*background:\s*#e9ecef;[^}]*color:\s*#495057;/s);
  assert.match(styles, /\.request-status-confirmed\s*\{[^}]*background:\s*#d1e7dd;[^}]*color:\s*#0f5132;/s);
  assert.match(styles, /\.request-status-rejected\s*\{[^}]*background:\s*#f8d7da;[^}]*color:\s*#842029;/s);
});

test('deleting a booking or cabin requires custom confirmation after choosing series scope', () => {
  assert.equal([...views.matchAll(/data-cancel-form data-confirm-action="delete"/g)].length, 1);
  assert.equal([...views.matchAll(/data-cancel-cabin-form data-confirm-action="delete"/g)].length, 1);
  assert.match(views, /action="\/\?action=booking-delete" data-confirm-action="delete"/);
  assert.match(source, /form\.dataset\.scopeConfirmed !== 'true'[\s\S]*?requestRecurrenceScope\('delete', form\)/);
  assert.doesNotMatch(source, /Möchten Sie diese Kabinenbelegung wirklich löschen\?/);
  assert.match(source, /Möchten Sie diese Buchung wirklich löschen\?/);
});

test('booking deletion and trainer cancellation use distinct wording', () => {
  assert.match(views, />Löschen<\/button>/);
  assert.match(views, /data-cancel-cabin-form[\s\S]*?<button class="btn btn-outline-danger" type="submit">Löschen<\/button>/);
  assert.match(views, /data-own-cancel-form[\s\S]*?<button class="btn btn-outline-danger" type="submit">Stornieren<\/button>/);
  assert.match(application, /Die Buchung wurde gelöscht/);
  assert.match(application, /Die Kabinenbelegung wurde gelöscht/);
  assert.match(application, /Die Buchung wurde storniert/);
  assert.match(source, /action === 'edit' \? 'Änderung' : 'Löschung'/);
  assert.match(source, /Buchung stornieren\?/);
  assert.match(source, /Die Buchung wird sofort storniert/);
  assert.match(bookingService, /'cancelled' => \['subject' => 'Bestätigte Buchung storniert'/);
});

test('booking type removal requires confirmation and preserves types used by bookings', () => {
  assert.match(views, /action="\/\?action=booking-type-remove" data-confirm-action="delete"/);
  assert.match(source, /form\.action\.includes\('booking-type-remove'\)/);
  assert.match(source, /Bei vorhandenen Terminen wird die Buchungsart archiviert/);
  assert.match(bookingTypesService, /SELECT 1 FROM booking_occurrences WHERE event_type = :code LIMIT 1/);
  assert.match(bookingTypesService, /UPDATE booking_types SET is_active = 0 WHERE code = :code/);
});

test('vehicle details retain the title and both dates without removed fields', () => {
  const ui = setup();
  ui.show({
    ...pitch, event_type: 'bus', title: 'Auswärtsfahrt', team_name: null,
    display_title: 'Auswärtsfahrt', destination: 'Berlin', purpose: 'Turnier', driver_name: 'Max',
    end: '2026-10-26T09:00:00Z',
  });
  assert.equal(ui.text('title'), 'Auswärtsfahrt');
  assert.doesNotMatch(views, /data-event-destination|data-event-purpose|data-event-driver/);
  assert.doesNotMatch(source, /event\.destination|event\.purpose|event\.driver_name/);
  assert.equal(ui.text('date'), '24.10.2026 – 26.10.2026');
  assert.equal(ui.text('time'), '15:00–10:00 Uhr');
  assert.equal(ui.text('resource-label'), 'Fahrzeug');
  assert.equal(ui.hidden('type'), true);
  assert.ok(ui.busFields.every(field => !field.hidden));
  assert.ok(ui.pitchFields.every(field => field.hidden));
  assert.equal(ui.hidden('notes-field'), false);
  ui.show({
    ...pitch, destination: '', purpose: null, driver_name: '  ', private_notes: null,
  });
  assert.equal(ui.hidden('notes-field'), true);
  assert.ok(ui.busFields.every(field => field.hidden));
});

test('cabin calendar details always show the booking type', () => {
  const ui = setup();
  ui.setResourceType('cabin');
  ui.show({ ...pitch, event_type: 'bus', resource_type: 'cabin', resource_name: 'Kabine 1' });
  assert.equal(ui.text('type'), 'Fahrzeug');
  assert.equal(ui.hidden('type'), false);
  assert.equal(ui.text('resource-label'), 'Kabine');
});

test('cabin calendar downloads a PDF with the cabin print layout', () => {
  const printStyles = styles.slice(styles.indexOf('@media print'));
  assert.match(views, /id="calendar-print"[^>]*aria-label="Kabinenbelegung als PDF herunterladen"[^>]*hidden><svg/);
  assert.match(views, /\$printButton = \$user !== null[\s\S]*?id="calendar-print"[\s\S]*?: '';/);
  assert.match(views, /\$printView = \$user !== null[\s\S]*?data-calendar-print-view[\s\S]*?: '';/);
  assert.ok(views.includes('data-calendar-print-days'));
  assert.doesNotMatch(views.slice(views.indexOf('data-calendar-print-view'), views.indexOf('</section>', views.indexOf('data-calendar-print-view'))), /<table/);
  assert.match(views, /class="calendar-print-heading"><img class="calendar-print-logo" src="\/assets\/images\/vfl-fussball-logo-print\.png"[^>]*><span>Kabinenbelegung<\/span><\/h1>/);
  assert.ok(readFileSync(new URL('../www/assets/images/vfl-fussball-logo-print.png', import.meta.url)).byteLength > 0);
  assert.match(source, /printButton\.hidden = state\.resourceType !== 'cabin'/);
  assert.match(source, /state\.resourceType === 'cabin' && Boolean\(printButton\)/);
  assert.match(source, /data-calendar-print[\s\S]*?pdf: 'cabin-calendar'[\s\S]*?start: start\.toISOString\(\)[\s\S]*?end: end\.toISOString\(\)/);
  assert.doesNotMatch(source, /data-calendar-print[^\n]*window\.print\(\)/);
  assert.match(application, /sendCabinCalendarPdf\(\)[\s\S]*?CabinCalendarPdf::render\(\$events, \$format, \$start, \$end\)/);
  assert.match(views, /data-cabin-pdf-format="standard"[\s\S]*data-cabin-pdf-format="tournament"/);
  assert.match(source, /format: button\.dataset\.cabinPdfFormat/);
  assert.ok(application.includes("header('Content-Type: application/pdf')"));
  assert.match(cabinPdf, /extension_loaded\('gd'\)/);
  assert.match(cabinPdf, /new Mpdf\(\[/);
  assert.match(cabinPdf, /\$page->OutputBinaryData\(\)/);
  assert.match(cabinPdf, /return \[\$cabin, \$period, \$title, \$type\]/);
  assert.match(cabinPdf, /bookingValues\(\$booking, false\)/);
  assert.doesNotMatch(cabinPdf, /drawCabinHeading|CABIN_HEADING_HEIGHT/);
  assert.match(source, /function renderPrintCabinTable\(\)[\s\S]*?event\.resource_name[\s\S]*?bookingDisplayTitle\(event/);
  assert.doesNotMatch(printCabinTableSource, /event\.status/);
  assert.match(printCabinTableSource, /weekday: 'long'/);
  assert.match(printCabinTableSource, /calendar-print-day[\s\S]*?calendar-print-date/);
  assert.doesNotMatch(printCabinTableSource, /createElement\('thead'\)/);
  assert.match(styles, /\.calendar-actions-menu > summary,\s*\.booking-create-menu > summary,\s*\.calendar-print-button\s*\{[^}]*width: 2\.35rem;[^}]*height: 2\.35rem;/);
  assert.match(styles, /@media print[\s\S]*?\.calendar-print-view\s*\{\s*display: block !important/);
  assert.match(styles, /@page\s*\{\s*size: portrait;/);
  assert.match(styles, /\.calendar-print-day\s*\{\s*margin-top:/);
  assert.match(styles, /\.calendar-print-logo\s*\{\s*display: block;[\s\S]*?width: 2\.15in/);
  assert.match(styles, /\.calendar-print-heading\s*\{[^}]*flex: 0 0 100%;[^}]*width: 100%;[^}]*background: #fff/);
  assert.match(styles, /body\.print-cabin-calendar \.calendar-print-heading\s*\{[^}]*justify-content: space-between/);
  assert.match(styles, /body\.print-cabin-calendar \.calendar-navigation\s*\{\s*display: none !important;/);
  assert.doesNotMatch(styles, /calendar-print-cabin-group/);
  assert.doesNotMatch(printCabinTableSource, /appendCabinRow|calendar-print-cabin-group/);
  assert.match(printCabinTableSource, /for \(const width of \['18%', '18%', '44%', '20%'\]\)/);
  assert.match(styles, /calendar-print-table tr\.calendar-print-cabin-separator td\s*\{[^}]*border-top: 1px solid #555 !important[^}]*padding-top: \.45rem/);
  assert.match(cabinPdf, /drawCabinSeparator/);
  assert.match(cabinPdf, /CABIN_SEPARATOR_HEIGHT = 12/);
  assert.doesNotMatch(printStyles, /background-image:\s*linear-gradient/);
  assert.doesNotMatch(printStyles, /border-bottom:\s*1px solid var\(--club-line\)/);
  assert.match(printStyles, /\.calendar-print-table th,\s*body\.print-cabin-calendar \.calendar-print-table td\s*\{[^}]*border: 0 !important/);
  assert.match(printStyles, /body\.print-cabin-calendar \.calendar-print-table tr\s*\{[^}]*border: 0 !important/);
  assert.match(printCabinTableSource, /for \(const value of \[\s*isNewCabin \? cabin : '',\s*period,/);
});

test('cabin print table lists each cabin once per section and groups by date', () => {
  const table = setupPrintCabinTable([
    {
      start: '2026-11-25T08:00:00Z', end: '2026-11-25T09:00:00Z', resource_name: 'Kabine 1',
      event_type: 'training', event_type_name: 'Training', team_name: 'U13', title: 'Training', status: 'confirmed',
    },
    {
      start: '2026-11-24T22:30:00Z', end: '2026-11-25T00:15:00Z', resource_name: 'Kabine 2',
      event_type: 'match', event_type_name: 'Spiel', team_name: null, title: 'Übernachtung', status: 'pending',
    },
    {
      start: '2026-11-24T13:00:00Z', end: '2026-11-24T14:30:00Z', resource_name: 'Kabine 2',
      event_type: 'match', event_type_name: 'Spiel', team_name: 'U17', title: 'Heimspiel', cabin_label: 'Heim', status: 'confirmed',
    },
    {
      start: '2026-11-24T15:00:00Z', end: '2026-11-24T16:00:00Z', resource_name: 'Kabine 1',
      event_type: 'training', event_type_name: 'Training', team_name: 'U19', title: 'Training', status: 'confirmed',
    },
  ]);
  table.render();
  assert.deepEqual(table.days(), [
    {
      heading: 'Dienstag, 24.11.2026',
      tableChildren: ['colgroup', 'tbody'],
      tableLayout: 'fixed',
      columnWidths: ['18%', '18%', '44%', '20%'],
      separatorRows: [1],
      rows: [
        ['Kabine 1', '16:00–17:00', 'U19\nTraining', 'Training'],
        ['Kabine 2', '14:00–15:30', 'U17\nHeimspiel – Heim', 'Spiel'],
        ['', 'Dienstag, 24.11.2026 23:30 – Mittwoch, 25.11.2026 01:15', 'Übernachtung', 'Spiel'],
      ],
    },
    {
      heading: 'Mittwoch, 25.11.2026',
      tableChildren: ['colgroup', 'tbody'],
      tableLayout: 'fixed',
      columnWidths: ['18%', '18%', '44%', '20%'],
      separatorRows: [],
      rows: [
        ['Kabine 1', '09:00–10:00', 'U13\nTraining', 'Training'],
      ],
    },
  ]);

  const emptyTable = setupPrintCabinTable([]);
  emptyTable.render();
  assert.equal(emptyTable.emptyMessage(), 'Keine Kabinenbelegungen im gewählten Zeitraum.');
});

test('weekly series show interval, weekdays and the end date', () => {
  const ui = setup();
  ui.show({
    ...pitch,
    recurrence_rule: { frequency: 'weekly', interval: 2, weekdays: ['MO', 'WE'], limit_type: 'until', until: '2027-03-31' },
  });
  assert.equal(ui.text('recurrence'), 'Alle 2 Wochen · Mo, Mi · bis 31.03.2027');
});

test('all recurrence frequencies display count limits and intervals', () => {
  const ui = setup();
  for (const [frequency, label, unit] of [
    ['daily', 'Täglich', 'Tage'], ['weekly', 'Wöchentlich', 'Wochen'],
    ['monthly', 'Monatlich', 'Monate'], ['yearly', 'Jährlich', 'Jahre'],
  ]) {
    for (const interval of [1, 3]) {
      ui.show({ ...pitch, recurrence_rule: { frequency, interval, limit_type: 'count', count: 10 } });
      assert.equal(ui.text('recurrence'), `${interval === 1 ? label : `Alle 3 ${unit}`} · 10 Termine`);
    }
  }
  ui.show({ ...pitch, cabins: null, recurrence_rule: null });
  assert.equal(ui.text('recurrence'), 'Keine');
  assert.equal(ui.text('cabins'), 'Keine Kabine');
});
