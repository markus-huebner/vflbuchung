export function initMailQueueStatus(document, window) {
  const count = document.querySelector('[data-pending-mail-count]');
  const button = document.querySelector('[data-mail-send-button]');
  if (!count || !button) return async () => {};

  const refresh = async () => {
    try {
      const response = await window.fetch('/?api=mail-count', {
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) throw new Error('Mailstatus konnte nicht geladen werden.');
      const data = await response.json();
      if (!Number.isSafeInteger(data.pending_mail_count) || data.pending_mail_count < 0) {
        throw new Error('Der Mailstatus ist ungültig.');
      }
      count.textContent = String(data.pending_mail_count);
      button.disabled = data.pending_mail_count === 0;
    } catch (error) {
      window.console?.error('Mailstatus konnte nicht aktualisiert werden.', error);
    }
  };

  window.setInterval(refresh, 30_000);
  return refresh;
}
