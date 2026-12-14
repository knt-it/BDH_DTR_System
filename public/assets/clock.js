(function () {
  // live clock: server time at page load + local elapsed time, shown in the SERVER's timezone
  var c = document.getElementById('clock');
  if (c) {
    var base = parseInt(c.getAttribute('data-server-ts'), 10) * 1000, t0 = Date.now(), tz = c.getAttribute('data-tz') || undefined;
    var d = document.getElementById('date');
    function tick() {
      var now = new Date(base + (Date.now() - t0));
      try {
        c.textContent = now.toLocaleTimeString('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit', second: '2-digit' });
        if (d) d.textContent = now.toLocaleDateString('en-US', { timeZone: tz, weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
      } catch (e) { c.textContent = now.toLocaleTimeString(); }
    }
    tick(); setInterval(tick, 1000);
  }
  // result page: return to the start screen so the next employee sees an empty form
  var done = document.getElementById('done');
  if (done) {
    var n = 20, span = document.getElementById('count');
    setInterval(function () {
      n--; if (span) span.textContent = n;
      if (n <= 0) window.location.href = done.getAttribute('data-return');
    }, 1000);
  }
  // avoid double submission; re-enable if the page is restored from the back/forward cache
  document.addEventListener('submit', function (ev) {
    setTimeout(function () { ev.target.querySelectorAll('button').forEach(function (b) { b.disabled = true; }); }, 0);
  });
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) document.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
    var p = document.getElementById('pin'); if (p) p.value = '';
  });
})();
