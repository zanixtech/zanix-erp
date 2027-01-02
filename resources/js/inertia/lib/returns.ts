/** How many free ones go with a quantity of a sale that gave `free` with `sold`; null when it isn't a whole number, so staff say it. */
export function freeShare(qty: number, sold: number, free: number, left: number): string | null {
    if (qty <= 0 || sold <= 0) return null;
    const share = (qty * free) / sold;
    return Math.abs(share - Math.round(share)) < 1e-9 ? String(Math.min(Math.round(share), left)) : null;
}

/** The damaged ones of an item, over its rows (paid first, then free): a row never has more than came back on it; what is too many stays on the last. */
export function spreadDamaged(total: number, quantities: number[]): string[] {
    let rest = total;
    return quantities.map((q, i) => {
        const here = i === quantities.length - 1 ? rest : Math.min(rest, q);
        rest -= here;
        return String(Number(here.toFixed(6)));
    });
}
