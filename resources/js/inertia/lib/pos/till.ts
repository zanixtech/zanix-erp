/* Zanix POS till (spec §6.4).
   Scans are looked up in the browser: the till's catalogue (items, barcodes,
   prices) is kept in IndexedDB and in memory, so a scan never waits for the
   server. Carts live on the till (several at once: hold and resume), and the
   server is called to price the cart exactly in the background, to pay, to
   check a price and to refund. Without a connection the till sells for cash
   and keeps the sales in an outbox until the internet is back.

   The till is a small store: its methods change it and tell the screen, which
   reads it with useSyncExternalStore. */
import { code128, esc, num, Outbox, readCatalogue, uuid, western, writeCatalogue, type CatalogueItem, type CatalogueUnit, type OfflineSale, type Tax } from './storage';

export type TillConfig = {
    shift: { id: number; name: string };
    profile: { id: number; name: string; walkInId: number | null; walkInName: string };
    methods: { id: number; name: string; cash: boolean }[];
    decimals: number;
    currency: string;
    urls: { catalogue: string; quote: string; checkout: string; price: string; sale: string; refund: string; refundQuote: string; customers: string; receipt: string; shift: string; offline: string; sw: string };
    company: { name: string; taxId: string | null };
    csrf: string;
};
export type Translate = (english: string, replace?: Record<string, string | number>) => string;

export type Customer = { id: number; name: string };
/** "uom_id" and "uom": the unit it sells in when that isn't the stock unit (a set). */
export type CartLine = { item_id: number; uom_id?: number | null; uom?: string | null; code: string; name: string; price: string | number | null; qty: number | string; discount: string; serials?: string[] };
export type Cart = { id: string; rev: number; lines: CartLine[]; customer: Customer | null; referral: string; points: string; createdAt: number };
export type QuoteLine = { item_id: number; uom_id: number | null; uom: string | null; item_name: string; qty: string; rate: string; amount: string; is_free_item: boolean };
export type Quote = {
    lines: QuoteLine[];
    total: string;
    due: string;
    total_taxes: string;
    referral_discount: string;
    loyalty_amount: string;
    loyalty_balance: number | null;
    _cart?: string;
    _rev?: number;
};
export type PriceCard = { item_name: string; uom?: string | null; stock_uom?: string | null; price: string | number | null; rate?: string; discount_percentage?: string; stock: string | number; free_items?: { qty: string; item_name: string }[] };
export type ReturnLine = { invoice_detail_id: number | string; item_id?: number; uom_id?: number | null; uom?: string | null; item_name: string; rate: string | number | null; qty: number | string; returnable?: string; serials?: string[] | null };
export type ReturnSale = { id?: number; name: string; customer?: string; posting_date?: string; noReceipt?: boolean; lines: ReturnLine[] };
export type ShownLine = { key: string; index: number; name: string; uom: string | null; units: CatalogueUnit[]; uomId: number | null; stockUom: string; qty: number | string; rate: number | string; discount: string; amount: number | string; free: boolean };
export type Mode = 'sell' | 'pay' | 'price' | 'return';
type Failure = { network?: boolean; status?: number; errors?: Record<string, string[]> | null; message: string };

/** What the screen does for the till: put the cursor somewhere, print a receipt. */
export type TillScreen = { focus: (what: 'scan' | 'pay' | 'pin' | 'customer') => void; print: (url: string) => void; printHtml: (html: string) => void };

export class Till {
    // The catalogue stays outside what the screen watches: thousands of items, read only.
    private items = new Map<number, CatalogueItem & { _search: string }>();
    private byBarcode = new Map<string, { item: CatalogueItem; unit: CatalogueUnit | null }>();
    private byCode = new Map<string, CatalogueItem & { _search: string }>();
    private bySerial = new Map<string, number>();
    private taxes: Tax[] = [];
    private version: string | null = null;
    private storeKey: string;
    private quoteTimer: ReturnType<typeof setTimeout> | undefined;
    private returnTimer: ReturnType<typeof setTimeout> | undefined;
    private returnAsked = 0;
    private messageTimer: ReturnType<typeof setTimeout> | undefined;
    private cardTimer: ReturnType<typeof setTimeout> | undefined;
    private timers: ReturnType<typeof setInterval>[] = [];
    private listeners = new Set<() => void>();
    private tick = 0;
    private pinRetry: (pin: string) => void = () => undefined;

    cart: Cart;
    held: Cart[] = [];
    quote: Quote | null = null;
    mode: Mode = 'sell';
    search = '';
    suggestions: CatalogueItem[] = [];
    suggestion = 0;
    lastIndex = -1;
    message: { type: 'error' | 'success' | 'info'; text: string } | null = null;
    status: string;
    online = navigator.onLine;
    waiting = 0; // offline sales in the outbox
    syncing = false;
    priceCard: PriceCard | null = null;
    returnSale: ReturnSale | null = null;
    returnQty: Record<string, string> = {};
    returnTotal: string | null = null;
    returnMethod: number | null;
    amounts: Record<number, string> = {};
    busy = false;
    awaitSerial: CatalogueItem | null = null;
    customerSearch = false;
    customerQuery = '';
    customers: Customer[] = [];
    pin = { open: false, value: '', reasons: '' };
    confirmClose = false;

    constructor(
        readonly cfg: TillConfig,
        private t: Translate,
        private screen: TillScreen,
    ) {
        this.storeKey = `zx-pos-carts-${cfg.shift.id}`;
        this.status = t('Loading items…');
        this.returnMethod = cfg.methods[0]?.id ?? null;
        this.cart = this.newCart();
    }

    /* ---------- The screen watches the till ---------- */
    subscribe = (listener: () => void) => {
        this.listeners.add(listener);
        return () => this.listeners.delete(listener);
    };
    snapshot = () => this.tick;
    private emit() {
        this.tick++;
        this.listeners.forEach((l) => l());
    }
    /** Changes a value the screen shows (a typed amount, the customer search…). */
    set<K extends keyof this>(key: K, value: this[K]) {
        this[key] = value;
        this.emit();
    }

    start() {
        let saved: { cart?: Cart; held?: Cart[] } | null = null;
        try {
            saved = JSON.parse(localStorage.getItem(this.storeKey) || 'null');
        } catch {
            saved = null;
        }
        this.cart = saved?.cart ?? this.newCart();
        this.held = saved?.held ?? [];
        this.loadCatalogue();
        this.timers.push(setInterval(() => this.refreshCatalogue(), 5 * 60 * 1000));
        this.requestQuote();
        this.focusScan();
        // Offline mode (spec §6.4): the page and its files stay on the till; sales wait in the outbox until the internet is back.
        if ('serviceWorker' in navigator) navigator.serviceWorker.register(this.cfg.urls.sw, { scope: '/' }).catch(() => undefined);
        window.addEventListener('online', this.wentOnline);
        window.addEventListener('offline', this.wentOffline);
        this.timers.push(setInterval(() => this.waiting && this.sync(), 20000));
        Outbox.all()
            .then((list) => {
                this.waiting = list.length;
                this.emit();
                if (list.length) this.sync();
            })
            .catch(() => undefined);
        this.emit();
    }

    stop() {
        this.timers.forEach(clearInterval);
        clearTimeout(this.quoteTimer);
        clearTimeout(this.returnTimer);
        clearTimeout(this.messageTimer);
        clearTimeout(this.cardTimer);
        window.removeEventListener('online', this.wentOnline);
        window.removeEventListener('offline', this.wentOffline);
    }
    private wentOnline = () => {
        this.online = true;
        this.emit();
        this.sync();
    };
    private wentOffline = () => {
        this.online = false;
        this.emit();
    };

    /* ---------- Offline ---------- */
    /** What an offline sale comes to: catalogue prices, the cashier's line discounts, the default taxes added on top. */
    offlineDue() {
        const net = this.localTotal(this.cart);
        const added = this.taxes.filter((t) => !t.included).reduce((s, t) => s + (net * num(t.rate)) / 100, 0);
        return this.round(net + added);
    }
    private completeOffline() {
        const t = this.t;
        const cash = this.cfg.methods.find((m) => m.cash);
        const other = this.cfg.methods.some((m) => !m.cash && num(this.amounts[m.id]) > 0);
        if (other || !cash) return this.say('error', t('Offline, sales are cash only. Take cash, or wait for the connection.'));
        if (this.cart.referral || this.cart.points) return this.say('error', t('Referral codes and loyalty points need the connection. Remove them, or wait.'));
        const due = this.offlineDue();
        const paid = num(this.amounts[cash.id]);
        if (paid < due) return this.say('error', `${t('Left to pay')}: ${this.money(due - paid)}`);
        const sale: OfflineSale = {
            client_id: this.cart.id,
            sold_at: new Date().toISOString(),
            customer_id: this.cart.customer ? this.cart.customer.id : null,
            cash: String(due),
            lines: this.cart.lines.map((l) => ({ item_id: l.item_id, uom_id: l.uom_id ?? null, uom: l.uom ?? null, qty: String(l.qty), rate: String(this.round(num(l.price) * (1 - num(l.discount) / 100))), serial_nos: l.serials || null })),
        };
        const receipt = this.offlineReceipt(sale, paid - due);
        Outbox.put(sale)
            .then(() => {
                this.waiting++;
                this.screen.printHtml(receipt);
                this.say('success', t('Offline sale :code kept on this till; it is sent when the internet is back.', { code: this.offlineCode(sale.client_id) }) + (paid > due ? ` · ${t('Change')}: ${this.money(paid - due)}` : ''));
                this.cart = this.newCart();
                this.quote = null;
                this.mode = 'sell';
                this.save();
                this.focusScan();
                this.emit();
            })
            .catch(() => this.say('error', t('This browser couldn\'t keep the sale. Don\'t give the goods; try again or use another till.')));
    }
    offlineCode(id: string) {
        return `OFF-${id.replace(/-/g, '').slice(0, 8).toUpperCase()}`;
    }
    private offlineReceipt(sale: OfflineSale, change: number) {
        const t = this.t;
        const code = this.offlineCode(sale.client_id);
        let total = 0;
        const rows = sale.lines
            .map((l) => {
                const item = this.items.get(l.item_id) || { name: `#${l.item_id}` };
                const amount = num(l.qty) * num(l.rate);
                total += amount;
                return `<tr><td colspan="2">${esc(item.name)}${l.serial_nos ? ` · ${esc(l.serial_nos.join(', '))}` : ''}</td></tr><tr><td class="m">${num(l.qty)}${l.uom ? ` ${esc(l.uom)}` : ''} × ${this.money(l.rate)}</td><td class="n">${this.money(amount)}</td></tr>`;
            })
            .join('');
        const taxRows = this.taxes
            .filter((x) => !x.included)
            .map((x) => `<tr><td>${esc(t('Taxes'))} ${num(x.rate)}%</td><td class="n">${this.money((total * num(x.rate)) / 100)}</td></tr>`)
            .join('');
        const cash = this.cfg.methods.find((m) => m.cash);
        return (
            `<!DOCTYPE html><html dir="${document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr'}"><head><meta charset="utf-8"><style>@page{size:80mm auto;margin:0}body{width:72mm;margin:0 auto;padding:4mm 0;font:12px system-ui,sans-serif}h1{font-size:15px;text-align:center;margin:0}.c{text-align:center}.m{font-size:11px;color:#333}table{width:100%;border-collapse:collapse;margin-top:6px}td{padding:2px 0}.n{text-align:end;white-space:nowrap}.t td{font-weight:700;font-size:14px;border-top:1px dashed #000}svg{max-width:100%;height:40px}</style></head>` +
            `<body onload="window.print()"><h1>${esc(this.cfg.company.name)}</h1>${this.cfg.company.taxId ? `<div class="c m">${esc(t('Tax ID'))}: ${esc(this.cfg.company.taxId)}</div>` : ''}` +
            `<div class="c m">${esc(t('Offline sale'))} · ${code} · ${new Date(sale.sold_at).toLocaleString('en-GB')}</div><table>${rows}${taxRows}` +
            `<tr class="t"><td>${esc(t('To pay'))}</td><td class="n">${this.money(sale.cash)} ${esc(this.cfg.currency)}</td></tr>` +
            `<tr><td>${esc(cash?.name)}</td><td class="n">${this.money(num(sale.cash) + change)}</td></tr>` +
            (change > 0 ? `<tr><td>${esc(t('Change'))}</td><td class="n">${this.money(change)}</td></tr>` : '') +
            `</table><div class="c" style="margin-top:8px">${code128(code)}</div><div class="c m">${esc(t('Keep this receipt for returns.'))}</div></body></html>`
        );
    }
    /** Sends the outbox, oldest first; a sale the server can't record is held there for a manager, never lost. */
    sync() {
        if (this.syncing) return;
        this.syncing = true;
        Outbox.all()
            .then((list) => {
                const next = (i: number): void => {
                    this.waiting = list.length - i;
                    this.emit();
                    if (i >= list.length) {
                        this.syncing = false;
                        return;
                    }
                    this.call<{ status: 'done' | 'held'; error?: string }>('POST', this.cfg.urls.offline, list[i])
                        .then((result) => {
                            this.online = true;
                            if (result.status === 'held') {
                                this.say('error', this.t('Offline sale :code couldn\'t be recorded and is held for a manager: :error', { code: this.offlineCode(list[i].client_id), error: result.error ?? '' }));
                            }
                            return Outbox.remove(list[i].client_id).then(() => next(i + 1));
                        })
                        .catch((e: Failure) => {
                            this.syncing = false;
                            if (e.status === 401 || e.status === 419) this.say('error', this.t('Sign in again to send the :count offline sales.', { count: list.length - i }));
                        });
                };
                next(0);
            })
            .catch(() => {
                this.syncing = false;
            });
    }

    /* ---------- Catalogue ---------- */
    private index(list: CatalogueItem[], full: boolean) {
        if (full) {
            this.items.clear();
            this.byBarcode.clear();
            this.byCode.clear();
        }
        list.forEach((raw) => {
            this.forget(raw.id);
            const item = { ...raw, _search: `${raw.name} ${raw.code}`.toLowerCase() };
            this.items.set(item.id, item);
            this.byCode.set(String(item.code).toUpperCase(), item);
            item.barcodes.forEach((b) => this.byBarcode.set(String(b), { item, unit: null }));
            (item.units ?? []).forEach((unit) => unit.barcodes.forEach((b) => this.byBarcode.set(String(b), { item, unit })));
        });
    }
    /** An item changed or deleted in the office: it and its barcodes go. */
    private forget(id: number) {
        const item = this.items.get(id);
        if (!item) return;
        // A barcode may have moved to another item since.
        [...item.barcodes, ...(item.units ?? []).flatMap((u) => u.barcodes)].forEach((b) => {
            if (this.byBarcode.get(String(b))?.item.id === id) this.byBarcode.delete(String(b));
        });
        if (this.byCode.get(String(item.code).toUpperCase())?.id === id) this.byCode.delete(String(item.code).toUpperCase());
        this.items.delete(id);
    }
    private ready() {
        return this.t(':count items ready', { count: this.items.size });
    }
    private loadCatalogue() {
        readCatalogue(`profile-${this.cfg.profile.id}`).then((stored) => {
            if (stored?.items) {
                this.index(stored.items, true);
                this.bySerial = new Map(stored.serials || []);
                this.taxes = stored.taxes || [];
                this.version = stored.version;
                this.status = this.ready();
                this.emit();
                // Kept before items had other units: fetched whole once.
                if (stored.units) this.refreshCatalogue();
                else this.fetchCatalogue(null);
            } else {
                this.fetchCatalogue(null);
            }
        });
    }
    private refreshCatalogue() {
        this.fetchCatalogue(this.version || null);
    }
    private fetchCatalogue(since: string | null) {
        return this.call<{ items: CatalogueItem[]; full: boolean; removed?: number[]; serials?: [string | number, number][]; taxes?: Tax[]; version: string }>(
            'GET',
            this.cfg.urls.catalogue + (since ? `?since=${encodeURIComponent(since)}` : ''),
        )
            .then((data) => {
                this.index(data.items, data.full);
                (data.removed ?? []).forEach((id) => this.forget(id));
                this.bySerial = new Map((data.serials || []).map((s) => [String(s[0]), s[1]]));
                this.taxes = data.taxes || [];
                this.online = true;
                this.version = data.version;
                this.status = this.ready();
                writeCatalogue(`profile-${this.cfg.profile.id}`, {
                    units: true,
                    version: data.version,
                    items: Array.from(this.items.values()).map((i) => ({ id: i.id, code: i.code, name: i.name, barcodes: i.barcodes, uom: i.uom, price: i.price, units: i.units, enabled: i.enabled, batch: i.batch, serial: i.serial })),
                    serials: Array.from(this.bySerial.entries()),
                    taxes: this.taxes,
                });
                this.emit();
            })
            .catch(() => {
                this.online = false;
                this.status = this.items.size ? this.ready() : this.t('Loading items…');
                this.emit();
            });
    }

    /* ---------- Scanning ---------- */
    enter() {
        let text = western(this.search).trim();
        if (this.awaitSerial) {
            this.search = '';
            return this.takeSerial(text);
        }
        if (this.mode === 'return' && !this.returnSale?.noReceipt) return this.findSale(text);
        if (!text) {
            if (this.mode === 'pay') this.complete();
            return;
        }
        if (this.mode !== 'return' && this.bySerial.has(text)) {
            this.search = '';
            return this.addSerial(this.items.get(this.bySerial.get(text) as number), text);
        }
        let qty = 1;
        const m = text.match(/^(\d+(?:\.\d+)?)\*(.+)$/); // "3*barcode" sells 3
        if (m) {
            qty = num(m[1]);
            text = m[2].trim();
        }
        const scanned = this.byBarcode.get(text);
        const item = scanned?.item || this.byCode.get(text.toUpperCase()) || (this.suggestions.length ? this.suggestions[this.suggestion] : null);
        this.search = '';
        this.suggestions = [];
        if (!item) return this.say('error', this.t('No item ":code".', { code: text }));
        this.add(item, qty, scanned ? scanned.unit : undefined);
    }
    typed(value: string) {
        this.search = value;
        const q = value.trim().toLowerCase();
        // Digits only is a barcode on its way: no searching while the scanner types.
        if (q.length < 2 || /^[\d*]+$/.test(q) || this.mode === 'return') {
            this.suggestions = [];
        } else {
            const found: CatalogueItem[] = [];
            for (const item of this.items.values()) {
                if (item.enabled && item._search.includes(q)) {
                    found.push(item);
                    if (found.length === 8) break;
                }
            }
            this.suggestions = found;
            this.suggestion = 0;
        }
        this.emit();
    }
    moveSuggestion(d: number) {
        if (this.suggestions.length) this.suggestion = (this.suggestion + d + this.suggestions.length) % this.suggestions.length;
        this.emit();
    }
    pick(item: CatalogueItem) {
        this.search = '';
        this.suggestions = [];
        this.add(item, 1);
    }
    /** "chosen": the unit whose barcode was scanned (null: one piece). Without it, by code or name. */
    add(item: CatalogueItem, qty: number, chosen?: CatalogueUnit | null) {
        const t = this.t;
        // Found by name and sold only in sets (no price per piece): a set. A scanned piece never becomes one.
        const unit = chosen !== undefined ? chosen : item.price === null && !item.serial ? ((item.units ?? []).find((u) => u.price !== null) ?? null) : null;
        if (this.mode === 'price') return this.priceCheck(item, unit);
        if (!item.enabled) return this.say('error', t(':item is disabled.', { item: item.name }));
        if ((unit ?? item).price === null) return this.say('error', t(':item has no price in this till\'s price list.', { item: item.name }));
        if (unit && item.serial) return this.say('error', t(':item is sold by serial number: scan each one, not the :unit.', { item: item.name, unit: unit.name }));
        if (this.mode === 'return') return this.addReturn(item, qty, undefined, unit);
        // A serial item is sold one unit at a time, by its serial number.
        if (item.serial) {
            this.awaitSerial = item;
            return this.say('info', t('Scan the serial number of :item', { item: item.name }));
        }
        if (this.mode === 'pay') this.mode = 'sell';
        let i = this.lineOf(item.id, unit?.id ?? null);
        if (i === -1) {
            this.cart.lines.push({ item_id: item.id, uom_id: unit?.id ?? null, uom: unit?.name ?? null, code: item.code, name: item.name, price: (unit ?? item).price, qty, discount: '' });
            i = this.cart.lines.length - 1;
        } else {
            this.cart.lines[i].qty = num(this.cart.lines[i].qty) + qty;
        }
        this.lastIndex = i;
        this.message = null;
        this.changed();
    }
    /** Pieces and sets of one item are lines of their own. */
    private lineOf(itemId: number, uomId: number | null) {
        return this.cart.lines.findIndex((l) => l.item_id === itemId && (l.uom_id ?? null) === uomId);
    }
    /** Sells a line in another unit: 1 piece becomes 1 set. It joins a line already in that unit. */
    setUnit(i: number, uomId: number | null) {
        const line = this.cart.lines[i];
        const item = line && this.items.get(line.item_id);
        const unit = uomId === null ? null : (item?.units ?? []).find((u) => u.id === uomId);
        if (!item || unit === undefined || line.serials || (line.uom_id ?? null) === uomId) return this.emit();
        if ((unit ?? item).price === null) {
            this.say('error', this.t(':item has no price in this till\'s price list.', { item: item.name }));
            return;
        }
        const other = this.lineOf(line.item_id, uomId);
        if (other !== -1) {
            this.cart.lines[other].qty = num(this.cart.lines[other].qty) + num(line.qty);
            this.cart.lines.splice(i, 1);
        } else {
            this.cart.lines[i] = { ...line, uom_id: unit?.id ?? null, uom: unit?.name ?? null, price: (unit ?? item).price };
        }
        this.lastIndex = this.lineOf(line.item_id, uomId);
        this.message = null;
        this.changed();
    }
    private takeSerial(serial: string) {
        const item = this.awaitSerial as CatalogueItem;
        this.awaitSerial = null;
        if (!serial) return this.emit();
        if (this.mode === 'return') return this.addReturn(item, 1, serial);
        if (this.bySerial.get(serial) !== item.id) return this.say('error', this.t(':serial isn\'t a serial number of :item in stock here.', { serial, item: item.name }));
        this.addSerial(item, serial);
    }
    private addSerial(item: CatalogueItem | undefined, serial: string) {
        if (!item) return this.emit();
        if (this.mode === 'pay') this.mode = 'sell';
        if (this.cart.lines.some((l) => (l.serials || []).includes(serial))) return this.say('error', this.t(':serial is already in the cart.', { serial }));
        let i = this.cart.lines.findIndex((l) => l.item_id === item.id);
        if (i === -1) {
            this.cart.lines.push({ item_id: item.id, code: item.code, name: item.name, price: item.price, qty: 1, discount: '', serials: [serial] });
            i = this.cart.lines.length - 1;
        } else {
            const line = this.cart.lines[i];
            line.serials = [...(line.serials || []), serial];
            line.qty = line.serials.length;
        }
        this.lastIndex = i;
        this.message = null;
        this.changed();
    }
    step(i: number, d: number) {
        const line = this.cart.lines[i];
        if (line.serials) {
            // One serial per unit: adding asks for the next serial; taking away drops the last one.
            if (d > 0) {
                this.awaitSerial = this.items.get(line.item_id) ?? null;
                this.say('info', this.t('Scan the serial number of :item', { item: line.name }));
                return this.focusScan();
            }
            line.serials.pop();
            if (!line.serials.length) return this.remove(i);
            line.qty = line.serials.length;
            return this.changed();
        }
        const q = num(line.qty) + d;
        if (q <= 0) return this.remove(i);
        line.qty = q;
        this.changed();
    }
    setQty(i: number, v: string) {
        if (this.cart.lines[i].serials) return this.changed();
        const q = num(v);
        if (q <= 0) return this.remove(i);
        this.cart.lines[i].qty = q;
        this.changed();
    }
    setDiscount(i: number, v: string) {
        this.cart.lines[i].discount = v === '' ? '' : String(Math.min(100, Math.max(0, num(v))));
        this.changed();
    }
    remove(i: number) {
        this.cart.lines.splice(i, 1);
        this.lastIndex = -1;
        this.changed();
    }

    /* ---------- Cart, totals and the background price ---------- */
    private newCart(): Cart {
        return { id: uuid(), rev: 0, lines: [], customer: null, referral: '', points: '', createdAt: Date.now() };
    }
    changed() {
        this.cart.rev++;
        this.save();
        this.requestQuote();
        this.focusScan();
        this.emit();
    }
    private save() {
        try {
            localStorage.setItem(this.storeKey, JSON.stringify({ cart: this.cart, held: this.held }));
        } catch {
            // A full or blocked storage only loses the carts on reload.
        }
    }
    lineAmount(l: CartLine) {
        return num(l.qty) * num(l.price) * (1 - num(l.discount) / 100);
    }
    localTotal(cart: Cart) {
        return cart.lines.reduce((s, l) => s + this.lineAmount(l), 0);
    }
    due() {
        return this.quote ? num(this.quote.due) : this.online ? this.localTotal(this.cart) : this.offlineDue();
    }
    private payload() {
        return {
            customer_id: this.cart.customer ? this.cart.customer.id : null,
            referral_code: this.cart.referral || null,
            redeem_points: this.cart.points ? num(this.cart.points) : null,
            lines: this.cart.lines.map((l) => ({ item_id: l.item_id, uom_id: l.uom_id ?? null, qty: String(l.qty), discount_percentage: l.discount === '' ? null : l.discount, serial_nos: l.serials || null })),
        };
    }
    private requestQuote() {
        clearTimeout(this.quoteTimer);
        if (!this.cart.lines.length || !this.online) {
            this.quote = null;
            return;
        }
        const { rev, id } = this.cart;
        this.quote = this.quote && this.quote._cart === id && this.quote._rev === rev ? this.quote : null;
        this.quoteTimer = setTimeout(() => {
            this.call<Quote>('POST', this.cfg.urls.quote, this.payload())
                .then((data) => {
                    if (this.cart.id === id && this.cart.rev === rev) {
                        this.quote = { ...data, _cart: id, _rev: rev };
                        this.emit();
                    }
                })
                .catch(() => undefined);
        }, 300);
    }
    /** The lines as the invoice will have them (with promotions and free items) once priced; until then, as scanned. */
    shownLines(): ShownLine[] {
        // The units a line can be sold in; none to choose for a serial number or an item with one unit.
        const units = (itemId: number, free: boolean) => {
            const item = this.items.get(itemId);
            return { units: item && !item.serial && !free ? (item.units ?? []) : [], stockUom: item?.uom ?? '' };
        };
        if (this.quote) {
            return this.quote.lines.map((l, n) => {
                const index = l.is_free_item ? -1 : this.lineOf(l.item_id, l.uom_id ?? null);
                return {
                    key: `q${n}-${l.item_id}`,
                    index,
                    name: l.item_name,
                    uom: l.uom ?? null,
                    uomId: l.uom_id ?? null,
                    ...units(l.item_id, l.is_free_item),
                    qty: Number(l.qty),
                    rate: l.rate,
                    discount: index >= 0 ? this.cart.lines[index].discount : '',
                    amount: l.amount,
                    free: l.is_free_item,
                };
            });
        }
        return this.cart.lines.map((l, i) => ({
            key: `c${i}-${l.item_id}`,
            index: i,
            name: l.name,
            uom: l.uom ?? null,
            uomId: l.uom_id ?? null,
            ...units(l.item_id, false),
            qty: l.qty,
            rate: num(l.price) * (1 - num(l.discount) / 100),
            discount: l.discount,
            amount: this.lineAmount(l),
            free: false,
        }));
    }

    /* ---------- Holding carts ---------- */
    hold() {
        if (!this.cart.lines.length) return;
        this.held.push(this.cart);
        this.cart = this.newCart();
        this.quote = null;
        this.mode = 'sell';
        this.save();
        this.focusScan();
        this.emit();
    }
    resume(id: string) {
        const i = this.held.findIndex((c) => c.id === id);
        if (i === -1) return;
        const cart = this.held.splice(i, 1)[0];
        if (this.cart.lines.length) this.held.push(this.cart);
        this.cart = cart;
        this.quote = null;
        this.mode = 'sell';
        this.changed();
    }

    /* ---------- Paying ---------- */
    startPay() {
        if (!this.cart.lines.length) return;
        this.mode = 'pay';
        this.amounts = {};
        const cash = this.cfg.methods.find((m) => m.cash);
        if (cash) this.amounts[cash.id] = String(this.round(this.due()));
        this.emit();
        this.screen.focus('pay');
    }
    setAmount(methodId: number, value: string) {
        this.amounts = { ...this.amounts, [methodId]: value };
        this.emit();
    }
    paid() {
        return Object.values(this.amounts).reduce((s, v) => s + num(v), 0);
    }
    quickCash() {
        const due = this.due();
        const out: number[] = [];
        [250, 500, 1000, 5000, 10000, 25000, 50000].forEach((note) => {
            const v = Math.ceil(due / note) * note;
            if (v > due && !out.includes(v) && out.length < 3) out.push(v);
        });
        return out;
    }
    setCash(v: number) {
        const cash = this.cfg.methods.find((m) => m.cash);
        if (cash) this.setAmount(cash.id, String(v));
    }
    complete(approvalPin?: string) {
        if (this.busy || !this.cart.lines.length) return;
        if (!this.online) return this.completeOffline();
        const body = {
            ...this.payload(),
            client_id: this.cart.id,
            approval_pin: approvalPin || null,
            payments: this.cfg.methods.map((m) => ({ payment_method_id: m.id, amount: String(num(this.amounts[m.id])) })).filter((p) => num(p.amount) > 0),
        };
        this.busy = true;
        this.emit();
        this.call<{ name: string; change: string; receipt_url: string }>('POST', this.cfg.urls.checkout, body)
            .then((sale) => {
                this.busy = false;
                this.pin = { open: false, value: '', reasons: '' };
                this.screen.print(sale.receipt_url);
                this.say('success', this.t('Sale :name done.', { name: sale.name }) + (num(sale.change) > 0 ? ` · ${this.t('Change')}: ${this.money(sale.change)}` : ''));
                this.cart = this.newCart();
                this.quote = null;
                this.mode = 'sell';
                this.save();
                this.focusScan();
                this.emit();
            })
            .catch((e: Failure) => {
                this.busy = false;
                if (e.errors?.approval_pin) return this.askPin(e.errors.approval_pin[0], (pin) => this.complete(pin));
                if (e.network) {
                    // The connection dropped: keep the sale on the till.
                    this.online = false;
                    return this.completeOffline();
                }
                this.say('error', e.message);
            });
    }

    /* ---------- Price check ---------- */
    private priceCheck(item: CatalogueItem, unit: CatalogueUnit | null) {
        this.mode = 'sell';
        this.emit();
        this.call<PriceCard>('GET', this.cfg.urls.price.replace(/\/0$/, `/${item.id}`) + (unit ? `?uom=${unit.id}` : ''))
            .then((data) => this.showCard(data))
            .catch((e: Failure) => {
                this.showCard({ item_name: item.name, uom: unit?.name, price: (unit ?? item).price, stock: '?' });
                if (!e.network) this.say('error', e.message);
            });
    }
    private showCard(card: PriceCard) {
        this.priceCard = card;
        clearTimeout(this.cardTimer);
        this.cardTimer = setTimeout(() => this.set('priceCard', null), 8000);
        this.emit();
    }

    /* ---------- Returns ---------- */
    private findSale(number: string) {
        if (!number) return;
        if (!this.online) return this.say('error', this.t('Returns need the connection.'));
        this.search = '';
        this.emit();
        this.call<ReturnSale>('GET', `${this.cfg.urls.sale}?number=${encodeURIComponent(number)}`)
            .then((sale) => {
                this.returnSale = sale;
                this.returnQty = {};
                this.requestReturnTotal();
                this.message = null;
                this.emit();
            })
            .catch((e: Failure) => this.say('error', e.message));
    }
    /** What comes back, as the server takes it. */
    private returnLines() {
        const sale = this.returnSale;
        if (!sale) return [];
        return sale.noReceipt
            ? sale.lines.map((l) => ({ item_id: l.item_id, uom_id: l.uom_id ?? null, qty: String(l.qty), serial_nos: l.serials })).filter((l) => num(l.qty) > 0)
            : sale.lines.map((l) => ({ invoice_detail_id: l.invoice_detail_id, qty: String(num(this.returnQty[l.invoice_detail_id])) })).filter((l) => num(l.qty) > 0);
    }
    /** The refund's exact amount (discounts and taxes of the sale), asked from the server; unknown until it answers. */
    private requestReturnTotal() {
        clearTimeout(this.returnTimer);
        this.returnTotal = null;
        const asked = ++this.returnAsked;
        const sale = this.returnSale;
        const lines = this.returnLines();
        if (!sale || !lines.length) return;
        this.returnTimer = setTimeout(() => {
            this.call<{ grand_total: string }>('POST', this.cfg.urls.refundQuote, {
                invoice_id: sale.noReceipt ? null : sale.id,
                without_receipt: !!sale.noReceipt,
                customer_id: this.cart.customer ? this.cart.customer.id : null,
                lines,
            })
                .then((data) => {
                    if (asked !== this.returnAsked || sale !== this.returnSale) return;
                    this.returnTotal = data.grand_total;
                    this.emit();
                })
                .catch(() => undefined); // The button then shows no amount; refunding says what is wrong.
        }, 250);
    }
    /** No receipt: scan what comes back; priced at today's price, a manager approves (spec §6.4). */
    noReceipt() {
        this.mode = 'return';
        this.returnSale = { noReceipt: true, name: this.t('No receipt'), lines: [] };
        this.requestReturnTotal();
        this.focusScan();
        this.emit();
    }
    setReturnQty(line: ReturnLine, value: string) {
        if (this.returnSale?.noReceipt) line.qty = value;
        else this.returnQty = { ...this.returnQty, [line.invoice_detail_id]: value };
        this.requestReturnTotal();
        this.emit();
    }
    private addReturn(item: CatalogueItem, qty: number, serial?: string, unit: CatalogueUnit | null = null) {
        if (!this.returnSale?.noReceipt) return this.emit();
        if (item.batch) return this.say('error', this.t(':item is a batch item: its return needs the receipt.', { item: item.name }));
        if (item.serial && !serial) {
            this.awaitSerial = item;
            return this.say('info', this.t('Scan the serial number of :item', { item: item.name }));
        }
        const lines = this.returnSale.lines;
        let line = lines.find((l) => l.item_id === item.id && (l.uom_id ?? null) === (unit?.id ?? null));
        if (!line) {
            line = { item_id: item.id, uom_id: unit?.id ?? null, uom: unit?.name ?? null, item_name: item.name, rate: (unit ?? item).price, qty: 0, serials: item.serial ? [] : null, invoice_detail_id: `n${item.id}-${unit?.id ?? 0}` };
            lines.push(line);
        }
        if (serial && line.serials) {
            if (!line.serials.includes(serial)) line.serials.push(serial);
            line.qty = line.serials.length;
        } else {
            line.qty = num(line.qty) + qty;
        }
        this.requestReturnTotal();
        this.focusScan();
        this.emit();
    }
    refund(approvalPin?: string, clientId: string = uuid()) {
        const sale = this.returnSale;
        if (!sale) return;
        const noReceipt = !!sale.noReceipt;
        const lines = this.returnLines();
        this.call<{ grand_total: string }>('POST', this.cfg.urls.refund, {
            client_id: clientId,
            invoice_id: noReceipt ? null : sale.id,
            without_receipt: noReceipt,
            customer_id: this.cart.customer ? this.cart.customer.id : null,
            payment_method_id: this.returnMethod,
            lines,
            approval_pin: approvalPin || null,
        })
            .then((ret) => {
                this.pin = { open: false, value: '', reasons: '' };
                this.say('success', this.t('Refunded :amount.', { amount: this.money(ret.grand_total) }));
                this.returnSale = null;
                this.mode = 'sell';
                this.focusScan();
                this.emit();
            })
            .catch((e: Failure) => {
                if (e.errors?.approval_pin) return this.askPin(e.errors.approval_pin[0], (pin) => this.refund(pin, clientId));
                this.say('error', e.message);
            });
    }

    /* ---------- Customer ---------- */
    openCustomers() {
        this.customerSearch = !this.customerSearch;
        this.emit();
        if (this.customerSearch) this.screen.focus('customer');
    }
    findCustomers(query: string) {
        this.customerQuery = query;
        this.emit();
        this.call<Customer[]>('GET', `${this.cfg.urls.customers}?q=${encodeURIComponent(query)}`)
            .then((list) => this.set('customers', list))
            .catch(() => undefined);
    }
    chooseCustomer(c: Customer) {
        this.cart.customer = c.id === this.cfg.profile.walkInId ? null : c;
        this.customerSearch = false;
        this.changed();
    }
    closeCustomers() {
        this.customerSearch = false;
        this.focusScan();
        this.emit();
    }
    setExtra(key: 'referral' | 'points', value: string) {
        this.cart[key] = value;
        this.emit();
    }

    /* ---------- Modes, keys, messages ---------- */
    setMode(mode: Mode) {
        this.mode = this.mode === mode ? 'sell' : mode;
        this.priceCard = null;
        if (this.mode !== 'return') this.returnSale = null;
        this.focusScan();
        this.emit();
    }
    key(e: KeyboardEvent) {
        const modes: Record<string, Mode> = { F2: 'price', F8: 'return' };
        if (modes[e.key]) {
            e.preventDefault();
            return this.setMode(modes[e.key]);
        }
        if (e.key === 'F4') {
            e.preventDefault();
            return this.hold();
        }
        if (e.key === 'F9') {
            e.preventDefault();
            return this.mode === 'pay' ? this.complete() : this.startPay();
        }
        if (e.key === 'Escape') {
            this.awaitSerial = null;
            this.mode = 'sell';
            this.priceCard = null;
            this.returnSale = null;
            this.suggestions = [];
            this.customerSearch = false;
            this.pin = { open: false, value: '', reasons: '' };
            this.confirmClose = false;
            this.focusScan();
            this.emit();
        }
    }
    private askPin(reasons: string, retry: (pin: string) => void) {
        // The form's own instruction ("save, then submit again") doesn't apply at the till: only the reasons are shown.
        const instruction = this.t('Ask a manager to type their approval PIN in "Manager PIN", save, then submit again.');
        this.pin = { open: true, value: '', reasons: String(reasons).replace(instruction, '').trim() };
        this.pinRetry = retry;
        this.emit();
        this.screen.focus('pin');
    }
    approve() {
        this.pinRetry(this.pin.value);
    }
    cancelPin() {
        this.pin = { open: false, value: '', reasons: '' };
        this.focusScan();
        this.emit();
    }
    say(type: 'error' | 'success' | 'info', text: string) {
        this.message = { type, text };
        clearTimeout(this.messageTimer);
        this.messageTimer = setTimeout(() => this.set('message', null), type === 'error' ? 8000 : 5000);
        this.emit();
    }
    focusScan() {
        if (this.mode !== 'pay' && !this.customerSearch && !this.pin.open) this.screen.focus('scan');
    }
    /** Closing the shift: offline sales must be sent first; held carts are asked about. */
    closeShift(confirmed = false) {
        if (this.waiting) {
            this.say('error', this.t(':count offline sales still have to be sent. The shift can close once they are (the internet must be back).', { count: this.waiting }));
            return this.sync();
        }
        if (this.held.length && !confirmed) return this.set('confirmClose', true);
        window.location.href = this.cfg.urls.shift;
    }

    /* ---------- Helpers ---------- */
    round(v: number) {
        const f = Math.pow(10, this.cfg.decimals);
        return Math.round(v * f) / f;
    }
    money(v: unknown) {
        if (v === null || v === undefined || v === '') return '';
        return Number(v).toLocaleString('en-US', { minimumFractionDigits: this.cfg.decimals, maximumFractionDigits: this.cfg.decimals });
    }
    time(ts: number) {
        const d = new Date(ts);
        return `${`0${d.getHours()}`.slice(-2)}:${`0${d.getMinutes()}`.slice(-2)}`;
    }
    private call<T>(method: 'GET' | 'POST', url: string, body?: unknown): Promise<T> {
        return fetch(url, {
            method,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: body ? JSON.stringify(body) : undefined,
            credentials: 'same-origin',
        })
            .catch(() => {
                throw { network: true, message: this.t('No connection') } satisfies Failure;
            })
            .then((r) =>
                r
                    .json()
                    .catch(() => ({}))
                    .then((data) => {
                        if (r.ok) return data as T;
                        const errors = (data.errors as Record<string, string[]>) || null;
                        const first = errors ? Object.values(errors)[0][0] : data.message || `HTTP ${r.status}`;
                        throw { status: r.status, errors, message: first } satisfies Failure;
                    }),
            );
    }
}
