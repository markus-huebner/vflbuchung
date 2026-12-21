export function initSystemSettings(root = document, browser = window) {
  for (const form of root.querySelectorAll('[data-system-settings-form]')) {
    const dialog = form.closest('dialog');
    const opener = root.querySelector(`[data-system-settings-open="${dialog.id}"]`);
    const close = form.querySelector('[data-system-settings-close]');
    const test = form.querySelector('[data-system-settings-test]');
    const result = form.querySelector('[data-system-settings-result]');
    let busy = false;

    opener.addEventListener('click', () => dialog.showModal());
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', (event) => {
      if (busy) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
      form.reset();
      result.hidden = true;
      result.textContent = '';
    });
    form.addEventListener('input', () => { result.hidden = true; });
    form.addEventListener('change', () => { result.hidden = true; });

    async function send(url, save) {
      if (busy || !form.reportValidity()) return;
      const body = new FormData(form);
      busy = true;
      const controls = [...form.elements].filter((element) => !element.disabled);
      controls.forEach((element) => { element.disabled = true; });
      result.hidden = false;
      result.className = 'alert alert-info';
      result.textContent = save ? 'Einstellungen werden gespeichert …' : 'Einstellungen werden geprüft …';
      try {
        const response = await browser.fetch(url, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || data.success !== true) {
          throw new Error(data.error || 'Die Anfrage ist fehlgeschlagen.');
        }
        if (save) {
          for (const element of form.elements) {
            if (element.type === 'password') {
              element.value = '';
              element.defaultValue = '';
            } else if (element.name && Object.hasOwn(data.values, element.name)) {
              element.value = data.values[element.name];
              if (element.tagName === 'SELECT') {
                for (const option of element.options) option.defaultSelected = option.selected;
              } else {
                element.defaultValue = element.value;
              }
            }
          }
        }
        result.className = 'alert alert-success';
        result.textContent = data.message;
      } catch (error) {
        result.className = 'alert alert-danger';
        result.textContent = error.message || 'Die Anfrage ist fehlgeschlagen.';
      } finally {
        controls.forEach((element) => { element.disabled = false; });
        busy = false;
      }
    }

    test.addEventListener('click', () => send(form.dataset.testUrl, false));
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      send(form.action, true);
    });
  }
}
