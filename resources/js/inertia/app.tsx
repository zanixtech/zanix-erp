import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import type { ComponentType } from 'react';
import './app.css';
import '../../zanix/zanix-loader.css';
import '../../zanix/zanix-loader.js';
import '../../zanix/zanix-erp.js';
import './lib/waiting';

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
    // lib/waiting shows it (spec §4.14).
    progress: false,
    // Menu pages loaded ahead (Shell's NavLink): once the mouse rests there, and used only within a few seconds.
    defaults: { prefetch: { hoverDelay: 120, cacheFor: 5000 } },
});
