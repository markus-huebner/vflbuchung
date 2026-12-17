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
  let selecting = false;
  const options = values.map((value) => {
    const option = document.createElement('button');
    option.type = 'button';
    option.className = 'suggestion-picker-option';
    option.textContent = value;
    option.setAttribute('role', 'menuitemradio');
    option.addEventListener('mousedown', keepFocus);
    option.addEventListener('click', () => {
      selecting = true;
      input.value = value;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      selecting = false;
      close();
      (input.readOnly ? trigger : input).focus();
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
  function setExpanded(expanded) {
    trigger.setAttribute('aria-expanded', String(expanded));
    input.setAttribute('aria-expanded', String(expanded));
  }
  function visibleOptions() {
    return options.filter((option) => !option.hidden);
  }
  function filter(query = '') {
    const needle = query.trim().toLocaleLowerCase('de');
    options.forEach((option) => {
      option.hidden = needle !== '' && !option.textContent.toLocaleLowerCase('de').includes(needle);
    });
    return visibleOptions().length;
  }
  // Opens the list upwards when the viewport or a clipping/scrolling ancestor
  // (e.g. the dialog body) leaves too little room below the field.
  function place() {
    menu.classList.remove('is-above');
    menu.style.maxHeight = '';
    if (typeof wrapper.getBoundingClientRect !== 'function') return;
    const view = document.defaultView;
    let top = 0;
    let bottom = view?.innerHeight ?? Infinity;
    for (let node = wrapper.parentElement; node; node = node.parentElement) {
      const style = view?.getComputedStyle(node);
      if (style && /auto|scroll|hidden|clip/.test(`${style.overflowX} ${style.overflowY}`)) {
        const rect = node.getBoundingClientRect();
        top = Math.max(top, rect.top);
        bottom = Math.min(bottom, rect.bottom);
      }
    }
    const field = wrapper.getBoundingClientRect();
    const gap = 8;
    const below = bottom - field.bottom - gap;
    const above = field.top - top - gap;
    const height = menu.offsetHeight;
    const up = height > below && above > below;
    menu.classList.toggle('is-above', up);
    const space = up ? above : below;
    if (height > space) menu.style.maxHeight = `${Math.max(space, 96)}px`;
  }
  function close(restoreFocus = false) {
    menu.hidden = true;
    setExpanded(false);
    if (restoreFocus) trigger.focus();
  }
  function open({ focusOption = true } = {}) {
    filter();
    options.forEach((option) => option.setAttribute('aria-checked', String(option.textContent === input.value)));
    menu.hidden = false;
    setExpanded(true);
    place();
    if (focusOption) (options.find((option) => option.textContent === input.value) || options[0])?.focus();
  }
  input.setAttribute('aria-controls', id);
  input.setAttribute('aria-expanded', 'false');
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
  // Tapping the field opens the list too. Editable fields keep the caret so
  // free text can still be typed; read-only fields behave like the trigger.
  // Read-only fields act like a select: no caret and no focus on the text
  // field itself (which would show the iOS keyboard accessory bar).
  input.addEventListener('mousedown', (event) => {
    if (input.readOnly) event.preventDefault();
  });
  input.addEventListener('click', () => {
    if (input.readOnly) {
      if (menu.hidden) open();
      else close();
    } else if (menu.hidden) {
      open({ focusOption: false });
    }
  });
  input.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowDown') return;
    event.preventDefault();
    if (menu.hidden) open();
    else visibleOptions()[0]?.focus();
  });
  input.addEventListener('input', () => {
    if (selecting || input.readOnly) return;
    if (filter(input.value) > 0) {
      menu.hidden = false;
      setExpanded(true);
      place();
    } else {
      close();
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
    const visible = visibleOptions();
    const current = visible.indexOf(event.target);
    if (current < 0) return;
    let next;
    if (event.key === 'ArrowDown') next = Math.min(current + 1, visible.length - 1);
    else if (event.key === 'ArrowUp') next = Math.max(current - 1, 0);
    else if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = visible.length - 1;
    else return;
    event.preventDefault();
    visible[next].focus();
  });
  wrapper.append(input, trigger, menu);
  return wrapper;
}
