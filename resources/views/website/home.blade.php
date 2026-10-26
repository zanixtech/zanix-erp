@extends('website.layout')

@section('title', __('Zanix ERP: run your whole business in one place'))

@section('content')
<section class="hero">
    <div class="container hero-grid">
        <div>
            <h1>{{ __('Run your whole business in one place.') }}</h1>
            <p class="lead">{{ __('Accounting, stock, selling, buying, a point of sale that keeps working when the internet doesn\'t, and CRM — in Kurdish, Arabic and English, made for businesses in Kurdistan and Iraq.') }}</p>
            <div class="hero-actions">
                <a href="{{ route('signup') }}" class="btn">{{ __('Start your 14-day free trial') }}</a>
                @if ($demo)<a href="{{ $demo }}" class="btn btn-ghost">{{ __('Try the demo') }}</a>@endif
            </div>
            <p class="fine">{{ __('No card needed. Your own address, ready in a minute.') }}</p>
        </div>
        <div class="hero-card" aria-hidden="true">
            <div class="hc-row"><span>{{ __('Sales today') }}</span><strong>4,250,000 IQD</strong></div>
            <div class="hc-row"><span>{{ __('Owed by customers') }}</span><strong>12,800,000 IQD</strong></div>
            <div class="hc-row"><span>{{ __('Items to reorder') }}</span><strong>7</strong></div>
            <div class="hc-bars"><i style="height:40%"></i><i style="height:65%"></i><i style="height:52%"></i><i style="height:80%"></i><i style="height:70%"></i><i style="height:92%"></i></div>
        </div>
    </div>
</section>

<section id="features" class="section">
    <div class="container">
        <h2>{{ __('Everything a growing business needs') }}</h2>
        <div class="features">
            @foreach ([
                [__('Accounting'), __('Iraqi unified chart of accounts and official statements in Arabic, IQD and USD side by side, cheques, bank reconciliation, fixed assets and budgets.')],
                [__('Stock'), __('Several warehouses and branches, batches with expiry dates, serial numbers, variants, transfers on the road, stock counts and barcode labels.')],
                [__('Selling and buying'), __('Quotations to invoices in one click, returns, price lists, promotions, credit limits with manager approval, instalments and van sales.')],
                [__('Point of sale'), __('Instant barcode scanning, held carts, returns, split payments — and it keeps selling for cash when the internet is down.')],
                [__('CRM'), __('Leads in a pipeline, follow-up reminders on Telegram, and one click to turn a lead into a customer.')],
                [__('Your language'), __('Kurdish, Arabic and English, right to left where it should be, printed documents in any language, and a Learning Hub with videos.')],
            ] as [$title, $text])
                <article class="feature"><h3>{{ $title }}</h3><p>{{ $text }}</p></article>
            @endforeach
        </div>
    </div>
</section>

<section id="pricing" class="section section-alt">
    <div class="container" x-data>
        <h2>{{ __('Simple prices') }}</h2>
        @if ($plans->isEmpty())
            <p class="center">{{ __('Plans are being finalised. Start a free trial today; we\'ll help you choose.') }}</p>
        @else
            <div class="cycle" role="tablist">
                <label><input type="radio" name="cycle" value="monthly" checked onchange="document.body.dataset.cycle='monthly'"> {{ __('Monthly') }}</label>
                <label><input type="radio" name="cycle" value="yearly" onchange="document.body.dataset.cycle='yearly'"> {{ __('Yearly') }}</label>
            </div>
            <div class="plans">
                @foreach ($plans as $plan)
                    <article class="plan">
                        <h3>{{ $plan->name }}</h3>
                        @if ($plan->description)<p class="plan-desc">{{ $plan->description }}</p>@endif
                        <p class="price"><span class="m">${{ rtrim(rtrim(number_format((float) $plan->monthly_price, 2), '0'), '.') }}<small>/{{ __('month') }}</small></span>
                            <span class="y">${{ rtrim(rtrim(number_format((float) $plan->yearly_price, 2), '0'), '.') }}<small>/{{ __('year') }}</small></span></p>
                        <ul>
                            <li>{{ $plan->max_users ? trans_choice('{1} 1 user|[2,*] :count users', $plan->max_users, ['count' => $plan->max_users]) : __('Unlimited users') }}</li>
                            <li>{{ $plan->max_companies ? trans_choice('{1} 1 company|[2,*] :count companies', $plan->max_companies, ['count' => $plan->max_companies]) : __('Unlimited companies') }}</li>
                            <li>{{ __(':size storage', ['size' => $plan->storage_mb >= 1024 ? round($plan->storage_mb / 1024, 1).' GB' : $plan->storage_mb.' MB']) }}</li>
                            <li>{{ collect([__('Accounting'), ...collect($plan->modules)->map(fn ($m) => __(\App\Models\Plan::OPTIONAL_MODULES[$m] ?? $m))])->join(' · ') }}</li>
                        </ul>
                        <a href="{{ route('signup', ['plan' => $plan->id]) }}" class="btn">{{ __('Start free trial') }}</a>
                    </article>
                @endforeach
            </div>
            <p class="fine center">{{ __('Prices in US dollars. Every plan starts with a 14-day free trial.') }}</p>
        @endif
    </div>
</section>

<section class="section cta">
    <div class="container center">
        <h2>{{ __('Ready in a minute') }}</h2>
        <p class="lead">{{ __('Choose your address, and your Zanix is ready with your company, your currency and your language.') }}</p>
        <a href="{{ route('signup') }}" class="btn">{{ __('Start your free trial') }}</a>
    </div>
</section>
@endsection
