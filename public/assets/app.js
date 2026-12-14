document.addEventListener('click', function (ev) {
  if (ev.target.closest('[data-print]')) { window.print(); }
  var t = ev.target.closest('[data-toggle]');
  if (t) {
    var el = document.getElementById(t.getAttribute('data-toggle'));
    if (el) el.classList.toggle('hidden');
  }
  var c = ev.target.closest('[data-confirm]');
  if (c && !window.confirm(c.getAttribute('data-confirm'))) ev.preventDefault();
});
// disable buttons after submit so slow device operations are not triggered twice
document.addEventListener('submit', function (ev) {
  var f = ev.target;
  if (ev.submitter && ev.submitter.hasAttribute('data-download')) return;   // a file download does not leave the page
  if (f.method && f.method.toLowerCase() === 'post') {
    setTimeout(function () {
      f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
      document.body.classList.add('busy');
    }, 0);
  }
});

// the browser's Back button can restore the page with buttons still disabled
window.addEventListener('pageshow', function (ev) {
  if (ev.persisted) {
    document.body.classList.remove('busy');
    document.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
  }
});

// "tick all" checkbox
document.addEventListener('change', function (ev) {
  var t = ev.target;
  if (t.getAttribute && t.getAttribute('data-checkall')) {
    document.querySelectorAll('input[name="' + t.getAttribute('data-checkall') + '"]').forEach(function (c) { c.checked = t.checked; });
  }
});

// shift form: show only the settings of the selected shift type
document.addEventListener('change', function (ev) {
  var t = ev.target;
  if (t.hasAttribute && t.hasAttribute('data-shifttype')) {
    document.querySelectorAll('[data-for-type]').forEach(function (el) {
      el.classList.toggle('hidden', el.getAttribute('data-for-type') !== t.value);
    });
  }
});

// DAR forms: show the employee or the department picker, and the end date / weekday only when they apply
function darSync(root) {
  var sc = root.querySelector('[data-dar-scope]'), rc = null;
  if (sc) root.querySelectorAll('[data-for-scope]').forEach(function (el) { el.classList.toggle('hidden', el.getAttribute('data-for-scope') !== sc.value); });
  if (rc) root.querySelectorAll('[data-for-recur]').forEach(function (el) { el.classList.toggle('hidden', el.getAttribute('data-for-recur').split(' ').indexOf(rc.value) < 0); });
}
document.addEventListener('change', function (ev) {
  var f = ev.target.closest && ev.target.closest('form');
  if (f && ev.target.matches && ev.target.matches('[data-dar-scope],[data-dar-recur]')) darSync(f);
});
document.querySelectorAll('form').forEach(function (f) { if (f.querySelector('[data-dar-scope],[data-dar-recur]')) darSync(f); });

// ---- app shell ----
function dtrTheme(t) {
  if (t === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
  else document.documentElement.removeAttribute('data-theme');
  try { localStorage.setItem('dtr-theme', t); } catch (e) {}
}
document.addEventListener('click', function (ev) {
  if (ev.target.closest('[data-navtoggle]')) {
    // phones: slide-in drawer; desktop: collapse / expand the fixed sidebar (visible by default)
    document.body.classList.toggle(window.matchMedia('(max-width:900px)').matches ? 'nav-open' : 'nav-collapsed');
  }
  else if (document.body.classList.contains('nav-open') && ev.target.closest('#sidebar a')) { document.body.classList.remove('nav-open'); }
  if (ev.target.closest('[data-theme-toggle]')) {
    dtrTheme(document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
  }
  // close the account menu when clicking elsewhere
  var m = document.getElementById('usermenu');
  if (m && !m.classList.contains('hidden') && !ev.target.closest('.usermenu')) m.classList.add('hidden');
});
document.addEventListener('keydown', function (ev) {
  if (ev.key === 'Escape') {
    document.body.classList.remove('nav-open');
    var m = document.getElementById('usermenu'); if (m) m.classList.add('hidden');
  }
});
// wide tables scroll sideways inside their card instead of breaking the page on phones
document.querySelectorAll('main table').forEach(function (t) {
  if (t.parentElement.classList.contains('table-wrap')) return;
  var w = document.createElement('div');
  w.className = 'table-wrap';
  t.parentNode.insertBefore(w, t);
  w.appendChild(t);
});
// tables whose rows hold action buttons turn into stacked cards on phones (labels come from the header cells)
document.querySelectorAll('main table').forEach(function (t) {
  if (!t.querySelector('tbody .btn.sm, td .acts') && !t.querySelector('td a.btn.sm')) return;
  var heads = Array.prototype.map.call(t.querySelectorAll('thead th, tr:first-child th'), function (h) { return h.textContent.trim(); });
  if (!heads.length) return;
  t.classList.add('rowcards');
  t.querySelectorAll('tr').forEach(function (r) {
    Array.prototype.forEach.call(r.children, function (c, i) {
      if (c.tagName === 'TD' && heads[i]) c.setAttribute('data-label', heads[i]);
    });
  });
});
