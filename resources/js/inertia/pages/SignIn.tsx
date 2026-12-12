import { usePage } from '@inertiajs/react';
import SignInForm from '../components/SignInForm';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** Signing in to the ERP (spec §4.9). Why someone was signed out (idle, another device) shows above the form. */
export default function SignIn() {
    const t = useT();
    const { signedOut } = usePage<SharedProps & { signedOut: string | null }>().props;

    return (
        <SignInForm
            title={t('Sign in')}
            action="/next/login"
            message={signedOut}
            footer={t('Forgot your password? Ask an administrator of your company to set a new one.')}
        />
    );
}
