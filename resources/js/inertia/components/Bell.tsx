import { BellIcon } from "@heroicons/react/24/outline";
import { router, usePage } from "@inertiajs/react";
import { useState } from "react";
import { useT } from "../lib/i18n";
import type { SharedProps } from "../lib/types";

const dot = {
    success: "bg-green-600",
    info: "bg-zanix-graphite",
    warning: "bg-amber-500",
    danger: "bg-zanix-red",
};

/** Notices kept for later (an export that's ready, a reset that finished…), newest first (App\Frontend\Bell). */
export default function Bell() {
    const t = useT();
    const { bell, locale } = usePage<SharedProps>().props;
    const [open, setOpen] = useState(false);

    if (!bell) return null;

    const keep = { preserveScroll: true, preserveState: true };
    const when = (at: string) =>
        new Date(at).toLocaleString(locale.code, {
            dateStyle: "medium",
            timeStyle: "short",
        });

    return (
        <div className="relative">
            <button
                type="button"
                onClick={() => setOpen(!open)}
                className="relative rounded-lg p-1.5 text-zanix-graphite hover:bg-zanix-paper hover:text-zanix-ink"
                aria-expanded={open}
                aria-label={
                    bell.unread > 0
                        ? t("Notifications: :count unread", {
                              count: String(bell.unread),
                          })
                        : t("Notifications")
                }
                title={t("Notifications")}
            >
                <BellIcon className="size-6" aria-hidden="true" />
                {bell.unread > 0 && (
                    <span className="absolute -end-0.5 -top-0.5 flex min-w-5 items-center justify-center rounded-full bg-zanix-red px-1 text-xs font-semibold text-white">
                        {bell.unread > 99 ? "99+" : bell.unread}
                    </span>
                )}
            </button>
            {open && (
                <div className="absolute end-0 z-20 mt-2 w-80 max-w-[90vw] rounded-xl border border-zanix-orbit/60 bg-white shadow-lg">
                    <div className="flex items-center justify-between gap-2 border-b border-zanix-orbit/60 px-4 py-3">
                        <h2 className="text-sm font-semibold">
                            {t("Notifications")}
                        </h2>
                        {bell.items.length > 0 && (
                            <div className="flex gap-3 text-xs">
                                {bell.unread > 0 && (
                                    <button
                                        type="button"
                                        className="text-zanix-graphite hover:text-zanix-red"
                                        onClick={() =>
                                            router.post(bell.readUrl, {}, keep)
                                        }
                                    >
                                        {t("Mark all as read")}
                                    </button>
                                )}
                                <button
                                    type="button"
                                    className="text-zanix-graphite hover:text-zanix-red"
                                    onClick={() =>
                                        router.delete(bell.clearUrl, keep)
                                    }
                                >
                                    {t("Clear")}
                                </button>
                            </div>
                        )}
                    </div>
                    {bell.items.length === 0 ? (
                        <p className="px-4 py-6 text-center text-sm text-zanix-graphite">
                            {t("No notifications.")}
                        </p>
                    ) : (
                        <ul className="max-h-96 divide-y divide-zanix-orbit/40 overflow-y-auto">
                            {bell.items.map((n) => (
                                <li
                                    key={n.id}
                                    className={`flex gap-3 px-4 py-3 ${n.read ? "" : "bg-zanix-paper/60"}`}
                                >
                                    <span
                                        className={`mt-1.5 size-2 shrink-0 rounded-full ${dot[n.level]}`}
                                        aria-hidden="true"
                                    />
                                    <div className="min-w-0 flex-1 text-sm">
                                        <p className={n.read ? "" : "font-semibold"}>
                                            {n.title}
                                        </p>
                                        {n.body && (
                                            <p className="mt-0.5 text-zanix-graphite">
                                                {n.body}
                                            </p>
                                        )}
                                        {n.links.map((l) => (
                                            <a
                                                key={l.url}
                                                href={l.url}
                                                className="me-3 mt-1 inline-block font-medium text-zanix-red hover:underline"
                                            >
                                                {l.label}
                                            </a>
                                        ))}
                                        <p className="mt-1 text-xs text-zanix-graphite">
                                            {when(n.at)}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
