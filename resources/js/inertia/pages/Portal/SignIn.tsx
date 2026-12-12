import SignInForm from '../../components/SignInForm';
import { useT } from '../../lib/i18n';

/** Signing in to the customer portal (spec §6.3). People get their first password from the invitation link. */
export default function PortalSignIn() {
    const t = useT();

    return (
        <SignInForm
            title={t('Customer portal')}
            intro={t('See your invoices and what you owe.')}
            action="/next/portal/login"
            footer={t('No password yet? Use the link in your invitation email, or ask the company to send a new one.')}
        />
    );
}
