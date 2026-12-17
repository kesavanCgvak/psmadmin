@extends('adminlte::page')

@section('title', 'Dashboard')

@section('plugins.Chartjs', true)

@section('content_header')
    <div class="psm-top">
        <div>
            <h1>Dashboard</h1>
            <p>Platform growth, subscriptions, marketplace demand, referrals, and integration health. Dates are UTC.</p>
        </div>
        @php
            $referralQuery = array_filter([
                'referral_q' => $referrals['filters']['q'] ?? '',
                'referral_status' => $referrals['filters']['status'] ?? '',
                'referral_company' => $referrals['filters']['company'] ?? '',
            ], fn ($value) => $value !== '' && $value !== null);
        @endphp
        <nav class="psm-ranges" aria-label="Dashboard date range">
            @foreach($rangeOptions as $key => $label)
                <a href="{{ route('dashboard', array_merge(['range' => $key], $referralQuery)) }}" @class(['is-active' => $range === $key]) @if($range === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    </div>
    <p class="psm-range-note">{{ $dashboard['range']['label'] }} · {{ $dashboard['range']['start_display'] }} – {{ $dashboard['range']['end_display'] }} UTC. Totals marked “All time” or “Current” stay outside this range.</p>
@stop

@section('content')
    <div class="psm-dashboard">
        @unless($dashboard['payment_enabled'])
            <div class="psm-banner">
                <i class="fas fa-info-circle"></i>
                <div>
                    <strong>Payment requirement is off.</strong>
                    New companies are stored with subscription mode free. Subscription figures on this page come from Stripe subscription records, not from collected payments.
                </div>
            </div>
        @endunless

        @if(!empty($monitoring))
            <section class="psm-section" aria-label="Operations monitoring">
                <div class="psm-section-head">
                    <h2>Operations</h2>
                    <a href="{{ $monitoring['scheduler_url'] }}">Scheduler health</a>
                </div>
                <div class="psm-stat-row">
                    <div>
                        <span>Scheduler</span>
                        <strong>{{ ucfirst($monitoring['status']) }}</strong>
                    </div>
                    <div>
                        <span>Last heartbeat</span>
                        <strong>{{ $monitoring['heartbeat_label'] }}</strong>
                    </div>
                    <div>
                        <span>Failed cron runs (24h)</span>
                        <strong><a href="{{ $monitoring['tasks_url'] }}">{{ number_format($monitoring['failed_task_runs_24h']) }}</a></strong>
                    </div>
                    <div>
                        <span>Overdue jobs</span>
                        <strong><a href="{{ $monitoring['scheduler_url'] }}">{{ number_format($monitoring['overdue_count']) }}</a></strong>
                    </div>
                    <div>
                        <span>HubSpot failures (24h)</span>
                        <strong><a href="{{ $monitoring['hubspot_url'] }}">{{ number_format($monitoring['hubspot_failed_24h']) }}</a></strong>
                    </div>
                </div>
            </section>
        @endif

        <section class="psm-kpis" aria-label="Business overview">
            @foreach($dashboard['kpis'] as $kpi)
                <a class="psm-kpi" href="{{ $kpi['href'] }}">
                    <span class="psm-kpi-icon psm-tone-{{ $kpi['tone'] }}"><i class="fas {{ $kpi['icon'] }}"></i></span>
                    <span class="psm-kpi-body">
                        <span class="psm-kpi-label">{{ $kpi['label'] }}</span>
                        <span class="psm-kpi-value">{{ $kpi['value'] }}</span>
                        <span class="psm-kpi-hint">{{ $kpi['hint'] }}</span>
                        <span class="psm-kpi-meta">
                            <span class="psm-scope">{{ $kpi['scope'] }}</span>
                            @if($kpi['trend'])
                                <span class="psm-trend psm-trend-{{ $kpi['trend']['direction'] }}">
                                    @if($kpi['trend']['direction'] === 'up')
                                        <i class="fas fa-arrow-up"></i>
                                    @elseif($kpi['trend']['direction'] === 'down')
                                        <i class="fas fa-arrow-down"></i>
                                    @endif
                                    {{ $kpi['trend']['text'] }}
                                </span>
                            @endif
                        </span>
                    </span>
                </a>
            @endforeach
        </section>

        <section class="psm-section" aria-label="Needs attention">
            <div class="psm-section-head">
                <h2>Needs attention</h2>
            </div>
            <div class="psm-work">
                <article>
                    <h3>Pending submissions</h3>
                    <strong>{{ number_format($dashboard['equipment']['pending_submissions']) }}</strong>
                    <p>Products waiting for a catalog decision.</p>
                    <a href="{{ $dashboard['equipment']['submissions_url'] }}">Review submissions</a>
                </article>
                <article>
                    <h3>Unmatched requests</h3>
                    <strong>{{ number_format($dashboard['marketplace']['without_supply']) }}</strong>
                    <p>Rental requests in this period with no supply job.</p>
                    <a href="{{ route('admin.rental-jobs.index') }}">View rental requests</a>
                </article>
                <article>
                    <h3>Expiring subscriptions</h3>
                    <strong>{{ number_format(count($dashboard['subscriptions']['expiring'])) }}</strong>
                    <p>Active and trial subscriptions ending in the next 30 days.</p>
                    <a href="#psm-expiring">View expirations</a>
                </article>
                <article>
                    <h3>Integration failures</h3>
                    @php
                        $integrationAlerts = array_values(array_filter($dashboard['integrations']['rows'], function ($row) {
                            return ($row['sync_failures_7d'] ?? 0) > 0
                                || ($row['stuck'] ?? 0) > 0
                                || ($row['supply_failed'] ?? 0) > 0;
                        }));
                    @endphp
                    @if ($integrationAlerts === [])
                        @include('admin.partials.empty-state', ['message' => 'No failed or stuck syncs in the last 7 days.'])
                    @else
                        <ul class="psm-list">
                            @foreach ($integrationAlerts as $row)
                                <li>
                                    <span>{{ $row['label'] }}</span>
                                    @include('admin.partials.status-badge', [
                                        'label' => number_format($row['stuck'] + $row['sync_failures_7d'] + $row['supply_failed']).' to review',
                                        'tone' => 'warning',
                                    ])
                                </li>
                            @endforeach
                        </ul>
                        <a href="#psm-integrations">View integration health</a>
                    @endif
                </article>
            </div>
        </section>

        <section class="psm-section">
            <div class="psm-section-head">
                <h2>Subscription analytics</h2>
                <a href="{{ route('admin.subscriptions.index') }}">View subscriptions</a>
            </div>
            <p class="psm-note">Status counts are the current Stripe book and do not follow the date filter. Unpaid is a payment failure, not a cancellation. Active and trial subscriptions: {{ number_format($dashboard['subscriptions']['provider']) }} providers and {{ number_format($dashboard['subscriptions']['user']) }} user companies.</p>

            <div class="psm-grid psm-grid-3">
                <article class="psm-card">
                    <h3>Subscription status</h3>
                    @include('dashboard.chart', ['chartId' => 'chartSubscriptionStatus', 'chart' => $dashboard['charts']['subscription_status'], 'empty' => 'No subscriptions yet.'])
                </article>
                <article class="psm-card">
                    <h3>Current plans</h3>
                    <p class="psm-note">Active and trial subscriptions.</p>
                    @include('dashboard.chart', ['chartId' => 'chartSubscriptionPlans', 'chart' => $dashboard['charts']['subscription_plans'], 'empty' => 'No active or trial plans.'])
                </article>
                <article class="psm-card">
                    <h3>Active subscription plan value (MRR)</h3>
                    <p class="psm-note">Monthly price of subscriptions with status active. Trials are excluded. This is not cash collected. Currencies are shown separately. Annual prices, if any, are divided by 12.</p>
                    @forelse($dashboard['subscriptions']['active_mrr']['totals'] as $money)
                        <p class="psm-money">{{ $money['amount'] }}</p>
                    @empty
                        <p class="psm-empty">No active paid subscriptions.</p>
                    @endforelse
                    @foreach($dashboard['subscriptions']['active_mrr']['unnormalized'] as $money)
                        <p class="psm-note">{{ $money['amount'] }} uses interval “{{ $money['interval'] }}” and is not included in MRR.</p>
                    @endforeach
                    <h3 class="psm-subhead">Trial plan value</h3>
                    <p class="psm-note">Not collected while status is trialing.</p>
                    @forelse($dashboard['subscriptions']['trial_value']['totals'] as $money)
                        <p class="psm-money psm-money-muted">{{ $money['amount'] }}</p>
                    @empty
                        <p class="psm-empty">No trial subscriptions.</p>
                    @endforelse
                </article>
            </div>

            <article class="psm-card psm-card-gap">
                <h3>Subscription registrations</h3>
                <p class="psm-note">{{ $dashboard['subscriptions']['trend_note'] }}</p>
                @include('dashboard.chart', ['chartId' => 'chartSubscriptionTrend', 'chart' => $dashboard['charts']['subscription_trend'], 'empty' => 'No subscriptions were created in this period.', 'tall' => true])
            </article>

            <article class="psm-card psm-card-gap" id="psm-expiring">
                <h3>Upcoming expirations</h3>
                <p class="psm-note">Active and trial subscriptions with a period end or trial end in the next 30 days. This looks forward and ignores the date filter.</p>
                @if($dashboard['subscriptions']['expiring'] === [])
                    <p class="psm-empty">No subscriptions expire in the next 30 days.</p>
                @else
                    <ul class="psm-list">
                        @foreach($dashboard['subscriptions']['expiring'] as $item)
                            <li>
                                <a href="{{ $item['url'] }}">{{ $item['name'] }}</a>
                                <span>{{ $item['plan'] }} · {{ $item['when_label'] }} {{ $item['when'] }} UTC · {{ $item['status'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </article>
        </section>

        <section class="psm-section">
            <div class="psm-section-head">
                <h2>Marketplace performance</h2>
                <a href="{{ route('admin.rental-jobs.index') }}">View rental requests</a>
            </div>
            <div class="psm-grid psm-grid-3">
                <article class="psm-card">
                    <h3>Rental request status</h3>
                    <p class="psm-note">Requests created in the selected period.</p>
                    @include('dashboard.chart', ['chartId' => 'chartRentalStatus', 'chart' => $dashboard['charts']['rental_status'], 'empty' => 'No rental requests in this period.'])
                </article>
                <article class="psm-card">
                    <h3>Requests created</h3>
                    @include('dashboard.chart', ['chartId' => 'chartRentalTrend', 'chart' => $dashboard['charts']['rental_trend'], 'empty' => 'No rental requests in this period.'])
                </article>
                <article class="psm-card">
                    <h3>Provider responses</h3>
                    <p class="psm-note">Supply jobs created in the selected period.</p>
                    @include('dashboard.chart', ['chartId' => 'chartSupplyStatus', 'chart' => $dashboard['charts']['supply_status'], 'empty' => 'No supply jobs in this period.'])
                </article>
            </div>
            <div class="psm-grid psm-grid-2 psm-card-gap">
                <article class="psm-card">
                    <h3>Marketplace conversion</h3>
                    <p class="psm-rate">{{ $dashboard['marketplace']['conversion']['rate'] === null ? '—' : $dashboard['marketplace']['conversion']['rate'].'%' }}</p>
                    <p class="psm-note">{{ number_format($dashboard['marketplace']['conversion']['numerator']) }} converted of {{ number_format($dashboard['marketplace']['conversion']['denominator']) }} created.</p>
                    <p class="psm-note">{{ $dashboard['marketplace']['conversion']['definition'] }}</p>
                </article>
                <article class="psm-card">
                    <h3>Provider response</h3>
                    <p><strong>{{ number_format($dashboard['marketplace']['pending_supply']) }}</strong> supply jobs are still pending.</p>
                    <p><strong>{{ number_format($dashboard['marketplace']['without_supply']) }}</strong> rental requests in this period have no supply job.</p>
                    <p class="psm-note">Pending is the stored supply-job status. A request with no supply job has not been matched to a provider. Negotiated prices are not PSM revenue and are not shown here.</p>
                    <a href="{{ route('admin.supply-jobs.index') }}">View supply jobs</a>
                </article>
            </div>
        </section>

        <section class="psm-section">
            <div class="psm-section-head">
                <h2>Top performing equipment</h2>
                <a href="{{ $dashboard['equipment']['catalogue_url'] }}">View catalogue</a>
            </div>
            <p class="psm-note">Demand and fulfilment for equipment rented through PSM. These quantities are not sales and are not revenue.</p>
            <div class="psm-stat-row">
                <div><span>Catalogue products</span><strong>{{ number_format($dashboard['equipment']['catalogue_total']) }}</strong></div>
                <div><span>Added in period</span><strong>{{ number_format($dashboard['equipment']['catalogue_added']) }}</strong></div>
                <div><span>Inventory added</span><strong>{{ number_format($dashboard['equipment']['inventory_added']) }}</strong></div>
                <div><span>Pending submissions</span><strong><a href="{{ $dashboard['equipment']['submissions_url'] }}">{{ number_format($dashboard['equipment']['pending_submissions']) }}</a></strong></div>
                <div><span>Unverified products</span><strong>{{ number_format($dashboard['equipment']['unverified_products']) }}</strong></div>
            </div>
            <div class="psm-tabs" role="tablist" aria-label="Equipment ranking">
                @foreach($dashboard['equipment']['rankings'] as $key => $ranking)
                    <button type="button" class="psm-tab @if($loop->first) is-active @endif" role="tab" data-equipment-tab="{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $ranking['title'] }}</button>
                @endforeach
            </div>
            @foreach($dashboard['equipment']['rankings'] as $key => $ranking)
                <article class="psm-card psm-equipment @if(!$loop->first) is-hidden @endif" data-equipment-panel="{{ $key }}">
                    <p class="psm-note">{{ $ranking['definition'] }}</p>
                    @if($ranking['rows'] === [])
                        <p class="psm-empty">No equipment matches this ranking in the selected period.</p>
                    @else
                        <ol class="psm-rank">
                            @foreach($ranking['rows'] as $row)
                                <li>
                                    <span class="psm-rank-num">{{ $row['rank'] }}</span>
                                    <span class="psm-rank-photo">
                                        @if($row['image_url'])
                                            <img src="{{ $row['image_url'] }}" alt="">
                                        @else
                                            <i class="fas fa-toolbox"></i>
                                        @endif
                                    </span>
                                    <span class="psm-rank-copy">
                                        @if($row['url'])
                                            <a href="{{ $row['url'] }}">{{ $row['name'] }}</a>
                                        @else
                                            <strong>{{ $row['name'] }}</strong>
                                        @endif
                                        <small>{{ $row['psm_code'] ?: 'No PSM code' }} · {{ $row['category'] }}</small>
                                    </span>
                                    <span class="psm-rank-qty">
                                        <strong>{{ number_format($row['quantity']) }}</strong>
                                        <small>{{ $ranking['quantity_label'] }} · {{ number_format($row['request_count']) }} {{ \Illuminate\Support\Str::plural('request', $row['request_count']) }}</small>
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </article>
            @endforeach
        </section>

        <section class="psm-section">
            <div class="psm-section-head">
                <h2>User and company analytics</h2>
                <a href="{{ $dashboard['audience']['auth_url'] }}">View login history</a>
            </div>
            <div class="psm-stat-row">
                <div><span>Provider companies</span><strong>{{ number_format($dashboard['audience']['companies_provider']) }}</strong></div>
                <div><span>User companies</span><strong>{{ number_format($dashboard['audience']['companies_user']) }}</strong></div>
                <div><span>Blocked companies</span><strong>{{ number_format($dashboard['audience']['blocked_companies']) }}</strong></div>
                <div><span>Blocked users</span><strong>{{ number_format($dashboard['audience']['blocked_users']) }}</strong></div>
                <div><span>Signed in today</span><strong>{{ number_format($dashboard['audience']['signed_in_today']) }}</strong></div>
                <div><span>Online now</span><strong>{{ number_format($dashboard['audience']['online_now']) }}</strong></div>
                <div><span>Failed logins in period</span><strong>{{ number_format($dashboard['audience']['failed_logins']) }}</strong></div>
            </div>
            <p class="psm-note">
                New users {{ $dashboard['audience']['users_trend']['text'] }}.
                New companies in this period: {{ number_format($dashboard['audience']['companies_new_provider']) }} providers and {{ number_format($dashboard['audience']['companies_new_user']) }} user companies.
                Signed in today and online now are live. Online uses last seen within the presence window and is not a login history. Failed and successful sign-ins use login events, not account creation.
            </p>
            <div class="psm-grid psm-grid-2">
                <article class="psm-card">
                    <h3>User registrations</h3>
                    @include('dashboard.chart', ['chartId' => 'chartUserTrend', 'chart' => $dashboard['charts']['user_trend'], 'empty' => 'No user registrations in this period.'])
                </article>
                <article class="psm-card">
                    <h3>Company registrations</h3>
                    @include('dashboard.chart', ['chartId' => 'chartCompanyTrend', 'chart' => $dashboard['charts']['company_trend'], 'empty' => 'No company registrations in this period.'])
                </article>
            </div>
            <div class="psm-grid psm-grid-2 psm-card-gap">
                <article class="psm-card">
                    <h3>Login activity</h3>
                    <p class="psm-note">Successful logins only, split by web and API.</p>
                    @include('dashboard.chart', ['chartId' => 'chartLogins', 'chart' => $dashboard['charts']['login_trend'], 'empty' => 'No successful logins in this period.'])
                </article>
                <article class="psm-card">
                    <h3>Recently registered companies</h3>
                    @if($dashboard['audience']['recent_companies'] === [])
                        <p class="psm-empty">No companies registered in this period.</p>
                    @else
                        <ul class="psm-list">
                            @foreach($dashboard['audience']['recent_companies'] as $company)
                                <li>
                                    <a href="{{ $company['url'] }}">{{ $company['name'] }}</a>
                                    <span>{{ $company['type'] }} · {{ $company['when'] }}@if($company['blocked']) · Blocked @endif</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ $dashboard['audience']['companies_url'] }}">View companies</a>
                </article>
            </div>
        </section>

        @include('dashboard.referrals')

        <section class="psm-grid psm-grid-2">
            <article class="psm-card">
                <div class="psm-section-head">
                    <h2>Recent platform activity</h2>
                </div>
                <p class="psm-note">Latest company registrations, rental requests, subscriptions, equipment submissions, and failed syncs in the selected period. Sign-ins stay in the login chart.</p>
                @if($dashboard['activity'] === [])
                    <p class="psm-empty">No platform activity in this period.</p>
                @else
                    <ol class="psm-activity">
                        @foreach($dashboard['activity'] as $item)
                            <li>
                                <span class="psm-activity-icon psm-tone-{{ $item['tone'] }}"><i class="fas {{ $item['icon'] }}"></i></span>
                                <span>
                                    <a href="{{ $item['url'] }}">{{ $item['title'] }}</a>
                                    <small>{{ $item['detail'] }}</small>
                                    <time datetime="{{ $item['at'] }}">{{ $item['when'] }}</time>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </article>
            <article class="psm-card" id="psm-integrations">
                <div class="psm-section-head">
                    <h2>Integration health</h2>
                    <a href="{{ $dashboard['integrations']['companies_url'] }}">View companies</a>
                </div>
                <p class="psm-note">A company is connected when its Flex, Rentman, or HireHop record has the credentials that integration requires. API keys and tokens are not read or shown. Failed syncs are job-level logs from the last 7 days. Failed steps are separate log lines and are not added to that count. In progress includes stuck rows. Stuck means pending or processing for more than {{ $dashboard['integrations']['stuck_after_minutes'] }} minutes. Supply-job failures are the current sync status on supply jobs. There is no separate integration admin page.</p>
                <div class="psm-table-wrap">
                    <table class="psm-table">
                        <thead>
                            <tr>
                                <th>Integration</th>
                                <th>Connected</th>
                                <th>Failed syncs</th>
                                <th>Failed steps</th>
                                <th>In progress</th>
                                <th>Stuck</th>
                                <th>Supply failed</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($dashboard['integrations']['rows'] as $row)
                                <tr>
                                    <td>{{ $row['label'] }}</td>
                                    <td>{{ number_format($row['connected']) }}</td>
                                    <td @class(['psm-warn' => $row['sync_failures_7d'] > 0])>{{ number_format($row['sync_failures_7d']) }}</td>
                                    <td @class(['psm-warn' => $row['step_failures_7d'] > 0])>{{ number_format($row['step_failures_7d']) }}</td>
                                    <td>{{ number_format($row['processing']) }}</td>
                                    <td @class(['psm-warn' => $row['stuck'] > 0])>{{ number_format($row['stuck']) }}</td>
                                    <td @class(['psm-warn' => $row['supply_failed'] > 0])>{{ number_format($row['supply_failed']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <a href="{{ $dashboard['integrations']['rentals_url'] }}">View rental requests</a>
            </article>
        </section>
    </div>
@stop

@section('css')
    <style>
        .content-wrapper { background: #f3f6fb; }
        .psm-top { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; flex-wrap: wrap; }
        .psm-top h1 { margin: 0; font-size: 1.7rem; font-weight: 700; color: #0f172a; }
        .psm-top p, .psm-range-note, .psm-note { color: #64748b; margin: 4px 0 0; }
        .psm-range-note { margin-bottom: 0; }
        .psm-ranges { display: flex; flex-wrap: wrap; gap: 8px; }
        .psm-ranges a { background: #fff; color: #1e3a8a; border: 1px solid #dbe3f0; border-radius: 999px; padding: 6px 12px; font-size: 0.85rem; font-weight: 600; }
        .psm-ranges a.is-active { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .psm-dashboard { display: flex; flex-direction: column; gap: 22px; }
        .psm-banner { display: flex; gap: 12px; align-items: flex-start; background: #fff7ed; border: 1px solid #fdba74; color: #9a3412; border-radius: 12px; padding: 14px 16px; }
        .psm-kpis, .psm-grid { display: grid; gap: 16px; }
        .psm-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .psm-kpis.psm-kpis-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .psm-grid-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .psm-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .psm-kpi, .psm-card { background: #fff; border: 1px solid #e6edf7; border-radius: 14px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.04); }
        .psm-kpi { display: flex; gap: 14px; padding: 16px; color: inherit; min-height: 132px; }
        .psm-kpi:hover { text-decoration: none; border-color: #bfdbfe; color: inherit; }
        .psm-kpi-icon, .psm-activity-icon { width: 42px; height: 42px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; }
        .psm-tone-blue { background: #dbeafe; color: #1d4ed8; }
        .psm-tone-green { background: #dcfce7; color: #15803d; }
        .psm-tone-amber { background: #ffedd5; color: #c2410c; }
        .psm-tone-red { background: #fee2e2; color: #b91c1c; }
        .psm-kpi-body, .psm-rank-copy, .psm-activity li span { display: flex; flex-direction: column; min-width: 0; }
        .psm-kpi-label { color: #64748b; font-size: 0.82rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
        .psm-kpi-value { color: #0f172a; font-size: 1.7rem; font-weight: 700; line-height: 1.2; }
        .psm-kpi-hint, .psm-kpi-meta, .psm-rank small, .psm-activity small, .psm-activity time, .psm-list span { color: #64748b; font-size: 0.82rem; }
        .psm-kpi-meta { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
        .psm-scope { background: #eff6ff; color: #1d4ed8; border-radius: 999px; padding: 2px 8px; font-weight: 700; }
        .psm-trend-up { color: #15803d; font-weight: 700; }
        .psm-trend-down { color: #b91c1c; font-weight: 700; }
        .psm-trend-flat { color: #64748b; }
        .psm-section { display: flex; flex-direction: column; gap: 14px; }
        .psm-section-head, .psm-card-head { display: flex; justify-content: space-between; gap: 12px; align-items: baseline; }
        .psm-section h2, .psm-card h3 { margin: 0; color: #0f172a; font-weight: 700; }
        .psm-section h2 { font-size: 1.25rem; }
        .psm-card { padding: 16px 18px; }
        .psm-card-gap { margin-top: 0; }
        .psm-subhead { margin-top: 16px !important; font-size: 1rem; }
        .psm-stat-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; }
        .psm-stat-row div { background: #fff; border: 1px solid #e6edf7; border-radius: 12px; padding: 10px 12px; }
        .psm-stat-row span { display: block; color: #64748b; font-size: 0.78rem; }
        .psm-stat-row strong { color: #0f172a; font-size: 1.15rem; }
        .psm-chart { position: relative; height: 260px; }
        .psm-chart.is-tall { height: 280px; }
        .psm-empty { color: #64748b; background: #f8fafc; border: 1px dashed #dbe3f0; border-radius: 12px; padding: 18px; margin: 8px 0 0; }
        .psm-money { font-size: 1.45rem; font-weight: 700; color: #0f172a; margin: 8px 0; }
        .psm-money-muted { color: #1d4ed8; }
        .psm-rate { font-size: 2rem; font-weight: 700; color: #1d4ed8; margin: 8px 0; }
        .psm-list, .psm-activity, .psm-rank { list-style: none; padding: 0; margin: 12px 0; }
        .psm-list li, .psm-activity li, .psm-rank li { display: flex; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid #eef2f7; }
        .psm-activity li, .psm-rank li { justify-content: flex-start; align-items: center; }
        .psm-list a, .psm-activity a, .psm-rank a, .psm-section-head a, .psm-card > a, .psm-stat-row a { font-weight: 700; }
        .psm-tabs { display: flex; flex-wrap: wrap; gap: 8px; }
        .psm-tab { border: 1px solid #dbe3f0; background: #fff; color: #1e3a8a; border-radius: 999px; padding: 7px 14px; font-weight: 700; }
        .psm-tab.is-active { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .psm-equipment.is-hidden { display: none; }
        .psm-rank-num { width: 28px; height: 28px; border-radius: 50%; background: #eff6ff; color: #1d4ed8; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; }
        .psm-rank-photo { width: 54px; height: 54px; border-radius: 12px; background: #f8fafc; border: 1px solid #e6edf7; display: inline-flex; align-items: center; justify-content: center; overflow: hidden; color: #94a3b8; flex: 0 0 auto; }
        .psm-rank-photo img { width: 100%; height: 100%; object-fit: cover; }
        .psm-rank-qty { margin-left: auto; text-align: right; }
        .psm-rank-qty strong { display: block; color: #0f172a; font-size: 1.15rem; }
        .psm-table-wrap { overflow-x: auto; }
        .psm-table { width: 100%; border-collapse: collapse; margin: 12px 0; }
        .psm-table th, .psm-table td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #eef2f7; white-space: nowrap; }
        .psm-table th { color: #64748b; font-size: 0.78rem; text-transform: uppercase; }
        .psm-warn { color: #c2410c; font-weight: 700; }
        .psm-filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-top: 12px; }
        .psm-filters label { display: flex; flex-direction: column; gap: 4px; color: #64748b; font-size: 0.75rem; font-weight: 700; flex: 1 1 180px; }
        .psm-filters label span { text-transform: uppercase; letter-spacing: .03em; }
        .psm-filters input, .psm-filters select { border: 1px solid #dbe3f0; border-radius: 10px; padding: 8px 10px; color: #0f172a; background: #fff; font-weight: 600; }
        .psm-filters button, .psm-filter-clear { border-radius: 10px; padding: 8px 14px; font-weight: 700; }
        .psm-filters button { background: #1d4ed8; color: #fff; border: 0; }
        .psm-filter-clear { background: #fff; color: #1e3a8a; border: 1px solid #dbe3f0; }
        .psm-status { border-radius: 999px; padding: 2px 8px; font-size: 0.75rem; font-weight: 700; }
        .psm-status-registered { background: #dcfce7; color: #15803d; }
        .psm-status-cancelled { background: #f1f5f9; color: #475569; }
        .psm-status-other { background: #eff6ff; color: #1d4ed8; }
        .psm-table td.psm-wrap { white-space: normal; min-width: 180px; }
        .psm-pagination { margin-top: 8px; }
        @media (max-width: 1199px) {
            .psm-kpis, .psm-kpis.psm-kpis-3, .psm-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 767px) {
            .psm-kpis, .psm-kpis.psm-kpis-3, .psm-grid-3, .psm-grid-2 { grid-template-columns: 1fr; }
            .psm-rank li { align-items: flex-start; flex-wrap: wrap; }
            .psm-rank-qty { margin-left: 0; text-align: left; }
            .psm-list li { flex-direction: column; }
        }
    </style>
@stop

@section('js')
    <script>
        (function () {
            var tabs = document.querySelectorAll('[data-equipment-tab]');
            var panels = document.querySelectorAll('[data-equipment-panel]');
            var storageKey = 'psm-dashboard-equipment';

            function showEquipment(key) {
                tabs.forEach(function (tab) {
                    var active = tab.getAttribute('data-equipment-tab') === key;
                    tab.classList.toggle('is-active', active);
                    tab.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                panels.forEach(function (panel) {
                    panel.classList.toggle('is-hidden', panel.getAttribute('data-equipment-panel') !== key);
                });
            }

            var saved = 'requested';
            try { saved = localStorage.getItem(storageKey) || 'requested'; } catch (e) {}
            if (!document.querySelector('[data-equipment-panel="' + saved + '"]')) {
                saved = 'requested';
            }
            showEquipment(saved);
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    var key = tab.getAttribute('data-equipment-tab');
                    showEquipment(key);
                    try { localStorage.setItem(storageKey, key); } catch (e) {}
                });
            });

            if (typeof Chart === 'undefined') {
                return;
            }

            var charts = @json($dashboard['charts']);
            var palette = ['#2563eb', '#0ea5e9', '#16a34a', '#f59e0b', '#ea580c', '#dc2626', '#64748b', '#7c3aed'];

            function cssVar(name, fallback) {
                var value = getComputedStyle(document.body).getPropertyValue(name);
                value = value && value.trim();
                return value || fallback;
            }

            function colors(count) {
                var list = [];
                for (var i = 0; i < count; i++) {
                    list.push(palette[i % palette.length]);
                }
                return list;
            }

            function axes() {
                var muted = cssVar('--psm-text-muted', '#64748b');
                var grid = cssVar('--psm-border', '#e6edf7');
                return {
                    xAxes: [{ gridLines: { display: false }, ticks: { autoSkip: true, maxTicksLimit: 12, fontColor: muted, fontSize: 11 } }],
                    yAxes: [{
                        ticks: {
                            beginAtZero: true,
                            fontColor: muted,
                            fontSize: 11,
                            callback: function (value) {
                                if (Math.floor(value) === value) {
                                    return value;
                                }
                            }
                        },
                        gridLines: { color: grid, zeroLineColor: grid }
                    }]
                };
            }

            function draw(id, type, labels, datasets, legend) {
                var canvas = document.getElementById(id);
                if (!canvas) {
                    return;
                }
                var options = {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutoutPercentage: 64,
                    animation: { duration: 0 },
                    legend: { display: legend, position: 'bottom', labels: { boxWidth: 12, fontSize: 12, padding: 12, fontColor: cssVar('--psm-text', '#0f172a') } },
                    tooltips: { enabled: true, mode: 'index', intersect: false }
                };
                if (type !== 'doughnut') {
                    options.scales = axes();
                }
                new Chart(canvas.getContext('2d'), {
                    type: type,
                    data: { labels: labels, datasets: datasets },
                    options: options
                });
            }

            function doughnut(id, chart) {
                if (!chart || chart.empty) {
                    return;
                }
                draw(id, 'doughnut', chart.labels, [{
                    data: chart.data,
                    backgroundColor: colors(chart.data.length),
                    borderWidth: 2,
                    borderColor: cssVar('--psm-surface', '#ffffff')
                }], true);
            }

            function series(id, type, chart, datasets) {
                if (!chart || chart.empty) {
                    return;
                }
                draw(id, type, chart.labels, datasets, datasets.length > 1);
            }

            doughnut('chartSubscriptionStatus', charts.subscription_status);
            series('chartSubscriptionPlans', 'bar', charts.subscription_plans, [{
                label: 'Subscriptions',
                data: charts.subscription_plans.data,
                backgroundColor: '#2563eb'
            }]);
            series('chartSubscriptionTrend', 'bar', charts.subscription_trend, [{
                label: 'Subscriptions created',
                data: charts.subscription_trend.data,
                backgroundColor: '#1d4ed8'
            }]);
            doughnut('chartRentalStatus', charts.rental_status);
            series('chartRentalTrend', 'line', charts.rental_trend, [{
                label: 'Rental requests',
                data: charts.rental_trend.data,
                borderColor: '#2563eb',
                backgroundColor: 'rgba(37, 99, 235, 0.12)',
                pointBackgroundColor: '#2563eb',
                fill: true,
                lineTension: 0.25,
                borderWidth: 2
            }]);
            doughnut('chartSupplyStatus', charts.supply_status);
            series('chartUserTrend', 'bar', charts.user_trend, [{
                label: 'Users',
                data: charts.user_trend.data,
                backgroundColor: '#2563eb'
            }]);
            series('chartCompanyTrend', 'bar', charts.company_trend, [
                { label: 'Provider', data: charts.company_trend.provider, backgroundColor: '#2563eb' },
                { label: 'User', data: charts.company_trend.user, backgroundColor: '#94a3b8' }
            ]);
            series('chartLogins', 'line', charts.login_trend, [
                { label: 'Web', data: charts.login_trend.web, borderColor: '#2563eb', backgroundColor: 'rgba(37, 99, 235, 0.08)', fill: false, lineTension: 0.2, borderWidth: 2, pointBackgroundColor: '#2563eb' },
                { label: 'API', data: charts.login_trend.api, borderColor: '#0ea5e9', backgroundColor: 'rgba(14, 165, 233, 0.08)', fill: false, lineTension: 0.2, borderWidth: 2, pointBackgroundColor: '#0ea5e9' }
            ]);

            var referralChart = @json($referrals['chart']);
            series('chartReferralTrend', 'bar', referralChart, [
                { label: 'Referrals recorded', data: referralChart.created, backgroundColor: '#93c5fd' },
                { label: 'Successful registrations', data: referralChart.successful, backgroundColor: '#1d4ed8' }
            ]);
        })();
    </script>
@stop
