import type { Found, Option } from './types.ts';

/** What a list can show at once, before (or without) asking the server. */
export type Known = { found: Option[]; empty?: string | null; /** Nothing to ask: this is the answer. */ final: boolean };

/** Searches a field's choices; "known" answers from what the page remembers. */
export type ChoiceSearch = ((q: string) => Promise<Found>) & { known?: (q: string) => Known | null };

/** While typing, the server is asked once the keys rest this long (ms); opening a list doesn't wait. */
export const TYPING = 150;

type List = { found: Found; /** Every choice there is, so searching it needs no server. */ whole: boolean; at: number };

/** A remembered list is shown at once; older than this, it is also asked for again, so new records appear. */
const FRESH = 10_000;

/** Typed searches kept per page; the oldest go first. */
const KEEP = 200;

export const optionsOf = (found: Found): Option[] => (Array.isArray(found) ? found : found.options);

/**
 * What "q" finds in a list, as the server would order it: what starts with it first. A label is
 * "CUST-0001: Jaff Home · Erbil", and each of its parts counts as a start.
 */
export function narrow(options: Option[], q: string): Option[] {
    const words = q.trim().toLowerCase();
    if (words === '') return options;
    const hits = options.filter((o) => o.label.toLowerCase().includes(words));
    const starts = (o: Option) => o.label.toLowerCase().split(/: | · /).some((part) => part.startsWith(words));
    return [...hits.filter(starts), ...hits.filter((o) => !starts(o))];
}

/** The lists one form has loaded, until it is left: in the browser's memory only. */
export class Choices {
    private lists = new Map<string, List>();
    private now: () => number;

    constructor(now: () => number = Date.now) {
        this.now = now;
    }

    has(key: string): boolean {
        return this.lists.has(this.at(key, ''));
    }

    remember(key: string, q: string, found: Found, whole?: boolean): void {
        const at = this.at(key, q);
        const before = this.lists.get(at);
        this.lists.delete(at);
        // A list asked for again is whole only if it was, and still has as few choices as then.
        this.lists.set(at, { found, whole: whole ?? (!!before?.whole && optionsOf(found).length <= optionsOf(before.found).length), at: this.now() });
        if (this.lists.size <= KEEP) return;
        for (const old of this.lists.keys()) {
            if (old.endsWith('\n')) continue; // the lists themselves stay, only searches go
            this.lists.delete(old);
            break;
        }
    }

    known(key: string, q: string): Known | null {
        const words = q.trim();
        const exact = this.lists.get(this.at(key, words));
        if (exact) {
            return { found: optionsOf(exact.found), empty: Array.isArray(exact.found) ? null : exact.found.empty, final: this.now() - exact.at < FRESH };
        }
        const all = this.lists.get(this.at(key, ''));
        if (!all) return null;
        const found = narrow(optionsOf(all.found), words);
        // Nothing found in a whole list: the server is still asked, for a record added a moment ago.
        return { found, final: all.whole && found.length > 0 };
    }

    private at(key: string, q: string): string {
        return `${key}\n${q.trim().toLowerCase()}`;
    }
}
