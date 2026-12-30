import { router } from '@inertiajs/react';

declare global {
    interface Window {
        ZanixLoader: { page: { show: (o?: object) => void; hide: (o?: object) => void } };
        ZanixLoaderOptions: (extra?: object) => { label: string };
    }
}

/**
 * What waiting looks like after a click (spec §4.14): the screen stays as it is, with a thin line at the top;
 * a button that saves shows a spinner; only a page that takes really long gets the full Zanix loader.
 */
const LINE_AFTER = 120;
const PAGE_AFTER = 2000;

let timers: ReturnType<typeof setTimeout>[] = [];
let line: HTMLElement | null = null;
let covered = false;
let current: unknown = null;
let pressed: { button: HTMLButtonElement; at: number } | null = null;
let waiting: HTMLButtonElement | null = null;

// The button behind a save: Safari doesn't focus a clicked one, so it is remembered here.
document.addEventListener(
    'click',
    (e) => {
        const button = e.target instanceof Element ? e.target.closest('button') : null;
        pressed = button ? { button, at: Date.now() } : null;
    },
    true,
);

const showLine = () => {
    line?.remove();
    line = document.createElement('div');
    line.className = 'zx-line';
    line.setAttribute('role', 'progressbar');
    line.setAttribute('aria-label', window.ZanixLoaderOptions().label);
    document.body.appendChild(line);
};

const end = () => {
    current = null;
    timers.forEach(clearTimeout);
    timers = [];
    if (line) {
        const done = line;
        line = null;
        done.classList.add('zx-line-done');
        setTimeout(() => done.remove(), 250);
    }
    waiting?.removeAttribute('data-waiting');
    waiting?.removeAttribute('aria-busy');
    waiting = null;
    if (covered) window.ZanixLoader.page.hide({ minVisible: 450 });
    covered = false;
};

// From the click: a page still loading ahead has no "start" of its own when it is opened.
router.on('before', (event) => {
    const { visit } = event.detail;
    // Quiet work in the background (loading ahead, refreshing a part) isn't something the user waits for.
    if (visit.prefetch) return;
    // Inertia leaves the "loading ahead" mark on a link's headers, so a later click would carry it, and the server
    // would keep the page's notices back (HandleInertiaRequests) and not save the session (StartSession).
    visit.headers = Object.fromEntries(Object.entries(visit.headers).filter(([name]) => name !== 'Purpose'));
    if (visit.async) return;
    end();
    current = visit;
    timers.push(setTimeout(showLine, LINE_AFTER));
    if (visit.method === 'get') {
        timers.push(
            setTimeout(() => {
                covered = true;
                window.ZanixLoader.page.show(window.ZanixLoaderOptions());
            }, PAGE_AFTER),
        );
    } else if (pressed && Date.now() - pressed.at < 1000 && pressed.button.isConnected) {
        waiting = pressed.button;
        waiting.style.setProperty('--waiting-color', getComputedStyle(waiting).color);
        waiting.setAttribute('data-waiting', '');
        waiting.setAttribute('aria-busy', 'true');
    }
});

// A visit replaced by a newer one finishes too: only the one being waited for ends the wait.
router.on('finish', (event) => {
    // After a save, a page loaded ahead (Shell's menu) may show what was there before it.
    if (event.detail.visit.method !== 'get') router.flushAll();
    if (event.detail.visit.async || event.detail.visit.prefetch) return;
    if (sameVisit(event.detail.visit)) end();
});
// Nor has it a "finish": the page being there, or refused, ends the wait.
router.on('navigate', () => end());
router.on('httpException', () => end());
router.on('networkError', () => end());

function sameVisit(visit: unknown): boolean {
    return current !== null && (visit === current || (visit as { url: URL }).url.href === (current as { url: URL }).url.href);
}
