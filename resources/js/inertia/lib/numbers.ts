/** A short amount for a chart's scale: 40K, 1.2M. */
export function short(v: number): string {
    return new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 }).format(v);
}

export function blank(value: unknown): boolean {
    return value === null || value === undefined || value === '' || value === false || (Array.isArray(value) && value.length === 0);
}

/** "1234567.500" → "1,234,567.50": thousands grouped, no zeros past what the amount needs (two decimals when it has any). */
export function amount(value: string): string {
    const [whole, fraction = ''] = value.split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const kept = fraction.replace(/0+$/, '');
    return kept === '' ? grouped : `${grouped}.${kept.padEnd(2, '0')}`;
}

/** What was typed as a plain number: no thousands separators. */
export const typedNumber = (text: string) => text.replace(/[,\s\u066c]/g, '').replace('\u066b', '.');

/** A figure for sums on the screen; the server works out what is saved. */
export const figure = (value: unknown): number => {
    const n = Number.parseFloat(typedNumber(String(value ?? '')));
    return Number.isFinite(n) ? n : 0;
};

/** A figure back as plain text, rounded to the currency's decimals, without zeros at the end. */
export const rounded = (n: number, digits: number): string => String(Number(n.toFixed(digits)));

/** An amount split in equal parts to the currency's decimals; the last takes what rounding leaves, so they add up exactly. */
export function equalParts(total: number, count: number, digits: number): string[] {
    const unit = 10 ** digits;
    const all = Math.round(total * unit);
    const each = Math.floor(all / count);
    return Array.from({ length: count }, (_, i) => rounded((i === count - 1 ? all - each * (count - 1) : each) / unit, digits));
}

/** The same day some months later, or the month's last day when it is shorter: 31 January → 28 February. */
export function monthsLater(date: string, months: number): string {
    const [y, m, d] = date.split('-').map(Number);
    const at = new Date(Date.UTC(y, m - 1 + months, 1));
    const last = new Date(Date.UTC(at.getUTCFullYear(), at.getUTCMonth() + 1, 0)).getUTCDate();
    at.setUTCDate(Math.min(d, last));
    return at.toISOString().slice(0, 10);
}
