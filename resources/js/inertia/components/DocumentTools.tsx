import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ChoiceSearch } from '../lib/choices';
import { useT } from '../lib/i18n';
import type { DocFieldDef, Option, SharedProps } from '../lib/types';
import DocInput, { control, type DocValue } from './DocInput';
import { Dialog } from './ui';

export type PrintInfo = { url: string; formats: Option[]; format: string; images: boolean | null; currencies: string[] };
export type SendInfo = {
    email: { to: string[]; subject: string; message: string; formats: Option[]; format: string };
    whatsapp: { phone: string | null; message: string; about: string };
};
export type MyFormInfo = { hideable: Option[]; hidden: string[]; fields: DocFieldDef[]; defaults: Record<string, string | null> };
export type LanguageInfo = { code: string; name: string; dir: 'ltr' | 'rtl' };

declare global {
    interface Window {
        ZanixWhatsApp?: { send: (o: { pdfUrl: string; phone: string; message: string; fileName: string }) => void };
    }
}

/** The page's CSRF token (resources/views/inertia.blade.php), for the few requests made with fetch. */
function csrf(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

function Labelled({ id, label, help, error, children }: { id: string; label: string; help?: string; error?: string; children: React.ReactNode }) {
    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-sm font-medium">
                {label}
            </label>
            {children}
            {help && <p className="mt-1 text-xs text-zanix-graphite">{help}</p>}
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

function LanguageSelect({ id, value, onChange }: { id: string; value: string; onChange: (v: string) => void }) {
    const { locale } = usePage<SharedProps>().props;
    return (
        <select id={id} className={control} value={value} onChange={(e) => onChange(e.target.value)}>
            {locale.languages.map((l) => (
                <option key={l.code} value={l.code}>
                    {l.name}
                </option>
            ))}
        </select>
    );
}

/** Print in any enabled language, standard or the company's own format (spec §4.6). */
export function PrintDialog({ info, title, base, onClose }: { info: PrintInfo; title: string; base: string; onClose: () => void }) {
    const t = useT();
    const { locale } = usePage<SharedProps>().props;
    const [format, setFormat] = useState(info.format);
    const [language, setLanguage] = useState(locale.code);
    const [images, setImages] = useState(info.images ?? false);
    const [also, setAlso] = useState('');

    const open = (pdf: boolean) => {
        const params = new URLSearchParams({ format, lang: language });
        if (info.images !== null) params.set('images', images ? '1' : '0');
        if (also) params.set('also', also);
        if (pdf) params.set('pdf', '1');
        // Opened in the click itself, so the browser allows the new tab.
        window.open(`${info.url}?${params}`, '_blank');
        if (info.images !== null && images !== info.images) {
            fetch(`${base}/print-images`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ images }),
            }).then(() => router.reload({ only: ['extras'] }));
        }
        onClose();
    };

    return (
        <Dialog title={t('Print :name', { name: title })} yes={t('Open print view')} onYes={() => open(false)} onNo={onClose}>
            <div className="space-y-3">
                <Labelled id="print-format" label={t('Print format')}>
                    <select id="print-format" className={control} value={format} onChange={(e) => setFormat(e.target.value)}>
                        {info.formats.map((f) => (
                            <option key={f.value} value={f.value}>
                                {f.label}
                            </option>
                        ))}
                    </select>
                </Labelled>
                <Labelled id="print-language" label={t('Language')} help={t('Any language, whatever your screen language is.')}>
                    <LanguageSelect id="print-language" value={language} onChange={setLanguage} />
                </Labelled>
                {info.images !== null && (
                    <label className="flex items-start gap-2 text-sm">
                        <input type="checkbox" className="mt-0.5 size-4 accent-zanix-red" checked={images} onChange={(e) => setImages(e.target.checked)} />
                        <span>
                            <span className="font-medium">{t('Show item images')}</span>
                            <span className="block text-xs text-zanix-graphite">{t('A small picture of each item next to its line. Items without an image print without one.')}</span>
                        </span>
                    </label>
                )}
                {info.currencies.length > 0 && (
                    <Labelled id="print-also" label={t('Also show the total in')} help={t('For reference only, at the document\'s exchange rate. Nothing saved changes.')}>
                        <select id="print-also" className={control} value={also} onChange={(e) => setAlso(e.target.value)}>
                            <option value="">{t('No second currency')}</option>
                            {info.currencies.map((c) => (
                                <option key={c} value={c}>
                                    {c}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                )}
                <button type="button" className="text-sm text-zanix-red hover:underline" onClick={() => open(true)}>
                    {t('Download PDF')}
                </button>
            </div>
        </Dialog>
    );
}

/** Email the document with its PDF, from the company's own account (spec §4.7). */
export function EmailDialog({ info, title, base, onClose }: { info: SendInfo['email']; title: string; base: string; onClose: () => void }) {
    const t = useT();
    const { locale } = usePage<SharedProps>().props;
    const [data, setData] = useState({ to: info.to.join(', '), cc: '', subject: info.subject, message: info.message, format: info.format, language: locale.code });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const list = (s: string) => s.split(/[,;\s]+/).map((a) => a.trim()).filter(Boolean);
    const error = (key: string) => errors[key] ?? Object.entries(errors).find(([k]) => k.startsWith(`${key}.`))?.[1];

    const send = () =>
        router.post(`${base}/email`, { ...data, to: list(data.to), cc: list(data.cc) }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: setErrors,
            onSuccess: onClose,
        });

    return (
        <Dialog title={t('Email :name', { name: title })} yes={t('Send')} onYes={send} onNo={onClose} busy={busy}>
            <div className="space-y-3">
                <Labelled id="mail-to" label={t('To')} help={t('Separate addresses with commas.')} error={error('to')}>
                    <input id="mail-to" className={control} value={data.to} onChange={(e) => setData({ ...data, to: e.target.value })} />
                </Labelled>
                <Labelled id="mail-cc" label={t('Cc')} error={error('cc')}>
                    <input id="mail-cc" className={control} value={data.cc} onChange={(e) => setData({ ...data, cc: e.target.value })} />
                </Labelled>
                <Labelled id="mail-subject" label={t('Subject')} error={error('subject')}>
                    <input id="mail-subject" className={control} maxLength={200} value={data.subject} onChange={(e) => setData({ ...data, subject: e.target.value })} />
                </Labelled>
                <Labelled id="mail-message" label={t('Message')} error={error('message')}>
                    <textarea id="mail-message" rows={6} className={control} value={data.message} onChange={(e) => setData({ ...data, message: e.target.value })} />
                </Labelled>
                <div className="grid grid-cols-2 gap-3">
                    <Labelled id="mail-format" label={t('Attached PDF format')}>
                        <select id="mail-format" className={control} value={data.format} onChange={(e) => setData({ ...data, format: e.target.value })}>
                            {info.formats.map((f) => (
                                <option key={f.value} value={f.value}>
                                    {f.label}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                    <Labelled id="mail-language" label={t('PDF language')}>
                        <LanguageSelect id="mail-language" value={data.language} onChange={(language) => setData({ ...data, language })} />
                    </Labelled>
                </div>
            </div>
        </Dialog>
    );
}

/** "Send via WhatsApp" (spec §4.7): the PDF goes through the phone's share menu, or downloads with WhatsApp opened. */
export function WhatsAppDialog({ info, title, base, onClose }: { info: SendInfo['whatsapp']; title: string; base: string; onClose: () => void }) {
    const t = useT();
    const { locale } = usePage<SharedProps>().props;
    const [data, setData] = useState({ phone: info.phone ?? '', message: info.message, language: locale.code });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const send = async () => {
        setBusy(true);
        const response = await fetch(`${base}/whatsapp`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(data),
        });
        setBusy(false);
        const body = await response.json();
        if (!response.ok) {
            setErrors(Object.fromEntries(Object.entries((body.errors ?? {}) as Record<string, string[]>).map(([k, v]) => [k, v[0]])));
            return;
        }
        window.ZanixWhatsApp?.send(body);
        onClose();
    };

    return (
        <Dialog title={t('Send :name via WhatsApp', { name: title })} detail={info.about} yes={t('Send via WhatsApp')} onYes={send} onNo={onClose} busy={busy}>
            <div className="space-y-3">
                <Labelled id="wa-phone" label={t('Phone number (with country code)')} error={errors.phone}>
                    <input id="wa-phone" type="tel" dir="ltr" placeholder="+964 750 123 4567" className={control} value={data.phone} onChange={(e) => setData({ ...data, phone: e.target.value })} />
                </Labelled>
                <Labelled id="wa-message" label={t('Message')} error={errors.message}>
                    <textarea id="wa-message" rows={3} className={control} value={data.message} onChange={(e) => setData({ ...data, message: e.target.value })} />
                </Labelled>
                <Labelled id="wa-language" label={t('PDF language')}>
                    <LanguageSelect id="wa-language" value={data.language} onChange={(language) => setData({ ...data, language })} />
                </Labelled>
            </div>
        </Dialog>
    );
}

/** "My form": each user hides optional fields and sets their own defaults (spec §4.2). */
export function MyFormDialog({ info, docLabel, url, search, onClose }: { info: MyFormInfo; docLabel: string; url: string; search: (field: DocFieldDef) => ChoiceSearch; onClose: () => void }) {
    const t = useT();
    const [hidden, setHidden] = useState<string[]>(info.hidden);
    const [defaults, setDefaults] = useState<Record<string, DocValue>>(
        Object.fromEntries(info.fields.map((f) => [f.name, f.type === 'check' ? info.defaults[f.name] === '1' : (info.defaults[f.name] ?? null)])),
    );
    const [showDefaults, setShowDefaults] = useState(false);
    const [busy, setBusy] = useState(false);

    const save = () =>
        router.post(url, { hidden, defaults }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose });

    return (
        <Dialog title={t('My form: :doctype', { doctype: docLabel })} detail={t('These settings apply to you only.')} yes={t('Save')} onYes={save} onNo={onClose} busy={busy}>
            <div className="max-h-[60vh] space-y-4 overflow-y-auto pe-1">
                <fieldset>
                    <legend className="text-sm font-medium">{t('Hide fields')}</legend>
                    <p className="mb-2 text-xs text-zanix-graphite">{t('Optional fields you don\'t use. Required fields are always shown.')}</p>
                    <div className="grid grid-cols-2 gap-1">
                        {info.hideable.map((f) => (
                            <label key={f.value} className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="size-4 accent-zanix-red"
                                    checked={hidden.includes(f.value)}
                                    onChange={(e) => setHidden(e.target.checked ? [...hidden, f.value] : hidden.filter((h) => h !== f.value))}
                                />
                                {f.label}
                            </label>
                        ))}
                    </div>
                </fieldset>
                <div>
                    <button type="button" className="text-sm font-medium text-zanix-red hover:underline" aria-expanded={showDefaults} onClick={() => setShowDefaults(!showDefaults)}>
                        {t('My default values')}
                    </button>
                    <p className="text-xs text-zanix-graphite">{t('Filled in on new records. Your own default wins over company and role defaults.')}</p>
                    {showDefaults && (
                        <div className="mt-2 grid grid-cols-2 gap-3">
                            {info.fields.map((f) => (
                                <div key={f.name} className={f.type === 'text' ? 'col-span-2' : ''}>
                                    <label htmlFor={`def-${f.name}`} className="mb-1 block text-xs font-medium">
                                        {f.label}
                                    </label>
                                    <DocInput
                                        id={`def-${f.name}`}
                                        field={f}
                                        value={defaults[f.name]}
                                        onChange={(v) => setDefaults({ ...defaults, [f.name]: v })}
                                        disabled={false}
                                        search={f.type === 'link' ? search(f) : undefined}
                                    />
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </Dialog>
    );
}

/** A field's value in every enabled language (spec §4.3); empty ones use the main value. */
export function TranslateDialog({
    label,
    languages,
    values,
    onDone,
    onClose,
}: {
    label: string;
    languages: LanguageInfo[];
    values: Record<string, string | null>;
    onDone: (values: Record<string, string | null>) => void;
    onClose: () => void;
}) {
    const t = useT();
    const [data, setData] = useState(values);
    return (
        <Dialog
            title={t(':label in other languages', { label })}
            detail={t('Prints and lists in a language use its value; empty ones use the main value.')}
            yes={t('Done')}
            onYes={() => {
                onDone(data);
                onClose();
            }}
            onNo={onClose}
        >
            <div className="space-y-3">
                {languages.map((l) => (
                    <Labelled key={l.code} id={`tr-${l.code}`} label={l.name}>
                        <input id={`tr-${l.code}`} dir={l.dir} className={control} value={data[l.code] ?? ''} onChange={(e) => setData({ ...data, [l.code]: e.target.value })} />
                    </Labelled>
                ))}
            </div>
        </Dialog>
    );
}
