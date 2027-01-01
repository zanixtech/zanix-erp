import { router } from '@inertiajs/react';
import {
    ArrowTopRightOnSquareIcon, ClipboardDocumentIcon, CodeBracketIcon, DocumentIcon, EnvelopeIcon, EyeIcon, EyeSlashIcon, GlobeAltIcon, KeyIcon,
    LockClosedIcon, MapPinIcon, PaperClipIcon, PencilSquareIcon, PlusIcon, ServerIcon, TrashIcon, XMarkIcon,
} from '@heroicons/react/24/outline';
import { CheckIcon, MapPinIcon as MapPinSolid } from '@heroicons/react/24/solid';
import { useEffect, useRef, useState, type ClipboardEvent, type DragEvent, type ReactNode } from 'react';
import { useT } from '../lib/i18n';
import { Field, SearchBox, Select, control } from './settings';
import { Button, Dialog } from './ui';

type FileInfo = { id: number; name: string; url: string; size: string; isImage: boolean };
type Note = { id: number; body: string; pinned: boolean; by: string; when: string; at: string; edited: string | null; canChange: boolean; files: FileInfo[] };
type Kind = 'email' | 'website' | 'api' | 'server' | 'other';
type Private = { id: number; kind: Kind; title: string; url: string | null; username: string | null; hasSecret: boolean; hasDetails: boolean; by: string; when: string; files: FileInfo[] };
export type NotesInfo = { canAdd: boolean; items: Note[]; /** Null for those who may not see private details. */ private: { items: Private[] } | null };

/** A secret shown on the page hides itself again. */
const HIDE_AFTER = 30_000;

const kinds: Record<Kind, typeof KeyIcon> = { email: EnvelopeIcon, website: GlobeAltIcon, api: CodeBracketIcon, server: ServerIcon, other: KeyIcon };

type Errors = Record<string, string>;

/** Sends one change and answers with its mistakes, if any; the tab is then read again. JSON, so a secret never lands in the session. */
async function send(url: string, method: 'POST' | 'DELETE', body: FormData | null, unexpected: string): Promise<{ ok: boolean; errors: Errors; data: Record<string, string> }> {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
    try {
        const response = await fetch(url, { method, body, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } });
        const data = await response.json().catch(() => ({}));
        if (response.ok) return { ok: true, errors: {}, data };
        const errors: Errors = Object.fromEntries(Object.entries((data.errors ?? {}) as Record<string, string[]>).map(([key, messages]) => [key, messages[0]]));
        return { ok: false, errors: Object.keys(errors).length ? errors : { general: data.message || unexpected }, data: {} };
    } catch {
        return { ok: false, errors: { general: unexpected }, data: {} };
    }
}

const refresh = () => router.reload({ only: ['extras'] });

/** The mistakes that stand at no field of their own (a refused file, a read-only company ...). */
const others = (errors: Errors, fields: string[]) => [...new Set(Object.entries(errors).filter(([key]) => !fields.includes(key)).map(([, message]) => message))];

/** A customer's "Notes" tab: notes with files and, for those who may see them, private details (App\Selling\CustomerNotes, CustomerPrivateDetails). */
export function CustomerNotes({ info, url }: { info: NotesInfo; url: string }) {
    const t = useT();
    const [part, setPart] = useState<'notes' | 'private'>('notes');
    const parts = [
        { key: 'notes' as const, label: t('Notes & files'), count: info.items.length, icon: PencilSquareIcon },
        ...(info.private ? [{ key: 'private' as const, label: t('Private details'), count: info.private.items.length, icon: LockClosedIcon }] : []),
    ];

    return (
        <div>
            {parts.length > 1 && (
                <div className="mb-4 inline-flex rounded-xl bg-zanix-paper p-1 ring-1 ring-inset ring-zanix-orbit/60">
                    {parts.map(({ key, label, count, icon: Icon }) => (
                        <button
                            key={key}
                            type="button"
                            aria-pressed={part === key}
                            onClick={() => setPart(key)}
                            className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm ${part === key ? 'bg-white font-medium text-zanix-ink shadow-sm' : 'text-zanix-graphite hover:text-zanix-ink'}`}
                        >
                            <Icon className="size-4" aria-hidden="true" />
                            {label}
                            {count > 0 && <span className="text-xs tabular-nums text-zanix-graphite">{count}</span>}
                        </button>
                    ))}
                </div>
            )}
            <div hidden={part !== 'notes'}>
                <Notes info={info} url={`${url}/notes`} />
            </div>
            {/* Taken off the page when left, so nothing shown stays there. */}
            {info.private && part === 'private' && <PrivateDetails items={info.private.items} url={`${url}/private`} />}
        </div>
    );
}

function Notes({ info, url }: { info: NotesInfo; url: string }) {
    const t = useT();
    const [search, setSearch] = useState('');
    const [editing, setEditing] = useState<number | null>(null);
    const words = search.trim().toLowerCase();
    const shown = words ? info.items.filter((n) => [n.body, n.by, ...n.files.map((f) => f.name)].some((text) => text.toLowerCase().includes(words))) : info.items;

    return (
        <div className="space-y-4">
            {info.canAdd && <Composer url={url} />}
            {info.items.length > 5 && <SearchBox value={search} onChange={setSearch} label={t('Search notes')} />}
            {info.items.length === 0 && (
                <div className="rounded-2xl border border-dashed border-zanix-orbit px-6 py-10 text-center">
                    <PencilSquareIcon className="mx-auto size-8 text-zanix-orbit" aria-hidden="true" />
                    <p className="mt-2 text-sm text-zanix-graphite">{t('No notes about this customer yet.')}</p>
                </div>
            )}
            {info.items.length > 0 && shown.length === 0 && <p className="text-sm text-zanix-graphite">{t('No matches')}</p>}
            <ul className="space-y-3">
                {shown.map((note) => (
                    <li key={note.id}>{editing === note.id ? <Composer url={url} note={note} onClose={() => setEditing(null)} /> : <NoteCard note={note} url={url} canPin={info.canAdd} onEdit={() => setEditing(note.id)} />}</li>
                ))}
            </ul>
        </div>
    );
}

/** Writes a note: text, and files picked, dropped or pasted. */
function Composer({ url, note, onClose }: { url: string; note?: Note; onClose?: () => void }) {
    const t = useT();
    const [body, setBody] = useState(note?.body ?? '');
    const files = useFiles(note?.files ?? []);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const empty = body.trim() === '' && files.added.length === 0 && files.kept.length === 0;

    const save = async () => {
        if (busy || empty) return;
        setBusy(true);
        const data = files.into(new FormData());
        data.set('body', body);
        const answer = await send(note ? `${url}/${note.id}` : url, 'POST', data, t('Unexpected error'));
        setBusy(false);
        setErrors(answer.errors);
        if (!answer.ok) return;
        setBody('');
        files.reset();
        onClose?.();
        refresh();
    };

    return (
        <section {...files.drop} className={`rounded-2xl border bg-white p-4 ${files.over ? 'border-zanix-red ring-2 ring-zanix-blush' : 'border-zanix-orbit/60'}`}>
            <textarea
                aria-label={t('Note')}
                dir="auto"
                rows={note ? 4 : 2}
                autoFocus={!!note}
                value={body}
                maxLength={20000}
                placeholder={t('Write a note about this customer…')}
                onChange={(e) => setBody(e.target.value)}
                onPaste={files.paste}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) void save();
                    if (e.key === 'Escape') onClose?.();
                }}
                className="block w-full resize-y border-0 bg-transparent p-0 text-sm text-zanix-ink outline-none [field-sizing:content] placeholder:text-zanix-graphite"
            />
            <PickedFiles files={files} />
            <Mistakes messages={others(errors, [])} />
            <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-zanix-orbit/40 pt-3">
                <FilePicker files={files} />
                <span className="hidden flex-1 text-xs text-zanix-graphite sm:block">{t('or drop or paste files here')}</span>
                <span className="ms-auto flex gap-2">
                    {onClose && <Button onClick={onClose}>{t('Go back')}</Button>}
                    <Button tone="primary" onClick={() => void save()} disabled={busy || empty}>
                        {busy ? t('Loading') : note ? t('Save') : t('Add note')}
                    </Button>
                </span>
            </div>
        </section>
    );
}

function NoteCard({ note, url, canPin, onEdit }: { note: Note; url: string; canPin: boolean; onEdit: () => void }) {
    const t = useT();
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const images = note.files.filter((f) => f.isImage);

    const act = async (path: string, method: 'POST' | 'DELETE', data: FormData | null) => {
        setBusy(true);
        const answer = await send(`${url}/${note.id}${path}`, method, data, t('Unexpected error'));
        setBusy(false);
        setRemoving(false);
        setErrors(answer.errors);
        if (answer.ok) refresh();
    };
    const pin = () => {
        const data = new FormData();
        data.set('pinned', note.pinned ? '0' : '1');
        void act('/pin', 'POST', data);
    };

    return (
        <article className={`rounded-2xl border p-4 ${note.pinned ? 'border-amber-200 bg-amber-50/50' : 'border-zanix-orbit/60 bg-white'}`}>
            <header className="flex items-center gap-3">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-zanix-blush/50 text-xs font-semibold text-zanix-deep-red" aria-hidden="true">
                    {[...note.by.trim()][0]?.toUpperCase()}
                </span>
                <div className="min-w-0 flex-1">
                    <div className="truncate text-sm font-medium">{note.by}</div>
                    <div className="text-xs text-zanix-graphite">
                        <time title={note.at} dateTime={note.at}>
                            {note.when}
                        </time>
                        {note.edited && <span title={note.edited}> · {t('edited')}</span>}
                    </div>
                </div>
                {canPin && (
                    <IconButton label={note.pinned ? t('Unpin') : t('Pin to the top')} onClick={pin} disabled={busy}>
                        {note.pinned ? <MapPinSolid className="size-4 text-amber-600" /> : <MapPinIcon className="size-4" />}
                    </IconButton>
                )}
                {note.canChange && (
                    <>
                        <IconButton label={t('Edit')} onClick={onEdit}>
                            <PencilSquareIcon className="size-4" />
                        </IconButton>
                        <IconButton label={t('Delete')} onClick={() => setRemoving(true)}>
                            <TrashIcon className="size-4" />
                        </IconButton>
                    </>
                )}
            </header>
            {note.body && (
                <p dir="auto" className="mt-3 whitespace-pre-wrap break-words text-sm text-zanix-ink">
                    {note.body}
                </p>
            )}
            {images.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-2">
                    {images.map((file) => (
                        <a key={file.id} href={file.url} target="_blank" rel="noopener" title={file.name}>
                            <img src={file.url} alt={file.name} loading="lazy" className="size-24 rounded-xl border border-zanix-orbit/60 object-cover hover:border-zanix-red" />
                        </a>
                    ))}
                </div>
            )}
            <FileChips files={note.files.filter((f) => !f.isImage)} />
            <Mistakes messages={others(errors, [])} />
            {removing && (
                <Dialog title={t('Delete this note?')} detail={t("Its files are deleted too. This can't be undone.")} yes={t('Delete')} danger busy={busy} onNo={() => setRemoving(false)} onYes={() => void act('', 'DELETE', null)} />
            )}
        </article>
    );
}

function PrivateDetails({ items, url }: { items: Private[]; url: string }) {
    const t = useT();
    const [search, setSearch] = useState('');
    const [editing, setEditing] = useState<{ item: Private | null; secret: string; details: string } | null>(null);
    const words = search.trim().toLowerCase();
    const shown = words ? items.filter((i) => [i.title, i.username ?? '', i.url ?? ''].some((text) => text.toLowerCase().includes(words))) : items;

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-3 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                <LockClosedIcon className="size-5 text-zanix-graphite" aria-hidden="true" />
                <p className="min-w-0 flex-1 text-sm text-zanix-graphite">{t('Encrypted, and only for administrators and roles allowed to see it. Each time someone shows or copies a password, it goes to the security log.')}</p>
                <Button tone="primary" onClick={() => setEditing({ item: null, secret: '', details: '' })}>
                    <span className="inline-flex items-center gap-1.5">
                        <PlusIcon className="size-4" aria-hidden="true" />
                        {t('Add private details')}
                    </span>
                </Button>
            </div>
            {items.length > 5 && <SearchBox value={search} onChange={setSearch} label={t('Search private details')} />}
            {items.length === 0 && (
                <div className="rounded-2xl border border-dashed border-zanix-orbit px-6 py-10 text-center">
                    <KeyIcon className="mx-auto size-8 text-zanix-orbit" aria-hidden="true" />
                    <p className="mt-2 text-sm text-zanix-graphite">{t('No emails, passwords or API keys saved for this customer yet.')}</p>
                </div>
            )}
            {items.length > 0 && shown.length === 0 && <p className="text-sm text-zanix-graphite">{t('No matches')}</p>}
            <ul className="grid gap-3 lg:grid-cols-2">
                {shown.map((item) => (
                    <PrivateCard key={item.id} item={item} url={`${url}/${item.id}`} onEdit={(revealed) => setEditing({ item, ...revealed })} />
                ))}
            </ul>
            {editing && <PrivateForm {...editing} url={url} onClose={() => setEditing(null)} />}
        </div>
    );
}

function PrivateCard({ item, url, onEdit }: { item: Private; url: string; onEdit: (revealed: { secret: string; details: string }) => void }) {
    const t = useT();
    const [shown, setShown] = useState<{ secret: string; details: string } | null>(null);
    const [copied, setCopied] = useState<'username' | 'secret' | null>(null);
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const Icon = kinds[item.kind] ?? KeyIcon;

    useEffect(() => {
        if (!shown) return;
        const timer = setTimeout(() => setShown(null), HIDE_AFTER);
        return () => clearTimeout(timer);
    }, [shown]);
    useEffect(() => {
        if (!copied) return;
        const timer = setTimeout(() => setCopied(null), 2000);
        return () => clearTimeout(timer);
    }, [copied]);

    const reveal = async () => {
        if (shown) return shown;
        setBusy(true);
        const answer = await send(`${url}/reveal`, 'POST', null, t('Unexpected error'));
        setBusy(false);
        setErrors(answer.errors);
        return answer.ok ? { secret: answer.data.secret, details: answer.data.details } : null;
    };
    const copy = async (what: 'username' | 'secret') => {
        const revealed = what === 'secret' ? await reveal() : null;
        const text = what === 'username' ? item.username : revealed?.secret;
        if (!text) return;
        try {
            await navigator.clipboard.writeText(text);
            setCopied(what);
        } catch {
            // The browser doesn't let the page copy: show it, to be copied by hand.
            if (revealed) setShown(revealed);
            setErrors({ general: t("Your browser didn't allow copying. Select the text and copy it.") });
        }
    };
    const remove = async () => {
        setBusy(true);
        const answer = await send(url, 'DELETE', null, t('Unexpected error'));
        setBusy(false);
        setRemoving(false);
        setErrors(answer.errors);
        if (answer.ok) refresh();
    };
    const copyButton = (what: 'username' | 'secret') => (
        <IconButton label={copied === what ? t('Copied') : t('Copy')} onClick={() => void copy(what)} disabled={busy}>
            {copied === what ? <CheckIcon className="size-4 text-green-700" /> : <ClipboardDocumentIcon className="size-4" />}
        </IconButton>
    );

    return (
        <li className="flex flex-col rounded-2xl border border-zanix-orbit/60 bg-white p-4">
            <div className="flex items-center gap-3">
                <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-zanix-paper text-zanix-graphite" aria-hidden="true">
                    <Icon className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="truncate text-sm font-semibold" title={item.title}>
                        <bdi>{item.title}</bdi>
                    </div>
                    {item.url && (
                        <a href={item.url} target="_blank" rel="noopener noreferrer" className="flex items-center gap-1 text-xs text-zanix-red hover:underline">
                            <span className="truncate" dir="ltr">
                                {item.url.replace(/^https?:\/\//, '')}
                            </span>
                            <ArrowTopRightOnSquareIcon className="size-3 shrink-0" aria-hidden="true" />
                        </a>
                    )}
                </div>
                <IconButton label={t('Edit')} disabled={busy} onClick={() => void reveal().then((revealed) => revealed && onEdit(revealed))}>
                    <PencilSquareIcon className="size-4" />
                </IconButton>
                <IconButton label={t('Delete')} onClick={() => setRemoving(true)}>
                    <TrashIcon className="size-4" />
                </IconButton>
            </div>
            <dl className="mt-3 space-y-2">
                {item.username && (
                    <Line label={item.kind === 'api' ? t('Key ID') : t('Email or username')} actions={copyButton('username')}>
                        <span dir="ltr">{item.username}</span>
                    </Line>
                )}
                {item.hasSecret && (
                    <Line
                        label={item.kind === 'api' ? t('API key') : t('Password')}
                        actions={
                            <>
                                <IconButton label={shown ? t('Hide') : t('Show')} disabled={busy} onClick={() => (shown ? setShown(null) : void reveal().then(setShown))}>
                                    {shown ? <EyeSlashIcon className="size-4" /> : <EyeIcon className="size-4" />}
                                </IconButton>
                                {copyButton('secret')}
                            </>
                        }
                    >
                        {shown ? (
                            <span dir="ltr" className="whitespace-pre-wrap break-all font-mono">
                                {shown.secret}
                            </span>
                        ) : (
                            <span aria-label={t('Hidden')}>••••••••••</span>
                        )}
                    </Line>
                )}
                {item.hasDetails && (
                    <Line
                        label={t('Private notes')}
                        actions={
                            !item.hasSecret && (
                                <IconButton label={shown ? t('Hide') : t('Show')} disabled={busy} onClick={() => (shown ? setShown(null) : void reveal().then(setShown))}>
                                    {shown ? <EyeSlashIcon className="size-4" /> : <EyeIcon className="size-4" />}
                                </IconButton>
                            )
                        }
                    >
                        {shown ? (
                            <span dir="auto" className="block whitespace-pre-wrap break-words">
                                {shown.details}
                            </span>
                        ) : (
                            <span aria-label={t('Hidden')}>••••••••••</span>
                        )}
                    </Line>
                )}
            </dl>
            <FileChips files={item.files} />
            <Mistakes messages={others(errors, [])} />
            <p className="mt-auto pt-3 text-xs text-zanix-graphite">{t('Updated :when by :name', { when: item.when, name: item.by })}</p>
            {removing && (
                <Dialog title={t('Delete :name?', { name: item.title })} detail={t("Its password and files are deleted too. This can't be undone.")} yes={t('Delete')} danger busy={busy} onNo={() => setRemoving(false)} onYes={() => void remove()} />
            )}
        </li>
    );
}

function PrivateForm({ item, secret, details, url, onClose }: { item: Private | null; secret: string; details: string; url: string; onClose: () => void }) {
    const t = useT();
    const [data, setData] = useState({ kind: item?.kind ?? ('email' as Kind), title: item?.title ?? '', url: item?.url ?? '', username: item?.username ?? '', secret, details });
    const files = useFiles(item?.files ?? []);
    const [visible, setVisible] = useState(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const set = (name: keyof typeof data) => (e: { target: { value: string } }) => setData((d) => ({ ...d, [name]: e.target.value }));
    const api = data.kind === 'api';
    const look = (invalid: boolean) => `${control} ${invalid ? 'border-zanix-red' : ''}`;

    const save = async () => {
        if (busy) return;
        setBusy(true);
        const body = files.into(new FormData());
        for (const name of ['kind', 'title', 'url', 'username', 'details'] as const) body.set(name, data[name]);
        body.set('secret_as_typed', data.secret);
        const answer = await send(item ? `${url}/${item.id}` : url, 'POST', body, t('Unexpected error'));
        setBusy(false);
        setErrors(answer.errors);
        if (!answer.ok) return;
        onClose();
        refresh();
    };

    return (
        <div className="fixed inset-0 z-40 flex items-center justify-center bg-zanix-ink/30 p-4" onKeyDown={(e) => e.key === 'Escape' && onClose()}>
            <form
                role="dialog"
                aria-modal="true"
                aria-labelledby="private-title"
                autoComplete="off"
                onSubmit={(e) => {
                    e.preventDefault();
                    void save();
                }}
                {...files.drop}
                className="flex max-h-full w-full max-w-lg flex-col rounded-2xl bg-white shadow-xl"
            >
                <h2 id="private-title" className="px-5 pt-5 text-base font-semibold">
                    {item ? t('Edit private details') : t('Add private details')}
                </h2>
                <div className="space-y-4 overflow-y-auto p-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Type')} error={errors.kind}>
                            {(id) => (
                                <Select
                                    id={id}
                                    value={data.kind}
                                    onChange={(kind) => setData((d) => ({ ...d, kind: kind as Kind }))}
                                    options={[
                                        { value: 'email', label: t('Email') },
                                        { value: 'website', label: t('Website') },
                                        { value: 'api', label: t('API key') },
                                        { value: 'server', label: t('Server') },
                                        { value: 'other', label: t('Other') },
                                    ]}
                                />
                            )}
                        </Field>
                        <Field label={t('Name')} required error={errors.title}>
                            {(id, bad) => <input id={id} autoFocus dir="auto" maxLength={140} className={look(bad)} value={data.title} placeholder={t('e.g. Company Gmail')} onChange={set('title')} />}
                        </Field>
                    </div>
                    <Field label={t('Web address')} error={errors.url}>
                        {(id, bad) => <input id={id} dir="ltr" maxLength={500} className={look(bad)} value={data.url} placeholder="https://" onChange={set('url')} />}
                    </Field>
                    <Field label={api ? t('Key ID') : t('Email or username')} error={errors.username}>
                        {(id, bad) => <input id={id} dir="ltr" maxLength={500} autoComplete="off" className={look(bad)} value={data.username} onChange={set('username')} />}
                    </Field>
                    <Field label={api ? t('API key') : t('Password')} error={errors.secret} help={t('Saved exactly as you type it.')}>
                        {(id, bad) => (
                            <div className="flex items-start gap-1">
                                {/* Dots by style, not a password field: the browser would offer to save it as the user's own. */}
                                <textarea
                                    id={id}
                                    dir="ltr"
                                    rows={api ? 3 : 1}
                                    data-as-typed=""
                                    autoComplete="off"
                                    spellCheck={false}
                                    className={`${look(bad)} resize-y font-mono ${visible ? '' : '[-webkit-text-security:disc]'}`}
                                    value={data.secret}
                                    onChange={set('secret')}
                                />
                                <IconButton label={visible ? t('Hide') : t('Show')} onClick={() => setVisible(!visible)}>
                                    {visible ? <EyeSlashIcon className="size-4" /> : <EyeIcon className="size-4" />}
                                </IconButton>
                            </div>
                        )}
                    </Field>
                    <Field label={t('Private notes')} error={errors.details}>
                        {(id, bad) => <textarea id={id} dir="auto" rows={3} className={look(bad)} value={data.details} placeholder={t('Recovery codes, security questions, who uses it…')} onChange={set('details')} />}
                    </Field>
                    <div>
                        <FilePicker files={files} />
                        <PickedFiles files={files} />
                    </div>
                    <Mistakes messages={others(errors, ['kind', 'title', 'url', 'username', 'secret', 'details'])} />
                </div>
                <div className="flex justify-end gap-2 border-t border-zanix-orbit/60 px-5 py-4">
                    <Button onClick={onClose}>{t('Go back')}</Button>
                    <Button type="submit" tone="primary" disabled={busy}>
                        {busy ? t('Loading') : t('Save')}
                    </Button>
                </div>
            </form>
        </div>
    );
}

/* ---------- Pieces ---------- */

type Files = ReturnType<typeof useFiles>;

/** The files of a note or of private details while it is written: those kept, those added, and dropping or pasting more. */
function useFiles(existing: FileInfo[]) {
    const [added, setAdded] = useState<File[]>([]);
    const [removed, setRemoved] = useState<number[]>([]);
    const [over, setOver] = useState(false);
    const add = (list: FileList | File[]) => {
        const more = Array.from(list); // now: the browser empties the list after the event
        setAdded((files) => [...files, ...more]);
    };
    const carries = (e: DragEvent) => e.dataTransfer.types.includes('Files');

    return {
        added,
        kept: existing.filter((f) => !removed.includes(f.id)),
        over,
        add,
        drop: {
            onDragOver: (e: DragEvent) => {
                if (!carries(e)) return;
                e.preventDefault();
                setOver(true);
            },
            onDragLeave: () => setOver(false),
            onDrop: (e: DragEvent) => {
                if (!carries(e)) return;
                e.preventDefault();
                setOver(false);
                add(e.dataTransfer.files);
            },
        },
        paste: (e: ClipboardEvent) => {
            // Text copied from Office brings a picture of itself along: that stays text.
            if (e.clipboardData.files.length === 0 || e.clipboardData.types.includes('text/plain')) return;
            e.preventDefault();
            add(e.clipboardData.files);
        },
        unpick: (at: number) => setAdded((files) => files.filter((_, i) => i !== at)),
        remove: (id: number) => setRemoved((ids) => [...ids, id]),
        reset: () => {
            setAdded([]);
            setRemoved([]);
        },
        into: (data: FormData) => {
            for (const file of added) data.append('files[]', file);
            for (const id of removed) data.append('remove[]', String(id));
            return data;
        },
    };
}

function FilePicker({ files }: { files: Files }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    return (
        <>
            <input
                ref={input}
                type="file"
                multiple
                className="hidden"
                onChange={(e) => {
                    if (e.target.files) files.add(e.target.files);
                    e.target.value = '';
                }}
            />
            <Button onClick={() => input.current?.click()}>
                <span className="inline-flex items-center gap-1.5">
                    <PaperClipIcon className="size-4" aria-hidden="true" />
                    {t('Attach files')}
                </span>
            </Button>
        </>
    );
}

function PickedFiles({ files }: { files: Files }) {
    const t = useT();
    if (files.kept.length + files.added.length === 0) return null;
    const chip = (key: string, name: string, onRemove: () => void) => (
        <li key={key} className="inline-flex max-w-full items-center gap-1.5 rounded-lg bg-zanix-paper py-1 pe-1 ps-2.5 text-xs">
            <DocumentIcon className="size-4 shrink-0 text-zanix-graphite" aria-hidden="true" />
            <bdi className="truncate">{name}</bdi>
            <button type="button" aria-label={`${t('Remove')}: ${name}`} className="rounded p-1 text-zanix-graphite hover:text-zanix-red" onClick={onRemove}>
                <XMarkIcon className="size-3.5" />
            </button>
        </li>
    );
    return (
        <ul className="mt-3 flex flex-wrap gap-2">
            {files.kept.map((f) => chip(`kept-${f.id}`, f.name, () => files.remove(f.id)))}
            {files.added.map((f, i) => chip(`added-${i}-${f.name}`, f.name, () => files.unpick(i)))}
        </ul>
    );
}

function FileChips({ files }: { files: FileInfo[] }) {
    if (files.length === 0) return null;
    return (
        <ul className="mt-3 flex flex-wrap gap-2">
            {files.map((file) => (
                <li key={file.id} className="max-w-full">
                    <a href={file.url} target="_blank" rel="noopener" className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-zanix-orbit/60 bg-white px-2.5 py-1.5 text-xs hover:border-zanix-red">
                        <DocumentIcon className="size-4 shrink-0 text-zanix-graphite" aria-hidden="true" />
                        <bdi className="truncate font-medium">{file.name}</bdi>
                        <span className="shrink-0 text-zanix-graphite">{file.size}</span>
                    </a>
                </li>
            ))}
        </ul>
    );
}

function Line({ label, actions, children }: { label: string; actions?: ReactNode; children: ReactNode }) {
    return (
        <div className="flex items-start gap-2 rounded-xl bg-zanix-paper px-3 py-2">
            <div className="min-w-0 flex-1">
                <dt className="text-xs text-zanix-graphite">{label}</dt>
                <dd className="break-words text-sm text-zanix-ink">{children}</dd>
            </div>
            <div className="flex shrink-0">{actions}</div>
        </div>
    );
}

function IconButton({ label, onClick, disabled, children }: { label: string; onClick: () => void; disabled?: boolean; children: ReactNode }) {
    return (
        <button type="button" aria-label={label} title={label} onClick={onClick} disabled={disabled} className="rounded-lg p-1.5 text-zanix-graphite hover:bg-zanix-paper hover:text-zanix-red disabled:opacity-50">
            {children}
        </button>
    );
}

function Mistakes({ messages }: { messages: string[] }) {
    if (messages.length === 0) return null;
    return (
        <div role="alert" className="mt-3 space-y-1 text-xs text-zanix-red">
            {messages.map((message) => (
                <p key={message}>{message}</p>
            ))}
        </div>
    );
}
