import { Head, usePage } from '@inertiajs/react';
import Shell from '../components/Shell';
import Icon from '../components/Icon';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** The new interface's home: what it is, and the user's modules. */
export default function Home() {
    const t = useT();
    const { auth, sidebar, app } = usePage<SharedProps>().props;

    return (
        <Shell title={t('Home')}>
            <Head title={t('Home')} />
            <section className="mb-6 rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                <h2 className="text-xl font-semibold">{t('Welcome, :name', { name: auth.user?.name ?? '' })}</h2>
                <p className="mt-2 max-w-2xl text-sm text-zanix-graphite">
                    {t('This is the new Zanix interface. It is being built screen by screen; until a screen is ready here, it opens in the current interface.')}
                </p>
                <a href={app.classicUrl} className="mt-4 inline-flex rounded-lg bg-zanix-red px-4 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
                    {t('Open the current interface')}
                </a>
            </section>
            <h2 className="mb-3 text-sm font-semibold text-zanix-graphite">{t('Your modules')}</h2>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {sidebar.filter((group) => group.label !== '').map((group) => (
                    <a key={group.key} href={group.items[0]?.url} className="flex items-center gap-3 rounded-xl border border-zanix-orbit/60 bg-white p-4 hover:border-zanix-red">
                        <Icon name={group.icon} className="size-8 text-zanix-red" />
                        <span>
                            <span className="block font-medium">{group.label}</span>
                            <span className="text-xs text-zanix-graphite">{t(':count screens', { count: group.items.length })}</span>
                        </span>
                    </a>
                ))}
            </div>
        </Shell>
    );
}
