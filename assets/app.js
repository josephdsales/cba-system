// Exam countdown + auto-submit. Activates when #exam-timer exists.
(function () {
  var el = document.getElementById('exam-timer');
  var form = document.getElementById('exam-form');
  if (!el || !form) return;
  var remain = parseInt(el.dataset.seconds || '0', 10);
  var deadline = Date.now() + remain * 1000;
  var submitted = false;
  function fmt(s) {
    s = Math.max(0, s);
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
    return (h > 0 ? h + ':' : '') + String(m).padStart(2, '0') + ':' + String(x).padStart(2, '0');
  }
  function doSubmit() {
    if (submitted) return;
    submitted = true;
    clearInterval(iv);
    alert('Time is up. Submitting your exam.');
    form.submit();
  }
  function checkSubmit() {
    if (submitted) return;
    var left = Math.ceil((deadline - Date.now()) / 1000);
    el.textContent = '\u23F3 ' + fmt(left);
    if (left <= 0) doSubmit();
  }
  var iv = setInterval(checkSubmit, 1000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) checkSubmit();
  });
  window.addEventListener('focus', checkSubmit);
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) checkSubmit();
  });
})();

// Remedial "original score" popover: click a ?? REMEDIAL badge to see the
// pre-remedial attempt (server-rendered content in .rem-pop). No-op on pages
// without .rem-btn.
(function () {
  var open = null;
  function close() {
    if (!open) return;
    open.pop.classList.remove('open');
    open.pop.style.display = 'none';
    open.btn.setAttribute('aria-expanded', 'false');
    open = null;
  }
  function place() {
    if (!open) return;
    var r = open.btn.getBoundingClientRect();
    var p = open.pop;
    var left = Math.min(r.left, window.innerWidth - p.offsetWidth - 8);
    left = Math.max(8, left);
    var top = r.bottom + 6;
    if (top + p.offsetHeight > window.innerHeight - 8) top = Math.max(8, r.top - 6 - p.offsetHeight);
    p.style.left = left + 'px';
    p.style.top = top + 'px';
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var btn = t.closest('.rem-btn');
    if (btn) {
      var wrap = btn.closest('.rem-wrap');
      var pop = wrap && wrap.querySelector('.rem-pop');
      if (!pop) return;
      if (open && open.btn === btn) { close(); return; }
      close();
      open = { btn: btn, pop: pop };
      pop.classList.add('open');
      pop.style.display = 'flex';
      btn.setAttribute('aria-expanded', 'true');
      place();
      return;
    }
    if (open && !t.closest('.rem-pop')) close();
  });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') close(); });
  // Reposition (don't dismiss) when the viewport changes; no scroll-close
  // either — the popover is position:fixed, so it stays put on scroll.
  window.addEventListener('resize', function () { place(); });
})();
