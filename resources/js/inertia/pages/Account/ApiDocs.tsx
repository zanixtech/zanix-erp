import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import Shell from '../../components/Shell';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Props = SharedProps & { specUrl: string; tokensUrl: string };
type Redoc = { init: (spec: string, options: object, element: HTMLElement) => void };

const REDOC = 'https://cdn.jsdelivr.net/npm/redoc@2.4.0/bundles/redoc.standalone.js';

/** This company's API documentation, from its own metadata (spec §3), drawn by Redoc. */
export default function ApiDocs() {
    const t = useT();
    const { specUrl, tokensUrl } = usePage<Props>().props;
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const draw = () => {
            const redoc = (window as unknown as { Redoc?: Redoc }).Redoc;
            if (redoc && box.current) redoc.init(specUrl, { hideDownloadButton: false, theme: { colors: { primary: { main: '#C8102E' } } } }, box.current);
        };
        if ((window as unknown as { Redoc?: Redoc }).Redoc) {
            draw();
            return;
        }
        const script = document.createElement('script');
        script.src = REDOC;
        script.onload = draw;
        document.body.appendChild(script);
    }, [specUrl]);

    return (
        <Shell title={t('API documentation')}>
            <Head title={t('API documentation')} />
            <p className="mb-4 text-sm text-zanix-graphite">
                {t('OpenAPI description:')}{' '}
                <a href={specUrl} target="_blank" rel="noopener" className="text-zanix-red hover:underline">
                    openapi.json
                </a>{' '}
                ·{' '}
                <Link href={tokensUrl} className="text-zanix-red hover:underline">
                    {t('API tokens')}
                </Link>
            </p>
            <div ref={box} dir="ltr" className="overflow-hidden rounded-2xl bg-white" />
        </Shell>
    );
}
