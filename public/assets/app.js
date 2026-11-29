(() => {
  document.querySelectorAll('input.mono[readonly]').forEach((el) => {
    el.addEventListener('focus', () => el.select());
  });

  const toggle = document.getElementById('nav-toggle');
  const sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', () => {
      const open = sidebar.classList.toggle('nav-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
})();
