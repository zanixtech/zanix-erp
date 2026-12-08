import { Head, router, usePage } from "@inertiajs/react";
import {
    ArrowPathIcon,
    ArrowTopRightOnSquareIcon,
} from "@heroicons/react/24/outline";
import { useState } from "react";
import Shell from "../../components/Shell";
import { Card } from "../../components/settings";
import { Button, Dialog } from "../../components/ui";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Props = SharedProps & {
    demo: {
        address: string;
        enterUrl: string;
        lastReset: string | null;
    } | null;
    resetting: boolean;
    resetUrl: string;
};

/** The shared demo company (spec §9.1): where it is, when it was last reset, and Reset. */
export default function Demo() {
    const t = useT();
    const { demo, resetting, resetUrl } = usePage<Props>().props;
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const title = t("Demo company");
    const action = demo ? t("Reset the demo") : t("Make the demo");

    const reset = () =>
        router.post(
            resetUrl,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    setAsking(false);
                },
            },
        );

    return (
        <Shell title={title}>
            <Head title={title} />
            <div className="mb-4 flex justify-end">
                <Button
                    tone="primary"
                    disabled={resetting}
                    onClick={() => setAsking(true)}
                >
                    <span className="inline-flex items-center gap-1.5">
                        <ArrowPathIcon className="size-4" aria-hidden="true" />
                        {action}
                    </span>
                </Button>
            </div>
            <Card>
                <div className="space-y-2 text-sm">
                    {demo ? (
                        <>
                            <p>
                                {t(
                                    "Visitors open the demo from the website (Try demo) and are signed in as the demo user: they can use every document, but not the settings or the demo user's own password and devices. It isn't reset automatically.",
                                )}
                            </p>
                            <p>
                                <strong>{t("Address")}:</strong>{" "}
                                <a
                                    href={demo.enterUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 text-zanix-red hover:underline"
                                    dir="ltr"
                                >
                                    {demo.address}
                                    <ArrowTopRightOnSquareIcon
                                        className="size-3.5"
                                        aria-label={t("Opens in a new tab")}
                                    />
                                </a>
                            </p>
                            <p>
                                <strong>{t("Last reset")}:</strong>{" "}
                                {demo.lastReset ? (
                                    <span dir="ltr" className="tabular-nums">
                                        {demo.lastReset}
                                    </span>
                                ) : (
                                    t("not recorded")
                                )}
                            </p>
                        </>
                    ) : (
                        <p>
                            {t(
                                'There is no demo company yet. Make it, and "Try demo" appears on the website.',
                            )}
                        </p>
                    )}
                    {resetting && (
                        <p className="font-medium text-zanix-graphite">
                            {t("Resetting now…")}
                        </p>
                    )}
                </div>
            </Card>
            {asking && (
                <Dialog
                    title={demo ? t("Reset the demo?") : t("Make the demo?")}
                    detail={t(
                        "Everything visitors changed in the demo is replaced by fresh sample data. It takes a minute or two; you get a notification when it's done.",
                    )}
                    yes={action}
                    busy={busy}
                    onYes={reset}
                    onNo={() => setAsking(false)}
                />
            )}
        </Shell>
    );
}
