// Light / dark mode switch (partials/theme-toggle.blade.php).
// The choice is saved in this browser; partials/theme-head.blade.php applies it before the page is drawn.
(function () {
  const root = document.documentElement;

  function apply(theme, save) {
    root.setAttribute('data-theme', theme);
    root.setAttribute('data-bs-theme', theme);   // Bootstrap 5.3 components follow too
    if (save) {
      try { localStorage.setItem('lm-theme', theme); } catch (e) { /* private mode: works until reload */ }
    }
    document.querySelectorAll('[data-theme-set]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.themeSet === theme)));
    document.dispatchEvent(new CustomEvent('themechange', { detail: theme }));
  }

  document.addEventListener('click', e => {
    const btn = e.target.closest('[data-theme-set]');
    if (btn) apply(btn.dataset.themeSet, true);
  });

  apply(root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light', false);

  // Printing and "Save as PDF" always use the light design (dark pages waste ink)
  let beforePrint = null;
  window.addEventListener('beforeprint', () => { beforePrint = root.getAttribute('data-theme'); if (beforePrint === 'dark') apply('light', false); });
  window.addEventListener('afterprint', () => { if (beforePrint === 'dark') apply('dark', false); beforePrint = null; });
})();
