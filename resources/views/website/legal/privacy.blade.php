@extends('website.layout', ['title' => __('Privacy Policy · Zanix ERP')])
@section('content')
<section class="section legal">
    <div class="container prose">
        <h1>{{ __('Privacy Policy') }}</h1>
        <p class="muted">{{ __('Last updated: :date', ['date' => '2026-10-26']) }}</p>

        <p>{{ __('This Policy explains what personal data Zanix ERP collects, why, who sees it and your rights over it. "We", "our" and "Zanix" mean :company, registered in the Kurdistan Region of Iraq at :address, reachable at :email.', ['company' => config('zanix.company_name'), 'address' => config('zanix.company_address'), 'email' => config('zanix.company_email')]) }}</p>

        <h2>{{ __('1. Who processes what') }}</h2>
        <ul>
            <li>{{ __('For your account on Zanix (your name, email, phone, company, billing): Zanix is the controller.') }}</li>
            <li>{{ __('For the business data you put into your workspace (your customers\', suppliers\', staff\' data): you are the controller and Zanix is the processor. You decide what to collect and how long to keep it; we process it to run the Service for you, as instructed by you.') }}</li>
        </ul>

        <h2>{{ __('2. What we collect') }}</h2>
        <ul>
            <li>{{ __('Account data: full name, email, phone, company name, company address, chosen Zanix address (subdomain), locale, chart of accounts choice, plan.') }}</li>
            <li>{{ __('Payment data: payment references and amounts; we don\'t store card numbers.') }}</li>
            <li>{{ __('Sign-in and security data: hashed passwords, two-factor settings, device fingerprint and session information, recent sign-in events.') }}</li>
            <li>{{ __('Usage and diagnostic data: IP addresses, browser, times of requests, error reports.') }}</li>
            <li>{{ __('Communications: emails and messages you send us.') }}</li>
            <li>{{ __('Business data in your workspace: whatever you put in (customers, suppliers, invoices, items, employees, etc.). We only process this to run the Service for you.') }}</li>
        </ul>

        <h2>{{ __('3. Why we process it (legal bases)') }}</h2>
        <ul>
            <li>{{ __('To run the Service and perform our contract with you (sign-in, your workspace, backups, updates, support, billing).') }}</li>
            <li>{{ __('To keep the Service safe (abuse prevention, logs, rate limiting, security events).') }}</li>
            <li>{{ __('To meet legal and tax obligations (keeping invoices and records for the periods required).') }}</li>
            <li>{{ __('With your consent (optional marketing emails; you can withdraw it at any time).') }}</li>
        </ul>

        <h2>{{ __('4. How long we keep it') }}</h2>
        <ul>
            <li>{{ __('Active accounts: as long as the account is open.') }}</li>
            <li>{{ __('Cancelled accounts: workspace data is kept 30 days then deleted; a final backup is kept 90 days (needed for recovery and billing checks), then deleted.') }}</li>
            <li>{{ __('Sign-in and security logs: 12 months.') }}</li>
            <li>{{ __('Billing and tax records: as long as the law requires.') }}</li>
        </ul>

        <h2>{{ __('5. Who sees it') }}</h2>
        <ul>
            <li>{{ __('People in your company: whoever you give access to in your workspace.') }}</li>
            <li>{{ __('Zanix staff: only those who need access to run the Service, under confidentiality.') }}</li>
            <li>{{ __('Our hosting provider: :provider, where your workspace runs. We use Cloudflare as a reverse proxy for the website and sign-in.', ['provider' => config('zanix.hosting_provider')]) }}</li>
            <li>{{ __('Authorities: if we must by law.') }}</li>
            <li>{{ __('We don\'t sell your personal data, ever. We don\'t use your business data to train AI.') }}</li>
        </ul>

        <h2>{{ __('6. Where it is stored') }}</h2>
        <p>{{ __('Our servers are hosted in :region. Backups are kept with the same provider in the same region. Cloudflare caches public pages worldwide.', ['region' => config('zanix.hosting_region')]) }}</p>

        <h2>{{ __('7. How we protect it') }}</h2>
        <ul>
            <li>{{ __('HTTPS everywhere, with a modern cipher suite.') }}</li>
            <li>{{ __('Passwords stored hashed (never in clear).') }}</li>
            <li>{{ __('Two-factor authentication required for administrators by default.') }}</li>
            <li>{{ __('Daily backups kept 90 days; a backup is taken before every update.') }}</li>
            <li>{{ __('Each customer\'s data lives in its own database, separate from every other customer.') }}</li>
            <li>{{ __('Access to the production server is limited to named staff with SSH keys and logged.') }}</li>
        </ul>

        <h2>{{ __('8. Your rights') }}</h2>
        <p>{{ __('You have the right to access your personal data, correct it, get a copy or ask us to delete it. For data in your workspace, do this yourself in Zanix (export, edit, delete). For account data, write to :email. We answer within 30 days.', ['email' => config('zanix.company_email')]) }}</p>

        <h2>{{ __('9. Cookies and similar') }}</h2>
        <p>{{ __('We use cookies to keep you signed in, remember your language, and keep the Service safe. We do not use advertising or tracking cookies.') }}</p>

        <h2>{{ __('10. Children') }}</h2>
        <p>{{ __('Zanix is for businesses. We don\'t knowingly collect data from children under 16.') }}</p>

        <h2>{{ __('11. Changes to this Policy') }}</h2>
        <p>{{ __('We may update this Policy. We\'ll let you know in the app for material changes. The date at the top shows when it last changed.') }}</p>

        <h2>{{ __('12. Contact') }}</h2>
        <p>{{ __('Questions about this Policy or your data: write to :email.', ['email' => config('zanix.company_email')]) }}</p>
    </div>
</section>
@endsection
