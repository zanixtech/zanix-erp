import { Head, Link, usePage } from '@inertiajs/react';
import Shell from '../components/Shell';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type Page = {
    slug: string;
    title: string;
    dir: 'ltr' | 'rtl';
    note: string | null;
    video: string | null;
    html: string;
    languages: { name: string; status: 'done' | 'outdated' | 'missing'; label: string }[];
};
type Contents = { module: string; pages: { title: string; url: string; current: boolean }[] }[];
type Props = SharedProps & { page: Page; contents: Contents };

/** A Learning Hub page (spec §9.2): in your language when translated, else English, with its video. */
export default function Help() {
    const t = useT();
    const { page, contents } = usePage<Props>().props;
    const tone = { done: 'bg-green-50 text-green-800', outdated: 'bg-amber-50 text-amber-800', missing: 'bg-zanix-paper text-zanix-graphite' };

    return (
        <Shell title={page.title}>
            <Head title={page.title} />
            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
                <article dir={page.dir} className="rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                    {page.note && <p className="mb-4 rounded-lg bg-zanix-paper px-3 py-2 text-sm text-zanix-graphite">{page.note}</p>}
                    {page.video && (
                        <div className="mb-5 aspect-video overflow-hidden rounded-xl bg-zanix-ink">
                            <iframe src={page.video} title={page.title} className="size-full" allow="encrypted-media; picture-in-picture" allowFullScreen loading="lazy" />
                        </div>
                    )}
                    {/* Our own Learning Hub Markdown; HTML in it is stripped on the server (App\LearningHub\LearningHub). */}
                    <div className="zx-prose" dangerouslySetInnerHTML={{ __html: page.html }} />
                    {page.languages.length > 0 && (
                        <p className="mt-6 flex flex-wrap gap-2 border-t border-zanix-orbit/40 pt-4 text-xs">
                            {page.languages.map((l) => (
                                <span key={l.name} className={`rounded-full px-2 py-0.5 ${tone[l.status]}`}>
                                    {l.name}: {l.label}
                                </span>
                            ))}
                        </p>
                    )}
                </article>
                <nav aria-label={t('Learning Hub')} className="self-start rounded-2xl border border-zanix-orbit/60 bg-white p-4 text-sm">
                    {contents.map((group) => (
                        <div key={group.module} className="mb-3 last:mb-0">
                            <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-zanix-graphite">{group.module}</p>
                            {group.pages.map((p) => (
                                <Link
                                    key={p.url}
                                    href={p.url}
                                    aria-current={p.current ? 'page' : undefined}
                                    className={`block rounded-lg px-2 py-1 ${p.current ? 'bg-zanix-blush/40 font-medium text-zanix-red' : 'hover:bg-zanix-paper'}`}
                                >
                                    {p.title}
                                </Link>
                            ))}
                        </div>
                    ))}
                </nav>
            </div>
        </Shell>
    );
}
