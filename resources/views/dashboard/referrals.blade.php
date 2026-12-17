<section class="psm-section" id="psm-referrals" aria-label="Referral analytics">
    <div class="psm-section-head">
        <h2>Referral analytics</h2>
    </div>
    <p class="psm-note">
        A referral is recorded when a company registers with a referral code or a selected referring company.
        Each referred company is stored once. Sharing a link does not create a record, and unregistered invitations are not stored.
        The referrer name is the referring company’s contact saved on the referral. Summary cards, top referrers, and the chart follow {{ $referrals['scope'] }} only. Search and the filters below apply to the history table. The company list includes every company that has referred someone, including outside this date range.
    </p>

    <div class="psm-kpis psm-kpis-3">
        <div class="psm-kpi">
            <span class="psm-kpi-icon psm-tone-blue"><i class="fas fa-share-alt"></i></span>
            <span class="psm-kpi-body">
                <span class="psm-kpi-label">Total referrals</span>
                <span class="psm-kpi-value">{{ number_format($referrals['kpis']['total']) }}</span>
                <span class="psm-kpi-hint">One record per referred company</span>
                <span class="psm-kpi-meta">
                    <span class="psm-scope">{{ $referrals['scope'] }}</span>
                    <span class="psm-trend psm-trend-{{ $referrals['kpis']['total_trend']['direction'] }}">{{ $referrals['kpis']['total_trend']['text'] }}</span>
                </span>
            </span>
        </div>
        <div class="psm-kpi">
            <span class="psm-kpi-icon psm-tone-green"><i class="fas fa-user-check"></i></span>
            <span class="psm-kpi-body">
                <span class="psm-kpi-label">Successful referrals</span>
                <span class="psm-kpi-value">{{ number_format($referrals['kpis']['successful']) }}</span>
                <span class="psm-kpi-hint">
                    @if($referrals['kpis']['conversion'] === null)
                        Registered companies in this period
                    @else
                        {{ number_format($referrals['kpis']['conversion'], 1) }}% of referrals in this period registered
                    @endif
                </span>
                <span class="psm-kpi-meta">
                    <span class="psm-scope">{{ $referrals['scope'] }}</span>
                    <span class="psm-trend psm-trend-{{ $referrals['kpis']['successful_trend']['direction'] }}">{{ $referrals['kpis']['successful_trend']['text'] }}</span>
                </span>
            </span>
        </div>
        <div class="psm-kpi">
            <span class="psm-kpi-icon psm-tone-blue"><i class="fas fa-building"></i></span>
            <span class="psm-kpi-body">
                <span class="psm-kpi-label">Total referrers</span>
                <span class="psm-kpi-value">{{ number_format($referrals['kpis']['referrers']) }}</span>
                <span class="psm-kpi-hint">Unique companies with a referral record</span>
                <span class="psm-kpi-meta">
                    <span class="psm-scope">{{ $referrals['scope'] }}</span>
                    <span class="psm-trend psm-trend-{{ $referrals['kpis']['referrers_trend']['direction'] }}">{{ $referrals['kpis']['referrers_trend']['text'] }}</span>
                </span>
            </span>
        </div>
    </div>

    <div class="psm-grid psm-grid-2">
        <article class="psm-card">
            <h3>Referral activity</h3>
            <p class="psm-note">Referral records and successful registrations over the selected period.</p>
            @include('dashboard.chart', ['chartId' => 'chartReferralTrend', 'chart' => $referrals['chart'], 'empty' => 'No referrals in this period.'])
        </article>
        <article class="psm-card">
            <h3>Top referrers</h3>
            <p class="psm-note">Five companies with the most referral records. Conversion is successful registrations divided by total referrals.</p>
            @if($referrals['top'] === [])
                <p class="psm-empty">No referrers in this period.</p>
            @else
                <ol class="psm-rank">
                    @foreach($referrals['top'] as $index => $row)
                        <li>
                            <span class="psm-rank-num">{{ $index + 1 }}</span>
                            <span class="psm-rank-copy">
                                @if($row['referrer_url'] && $row['referrer_name'])
                                    <a href="{{ $row['referrer_url'] }}">{{ $row['referrer_name'] }}</a>
                                @else
                                    <strong>{{ $row['referrer_name'] ?: 'Not recorded' }}</strong>
                                @endif
                                <small>
                                    @if($row['company_url'] && $row['company_name'])
                                        <a href="{{ $row['company_url'] }}">{{ $row['company_name'] }}</a>
                                    @else
                                        {{ $row['company_name'] ?: 'Unknown company' }}
                                    @endif
                                </small>
                            </span>
                            <span class="psm-rank-qty">
                                <strong>{{ number_format($row['total']) }}</strong>
                                <small>
                                    {{ number_format($row['successful']) }} successful
                                    @if($row['conversion'] !== null)
                                        · {{ number_format($row['conversion'], 1) }}%
                                    @endif
                                </small>
                            </span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </article>
    </div>

    <article class="psm-card" id="psm-referral-history">
        <div class="psm-section-head">
            <h3>Referral history</h3>
        </div>
        <p class="psm-note">Who referred whom. Newest referral first. Company pages list that company’s referrals. There is no separate referral management page.</p>

        <form class="psm-filters" method="get" action="{{ route('dashboard') }}">
            <input type="hidden" name="range" value="{{ $range }}">
            <label>
                <span>Search</span>
                <input id="referral-q" type="search" name="referral_q" value="{{ $referrals['filters']['q'] }}" maxlength="255" placeholder="Referrer, person, or email" autocomplete="off">
            </label>
            <label>
                <span>Status</span>
                <select id="referral-status" name="referral_status">
                    <option value="">All statuses</option>
                    @foreach($referrals['statuses'] as $value => $label)
                        <option value="{{ $value }}" @selected($referrals['filters']['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Referrer company</span>
                <select id="referral-company" name="referral_company">
                    <option value="">All referrer companies</option>
                    @foreach($referrals['companies'] as $company)
                        <option value="{{ $company['id'] }}" @selected((int) $referrals['filters']['company'] === (int) $company['id'])>{{ $company['name'] }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">Apply</button>
            @if($referrals['history_filtered'])
                <a class="psm-filter-clear" href="{{ route('dashboard', ['range' => $range]) }}">Clear</a>
            @endif
        </form>

        @if($referrals['history']->isEmpty())
            <p class="psm-empty">{{ $referrals['history_filtered'] ? 'No referrals match these filters.' : 'No referrals in this period.' }}</p>
        @else
            <div class="psm-table-wrap">
                <table class="psm-table">
                    <thead>
                        <tr>
                            <th>Referrer name</th>
                            <th>Referrer company</th>
                            <th>Referred person</th>
                            <th>Referred email</th>
                            <th>Referred company</th>
                            <th>Referral date</th>
                            <th>Registration date</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($referrals['history'] as $row)
                            <tr>
                                <td>
                                    @if($row['referrer_url'] && $row['referrer_name'])
                                        <a href="{{ $row['referrer_url'] }}">{{ $row['referrer_name'] }}</a>
                                    @else
                                        {{ $row['referrer_name'] ?: 'Not recorded' }}
                                    @endif
                                </td>
                                <td>
                                    @if($row['referrer_company_url'] && $row['referrer_company'])
                                        <a href="{{ $row['referrer_company_url'] }}">{{ $row['referrer_company'] }}</a>
                                    @else
                                        {{ $row['referrer_company'] ?: 'Unknown company' }}
                                    @endif
                                </td>
                                <td>
                                    @if($row['referred_url'] && $row['referred_name'])
                                        <a href="{{ $row['referred_url'] }}">{{ $row['referred_name'] }}</a>
                                    @else
                                        {{ $row['referred_name'] ?: 'Not recorded' }}
                                    @endif
                                </td>
                                <td class="psm-wrap">{{ $row['referred_email'] ?: 'Not recorded' }}</td>
                                <td>
                                    @if($row['referred_company_url'] && $row['referred_company'])
                                        <a href="{{ $row['referred_company_url'] }}">{{ $row['referred_company'] }}</a>
                                    @else
                                        {{ $row['referred_company'] ?: 'Unknown company' }}
                                    @endif
                                </td>
                                <td>{{ $row['referral_date'] }}</td>
                                <td>{{ $row['registration_date'] }}</td>
                                <td><span class="psm-status psm-status-{{ $row['status_tone'] }}">{{ $row['status_label'] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($referrals['history']->hasPages())
                <div class="psm-pagination">{{ $referrals['history']->links() }}</div>
            @endif
        @endif
    </article>
</section>
