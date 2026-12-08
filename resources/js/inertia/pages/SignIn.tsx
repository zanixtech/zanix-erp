import { usePage } from '@inertiajs/react';
import SignInForm from '../components/SignInForm';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** Signing in to the ERP or the owner portal (spec §4.9). Why someone was signed out (idle, another device) shows above the form. */
export default function SignIn() {
    const t = useT();
    const { title, signedOut, action } = usePage<SharedProps & { title: string | null; signedOut: string | null; action: string }>().props;

    return (
        <SignInForm
            title={title ?? t('Sign in')}
            action={action}
            message={signedOut}
            footer={t('Forgot your password? Ask an administrator of your company to set a new one.')}
        />
    );
}
