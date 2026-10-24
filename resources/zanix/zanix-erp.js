/* Zanix ERP browser glue. Loaded on every Filament panel. */
(function () {
  'use strict';

  /* ---------- Digit normalisation, client side (spec §4.4) ----------
     Arabic-Indic and Persian digits become 0-9 as the user types or pastes,
     before Livewire/Alpine read the value. The server normalises again. */
  var DIGITS = /[٠-٩۰-۹]/g;
  function toWestern(s) {
    return s.replace(DIGITS, function (d) {
      var c = d.charCodeAt(0);
      return String(c >= 0x06F0 ? c - 0x06F0 : c - 0x0660);
    });
  }
  window.ZanixDigits = { normalize: toWestern };

  document.addEventListener('input', function (e) {
    var el = e.target;
    if (!el || !('value' in el) || typeof el.value !== 'string') return;
    if (el.type === 'file') return;
    if (!DIGITS.test(el.value)) return;
    DIGITS.lastIndex = 0;
    var start = el.selectionStart, end = el.selectionEnd;
    el.value = toWestern(el.value); // same length, so the caret stays put
    try { if (start !== null) el.setSelectionRange(start, end); } catch (_) { /* not a text input */ }
  }, true);

  /* ---------- Loader kit wiring (spec §4.14) ---------- */
  function loaderOptions(extra) {
    var html = document.documentElement;
    var o = {
      label: (window.Zanix && window.Zanix.loadingLabel) || 'Loading',
      dir: html.getAttribute('dir') === 'rtl' ? 'rtl' : null,
      theme: html.classList.contains('dark') ? 'dark' : null
    };
    for (var k in extra || {}) o[k] = extra[k];
    return o;
  }
  window.ZanixLoaderOptions = loaderOptions;

  // SPA navigation between pages: show the page loader only if the
  // navigation is slow, so fast clicks don't flash.
  var navTimer = null;
  document.addEventListener('livewire:navigate', function () {
    clearTimeout(navTimer);
    navTimer = setTimeout(function () { ZanixLoader.page.show(loaderOptions()); }, 250);
  });
  document.addEventListener('livewire:navigated', function () {
    clearTimeout(navTimer);
    ZanixLoader.page.hide({ minVisible: 450 });
  });

  // Tables refreshing (search, filters, sorting, pagination): cover the table
  // while the request runs. Buttons and fields already use the Zanix spinner
  // through Filament's loading indicator.
  document.addEventListener('livewire:init', function () {
    if (!window.Livewire || !Livewire.interceptMessage) return;
    Livewire.interceptMessage(function (ctx) {
      var root = ctx.message && ctx.message.component && ctx.message.component.el;
      var table = root && root.querySelector && root.querySelector('.fi-ta-ctn');
      if (!table) return;
      var handle = ZanixLoader.cover(table, loaderOptions());
      ctx.onFinish(function () { handle.done(); });
    });
  });
})();

/* ---------- Idle sign-out and activity heartbeat (spec §4.9) ----------
   The server signs out a session after the company's idle timeout. Typing in
   a form doesn't reach the server, so while the person is active we send a
   heartbeat every few minutes; when they really are away, we reload once the
   timeout has passed and the server shows the sign-in page with a message. */
(function () {
  'use strict';
  var cfg = window.Zanix || {};
  if (!cfg.idleMinutes || !cfg.heartbeatUrl) return;

  var idleMs = cfg.idleMinutes * 60 * 1000;
  var lastActivity = Date.now();
  var lastBeat = Date.now();
  var BEAT_EVERY = Math.min(5 * 60 * 1000, idleMs / 2);

  ['keydown', 'mousedown', 'mousemove', 'touchstart', 'scroll', 'wheel'].forEach(function (type) {
    document.addEventListener(type, function () { lastActivity = Date.now(); }, { passive: true, capture: true });
  });

  setInterval(function () {
    var now = Date.now();
    if (now - lastActivity >= idleMs + 5000) {
      window.location.reload();
      return;
    }
    if (lastActivity > lastBeat && now - lastBeat >= BEAT_EVERY) {
      lastBeat = now;
      var token = document.querySelector('meta[name="csrf-token"]');
      fetch(cfg.heartbeatUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-TOKEN': token ? token.content : '', 'Accept': 'application/json' }
      }).then(function (r) { if (r.status === 401 || r.status === 419) window.location.reload(); }).catch(function () {});
    }
  }, 15000);
})();

/* ---------- Send via WhatsApp (spec §4.7) ----------
   No WhatsApp API and no links to the document: phones and tablets hand the
   PDF to WhatsApp through the system share menu; computers download the PDF
   and open WhatsApp with the number and message, and the user attaches it. */
window.ZanixWhatsApp = {
  send: function (o) {
    fetch(o.pdfUrl, { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error('PDF ' + r.status); return r.blob(); })
      .then(function (blob) {
        var file = new File([blob], o.fileName, { type: 'application/pdf' });
        var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
        if (touch && navigator.canShare && navigator.canShare({ files: [file] })) {
          return navigator.share({ files: [file], text: o.message });
        }
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = o.fileName;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
        window.open('https://wa.me/' + o.phone + '?text=' + encodeURIComponent(o.message), '_blank', 'noopener');
      })
      .catch(function (e) { alert((window.Zanix && window.Zanix.whatsappError) || ('Could not prepare the PDF: ' + e.message)); });
  }
};
