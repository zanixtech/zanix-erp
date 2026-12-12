import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import type { ComponentType } from 'react';
import './app.css';
import '../../zanix/zanix-loader.css';
import '../../zanix/zanix-loader.js';
import '../../zanix/zanix-erp.js';

declare global {
    interface Window {
        ZanixLoader: { page: { show: (o?: object) => void; hide: (o?: object) => void } };
        ZanixLoaderOptions: (extra?: object) => object;
    }
}

const pages = import.meta.glob<{ default: ComponentType }>('./pages/**/*.tsx');

createInertiaApp({
    title: (title) => (title ? `${title} · Zanix ERP` : 'Zanix ERP'),
    resolve: async (name) => {
        const page = pages[`./pages/${name}.tsx`];
        if (!page) throw new Error(`Zanix: no React page named ${name}.`);
        return (await page()).default;
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    // The Zanix loader (spec §4.14) instead of Inertia's progress bar.
    progress: false,
});

// Slow page changes show the Zanix page loader; fast ones don't flash it.
let timer: ReturnType<typeof setTimeout> | undefined;
router.on('start', () => {
    clearTimeout(timer);
    timer = setTimeout(() => window.ZanixLoader.page.show(window.ZanixLoaderOptions()), 250);
});
router.on('finish', () => {
    clearTimeout(timer);
    window.ZanixLoader.page.hide({ minVisible: 450 });
});
