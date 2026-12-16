export function createSuggestionPicker(input, values, { id, label }) {
  const document = input.ownerDocument;
  const wrapper = document.createElement('div');
  wrapper.className = 'suggestion-input-wrap';
  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.className = 'suggestion-picker-trigger';
  trigger.setAttribute('aria-label', label);
  trigger.setAttribute('aria-haspopup', 'menu');
  trigger.setAttribute('aria-expanded', 'false');
  trigger.setAttribute('aria-controls', id);
  const icon = document.createElement('span');
  icon.className = 'suggestion-picker-arrow';
  icon.setAttribute('aria-hidden', 'true');
  trigger.append(icon);
  const menu = document.createElement('div');
  menu.id = id;
  menu.className = 'suggestion-picker-menu';
  menu.setAttribute('role', 'menu');
  menu.setAttribute('aria-label', label);
  menu.hidden = true;
  const options = values.map((value) => {
    const option = document.createElement('button');
    option.type = 'button';
    option.className = 'suggestion-picker-option';
    option.textContent = value;
    option.setAttribute('role', 'menuitemradio');
    option.addEventListener('mousedown', keepFocus);
    option.addEventListener('click', () => {
      input.value = value;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      close();
      input.focus();
    });
    menu.append(option);
    return option;
  });
  if (options.length === 0) {
    const empty = document.createElement('span');
    empty.className = 'suggestion-picker-empty';
    empty.textContent = 'Keine Vorschläge vorhanden.';
    menu.append(empty);
  }
  // iOS Safari does not focus tapped buttons, so the focused option would blur
  // with relatedTarget null and close the menu before the click is delivered.
  function keepFocus(event) {
    event.preventDefault();
  }
  function close(restoreFocus = false) {
    menu.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
    if (restoreFocus) trigger.focus();
  }
  function open() {
    options.forEach((option) => option.setAttribute('aria-checked', String(option.textContent === input.value)));
    menu.hidden = false;
    trigger.setAttribute('aria-expanded', 'true');
    (options.find((option) => option.textContent === input.value) || options[0])?.focus();
  }
  trigger.addEventListener('mousedown', keepFocus);
  trigger.addEventListener('click', () => {
    if (menu.hidden) open();
    else close();
  });
  trigger.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' && menu.hidden) {
      event.preventDefault();
      open();
    }
  });
  wrapper.addEventListener('focusout', (event) => {
    if (!wrapper.contains(event.relatedTarget)) close();
  });
  wrapper.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !menu.hidden) {
      event.preventDefault();
      close(true);
    }
  });
  menu.addEventListener('keydown', (event) => {
    const current = options.indexOf(event.target);
    if (current < 0) return;
    let next;
    if (event.key === 'ArrowDown') next = Math.min(current + 1, options.length - 1);
    else if (event.key === 'ArrowUp') next = Math.max(current - 1, 0);
    else if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = options.length - 1;
    else return;
    event.preventDefault();
    options[next].focus();
  });
  wrapper.append(input, trigger, menu);
  return wrapper;
}
