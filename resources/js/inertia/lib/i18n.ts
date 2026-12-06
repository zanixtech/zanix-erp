import { usePage } from '@inertiajs/react';
import type { SharedProps } from './types';

/**
 * The interface's own words in the user's language (spec §4.3). Each English
 * text must be listed in App\Frontend\UiStrings, where the server translates
 * it; :placeholders are filled in after translation, never glued into it.
 */
export function useT() {
    const { strings } = usePage<SharedProps>().props;

    return (english: string, replace: Record<string, string | number> = {}): string => {
        if (import.meta.env.DEV && !(english in strings)) {
            console.warn(`Zanix: "${english}" is not in App\\Frontend\\UiStrings, so it is not translated.`);
        }
        let text = strings[english] ?? english;
        for (const [key, value] of Object.entries(replace)) {
            text = text.replaceAll(`:${key}`, String(value));
        }
        return text;
    };
}
