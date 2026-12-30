/* =====================================================================
   Zanix loader kit · v1  (no dependencies, works with any framework)

   ZanixLoader.button(buttonEl, { label })          -> handle
   ZanixLoader.inline(containerEl, { label, size }) -> handle
   ZanixLoader.row(containerEl, { label })          -> handle
   ZanixLoader.cover(containerEl, { label })        -> handle
   ZanixLoader.modal({ title, message })            -> handle
   ZanixLoader.page.show({ label }) / .hide()

   Every handle has .done(). Every call also accepts { until: promise }
   to finish automatically when the promise settles.

   Fast requests do not flash: inline, row, cover and modal wait
   `delay` ms before appearing, and once visible stay at least
   `minVisible` ms. Buttons react immediately (and block double clicks).
   ===================================================================== */
(function (global) {
  'use strict';

  var defaults = {
    label: 'Loading',
    dir: null,          // 'rtl' for Kurdish / Arabic labels
    theme: null,        // null (light) | 'dark' | 'auto' (follows the system)
    delay: 250,
    minVisible: 450
  };

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function markSVG(size, intro) {
    return '<svg class="zx-mark' + (intro ? ' zx-intro' : '') + '" style="--zx-mark-size:' + size + 'px" viewBox="0 0 100 100" aria-hidden="true" focusable="false">' +
      '<circle class="zx-ring zx-r1" cx="50" cy="50" r="24"/>' +
      '<circle class="zx-ring zx-r2" cx="50" cy="50" r="29"/>' +
      '<circle class="zx-ring zx-r3" cx="50" cy="50" r="35"/>' +
      '<circle class="zx-ring zx-r4" cx="50" cy="50" r="42"/>' +
      '<circle class="zx-wave" cx="50" cy="50" r="42"/>' +
      '<line class="zx-arm zx-a1" x1="50" y1="50" x2="33.03" y2="33.03" pathLength="1"/>' +
      '<line class="zx-arm zx-a2" x1="50" y1="50" x2="79.7" y2="20.3" pathLength="1"/>' +
      '<line class="zx-arm zx-a3" x1="50" y1="50" x2="70.5" y2="70.5" pathLength="1"/>' +
      '<line class="zx-arm zx-a4" x1="50" y1="50" x2="25.25" y2="74.75" pathLength="1"/>' +
      '<circle class="zx-node zx-n1" cx="33.03" cy="33.03" r="5.2"/>' +
      '<circle class="zx-node zx-n2" cx="79.7" cy="20.3" r="5.2"/>' +
      '<circle class="zx-node zx-n3" cx="70.5" cy="70.5" r="5.2"/>' +
      '<circle class="zx-node zx-n4" cx="25.25" cy="74.75" r="5.2"/>' +
      '<circle class="zx-core" cx="50" cy="50" r="9.2"/>' +
      '</svg>';
  }

  var BTN_SVG =
    '<svg class="zx-btn-spin" viewBox="0 0 100 100" aria-hidden="true" focusable="false">' +
    '<circle class="zx-b-ring" cx="50" cy="50" r="44"/>' +
    '<line class="zx-b-arm" x1="33.03" y1="33.03" x2="70.5" y2="70.5"/>' +
    '<line class="zx-b-arm" x1="79.7" y1="20.3" x2="25.25" y2="74.75"/>' +
    '<circle class="zx-b-node zx-b-n1" cx="33.03" cy="33.03" r="9"/>' +
    '<circle class="zx-b-node zx-b-n2" cx="79.7" cy="20.3" r="9"/>' +
    '<circle class="zx-b-node zx-b-n3" cx="70.5" cy="70.5" r="9"/>' +
    '<circle class="zx-b-node zx-b-n4" cx="25.25" cy="74.75" r="9"/>' +
    '<circle class="zx-b-core" cx="50" cy="50" r="13"/>' +
    '</svg>';

  function labelHTML(text, dir, extraClass) {
    if (text === false || text === '') return '';
    return '<p class="zx-label' + (extraClass ? ' ' + extraClass : '') + '"' + (dir ? ' dir="' + dir + '"' : '') + '>' +
      esc(text) + '<span class="zx-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span></p>';
  }

  function opt(o, k) { return o && o[k] !== undefined ? o[k] : defaults[k]; }

  function themeClass(o) {
    var t = opt(o, 'theme');
    return t === 'dark' ? ' zx-dark' : t === 'auto' ? ' zx-auto' : '';
  }

  // show after `delay`, keep for at least `minVisible`
  function scheduled(show, hide, o) {
    var delay = opt(o, 'delay'), minVisible = opt(o, 'minVisible');
    var shownAt = null, finished = false;
    var timer = setTimeout(function () { shownAt = Date.now(); show(); }, delay);
    var handle = {
      done: function () {
        if (finished) return;
        finished = true;
        if (shownAt === null) { clearTimeout(timer); return; }
        setTimeout(hide, Math.max(0, minVisible - (Date.now() - shownAt)));
      }
    };
    if (o && o.until && typeof o.until.then === 'function') {
      o.until.then(handle.done, handle.done);
    }
    return handle;
  }

  function fadeOutRemove(el) {
    el.classList.remove('zx-in');
    setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 220);
  }

  /* ---------- inline: inside an empty area ---------- */
  function inline(container, o) {
    var el = document.createElement('div');
    el.className = 'zx zx-inline' + themeClass(o);
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = markSVG((o && o.size) || 56, false) + labelHTML(opt(o, 'label'), opt(o, 'dir'));
    return scheduled(
      function () { container.setAttribute('aria-busy', 'true'); container.appendChild(el); },
      function () { container.removeAttribute('aria-busy'); if (el.parentNode) el.parentNode.removeChild(el); },
      o
    );
  }

  /* ---------- row: compact one-line status ---------- */
  function row(container, o) {
    var el = document.createElement('span');
    el.className = 'zx zx-row' + themeClass(o);
    el.setAttribute('role', 'status');
    el.innerHTML = markSVG((o && o.size) || 24, false) + labelHTML(opt(o, 'label'), opt(o, 'dir'));
    return scheduled(
      function () { container.appendChild(el); },
      function () { if (el.parentNode) el.parentNode.removeChild(el); },
      o
    );
  }

  /* ---------- cover: over a table / form / card ---------- */
  function cover(container, o) {
    var el = document.createElement('div');
    el.className = 'zx zx-cover' + themeClass(o);
    el.innerHTML = '<div class="zx-inline" role="status" aria-live="polite">' +
      markSVG((o && o.size) || 56, false) + labelHTML(opt(o, 'label'), opt(o, 'dir')) + '</div>';
    var restorePos = null;
    return scheduled(
      function () {
        if (getComputedStyle(container).position === 'static') {
          restorePos = container.style.position;
          container.style.position = 'relative';
        }
        container.setAttribute('aria-busy', 'true');
        container.appendChild(el);
        requestAnimationFrame(function () { el.classList.add('zx-in'); });
      },
      function () {
        container.removeAttribute('aria-busy');
        fadeOutRemove(el);
        if (restorePos !== null) setTimeout(function () { container.style.position = restorePos; }, 230);
      },
      o
    );
  }

  /* ---------- modal: blocking pop-up ---------- */
  var modalCount = 0;
  function modal(o) {
    var id = 'zx-modal-title-' + (++modalCount);
    var dir = opt(o, 'dir');
    var title = (o && o.title) || 'Please wait';
    var el = document.createElement('div');
    el.className = 'zx zx-modal' + themeClass(o);
    el.innerHTML =
      '<div class="zx-modal-card" role="alertdialog" aria-modal="true" aria-busy="true" aria-labelledby="' + id + '" tabindex="-1"' + (dir ? ' dir="' + dir + '"' : '') + '>' +
      markSVG((o && o.size) || 76, true) +
      '<p class="zx-modal-title" id="' + id + '">' + esc(title) + '</p>' +
      (o && o.message ? '<p class="zx-modal-message">' + esc(o.message) + '</p>' : '') +
      '</div>';
    var lastFocus = null, prevOverflow = '';
    var blockKeys = function (e) { if (e.key === 'Escape' || e.key === 'Tab') e.preventDefault(); };
    return scheduled(
      function () {
        lastFocus = document.activeElement;
        prevOverflow = document.documentElement.style.overflow;
        document.documentElement.style.overflow = 'hidden';
        document.body.appendChild(el);
        document.addEventListener('keydown', blockKeys, true);
        requestAnimationFrame(function () { el.classList.add('zx-in'); el.firstChild.focus(); });
      },
      function () {
        document.removeEventListener('keydown', blockKeys, true);
        document.documentElement.style.overflow = prevOverflow;
        fadeOutRemove(el);
        if (lastFocus && lastFocus.focus) lastFocus.focus();
      },
      Object.assign({ minVisible: 900 }, o)
    );
  }

  /* ---------- button: immediate, blocks double submit ---------- */
  function button(btn, o) {
    if (btn.hasAttribute('data-zx-busy')) return { done: function () {} };
    var html = btn.innerHTML;
    var text = (o && o.label) || btn.textContent.trim();
    var iconOnly = !!(o && o.iconOnly);
    var prevMin = btn.style.minWidth;
    btn.style.minWidth = btn.getBoundingClientRect().width + 'px';
    btn.setAttribute('data-zx-busy', '');
    btn.setAttribute('aria-busy', 'true');
    if ('disabled' in btn) btn.disabled = true; else btn.setAttribute('aria-disabled', 'true');
    if (iconOnly) btn.classList.add('zx-btn-only');
    btn.innerHTML = BTN_SVG + (iconOnly ? '<span class="zx-sr">' + esc(text) + '</span>' : '<span>' + esc(text) + '</span>');
    var finished = false;
    var handle = {
      done: function () {
        if (finished) return;
        finished = true;
        btn.innerHTML = html;
        btn.style.minWidth = prevMin;
        btn.removeAttribute('data-zx-busy');
        btn.removeAttribute('aria-busy');
        btn.classList.remove('zx-btn-only');
        if ('disabled' in btn) btn.disabled = false; else btn.removeAttribute('aria-disabled');
      }
    };
    if (o && o.until && typeof o.until.then === 'function') o.until.then(handle.done, handle.done);
    return handle;
  }

  /* ---------- page: full screen ---------- */
  var page = (function () {
    var el = null, shownAt = 0, timers = [];
    function clear() { timers.forEach(clearTimeout); timers = []; }
    function build(o) {
      var n = document.createElement('div');
      n.className = 'zx zx-page' + themeClass(o);
      n.id = 'zx-page';
      n.setAttribute('role', 'status');
      n.setAttribute('aria-live', 'polite');
      n.innerHTML = '<div class="zx-stack">' + markSVG((o && o.size) || 140, true) +
        labelHTML(opt(o, 'label'), opt(o, 'dir'), 'zx-intro-label') + '</div>';
      return n;
    }
    return {
      show: function (o) {
        clear();
        var fresh = build(o);
        var existing = document.getElementById('zx-page');
        if (existing) existing.parentNode.replaceChild(fresh, existing); else document.body.appendChild(fresh);
        el = fresh;
        shownAt = Date.now();
        if (o && o.until && typeof o.until.then === 'function') o.until.then(page.hide, page.hide);
      },
      hide: function (o) {
        // Zanix ERP change: look the element up again, in case the page replaced
        // it since (the cached element is then detached and the visible one is new).
        el = document.getElementById('zx-page') || el;
        if (!el) return;
        var target = el;
        var min = (o && o.minVisible) || 2200; // lets the build-in finish
        if (!shownAt) shownAt = (global.performance && performance.timeOrigin) ? Math.round(performance.timeOrigin) : Date.now();
        timers.push(setTimeout(function () {
          target.classList.add('zx-out');
          timers.push(setTimeout(function () { target.style.display = 'none'; }, 700));
        }, Math.max(0, min - (Date.now() - shownAt))));
      }
    };
  })();

  var api = {
    defaults: defaults,
    button: button,
    inline: inline,
    row: row,
    cover: cover,
    modal: modal,
    page: page,
    markHTML: function (size, intro) { return markSVG(size || 56, !!intro); }
  };
  global.ZanixLoader = api;

  // Page loader written in the HTML (for the very first paint): hide it once the page has loaded.
  // Zanix ERP change: the mark builds itself once, when Zanix is opened in a tab; a reload only waits for the page.
  function autoHide() {
    if (!document.getElementById('zx-page')) return;
    var opened = false;
    try { opened = !!sessionStorage.getItem('zx-opened'); sessionStorage.setItem('zx-opened', '1'); } catch (_) { /* no storage: as the first time */ }
    page.hide(opened ? { minVisible: 300 } : undefined);
  }
  if (document.readyState === 'complete') autoHide();
  else global.addEventListener('load', autoHide, { once: true });
})(window);

