export function initMailFeedback(document, window) {
  const dialog = document.querySelector('#mail-feedback-dialog');
  if (!dialog) return null;
  const title = dialog.querySelector('[data-mail-feedback-title]');
  const message = dialog.querySelector('[data-mail-feedback-message]');
  const spinner = dialog.querySelector('[data-mail-feedback-spinner]');
  const icon = dialog.querySelector('[data-mail-feedback-icon]');
  const ok = dialog.querySelector('[data-mail-feedback-ok]');
  let waiting = false;

  const close = () => {
    waiting = false;
    if (dialog.open) dialog.close();
  };
  const show = (isWaiting, text) => {
    waiting = isWaiting;
    title.textContent = isWaiting ? 'Bitte warten' : 'Erfolgreich';
    message.textContent = text;
    spinner.hidden = !isWaiting;
    icon.hidden = isWaiting;
    ok.hidden = isWaiting;
    dialog.setAttribute('aria-busy', String(isWaiting));
    if (!dialog.open) dialog.showModal();
    if (!isWaiting) ok.focus();
  };
  ok.addEventListener('click', close);
  dialog.addEventListener('cancel', event => {
    if (waiting) event.preventDefault();
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted) close();
  });
  const flash = document.querySelector('[data-mail-feedback-success]');
  if (flash) {
    show(false, flash.textContent);
    flash.hidden = true;
  }
  return {
    wait: () => show(true, 'Bitte warten, die Aktion wird verarbeitet.'),
    success: text => show(false, text),
    close,
  };
}

export function isMailForm(form) {
  if (form.method.toLowerCase() !== 'post') return false;
  const action = new URL(form.action).searchParams.get('action');
  if (action === 'booking-cancel' || action === 'booking-cabin-cancel') {
    return form.dataset.mailNotification === 'true';
  }
  return [
    'register', 'registration-approve', 'registration-reject', 'password-request',
    'user-invite', 'booking-approve', 'request-edit', 'booking-reject', 'booking-delete',
    'booking-own-cancel', 'booking-change-decision',
  ].includes(action);
}
