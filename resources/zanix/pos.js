/* Zanix POS till (spec §6.4).
   Scans are looked up in the browser: the till's catalogue (items, barcodes,
   prices) is kept in IndexedDB and in memory, so a scan never waits for the
   server. Carts live on the till (several at once: hold and resume), and the
   server is called to price the cart exactly in the background, to pay, to
   check a price and to refund. */
(function () {
  'use strict';

  // The catalogue stays outside Alpine's reactivity: thousands of items, read only.
  var items = new Map();      // id -> item
  var byBarcode = new Map();  // barcode -> item
  var byCode = new Map();     // CODE -> item
  var bySerial = new Map();   // serial number in stock here -> item id

  function index(list, full) {
    if (full) { items.clear(); byBarcode.clear(); byCode.clear(); }
    list.forEach(function (item) {
      var old = items.get(item.id);
      if (old) { old.barcodes.forEach(function (b) { byBarcode.delete(b); }); byCode.delete(String(old.code).toUpperCase()); }
      items.set(item.id, item);
      byCode.set(String(item.code).toUpperCase(), item);
      item.barcodes.forEach(function (b) { byBarcode.set(String(b), item); });
      item._search = (item.name + ' ' + item.code).toLowerCase();
    });
  }

  function idb() {
    return new Promise(function (resolve, reject) {
      if (!window.indexedDB) { reject(new Error('no indexedDB')); return; }
      var open = indexedDB.open('zanix-pos', 1);
      open.onupgradeneeded = function () { open.result.createObjectStore('catalogue'); };
      open.onsuccess = function () { resolve(open.result); };
      open.onerror = function () { reject(open.error); };
    });
  }
  function idbGet(key) {
    return idb().then(function (db) { return new Promise(function (resolve) {
      var req = db.transaction('catalogue').objectStore('catalogue').get(key);
      req.onsuccess = function () { resolve(req.result || null); };
      req.onerror = function () { resolve(null); };
    }); }).catch(function () { return null; });
  }
  function idbPut(key, value) {
    return idb().then(function (db) { db.transaction('catalogue', 'readwrite').objectStore('catalogue').put(value, key); }).catch(function () {});
  }

  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  function num(v) { var n = parseFloat(window.ZanixDigits ? ZanixDigits.normalize(String(v ?? '')) : v); return isNaN(n) ? 0 : n; }

  window.zanixPos = function (cfg) {
    var storeKey = 'zx-pos-carts-' + cfg.shift.id;
    var quoteTimer = null;

    return {
      cfg: cfg,
      cart: null,
      held: [],
      quote: null,
      mode: 'sell',
      search: '',
      suggestions: [],
      suggestion: 0,
      lastIndex: -1,
      message: null,
      status: cfg.t.loading,
      priceCard: null,
      returnSale: null,
      returnQty: {},
      returnMethod: cfg.methods[0] ? cfg.methods[0].id : null,
      amounts: {},
      busy: false,
      awaitSerial: null,
      customerSearch: false,
      customerQuery: '',
      customers: [],
      pin: { open: false, value: '', reasons: '', retry: function () {} },

      start: function () {
        var saved = null;
        try { saved = JSON.parse(localStorage.getItem(storeKey) || 'null'); } catch (e) {}
        this.cart = saved && saved.cart ? saved.cart : this.newCart();
        this.held = saved && saved.held ? saved.held : [];
        this.loadCatalogue();
        setInterval(this.refreshCatalogue.bind(this), 5 * 60 * 1000);
        this.requestQuote();
        this.focusScan();
      },

      /* ---------- Catalogue ---------- */
      loadCatalogue: function () {
        var self = this;
        var key = 'profile-' + cfg.profile.id;
        idbGet(key).then(function (stored) {
          if (stored && stored.items) {
            index(stored.items, true);
            bySerial = new Map(stored.serials || []);
            self.version = stored.version;
            self.status = cfg.t.catalogueReady.replace(':count', items.size);
            self.refreshCatalogue();
          } else {
            self.fetchCatalogue(null);
          }
        });
      },
      refreshCatalogue: function () { this.fetchCatalogue(this.version || null); },
      fetchCatalogue: function (since) {
        var self = this;
        return this.call('GET', cfg.urls.catalogue + (since ? '?since=' + encodeURIComponent(since) : '')).then(function (data) {
          index(data.items, data.full);
          bySerial = new Map((data.serials || []).map(function (s) { return [String(s[0]), s[1]]; }));
          self.version = data.version;
          self.status = cfg.t.catalogueReady.replace(':count', items.size);
          idbPut('profile-' + cfg.profile.id, { version: data.version, items: Array.from(items.values()).map(function (i) {
            return { id: i.id, code: i.code, name: i.name, barcodes: i.barcodes, uom: i.uom, price: i.price, enabled: i.enabled, batch: i.batch, serial: i.serial };
          }), serials: Array.from(bySerial.entries()) });
        }).catch(function () { self.status = items.size ? cfg.t.catalogueReady.replace(':count', items.size) + ' · ' + cfg.t.offline : cfg.t.offline; });
      },

      /* ---------- Scanning ---------- */
      enter: function () {
        var text = (window.ZanixDigits ? ZanixDigits.normalize(this.search) : this.search).trim();
        if (this.awaitSerial) { this.search = ''; this.takeSerial(text); return; }
        if (this.mode === 'return' && !(this.returnSale && this.returnSale.noReceipt)) { this.findSale(text); return; }
        if (!text) { if (this.mode === 'pay') this.complete(); return; }
        if (this.mode !== 'return' && bySerial.has(text)) { this.search = ''; this.addSerial(items.get(bySerial.get(text)), text); return; }
        var qty = 1;
        var m = text.match(/^(\d+(?:\.\d+)?)\*(.+)$/); // "3*barcode" sells 3
        if (m) { qty = num(m[1]); text = m[2].trim(); }
        var item = byBarcode.get(text) || byCode.get(text.toUpperCase()) || (this.suggestions.length ? this.suggestions[this.suggestion] : null);
        this.search = '';
        this.suggestions = [];
        if (!item) { this.say('error', cfg.t.notFound.replace(':code', text)); return; }
        this.add(item, qty);
      },
      suggest: function () {
        var q = this.search.trim().toLowerCase();
        // Digits only is a barcode on its way: no searching while the scanner types.
        if (q.length < 2 || /^[\d*]+$/.test(q) || this.mode === 'return') { this.suggestions = []; return; }
        var found = [];
        for (var item of items.values()) {
          if (item.enabled && item._search.indexOf(q) !== -1) { found.push(item); if (found.length === 8) break; }
        }
        this.suggestions = found;
        this.suggestion = 0;
      },
      moveSuggestion: function (d) {
        if (this.suggestions.length) this.suggestion = (this.suggestion + d + this.suggestions.length) % this.suggestions.length;
      },
      add: function (item, qty) {
        if (this.mode === 'price') { this.priceCheck(item); return; }
        if (!item.enabled) { this.say('error', cfg.t.disabled.replace(':item', item.name)); return; }
        if (item.price === null) { this.say('error', cfg.t.noPrice.replace(':item', item.name)); return; }
        if (this.mode === 'return') { this.addReturn(item, qty); return; }
        // A serial item is sold one unit at a time, by its serial number.
        if (item.serial) { this.awaitSerial = item; this.say('info', cfg.t.scanSerial.replace(':item', item.name)); return; }
        if (this.mode === 'pay') this.mode = 'sell';
        var i = this.cart.lines.findIndex(function (l) { return l.item_id === item.id; });
        if (i === -1) {
          this.cart.lines.push({ item_id: item.id, code: item.code, name: item.name, price: item.price, qty: qty, discount: '' });
          i = this.cart.lines.length - 1;
        } else {
          this.cart.lines[i].qty = num(this.cart.lines[i].qty) + qty;
        }
        this.lastIndex = i;
        this.message = null;
        this.changed();
      },
      takeSerial: function (serial) {
        var item = this.awaitSerial;
        this.awaitSerial = null;
        if (!serial) return;
        if (this.mode === 'return') { this.addReturn(item, 1, serial); return; }
        if (bySerial.get(serial) !== item.id) { this.say('error', cfg.t.serialNotHere.replace(':serial', serial).replace(':item', item.name)); return; }
        this.addSerial(item, serial);
      },
      addSerial: function (item, serial) {
        if (!item) return;
        if (this.mode === 'pay') this.mode = 'sell';
        var taken = this.cart.lines.some(function (l) { return (l.serials || []).indexOf(serial) !== -1; });
        if (taken) { this.say('error', cfg.t.serialTwice.replace(':serial', serial)); return; }
        var i = this.cart.lines.findIndex(function (l) { return l.item_id === item.id; });
        if (i === -1) {
          this.cart.lines.push({ item_id: item.id, code: item.code, name: item.name, price: item.price, qty: 1, discount: '', serials: [serial] });
          i = this.cart.lines.length - 1;
        } else {
          this.cart.lines[i].serials.push(serial);
          this.cart.lines[i].qty = this.cart.lines[i].serials.length;
        }
        this.lastIndex = i;
        this.message = null;
        this.changed();
      },
      step: function (i, d) {
        var line = this.cart.lines[i];
        if (line.serials) { // one serial per unit: adding asks for the next serial; taking away drops the last one
          if (d > 0) { this.awaitSerial = items.get(line.item_id); this.say('info', cfg.t.scanSerial.replace(':item', line.name)); this.focusScan(); return; }
          line.serials.pop();
          if (!line.serials.length) { this.remove(i); return; }
          line.qty = line.serials.length;
          this.changed();
          return;
        } var q = num(this.cart.lines[i].qty) + d; if (q <= 0) { this.remove(i); return; } this.cart.lines[i].qty = q; this.changed(); },
      setQty: function (i, v) { if (this.cart.lines[i].serials) { this.changed(); return; } var q = num(v); if (q <= 0) { this.remove(i); return; } this.cart.lines[i].qty = q; this.changed(); },
      setDiscount: function (i, v) { this.cart.lines[i].discount = v === '' ? '' : String(Math.min(100, Math.max(0, num(v)))); this.changed(); },
      remove: function (i) { this.cart.lines.splice(i, 1); this.lastIndex = -1; this.changed(); },

      /* ---------- Cart, totals and the background price ---------- */
      newCart: function () { return { id: uuid(), rev: 0, lines: [], customer: null, referral: '', points: '', createdAt: Date.now() }; },
      changed: function () { this.cart.rev++; this.save(); this.requestQuote(); this.focusScan(); },
      save: function () { try { localStorage.setItem(storeKey, JSON.stringify({ cart: this.cart, held: this.held })); } catch (e) {} },
      lineAmount: function (l) { return num(l.qty) * num(l.price) * (1 - num(l.discount) / 100); },
      localTotal: function (cart) { var self = this; return cart.lines.reduce(function (s, l) { return s + self.lineAmount(l); }, 0); },
      due: function () { return this.quote ? num(this.quote.due) : this.localTotal(this.cart); },
      payload: function () {
        return {
          customer_id: this.cart.customer ? this.cart.customer.id : null,
          referral_code: this.cart.referral || null,
          redeem_points: this.cart.points ? num(this.cart.points) : null,
          lines: this.cart.lines.map(function (l) { return { item_id: l.item_id, qty: String(l.qty), discount_percentage: l.discount === '' ? null : l.discount, serial_nos: l.serials || null }; }),
        };
      },
      requestQuote: function () {
        var self = this;
        clearTimeout(quoteTimer);
        if (!this.cart.lines.length) { this.quote = null; return; }
        var rev = this.cart.rev, id = this.cart.id;
        this.quote = this.quote && this.quote._cart === id && this.quote._rev === rev ? this.quote : null;
        quoteTimer = setTimeout(function () {
          self.call('POST', cfg.urls.quote, self.payload()).then(function (data) {
            if (self.cart.id === id && self.cart.rev === rev) { data._cart = id; data._rev = rev; self.quote = data; }
          }).catch(function () {});
        }, 300);
      },
      /** The lines as the invoice will have them (with promotions and free items) once priced; until then, as scanned. */
      shownLines: function () {
        var self = this;
        if (this.quote) {
          var seen = {};
          return this.quote.lines.map(function (l, n) {
            var index = l.is_free_item ? -1 : self.cart.lines.findIndex(function (c) { return c.item_id === l.item_id; });
            seen[l.item_id] = true;
            return { key: 'q' + n + '-' + l.item_id, index: index, name: l.item_name, qty: Number(l.qty), rate: l.rate, discount: index >= 0 ? self.cart.lines[index].discount : '',
              amount: l.amount, free: l.is_free_item };
          });
        }
        return this.cart.lines.map(function (l, i) {
          return { key: 'c' + i + '-' + l.item_id, index: i, name: l.name, qty: l.qty, rate: num(l.price) * (1 - num(l.discount) / 100), discount: l.discount, amount: self.lineAmount(l), free: false };
        });
      },

      /* ---------- Holding carts ---------- */
      hold: function () {
        if (!this.cart.lines.length) return;
        this.held.push(this.cart);
        this.cart = this.newCart();
        this.quote = null;
        this.mode = 'sell';
        this.save();
        this.focusScan();
      },
      resume: function (id) {
        var i = this.held.findIndex(function (c) { return c.id === id; });
        if (i === -1) return;
        var cart = this.held.splice(i, 1)[0];
        if (this.cart.lines.length) this.held.push(this.cart);
        this.cart = cart;
        this.quote = null;
        this.mode = 'sell';
        this.changed();
      },

      /* ---------- Paying ---------- */
      startPay: function () {
        if (!this.cart.lines.length) return;
        this.mode = 'pay';
        this.amounts = {};
        var cash = cfg.methods.find(function (m) { return m.cash; });
        if (cash) this.amounts[cash.id] = String(this.round(this.due()));
        var self = this;
        this.$nextTick(function () { var input = self.$root.querySelector('.zx-pos-method input'); if (input) { input.focus(); input.select(); } });
      },
      paid: function () { var self = this; return Object.keys(this.amounts).reduce(function (s, k) { return s + num(self.amounts[k]); }, 0); },
      quickCash: function () {
        var due = this.due(), out = [];
        [250, 500, 1000, 5000, 10000, 25000, 50000].forEach(function (note) {
          var v = Math.ceil(due / note) * note;
          if (v > due && out.indexOf(v) === -1 && out.length < 3) out.push(v);
        });
        return out;
      },
      setCash: function (v) { var cash = cfg.methods.find(function (m) { return m.cash; }); if (cash) this.amounts[cash.id] = String(v); },
      complete: function (approvalPin) {
        var self = this;
        if (this.busy || !this.cart.lines.length) return;
        var body = this.payload();
        body.client_id = this.cart.id;
        body.approval_pin = approvalPin || null;
        body.payments = cfg.methods.map(function (m) { return { payment_method_id: m.id, amount: String(num(self.amounts[m.id])) }; }).filter(function (p) { return num(p.amount) > 0; });
        this.busy = true;
        this.call('POST', cfg.urls.checkout, body).then(function (sale) {
          self.busy = false;
          self.pin.open = false;
          self.print(sale.receipt_url);
          self.say('success', cfg.t.sold.replace(':name', sale.name) + (num(sale.change) > 0 ? ' · ' + cfg.t.change + ': ' + self.money(sale.change) : ''));
          self.cart = self.newCart();
          self.quote = null;
          self.mode = 'sell';
          self.save();
          self.focusScan();
        }).catch(function (e) {
          self.busy = false;
          if (e.errors && e.errors.approval_pin) { self.askPin(e.errors.approval_pin[0], function (pin) { self.complete(pin); }); return; }
          self.say('error', e.message);
        });
      },
      print: function (url) { this.$refs.printer.src = url; },

      /* ---------- Price check ---------- */
      priceCheck: function (item) {
        var self = this;
        this.mode = 'sell';
        this.call('GET', cfg.urls.price.replace(/\/0$/, '/' + item.id)).then(function (data) {
          self.priceCard = data;
          clearTimeout(self._cardTimer);
          self._cardTimer = setTimeout(function () { self.priceCard = null; }, 8000);
        }).catch(function (e) { self.priceCard = { item_name: item.name, price: item.price, stock: '?' }; self.say('error', e.message); });
      },

      /* ---------- Returns ---------- */
      findSale: function (number) {
        var self = this;
        if (!number) return;
        this.search = '';
        this.call('GET', cfg.urls.sale + '?number=' + encodeURIComponent(number)).then(function (sale) {
          self.returnSale = sale;
          self.returnQty = {};
          self.message = null;
        }).catch(function (e) { self.say('error', e.message); });
      },
      returnTotal: function () {
        var self = this;
        if (this.returnSale && this.returnSale.noReceipt) return this.returnSale.lines.reduce(function (s, l) { return s + num(l.qty) * num(l.rate); }, 0);
        return this.returnSale ? this.returnSale.lines.reduce(function (s, l) { return s + Math.min(num(self.returnQty[l.invoice_detail_id]), num(l.returnable)) * num(l.rate); }, 0) : 0;
      },
      /** No receipt: scan what comes back; priced at today's price, a manager approves (spec §6.4). */
      noReceipt: function () { this.mode = 'return'; this.returnSale = { noReceipt: true, name: cfg.t.noReceipt, lines: [] }; this.focusScan(); },
      addReturn: function (item, qty, serial) {
        if (!this.returnSale || !this.returnSale.noReceipt) return;
        if (item.batch) { this.say('error', cfg.t.batchNeedsReceipt.replace(':item', item.name)); return; }
        if (item.serial && !serial) { this.awaitSerial = item; this.say('info', cfg.t.scanSerial.replace(':item', item.name)); return; }
        var lines = this.returnSale.lines;
        var line = lines.find(function (l) { return l.item_id === item.id; });
        if (!line) { line = { item_id: item.id, item_name: item.name, rate: item.price, qty: 0, serials: item.serial ? [] : null, invoice_detail_id: 'n' + item.id }; lines.push(line); }
        if (serial) { if (line.serials.indexOf(serial) === -1) line.serials.push(serial); line.qty = line.serials.length; } else { line.qty = num(line.qty) + qty; }
        this.focusScan();
      },
      refund: function (approvalPin, clientId) {
        var self = this;
        clientId = clientId || uuid();
        var noReceipt = !!this.returnSale.noReceipt;
        var lines = noReceipt
          ? this.returnSale.lines.map(function (l) { return { item_id: l.item_id, qty: String(l.qty), serial_nos: l.serials }; }).filter(function (l) { return num(l.qty) > 0; })
          : this.returnSale.lines.map(function (l) { return { invoice_detail_id: l.invoice_detail_id, qty: String(num(self.returnQty[l.invoice_detail_id])) }; }).filter(function (l) { return num(l.qty) > 0; });
        this.call('POST', cfg.urls.refund, { client_id: clientId, invoice_id: noReceipt ? null : this.returnSale.id, without_receipt: noReceipt,
          customer_id: this.cart.customer ? this.cart.customer.id : null, payment_method_id: this.returnMethod, lines: lines, approval_pin: approvalPin || null })
          .then(function (ret) {
            self.pin.open = false;
            self.say('success', cfg.t.refunded.replace(':amount', self.money(ret.grand_total)));
            self.returnSale = null;
            self.mode = 'sell';
            self.focusScan();
          }).catch(function (e) {
            if (e.errors && e.errors.approval_pin) { self.askPin(e.errors.approval_pin[0], function (pin) { self.refund(pin, clientId); }); return; }
            self.say('error', e.message);
          });
      },

      /* ---------- Customer ---------- */
      openCustomers: function () { var self = this; this.customerSearch = !this.customerSearch; this.$nextTick(function () { if (self.$refs.customerInput) self.$refs.customerInput.focus(); }); },
      findCustomers: function () {
        var self = this;
        this.call('GET', cfg.urls.customers + '?q=' + encodeURIComponent(this.customerQuery)).then(function (list) { self.customers = list; }).catch(function () {});
      },
      chooseCustomer: function (c) { this.cart.customer = c.id === cfg.profile.walkInId ? null : c; this.customerSearch = false; this.changed(); },

      /* ---------- Modes, keys, messages ---------- */
      setMode: function (mode) {
        this.mode = this.mode === mode ? 'sell' : mode;
        this.priceCard = null;
        if (this.mode !== 'return') this.returnSale = null;
        this.focusScan();
      },
      key: function (e) {
        var keys = { F2: 'price', F8: 'return' };
        if (keys[e.key]) { e.preventDefault(); this.setMode(keys[e.key]); return; }
        if (e.key === 'F4') { e.preventDefault(); this.hold(); return; }
        if (e.key === 'F9') { e.preventDefault(); this.mode === 'pay' ? this.complete() : this.startPay(); return; }
        if (e.key === 'Escape') { this.awaitSerial = null; this.mode = 'sell'; this.priceCard = null; this.returnSale = null; this.suggestions = []; this.customerSearch = false; this.focusScan(); }
      },
      askPin: function (reasons, retry) {
        var self = this;
        this.pin = { open: true, value: '', reasons: reasons, retry: function () { retry(self.pin.value); } };
        this.$nextTick(function () { self.$refs.pinInput.focus(); });
      },
      say: function (type, text) {
        var self = this;
        this.message = { type: type, text: text };
        clearTimeout(this._msgTimer);
        this._msgTimer = setTimeout(function () { self.message = null; }, type === 'error' ? 8000 : 5000);
      },
      focusScan: function () { var self = this; this.$nextTick(function () { if (self.mode !== 'pay' && !self.customerSearch && !self.pin.open && self.$refs.scan) self.$refs.scan.focus(); }); },
      closeShift: function () {
        if (this.held.length && !confirm(cfg.t.heldWarn.replace(':count', this.held.length))) return;
        window.location.href = cfg.urls.shift;
      },

      /* ---------- Helpers ---------- */
      round: function (v) { var f = Math.pow(10, cfg.decimals); return Math.round(v * f) / f; },
      money: function (v) {
        if (v === null || v === undefined || v === '') return '';
        return Number(v).toLocaleString('en-US', { minimumFractionDigits: cfg.decimals, maximumFractionDigits: cfg.decimals });
      },
      time: function (ts) { var d = new Date(ts); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); },
      call: function (method, url, body) {
        return fetch(url, {
          method: method,
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' },
          body: body ? JSON.stringify(body) : undefined,
          credentials: 'same-origin',
        }).then(function (r) {
          return r.json().catch(function () { return {}; }).then(function (data) {
            if (r.ok) return data;
            var errors = data.errors || null;
            var first = errors ? Object.values(errors)[0][0] : (data.message || ('HTTP ' + r.status));
            throw { status: r.status, errors: errors, message: first };
          });
        });
      },
    };
  };
})();
