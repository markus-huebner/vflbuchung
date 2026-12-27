export function initPasswordDialogs(root = document) {
  const userDialog = root.querySelector('#user-password-dialog');
  const ownDialog = root.querySelector('#own-password-dialog');
  const profileDialog = root.querySelector('#own-profile-dialog');
  const pushDialog = root.querySelector('#own-push-dialog');
  [userDialog, ownDialog, profileDialog, pushDialog].forEach((dialog) => {
    dialog?.addEventListener('close', () => dialog.querySelector('form').reset());
  });
  root.querySelectorAll('[data-user-password]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!userDialog) return;
      userDialog.querySelector('[name="id"]').value = button.dataset.userId;
      userDialog.querySelector('[data-password-user-name]').textContent = button.dataset.userName;
      userDialog.showModal();
    });
  });
  [['[data-own-password]', ownDialog], ['[data-own-profile]', profileDialog], ['[data-own-push]', pushDialog]].forEach(([selector, dialog]) => {
    root.querySelector(selector)?.addEventListener('click', () => {
      const menu = root.querySelector('#user-menu');
      if (menu) menu.open = false;
      dialog?.showModal();
    });
  });
  const url = new URL(window.location.href);
  if (profileDialog && url.searchParams.get('edit-profile') === '1') {
    profileDialog.showModal();
    url.searchParams.delete('edit-profile');
    window.history.replaceState(window.history.state, '', url);
  }
}
