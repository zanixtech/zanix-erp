/** A short amount for a chart's scale: 40K, 1.2M. */
export function short(v: number): string {
    return new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 }).format(v);
}
