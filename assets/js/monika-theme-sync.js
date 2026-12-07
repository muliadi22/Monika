/* Sinkronisasi preferensi tema antarhalaman/tab MONIKA. Toggle halaman yang sudah ada tetap digunakan. */
(function () {
  'use strict';
  var KEY = 'eicv-theme';
  function applyTheme(theme) {
    if (theme !== 'dark' && theme !== 'light') return;
    document.documentElement.setAttribute('data-theme', theme);
    document.documentElement.setAttribute('data-bs-theme', theme);
    document.querySelectorAll('.theme-btn, .theme-toggle, #themeToggle').forEach(function (button) {
      button.setAttribute('aria-label', theme === 'dark' ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
      button.setAttribute('title', theme === 'dark' ? 'Mode gelap aktif — klik untuk mode terang' : 'Mode terang aktif — klik untuk mode gelap');
    });
  }
  try {
    var saved = localStorage.getItem(KEY);
    if (saved === 'dark' || saved === 'light') applyTheme(saved);
  } catch (e) {}
  window.addEventListener('storage', function (event) {
    if (event.key === KEY && (event.newValue === 'dark' || event.newValue === 'light')) {
      applyTheme(event.newValue);
    }
  });
  window.addEventListener('pageshow', function () {
    try {
      var current = localStorage.getItem(KEY);
      if (current === 'dark' || current === 'light') applyTheme(current);
    } catch (e) {}
  });
})();
