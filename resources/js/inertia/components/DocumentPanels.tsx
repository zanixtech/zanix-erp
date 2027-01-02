import { Link, router } from '@inertiajs/react';
import { DocumentIcon, PaperClipIcon, PhotoIcon, TrashIcon } from '@heroicons/react/24/outline';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useT } from '../lib/i18n';
import { Button, Dialog } from './ui';

export type ImageInfo = { title: string; url: string | null; about: string; add: string; confirmRemove: string; help: string; canChange: boolean; pending: string | null };
export type AttachmentInfo = {
    files: { id: number; name: string; url: string; size: string; by: string; when: string; isImage: boolean; role: string | null; use: string | null; confirmRemove: string }[];
    canChange: boolean;
    hint: string | null;
    help: string;
};
export type ActivityInfo = { items: { lines: string[]; when: string; at: string }[]; more: number | null };
export type SummaryInfo = {
    status: { label: string; color: string }[];
    amounts: { label: string; value: string; strong?: boolean; color?: string }[];
    details: { label: string; value: string; sub?: string; url?: string | null }[];
    timeline: { label: string; when: string; who: string | null }[];
};

const keep = { preserveScroll: true, preserveState: true } as const;

function Panel({ title, icon, action, children }: { title: string; icon?: ReactNode; action?: ReactNode; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-zanix-orbit/60 bg-white p-4">
            <div className="mb-3 flex items-center gap-2">
                {icon}
                <h2 className="flex-1 text-sm font-semibold">{title}</h2>
                {action}
            </div>
            {children}
        </section>
    );
}

/**
 * The picture at the top of items and companies. On a saved record it uploads at
 * once; on a new one the picked file waits for Save (onPick).
 */
export function ImageHeader({ image, uploadUrl, onPick, picked }: { image: ImageInfo; uploadUrl?: string; onPick?: (file: File | null) => void; picked?: File | null }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const [removing, setRemoving] = useState(false);
    const pickedUrl = useMemo(() => (picked ? URL.createObjectURL(picked) : null), [picked]);
    useEffect(() => () => {
        if (pickedUrl) URL.revokeObjectURL(pickedUrl);
    }, [pickedUrl]);
    const preview = pickedUrl ?? image.url;

    const chosen = (file: File | undefined) => {
        if (!file) return;
        if (onPick) return onPick(file);
        if (uploadUrl) router.post(uploadUrl, { image: file }, { ...keep, forceFormData: true });
    };

    return (
        <section className="mb-4 flex items-center gap-4 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
            {preview ? (
                <img src={preview} alt="" className="size-20 rounded-xl border border-zanix-orbit/60 object-contain" />
            ) : (
                <div className="flex size-20 items-center justify-center rounded-xl bg-zanix-paper text-zanix-orbit" aria-hidden="true">
                    <PhotoIcon className="size-8" />
                </div>
            )}
            <div className="min-w-0 flex-1">
                <div className="font-medium">{image.title}</div>
                <p className="text-xs text-zanix-graphite">{picked ? `${picked.name} · ${image.pending}` : image.about}</p>
                {image.canChange && (
                    <div className="mt-2 flex flex-wrap gap-2">
                        <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => chosen(e.target.files?.[0])} />
                        <Button onClick={() => input.current?.click()}>{image.add}</Button>
                        {(image.url || picked) && (
                            <Button tone="danger" onClick={() => (picked ? onPick?.(null) : setRemoving(true))}>
                                {t('Remove')}
                            </Button>
                        )}
                    </div>
                )}
                {image.canChange && <p className="mt-1 text-xs text-zanix-graphite">{image.help}</p>}
            </div>
            {removing && uploadUrl && (
                <Dialog
                    title={image.confirmRemove}
                    yes={t('Remove')}
                    danger
                    onNo={() => setRemoving(false)}
                    onYes={() => {
                        setRemoving(false);
                        router.delete(uploadUrl, keep);
                    }}
                />
            )}
        </section>
    );
}

/** Files attached to the record (spec §4.13). */
export function Attachments({ info, url }: { info: AttachmentInfo; url: string }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState<AttachmentInfo['files'][number] | null>(null);

    const attach = (files: FileList | null) => {
        if (!files?.length) return;
        router.post(url, { files: Array.from(files) }, { ...keep, forceFormData: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
        if (input.current) input.current.value = '';
    };

    return (
        <Panel
            title={t('Attachments')}
            icon={<PaperClipIcon className="size-4 text-zanix-graphite" aria-hidden="true" />}
            action={
                info.canChange && (
                    <>
                        <input ref={input} type="file" multiple className="hidden" onChange={(e) => attach(e.target.files)} />
                        <Button onClick={() => input.current?.click()} disabled={busy}>
                            {busy ? t('Loading') : t('Attach files')}
                        </Button>
                    </>
                )
            }
        >
            {info.canChange && <p className="mb-2 text-xs text-zanix-graphite">{info.help}</p>}
            {info.hint && <p className="mb-2 text-xs text-zanix-graphite">{info.hint}</p>}
            {info.files.length === 0 ? (
                <p className="text-sm text-zanix-graphite">{t('No files attached.')}</p>
            ) : (
                <ul className="divide-y divide-zanix-orbit/40">
                    {info.files.map((file) => (
                        <li key={file.id} className="flex items-center gap-3 py-2 text-sm">
                            {file.isImage ? <PhotoIcon className="size-5 text-zanix-graphite" aria-hidden="true" /> : <DocumentIcon className="size-5 text-zanix-graphite" aria-hidden="true" />}
                            <div className="min-w-0 flex-1">
                                <a href={file.url} target="_blank" rel="noopener" className="font-medium hover:text-zanix-red">
                                    {file.name}
                                </a>
                                {file.role && <span className="ms-2 rounded-full bg-zanix-blush/40 px-2 py-0.5 text-xs text-zanix-deep-red">{file.role}</span>}
                                <div className="text-xs text-zanix-graphite">
                                    {file.size} · {file.by} · {file.when}
                                </div>
                            </div>
                            {file.use && (
                                <button type="button" className="text-sm text-zanix-red hover:underline" onClick={() => router.post(`${url}/${file.id}/use`, {}, keep)}>
                                    {file.use}
                                </button>
                            )}
                            {info.canChange && (
                                <button type="button" aria-label={t('Remove')} title={t('Remove')} className="rounded p-1.5 text-zanix-graphite hover:text-zanix-red" onClick={() => setRemoving(file)}>
                                    <TrashIcon className="size-4" />
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {removing && (
                <Dialog
                    title={removing.confirmRemove}
                    yes={t('Remove')}
                    danger
                    onNo={() => setRemoving(null)}
                    onYes={() => {
                        router.delete(`${url}/${removing.id}`, keep);
                        setRemoving(null);
                    }}
                />
            )}
        </Panel>
    );
}

/** What happened to the document, newest first (spec §4.5). */
export function ActivityLog({ info }: { info: ActivityInfo }) {
    const t = useT();
    const more = () => router.reload({ data: { activity: info.more }, only: ['extras'] });

    return (
        <Panel title={t('Activity')}>
            {info.items.length === 0 ? (
                <p className="text-sm text-zanix-graphite">{t('No activity yet.')}</p>
            ) : (
                <ol className="space-y-3">
                    {info.items.map((item, i) => (
                        <li key={i} className="border-s-2 border-zanix-orbit/60 ps-3 text-sm">
                            <div className="flex flex-wrap items-baseline gap-2">
                                <span>{item.lines[0]}</span>
                                <time className="text-xs text-zanix-graphite" title={item.at} dateTime={item.at}>
                                    {item.when}
                                </time>
                            </div>
                            {item.lines.length > 1 && (
                                <ul className="mt-1 list-disc ps-5 text-xs text-zanix-graphite">
                                    {item.lines.slice(1).map((line, l) => (
                                        <li key={l}>{line}</li>
                                    ))}
                                </ul>
                            )}
                        </li>
                    ))}
                </ol>
            )}
            {info.more && (
                <button type="button" className="mt-3 text-sm text-zanix-red hover:underline" onClick={more}>
                    {t('Show older activity')}
                </button>
            )}
        </Panel>
    );
}

const tone: Record<string, string> = {
    success: 'bg-green-50 text-green-800 ring-green-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
};

/** Beside a sales or purchase document: status, amounts with every discount, details, and when and by whom. "together": all in one card. */
export function Summary({ summary, together }: { summary: SummaryInfo; together?: boolean }) {
    const t = useT();
    const Part = together ? Joined : Panel;
    return (
        <aside className={together ? 'min-w-0 divide-y divide-zanix-line self-start rounded-[14px] border border-zanix-line bg-white px-5' : 'space-y-4'}>
            <Part title={t('Status')}>
                <div className="flex flex-wrap gap-1.5">
                    {summary.status.map((b) => (
                        <span key={b.label} className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${tone[b.color] ?? tone.gray}`}>
                            {b.label}
                        </span>
                    ))}
                </div>
            </Part>
            <Part title={t('Amounts')}>
                <dl className="space-y-1 text-sm">
                    {summary.amounts.map((line) => (
                        <div key={line.label} className={`flex justify-between gap-3 ${line.strong ? 'font-semibold' : ''}`}>
                            <dt className="text-zanix-graphite">{line.label}</dt>
                            <dd className={`tabular-nums ${line.color === 'danger' ? 'text-zanix-red' : line.color === 'success' ? 'text-green-700' : ''}`} dir="ltr">
                                {line.value}
                            </dd>
                        </div>
                    ))}
                </dl>
            </Part>
            <Part title={t('Details')}>
                <dl className="space-y-2 text-sm">
                    {summary.details.map((line) => (
                        <div key={line.label}>
                            <dt className="text-xs text-zanix-graphite">{line.label}</dt>
                            <dd>
                                {line.url ? (
                                    <Link href={line.url} className="text-zanix-red hover:underline" dir="ltr">
                                        {line.value}
                                    </Link>
                                ) : (
                                    line.value
                                )}
                                {line.sub && <span className="block text-xs text-zanix-graphite">{line.sub}</span>}
                            </dd>
                        </div>
                    ))}
                </dl>
            </Part>
            <Part title={t('Timestamps')}>
                <ol className="space-y-2 text-sm">
                    {summary.timeline.map((step, i) => (
                        <li key={i}>
                            <span className="font-medium">{step.label}</span>{' '}
                            <span className="text-xs text-zanix-graphite" dir="ltr">
                                {step.when}
                            </span>
                            {step.who && <span className="block text-xs text-zanix-graphite">{t('by :name', { name: step.who })}</span>}
                        </li>
                    ))}
                </ol>
            </Part>
        </aside>
    );
}

/** One part of a card that holds several. */
function Joined({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="py-4">
            <h2 className="mb-2.5 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}
