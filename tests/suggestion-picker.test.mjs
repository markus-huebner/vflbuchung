import assert from 'node:assert/strict';
import test from 'node:test';
import { createSuggestionPicker } from '../www/htdocs/assets/js/suggestion-picker.mjs';

class Element extends EventTarget {
  constructor(document) {
    super();
    this.ownerDocument = document;
    this.children = [];
    this.attributes = new Map();
    this.value = '';
    this.style = {};
    const classes = new Set();
    this.classList = {
      remove: (name) => classes.delete(name),
      toggle: (name, force) => (force ? classes.add(name) : classes.delete(name), force),
      contains: (name) => classes.has(name),
    };
  }
  append(...children) { this.children.push(...children); }
  setAttribute(name, value) { this.attributes.set(name, String(value)); }
  getAttribute(name) { return this.attributes.get(name) ?? null; }
  contains(element) { return this === element || this.children.some(child => child.contains(element)); }
  focus() { this.ownerDocument.activeElement = this; }
}

function fixture(values, initial = '') {
  const document = { createElement: () => new Element(document) };
  const input = new Element(document);
  input.value = initial;
  const wrapper = createSuggestionPicker(input, values, { id: 'choices', label: 'Vorschläge auswählen' });
  const [, trigger, menu] = wrapper.children;
  return { document, input, wrapper, trigger, menu };
}

function keyEvent(key, target) {
  const event = new Event('keydown', { cancelable: true });
  Object.defineProperties(event, { key: { value: key }, target: { value: target } });
  return event;
}

test('opens the trailing button with the selected suggestion and supports keyboard navigation', () => {
  const { input, trigger, menu, document, wrapper } = fixture(['Heim', 'Gast'], 'Heim');
  trigger.dispatchEvent(new Event('click'));
  assert.equal(trigger.getAttribute('aria-expanded'), 'true');
  assert.equal(menu.hidden, false);
  assert.equal(document.activeElement, menu.children[0]);
  assert.equal(menu.children[0].getAttribute('aria-checked'), 'true');
  menu.dispatchEvent(keyEvent('ArrowDown', document.activeElement));
  assert.equal(document.activeElement, menu.children[1]);
  wrapper.dispatchEvent(keyEvent('Escape', document.activeElement));
  assert.equal(menu.hidden, true);
  assert.equal(document.activeElement, trigger);
  assert.equal(input.value, 'Heim');
});

test('selection updates the free text input and emits input and change', () => {
  const { input, trigger, menu, document } = fixture(['Heim', 'Gast'], 'Verein');
  const events = [];
  input.addEventListener('input', () => events.push('input'));
  input.addEventListener('change', () => events.push('change'));
  trigger.dispatchEvent(new Event('click'));
  menu.children[1].dispatchEvent(new Event('click'));
  assert.equal(input.value, 'Gast');
  assert.deepEqual(events, ['input', 'change']);
  assert.equal(menu.hidden, true);
  assert.equal(document.activeElement, input);
  input.value = 'Verein';
  assert.equal(input.value, 'Verein');
});

test('tapping an option keeps focus inside so the menu stays open until the click (iOS Safari)', () => {
  const { input, trigger, menu, wrapper } = fixture(['Platz 1', 'Platz 2']);
  trigger.dispatchEvent(new Event('click'));
  const option = menu.children[1];
  const mousedown = new Event('mousedown', { cancelable: true });
  option.dispatchEvent(mousedown);
  assert.equal(mousedown.defaultPrevented, true);
  if (!mousedown.defaultPrevented) {
    const blur = new Event('focusout');
    Object.defineProperty(blur, 'relatedTarget', { value: null });
    wrapper.dispatchEvent(blur);
  }
  assert.equal(menu.hidden, false);
  option.dispatchEvent(new Event('click'));
  assert.equal(input.value, 'Platz 2');
  const triggerMousedown = new Event('mousedown', { cancelable: true });
  trigger.dispatchEvent(triggerMousedown);
  assert.equal(triggerMousedown.defaultPrevented, true);
});

test('tapping an editable field opens the list without stealing focus and typing filters it', () => {
  const { input, menu, document } = fixture(['Platz 1', 'Platz 2', 'Kunstrasen']);
  input.focus();
  input.dispatchEvent(new Event('click'));
  assert.equal(menu.hidden, false);
  assert.equal(input.getAttribute('aria-expanded'), 'true');
  assert.equal(document.activeElement, input);
  input.value = 'kunst';
  input.dispatchEvent(new Event('input'));
  assert.deepEqual(menu.children.map(option => Boolean(option.hidden)), [true, true, false]);
  assert.equal(menu.hidden, false);
  input.value = 'Trainingsplatz West';
  input.dispatchEvent(new Event('input'));
  assert.equal(menu.hidden, true);
  assert.equal(input.value, 'Trainingsplatz West');
  input.dispatchEvent(new Event('click'));
  assert.equal(menu.hidden, false);
  assert.ok(menu.children.every(option => !option.hidden));
  menu.children[2].dispatchEvent(new Event('click'));
  assert.equal(input.value, 'Kunstrasen');
  assert.equal(menu.hidden, true);
});

test('tapping a read-only field toggles the list like the arrow', () => {
  const { input, menu, document } = fixture(['Platz 1', 'Platz 2'], 'Platz 2');
  input.readOnly = true;
  const mousedown = new Event('mousedown', { cancelable: true });
  input.dispatchEvent(mousedown);
  assert.equal(mousedown.defaultPrevented, true);
  input.dispatchEvent(new Event('click'));
  assert.equal(menu.hidden, false);
  assert.equal(document.activeElement, menu.children[1]);
  input.dispatchEvent(new Event('click'));
  assert.equal(menu.hidden, true);
  input.dispatchEvent(new Event('click'));
  menu.children[0].dispatchEvent(new Event('click'));
  assert.equal(input.value, 'Platz 1');
  assert.notEqual(document.activeElement, input);
});

test('an empty suggestion list remains usable and focus leaving closes the menu', () => {
  const { trigger, menu, wrapper } = fixture([]);
  trigger.dispatchEvent(new Event('click'));
  assert.equal(menu.children[0].textContent, 'Keine Vorschläge vorhanden.');
  const event = new Event('focusout');
  Object.defineProperty(event, 'relatedTarget', { value: null });
  wrapper.dispatchEvent(event);
  assert.equal(menu.hidden, true);
  assert.equal(trigger.getAttribute('aria-expanded'), 'false');
});

test('opens upwards when there is not enough room below the field', () => {
  const { document, input, wrapper, trigger, menu } = fixture(['Heim', 'Gast']);
  const dialogBody = new Element(document);
  dialogBody.getBoundingClientRect = () => ({ top: 100, bottom: 700 });
  wrapper.parentElement = dialogBody;
  document.defaultView = {
    innerHeight: 800,
    getComputedStyle: (node) => (node === dialogBody
      ? { overflowX: 'hidden', overflowY: 'auto' } : { overflowX: 'visible', overflowY: 'visible' }),
  };
  menu.offsetHeight = 200;
  wrapper.getBoundingClientRect = () => ({ top: 600, bottom: 640 });
  trigger.dispatchEvent(new Event('click'));
  assert.equal(menu.classList.contains('is-above'), true);
  assert.equal(menu.style.maxHeight, '');
  trigger.dispatchEvent(new Event('click'));
  wrapper.getBoundingClientRect = () => ({ top: 200, bottom: 240 });
  input.dispatchEvent(new Event('click'));
  assert.equal(menu.classList.contains('is-above'), false);
  trigger.dispatchEvent(new Event('click'));
  wrapper.getBoundingClientRect = () => ({ top: 230, bottom: 270 });
  menu.offsetHeight = 500;
  trigger.dispatchEvent(new Event('click'));
  assert.equal(menu.classList.contains('is-above'), false);
  assert.equal(menu.style.maxHeight, '422px');
});
