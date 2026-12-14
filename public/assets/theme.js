// runs in <head> so the saved theme is applied before first paint (no flash)
(function () {
  var t = null;
  try { t = localStorage.getItem('dtr-theme'); } catch (e) {}
  if (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) t = 'dark';
  if (t === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
})();
