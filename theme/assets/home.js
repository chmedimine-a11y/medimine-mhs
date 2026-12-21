(() => {
  const button = document.getElementById('mhs-show-password');
  const password = document.getElementById('mhs-password');
  if (button && password) {
    button.hidden = false;
    button.addEventListener('click', () => {
      const visible = password.type === 'password';
      password.type = visible ? 'text' : 'password';
      button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
      button.setAttribute('aria-pressed', String(visible));
    });
  }
  document.querySelector('a[href="#account-help"]')?.addEventListener('click', () => {
    document.getElementById('account-help').open = true;
  });
})();
