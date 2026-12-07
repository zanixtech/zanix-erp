import { usePage } from '@inertiajs/react';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** Banners above every screen: the demo, the plan's status, a waiting downgrade, unfinished setup (App\Frontend\ShellNotices). */
export function Banners() {
    const { banners } = usePage<SharedProps>().props;
    if (!banners?.length) return null;

    return (
        <div className="space-y-2 px-4 pt-4 sm:px-6">
            {banners.map((b) => (
                <div key={b.key} role="status" className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
                    {b.text}
                    {b.link && (
                        <>
                            {' '}
                            <a href={b.link.url} className="font-semibold underline">
                                {b.link.label}
                            </a>
                        </>
                    )}
                </div>
            ))}
        </div>
    );
}

function csrf(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/** A published release for an administrator (spec §4.8): update now, or be asked again next sign-in. Plain forms, as the server redirects to the update page. */
export function UpdatePrompt() {
    const t = useT();
    const { update } = usePage<SharedProps>().props;
    if (!update) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-zanix-ink/45 p-4">
            <div role="dialog" aria-modal="true" aria-labelledby="zx-update-title" className="flex max-h-[85vh] w-full max-w-xl flex-col gap-3 overflow-y-auto rounded-2xl bg-white p-6">
                <h2 id="zx-update-title" className="text-xl font-bold">
                    {t('Zanix :version is ready', { version: update.version })}
                </h2>
                {update.waiting.length > 1 && (
                    <p className="font-medium">
                        {t("You're on :current. :count updates are waiting (:versions); updating installs them all at once.", {
                            current: update.current,
                            count: update.waiting.length,
                            versions: update.waiting.join(', '),
                        })}
                    </p>
                )}
                {update.required && <p className="rounded-lg bg-zanix-blush/40 px-3 py-2.5 font-medium text-zanix-deep-red">{update.required}</p>}
                <div
                    className="space-y-2 text-sm leading-relaxed [&_.zx-update-notes]:rounded-lg [&_.zx-update-notes]:border [&_.zx-update-notes]:border-zanix-orbit/60 [&_.zx-update-notes]:px-3.5 [&_.zx-update-notes]:py-3 [&_h3]:font-semibold [&_ul]:list-disc [&_ul]:ps-5"
                    // Our own release notes: Markdown rendered on the server with HTML escaped.
                    dangerouslySetInnerHTML={{ __html: update.notesHtml }}
                />
                <p className="text-sm text-zanix-graphite">
                    {t('Updating takes a minute or two. A full backup is taken first; everyone in your company sees a short "being updated" page meanwhile. If anything goes wrong, your data is put back as it was.')}
                </p>
                <div className="flex justify-end gap-2">
                    <form method="post" action={update.laterUrl}>
                        <input type="hidden" name="_token" value={csrf()} />
                        <button type="submit" className="rounded-lg border border-zanix-orbit px-4 py-2 text-sm font-semibold hover:border-zanix-red">
                            {t('Later')}
                        </button>
                    </form>
                    <form method="post" action={update.updateUrl}>
                        <input type="hidden" name="_token" value={csrf()} />
                        <button type="submit" className="rounded-lg bg-zanix-red px-4 py-2 text-sm font-semibold text-white hover:bg-zanix-deep-red">
                            {t('Update now')}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    );
}
