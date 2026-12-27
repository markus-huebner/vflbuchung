export function initPushDevices(document, window, app, onRemoved) {
  const section = document.querySelector('[data-push-devices]');
  if (!section) return { refresh() {}, setCurrent() {} };
  const list = section.querySelector('[data-push-devices-list]');
  const status = section.querySelector('[data-push-devices-status]');
  const refreshButton = section.querySelector('[data-push-devices-refresh]');
  let devices = [];
  let currentId = null;
  let sequence = 0;

  const render = () => {
    list.replaceChildren();
    for (const device of devices) {
      const item = document.createElement('li');
      item.className = 'list-group-item';
      const label = document.createElement('div');
      const current = device.id === currentId ? ' · Dieses Gerät' : '';
      label.textContent = `${device.label} (Nr. ${device.id})${current}`;
      const date = document.createElement('div');
      date.className = 'form-text';
      date.textContent = device.registered_at
        ? `Registriert: ${new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Berlin' }).format(new Date(device.registered_at))}`
        : 'Registrierungsdatum unbekannt';
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'btn btn-sm btn-outline-danger mt-2';
      remove.textContent = 'Entfernen';
      remove.setAttribute('aria-label', `${device.label} (Nr. ${device.id}) entfernen`);
      remove.addEventListener('click', () => {
        remove.hidden = true;
        const prompt = document.createElement('span');
        prompt.textContent = ' Gerät wirklich entfernen? ';
        const confirm = document.createElement('button');
        confirm.type = 'button';
        confirm.className = 'btn btn-sm btn-danger mt-2';
        confirm.textContent = 'Ja, entfernen';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'btn btn-sm btn-outline-secondary mt-2 ms-2';
        cancel.textContent = 'Abbrechen';
        const reset = () => { prompt.remove(); confirm.remove(); cancel.remove(); remove.hidden = false; };
        cancel.addEventListener('click', reset);
        confirm.addEventListener('click', async () => {
          confirm.disabled = true;
          cancel.disabled = true;
          let message = '';
          try {
            const body = new URLSearchParams({ _csrf: app.csrfToken, id: String(device.id) });
            const response = await window.fetch('/?api=push-device-remove', { method: 'POST', body });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Das Gerät konnte nicht entfernt werden.');
            await onRemoved(device.id);
            message = 'Das Gerät wurde entfernt.';
          } catch (error) {
            message = error.message || 'Das Gerät konnte nicht entfernt werden.';
          }
          await refresh(message);
        });
        item.append(prompt, confirm, cancel);
        confirm.focus();
      });
      item.append(label, date, remove);
      list.append(item);
    }
  };
  const refresh = async (message = '') => {
    const request = ++sequence;
    refreshButton.disabled = true;
    try {
      const response = await window.fetch('/?api=push-devices', { headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Die Geräteliste konnte nicht geladen werden.');
      if (!Array.isArray(result.devices)) throw new Error('Die Geräteliste ist ungültig.');
      if (request !== sequence) return;
      devices = result.devices;
      render();
      status.textContent = [message, devices.length ? '' : 'Keine Geräte registriert.'].filter(Boolean).join(' ');
    } catch (error) {
      if (request !== sequence) return;
      status.textContent = [message, error.message || 'Die Geräteliste konnte nicht geladen werden.'].filter(Boolean).join(' ');
    } finally {
      if (request === sequence) refreshButton.disabled = false;
    }
  };
  refreshButton.addEventListener('click', () => { void refresh(); });
  return {
    refresh,
    setCurrent(id) { currentId = id; render(); },
  };
}
