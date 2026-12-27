/* The till's browser storage (spec §6.4): the catalogue kept in IndexedDB so a
   scan never waits for the server, and the outbox of sales made offline. The
   database is the same as the earlier till's ("zanix-pos"), so a till that
   already has a catalogue or waiting sales keeps them. */

/** Another unit the item sells in: a set of 6, with its own price and barcodes. */
export type CatalogueUnit = { id: number; name: string; factor: number; price: string | number | null; barcodes: string[] };
export type CatalogueItem = {
    id: number;
    code: string;
    name: string;
    barcodes: string[];
    uom: string | null;
    price: string | number | null;
    units?: CatalogueUnit[];
    enabled: boolean;
    batch: boolean;
    serial: boolean;
};
export type Tax = { rate: string | number; included: boolean };
/** "units": kept since items have them; a catalogue from before is fetched whole again. */
export type StoredCatalogue = { units?: boolean; version: string | null; items: CatalogueItem[]; serials: [string, number][]; taxes: Tax[] };
export type OfflineSale = {
    client_id: string;
    sold_at: string;
    customer_id: number | null;
    cash: string;
    lines: { item_id: number; uom_id?: number | null; uom?: string | null; qty: string; rate: string; serial_nos: string[] | null }[];
};

function idb(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        if (!window.indexedDB) {
            reject(new Error('no indexedDB'));
            return;
        }
        const open = indexedDB.open('zanix-pos', 2);
        open.onupgradeneeded = () => {
            if (!open.result.objectStoreNames.contains('catalogue')) open.result.createObjectStore('catalogue');
            if (!open.result.objectStoreNames.contains('outbox')) open.result.createObjectStore('outbox', { keyPath: 'client_id' });
        };
        open.onsuccess = () => resolve(open.result);
        open.onerror = () => reject(open.error);
    });
}

export function readCatalogue(key: string): Promise<StoredCatalogue | null> {
    return idb()
        .then(
            (db) =>
                new Promise<StoredCatalogue | null>((resolve) => {
                    const req = db.transaction('catalogue').objectStore('catalogue').get(key);
                    req.onsuccess = () => resolve((req.result as StoredCatalogue) || null);
                    req.onerror = () => resolve(null);
                }),
        )
        .catch(() => null);
}

export function writeCatalogue(key: string, value: StoredCatalogue): void {
    idb()
        .then((db) => db.transaction('catalogue', 'readwrite').objectStore('catalogue').put(value, key))
        .catch(() => undefined);
}

function outbox<T>(mode: IDBTransactionMode, fn: (store: IDBObjectStore) => IDBRequest | undefined): Promise<T> {
    return idb().then(
        (db) =>
            new Promise<T>((resolve, reject) => {
                const tx = db.transaction('outbox', mode);
                const req = fn(tx.objectStore('outbox'));
                tx.oncomplete = () => resolve(req?.result as T);
                tx.onerror = () => reject(tx.error);
            }),
    );
}

/** Offline sales waiting to be sent, oldest first. */
export const Outbox = {
    all: () => outbox<OfflineSale[]>('readonly', (s) => s.getAll()).then((list) => (list || []).sort((a, b) => (a.sold_at < b.sold_at ? -1 : 1))),
    put: (sale: OfflineSale) => outbox<unknown>('readwrite', (s) => s.put(sale)),
    remove: (id: string) => outbox<unknown>('readwrite', (s) => s.delete(id)),
};

/* Code 128 (set B) as SVG, for the barcode on an offline receipt (same as App\Support\Code128). */
const C128 = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221',
    '223211', '221132', '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321',
    '112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331', '231131', '213113', '213311', '213131',
    '311123', '311321', '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114',
    '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111', '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
];
export function code128(text: string): string {
    const values = [104];
    let sum = 104;
    for (let i = 0; i < text.length; i++) {
        const v = text.charCodeAt(i) - 32;
        values.push(v);
        sum += v * (i + 1);
    }
    values.push(sum % 103, 106);
    let x = 10;
    let bars = '';
    values.forEach((v) =>
        C128[v].split('').forEach((w, j) => {
            if (j % 2 === 0) bars += `<rect x="${x}" y="0" width="${w}" height="48"/>`;
            x += +w;
        }),
    );
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${x + 10} 48" width="${(x + 10) * 1.6}" height="48" shape-rendering="crispEdges"><g fill="#000">${bars}</g></svg>`;
}

export function esc(s: unknown): string {
    return String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c] as string);
}

export function uuid(): string {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64;
    b[8] = (b[8] & 63) | 128;
    const h = Array.prototype.map.call(b, (x: number) => (x + 256).toString(16).slice(1)).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

declare global {
    interface Window {
        ZanixDigits?: { normalize: (s: string) => string };
    }
}

/** Digits as 0-9, then a number; anything else is 0. */
export function western(v: unknown): string {
    const s = String(v ?? '');
    return window.ZanixDigits ? window.ZanixDigits.normalize(s) : s;
}
export function num(v: unknown): number {
    const n = parseFloat(western(v));
    return isNaN(n) ? 0 : n;
}
