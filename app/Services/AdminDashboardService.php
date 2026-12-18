<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyReferral;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\PsmProductSubmission;
use App\Models\RentalJob;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuthEvent;
use App\Support\InventoryImageManagementService;
use App\Support\UserPresence;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AdminDashboardService
{
    public const RANGES = [
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'last_3_months' => 'Last 3 months',
        'last_6_months' => 'Last 6 months',
        'last_12_months' => 'Last 12 months',
        'this_year' => 'This year',
    ];

    private const RENTAL_STATUSES = [
        'open',
        'in_negotiation',
        'partially_accepted',
        'accepted',
        'completed',
        'closed',
        'cancelled',
    ];

    private const SUPPLY_STATUSES = [
        'pending',
        'negotiating',
        'accepted',
        'partially_accepted',
        'completed',
        'closed',
        'cancelled',
    ];

    private const OPEN_PIPELINE = [
        'open',
        'in_negotiation',
        'partially_accepted',
        'accepted',
    ];

    private const CONVERTED_STATUSES = [
        'partially_accepted',
        'accepted',
        'completed',
    ];

    private const STUCK_AFTER_MINUTES = 120;

    private const REFERRAL_HISTORY_PER_PAGE = 15;

    public function normalizeRange(string $range): string
    {
        return array_key_exists($range, self::RANGES) ? $range : 'this_month';
    }

    public function onlineNow(): int
    {
        return User::query()
            ->where('role', '!=', 'super_admin')
            ->where('last_seen_at', '>=', now()->subSeconds(UserPresence::timeoutSeconds()))
            ->count();
    }

    public function signedInToday(): int
    {
        return (int) DB::table('user_auth_events')
            ->where('event_type', UserAuthEvent::EVENT_LOGIN)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNotNull('user_id')
            ->distinct()
            ->count('user_id');
    }

    public function build(string $range): array
    {
        $range = $this->normalizeRange($range);
        [$start, $end] = $this->window($range);
        [$previousStart, $previousEnd] = $this->comparisonWindow($start, $end);
        $symbols = DB::table('currencies')->pluck('symbol', 'code');

        $companies = $this->companyTypeCounts();
        $companiesInRange = $this->companyTypeCounts($start, $end);
        $companiesPrevious = $this->companyTypeCounts($previousStart, $previousEnd);
        $usersTotal = $this->registeredUsers();
        $usersNew = $this->registeredUsers($start, $end);
        $usersPrevious = $this->registeredUsers($previousStart, $previousEnd);
        $rentalInRange = $this->statusCounts('rental_jobs', self::RENTAL_STATUSES, $start, $end);
        $rentalPrevious = (int) DB::table('rental_jobs')->whereBetween('created_at', [$previousStart, $previousEnd])->count();
        $supplyInRange = $this->statusCounts('supply_jobs', self::SUPPLY_STATUSES, $start, $end);
        $inventoryTotal = Equipment::query()->count();

        $subscriptionStatus = DB::table('subscriptions')
            ->select('stripe_status')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('stripe_status')
            ->pluck('total', 'stripe_status');
        $subscriptionStatus['active'] = Subscription::query()->activePaid()->count();
        $subscriptionStatus['trialing'] = Subscription::query()->currentTrial()->count();

        return [
            'range' => [
                'key' => $range,
                'label' => self::RANGES[$range],
                'start_display' => $start->format('M j, Y'),
                'end_display' => $end->gt(now()) ? now()->format('M j, Y') : $end->format('M j, Y'),
            ],
            'payment_enabled' => \App\Models\Setting::isPaymentEnabled(),
            'kpis' => $this->kpis(
                $companies,
                $companiesInRange,
                $companiesPrevious,
                $usersTotal,
                $rentalInRange,
                $rentalPrevious,
                $subscriptionStatus,
                self::RANGES[$range],
                $inventoryTotal
            ),
            'subscriptions' => $this->subscriptions($subscriptionStatus, $symbols, $start, $end),
            'marketplace' => $this->marketplace($rentalInRange, $supplyInRange, $start, $end),
            'equipment' => $this->equipment($start, $end, $inventoryTotal),
            'audience' => $this->audience(
                $usersTotal,
                $usersNew,
                $usersPrevious,
                $companies,
                $companiesInRange,
                $start,
                $end
            ),
            'activity' => $this->activity($start, $end),
            'integrations' => $this->integrations(),
            'charts' => $this->charts($start, $end, $subscriptionStatus, $rentalInRange['counts'], $supplyInRange['counts']),
        ];
    }

    private function kpis(
        $companies,
        $companiesInRange,
        $companiesPrevious,
        int $usersTotal,
        array $rentalInRange,
        int $rentalPrevious,
        $subscriptionStatus,
        string $rangeLabel,
        int $inventoryTotal
    ): array {
        $companyTotal = (int) $companies->sum();
        $newCompanies = (int) $companiesInRange->sum();
        $rentalTotal = (int) array_sum($rentalInRange['counts']);

        return [
            $this->kpi(
                'Total companies',
                $companyTotal,
                $this->typeHint($companies),
                route('admin.companies.index'),
                'fa-building',
                'blue',
                'All time'
            ),
            $this->kpi(
                'New companies',
                $newCompanies,
                $this->typeHint($companiesInRange),
                route('admin.companies.index'),
                'fa-plus-circle',
                'blue',
                $rangeLabel,
                $this->trend($newCompanies, (int) $companiesPrevious->sum())
            ),
            $this->kpi(
                'Registered users',
                $usersTotal,
                'Excludes super admins',
                route('admin.users.index'),
                'fa-users',
                'blue',
                'All time'
            ),
            $this->kpi(
                'Active paid subscriptions',
                (int) ($subscriptionStatus['active'] ?? 0),
                'Status active. Trials are separate.',
                route('admin.subscriptions.index', ['status' => 'active']),
                'fa-check-circle',
                'green',
                'Current'
            ),
            $this->kpi(
                'Trial subscriptions',
                (int) ($subscriptionStatus['trialing'] ?? 0),
                'Current trials with a live user. Expired trials are excluded.',
                route('admin.subscriptions.index', ['book' => 'current_trial']),
                'fa-hourglass-half',
                'amber',
                'Current'
            ),
            $this->kpi(
                'Active inventory',
                $inventoryTotal,
                'Company stock, excluding deleted rows',
                route('admin.equipment.index'),
                'fa-boxes',
                'blue',
                'Current'
            ),
            $this->kpi(
                'Rental requests',
                $rentalTotal,
                'Created in the selected period',
                route('admin.rental-jobs.index'),
                'fa-clipboard-list',
                'blue',
                $rangeLabel,
                $this->trend($rentalTotal, $rentalPrevious)
            ),
            $this->kpi(
                'Open marketplace requests',
                RentalJob::query()->whereIn('status', self::OPEN_PIPELINE)->count(),
                'Open, negotiating, partially accepted, or accepted',
                route('admin.rental-jobs.index'),
                'fa-handshake',
                'green',
                'Current'
            ),
        ];
    }

    private function kpi(
        string $label,
        int $value,
        string $hint,
        string $href,
        string $icon,
        string $tone,
        string $scope,
        ?array $trend = null
    ): array {
        return [
            'label' => $label,
            'value' => number_format($value),
            'hint' => $hint,
            'href' => $href,
            'icon' => $icon,
            'tone' => $tone,
            'scope' => $scope,
            'trend' => $trend,
        ];
    }

    private function subscriptions($subscriptionStatus, $symbols, Carbon $start, Carbon $end): array
    {
        $known = ['active', 'trialing', 'past_due', 'unpaid', 'canceled'];
        $counts = [];
        foreach ($known as $status) {
            $counts[$status] = (int) ($subscriptionStatus[$status] ?? 0);
        }
        foreach ($subscriptionStatus as $status => $total) {
            if (! array_key_exists($status, $counts)) {
                $counts[$status] = (int) $total;
            }
        }

        $accountTypes = Subscription::query()
            ->inForce()
            ->select('account_type')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('account_type')
            ->pluck('total', 'account_type');

        $plans = Subscription::query()
            ->inForce()
            ->select('plan_name', 'account_type')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('plan_name', 'account_type')
            ->orderByDesc('total')
            ->get();

        $until = now()->addDays(30);
        $expiring = Subscription::query()
            ->select([
                'id',
                'company_id',
                'user_id',
                'plan_name',
                'stripe_status',
                'trial_ends_at',
                'current_period_end',
            ])
            ->with(['company:id,name', 'user:id,username'])
            ->inForce()
            ->where(function ($query) use ($until) {
                $query->whereBetween('current_period_end', [now(), $until])
                    ->orWhereBetween('trial_ends_at', [now(), $until]);
            })
            ->orderBy('current_period_end')
            ->limit(8)
            ->get()
            ->map(function (Subscription $subscription) {
                $isTrial = $subscription->stripe_status === 'trialing';
                $when = $isTrial && $subscription->trial_ends_at
                    ? $subscription->trial_ends_at
                    : $subscription->current_period_end;

                return [
                    'name' => $subscription->company->name
                        ?? $subscription->user->username
                        ?? 'Subscription #'.$subscription->id,
                    'plan' => $subscription->plan_name,
                    'status' => $subscription->stripe_status,
                    'when_label' => $isTrial ? 'Trial ends' : 'Period ends',
                    'when' => $when?->timezone('UTC')->format('M j, Y') ?? '—',
                    'url' => route('admin.subscriptions.show', $subscription->id),
                ];
            })
            ->all();

        return [
            'counts' => $counts,
            'payment_failed' => $counts['past_due'] + $counts['unpaid'],
            'provider' => (int) ($accountTypes['provider'] ?? 0),
            'user' => (int) ($accountTypes['user'] ?? 0),
            'plans' => $plans->map(fn ($row) => [
                'label' => $row->plan_name.' ('.$row->account_type.')',
                'count' => (int) $row->total,
            ])->all(),
            'active_mrr' => $this->planValue('activePaid', $symbols),
            'trial_value' => $this->planValue('currentTrial', $symbols),
            'expiring' => $expiring,
            'trend_note' => 'Registration trend counts subscriptions created in '.$start->format('M j, Y').' – '.($end->gt(now()) ? now()->format('M j, Y') : $end->format('M j, Y')).' UTC, including ones that later changed status.',
        ];
    }

    /**
     * Paid monthly revenue, using the same interval rules as the dashboard MRR card.
     * Month and year are normalized. Any other interval is returned separately.
     */
    public function paidMonthlyRevenue(): array
    {
        return $this->planValue('activePaid', DB::table('currencies')->pluck('symbol', 'code'));
    }

    private function planValue(string $scope, $symbols): array
    {
        $rows = Subscription::query()
            ->{$scope}()
            ->selectRaw('currency, `interval` as billing_interval, SUM(amount) as amount')
            ->groupByRaw('currency, `interval`')
            ->get();

        $totals = [];
        $unnormalized = [];
        foreach ($rows as $row) {
            $currency = strtoupper((string) ($row->currency ?: 'USD'));
            $monthly = $this->monthlyAmount((float) $row->amount, (string) $row->billing_interval);
            if ($monthly === null) {
                $unnormalized[] = [
                    'currency' => $currency,
                    'interval' => $row->billing_interval,
                    'amount' => $this->money((float) $row->amount, $currency, $symbols),
                ];
                continue;
            }
            $totals[$currency] = ($totals[$currency] ?? 0) + $monthly;
        }

        $formatted = [];
        foreach ($totals as $currency => $amount) {
            $formatted[] = [
                'currency' => $currency,
                'amount' => $this->money($amount, $currency, $symbols),
            ];
        }

        return [
            'totals' => $formatted,
            'unnormalized' => $unnormalized,
        ];
    }

    private function monthlyAmount(float $amount, string $interval): ?float
    {
        return match (strtolower($interval)) {
            'month' => $amount,
            'year' => $amount / 12,
            default => null,
        };
    }

    private function money(float $amount, string $currency, $symbols): string
    {
        $symbol = $symbols[strtoupper($currency)] ?? $symbols[$currency] ?? '';

        return trim($symbol.number_format($amount, 2).' '.$currency);
    }

    private function marketplace(array $rentalInRange, array $supplyInRange, Carbon $start, Carbon $end): array
    {
        $counts = $rentalInRange['counts'];
        $created = (int) array_sum($counts);
        $converted = (int) ($counts['partially_accepted'] ?? 0)
            + (int) ($counts['accepted'] ?? 0)
            + (int) ($counts['completed'] ?? 0);

        $withoutSupply = (int) DB::table('rental_jobs as rj')
            ->whereBetween('rj.created_at', [$start, $end])
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('supply_jobs as sj')
                    ->whereColumn('sj.rental_job_id', 'rj.id');
            })
            ->count();

        return [
            'created' => $created,
            'counts' => $counts,
            'supply_counts' => $supplyInRange['counts'],
            'pending_supply' => (int) ($supplyInRange['counts']['pending'] ?? 0),
            'without_supply' => $withoutSupply,
            'conversion' => [
                'numerator' => $converted,
                'denominator' => $created,
                'rate' => $created > 0 ? round($converted / $created * 100, 1) : null,
                'definition' => 'Converted requests are those created in this period whose status is partially accepted, accepted, or completed. The rate divides that count by every rental request created in the period. Open, negotiating, closed, and cancelled requests stay in the denominator only.',
            ],
        ];
    }

    private function equipment(Carbon $start, Carbon $end, int $inventoryTotal): array
    {
        return [
            'catalogue_total' => Product::query()->count(),
            'catalogue_added' => Product::query()->whereBetween('created_at', [$start, $end])->count(),
            'inventory_total' => $inventoryTotal,
            'inventory_added' => Equipment::query()->whereBetween('created_at', [$start, $end])->count(),
            'pending_submissions' => PsmProductSubmission::query()->where('status', PsmProductSubmission::STATUS_PENDING)->count(),
            'unverified_products' => Product::query()->where('is_verified', 0)->count(),
            'catalogue_url' => route('admin.products.index'),
            'submissions_url' => route('admin.psm-product-submissions.index'),
            'rankings' => [
                'requested' => [
                    'title' => 'Most requested',
                    'quantity_label' => 'Requested',
                    'definition' => 'Sum of requested quantity on rental requests created in this period. Cancelled requests and cancelled product lines are excluded.',
                    'rows' => $this->hydrateProducts($this->mostRequested($start, $end)),
                ],
                'accepted' => [
                    'title' => 'Most accepted',
                    'quantity_label' => 'Accepted',
                    'definition' => 'Sum of accepted quantity on supply jobs that are accepted, partially accepted, or completed, for rental requests created in this period. Cancelled requests are excluded. Rental product lines are not joined, so rows are not multiplied.',
                    'rows' => $this->hydrateProducts($this->mostAccepted($start, $end)),
                ],
                'completed' => [
                    'title' => 'Most completed',
                    'quantity_label' => 'Completed',
                    'definition' => 'Sum of accepted quantity for rental requests created in this period whose status is completed. Cancelled supply jobs are excluded. Only the stored completed status is used.',
                    'rows' => $this->hydrateProducts($this->mostCompleted($start, $end)),
                ],
            ],
        ];
    }

    private function mostRequested(Carbon $start, Carbon $end)
    {
        return DB::table('rental_job_products as rjp')
            ->join('rental_jobs as rj', 'rj.id', '=', 'rjp.rental_job_id')
            ->where('rj.status', '<>', 'cancelled')
            ->where('rjp.status', '<>', 'cancelled')
            ->whereBetween('rj.created_at', [$start, $end])
            ->groupBy('rjp.product_id')
            ->select('rjp.product_id')
            ->selectRaw('SUM(rjp.requested_quantity) as total_quantity')
            ->selectRaw('COUNT(DISTINCT rjp.rental_job_id) as request_count')
            ->orderByDesc('total_quantity')
            ->limit(5)
            ->get();
    }

    private function mostAccepted(Carbon $start, Carbon $end)
    {
        return DB::table('supply_job_products as sjp')
            ->join('supply_jobs as sj', 'sj.id', '=', 'sjp.supply_job_id')
            ->join('rental_jobs as rj', 'rj.id', '=', 'sj.rental_job_id')
            ->where('rj.status', '<>', 'cancelled')
            ->whereIn('sj.status', ['accepted', 'partially_accepted', 'completed'])
            ->where('sjp.accepted_quantity', '>', 0)
            ->whereBetween('rj.created_at', [$start, $end])
            ->groupBy('sjp.product_id')
            ->select('sjp.product_id')
            ->selectRaw('SUM(sjp.accepted_quantity) as total_quantity')
            ->selectRaw('COUNT(DISTINCT sj.rental_job_id) as request_count')
            ->orderByDesc('total_quantity')
            ->limit(5)
            ->get();
    }

    private function mostCompleted(Carbon $start, Carbon $end)
    {
        return DB::table('supply_job_products as sjp')
            ->join('supply_jobs as sj', 'sj.id', '=', 'sjp.supply_job_id')
            ->join('rental_jobs as rj', 'rj.id', '=', 'sj.rental_job_id')
            ->where('rj.status', 'completed')
            ->where('sj.status', '<>', 'cancelled')
            ->where('sjp.accepted_quantity', '>', 0)
            ->whereBetween('rj.created_at', [$start, $end])
            ->groupBy('sjp.product_id')
            ->select('sjp.product_id')
            ->selectRaw('SUM(sjp.accepted_quantity) as total_quantity')
            ->selectRaw('COUNT(DISTINCT rj.id) as request_count')
            ->orderByDesc('total_quantity')
            ->limit(5)
            ->get();
    }

    private function hydrateProducts($rows): array
    {
        $ids = $rows->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        $products = Product::query()
            ->select(['id', 'model', 'psm_code', 'category_id'])
            ->with([
                'category:id,name',
                'masterImages:id,inventory_master_id,image_path,is_primary,sort_order',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $ranked = [];
        $position = 1;
        foreach ($rows as $row) {
            $product = $products->get($row->product_id);
            $image = $product?->masterImages
                ?->sortBy([
                    ['is_primary', 'desc'],
                    ['sort_order', 'asc'],
                    ['id', 'asc'],
                ])
                ->first();

            $ranked[] = [
                'rank' => $position++,
                'name' => $product->model ?? 'Product no longer in the catalogue',
                'psm_code' => $product->psm_code ?? null,
                'category' => $product?->category?->name ?? 'Uncategorised',
                'quantity' => (int) $row->total_quantity,
                'request_count' => (int) $row->request_count,
                'image_url' => ($image && $image->image_path) ? InventoryImageManagementService::publicUrl($image->image_path) : null,
                'url' => $product ? route('admin.products.show', $product->id) : null,
            ];
        }

        return $ranked;
    }

    private function audience(
        int $usersTotal,
        int $usersNew,
        int $usersPrevious,
        $companies,
        $companiesInRange,
        Carbon $start,
        Carbon $end
    ): array {
        $recent = Company::query()
            ->select(['id', 'name', 'account_type', 'created_at', 'blocked_by_admin_at'])
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn (Company $company) => [
                'name' => $company->name,
                'type' => ucfirst(strtolower((string) $company->account_type)),
                'when' => $company->created_at?->timezone('UTC')->format('M j, Y H:i').' UTC',
                'blocked' => $company->blocked_by_admin_at !== null,
                'url' => route('admin.companies.show', $company->id),
            ])
            ->all();

        $signins = (int) DB::table('user_auth_events')
            ->where('event_type', UserAuthEvent::EVENT_LOGIN)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        return [
            'users_total' => $usersTotal,
            'users_new' => $usersNew,
            'users_trend' => $this->trend($usersNew, $usersPrevious),
            'companies_provider' => (int) ($companies['provider'] ?? 0),
            'companies_user' => (int) ($companies['user'] ?? 0),
            'companies_new_provider' => (int) ($companiesInRange['provider'] ?? 0),
            'companies_new_user' => (int) ($companiesInRange['user'] ?? 0),
            'blocked_companies' => Company::query()->whereNotNull('blocked_by_admin_at')->count(),
            'blocked_users' => User::query()->where('is_blocked', 1)->count(),
            'failed_logins' => UserAuthEvent::query()
                ->where('event_type', UserAuthEvent::EVENT_FAILED_LOGIN)
                ->whereBetween('created_at', [$start, $end])
                ->count(),
            'signins_in_period' => $signins,
            'recent_companies' => $recent,
            'companies_url' => route('admin.companies.index'),
            'users_url' => route('admin.users.index'),
            'auth_url' => route('admin.user-auth-events.index'),
        ];
    }

    private function activity(Carbon $start, Carbon $end): array
    {
        $items = [];

        Company::query()
            ->select(['id', 'name', 'account_type', 'created_at'])
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->each(function (Company $company) use (&$items) {
                $items[] = $this->activityItem(
                    $company->created_at,
                    'fa-building',
                    'blue',
                    ucfirst(strtolower((string) $company->account_type)).' company registered',
                    $company->name,
                    route('admin.companies.show', $company->id)
                );
            });

        RentalJob::query()
            ->select(['id', 'user_id', 'name', 'status', 'created_at'])
            ->with(['user:id,username,company_id', 'user.company:id,name'])
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->each(function (RentalJob $job) use (&$items) {
                $who = $job->user?->company?->name ?? $job->user?->username ?? 'Unknown user';
                $items[] = $this->activityItem(
                    $job->created_at,
                    'fa-clipboard-list',
                    'blue',
                    'Rental request created',
                    $job->name.' · '.$who,
                    route('admin.rental-jobs.show', $job->id)
                );
            });

        Subscription::query()
            ->select(['id', 'user_id', 'company_id', 'plan_name', 'stripe_status', 'created_at'])
            ->with(['company:id,name', 'user:id,username'])
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->each(function (Subscription $subscription) use (&$items) {
                $who = $subscription->company?->name ?? $subscription->user?->username ?? 'Unknown account';
                $items[] = $this->activityItem(
                    $subscription->created_at,
                    'fa-credit-card',
                    'green',
                    'Subscription created',
                    $subscription->plan_name.' · '.$who.' · '.$subscription->stripe_status,
                    route('admin.subscriptions.show', $subscription->id)
                );
            });

        PsmProductSubmission::query()
            ->select(['id', 'name', 'company_id', 'status', 'created_at'])
            ->with('company:id,name')
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->each(function (PsmProductSubmission $submission) use (&$items) {
                $items[] = $this->activityItem(
                    $submission->created_at,
                    'fa-box',
                    'amber',
                    'Equipment submitted for review',
                    $submission->name.' · '.($submission->company?->name ?? 'Unknown company'),
                    route('admin.psm-product-submissions.show', $submission->id)
                );
            });

        foreach ([
            'flex_sales_quote_sync_logs' => ['Flex sync failed', 'FAILED'],
            'rentman_project_request_sync_logs' => ['Rentman sync failed', 'FAILED'],
            'hirehop_job_sync_logs' => ['HireHop sync failed', 'failed'],
        ] as $table => [$title, $status]) {
            $failures = DB::table($table)
                ->select(['id', 'rental_job_id', 'provider_company_id', 'created_at'])
                ->where(function ($query) use ($status) {
                    $query->where('status', $status);
                    if (strtolower($status) === 'failed') {
                        $query->orWhere('status', 'FAILED');
                    }
                })
                ->whereBetween('created_at', [$start, $end])
                ->orderByDesc('created_at')
                ->limit(5)
                ->get();

            $providerIds = $failures->pluck('provider_company_id')->filter()->all();
            $names = $providerIds === []
                ? collect()
                : Company::query()->whereIn('id', $providerIds)->pluck('name', 'id');

            foreach ($failures as $failure) {
                $items[] = $this->activityItem(
                    $failure->created_at ? Carbon::parse($failure->created_at) : null,
                    'fa-plug',
                    'red',
                    $title,
                    $names[$failure->provider_company_id] ?? 'Unknown company',
                    $failure->rental_job_id ? route('admin.rental-jobs.show', $failure->rental_job_id) : route('admin.companies.index')
                );
            }
        }

        $items = array_values(array_filter($items));
        usort($items, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return array_slice($items, 0, 10);
    }

    private function activityItem($at, string $icon, string $tone, string $title, string $detail, string $url): ?array
    {
        if ($at === null) {
            return null;
        }

        $moment = $at instanceof Carbon ? $at->copy()->timezone('UTC') : Carbon::parse($at)->timezone('UTC');

        return [
            'at' => $moment->toIso8601String(),
            'when' => $moment->format('M j, Y H:i').' UTC',
            'icon' => $icon,
            'tone' => $tone,
            'title' => $title,
            'detail' => $detail,
            'url' => $url,
        ];
    }

    private function integrations(): array
    {
        $connectedRows = DB::table('company_integrations')
            ->whereNull('deleted_at')
            ->whereNotNull('api_key')
            ->where('api_key', '!=', '')
            ->where(function ($query) {
                $query->where('integration_type', '!=', 'flex')
                    ->orWhere(function ($flex) {
                        $flex->where('integration_type', 'flex')
                            ->whereNotNull('api_base_url')
                            ->where('api_base_url', '!=', '');
                    });
            })
            ->select('integration_type')
            ->selectRaw('COUNT(DISTINCT company_id) as total')
            ->groupBy('integration_type')
            ->pluck('total', 'integration_type');

        $since = now()->subDays(7);
        $stuckBefore = now()->subMinutes(self::STUCK_AFTER_MINUTES);

        $systems = [
            'flex' => 'Flex',
            'rentman' => 'Rentman',
            'hirehop' => 'HireHop',
        ];

        $rows = [];
        foreach ($systems as $key => $label) {
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'connected' => (int) ($connectedRows[$key] ?? 0),
                'sync_failures_7d' => $this->integrationSyncFailures($key, $since),
                'step_failures_7d' => $this->integrationStepFailures($key, $since),
                'processing' => $this->integrationInProgress($key, null),
                'stuck' => $this->integrationInProgress($key, $stuckBefore),
                'supply_failed' => $this->supplySyncFailures($key),
            ];
        }

        return [
            'rows' => $rows,
            'stuck_after_minutes' => self::STUCK_AFTER_MINUTES,
            'companies_url' => route('admin.companies.index'),
            'rentals_url' => route('admin.rental-jobs.index'),
        ];
    }

    private function integrationSyncFailures(string $system, Carbon $since): int
    {
        $table = match ($system) {
            'flex' => 'flex_sales_quote_sync_logs',
            'rentman' => 'rentman_project_request_sync_logs',
            'hirehop' => 'hirehop_job_sync_logs',
        };
        $statuses = $system === 'hirehop' ? ['failed', 'FAILED'] : ['FAILED'];

        return (int) DB::table($table)->whereIn('status', $statuses)->where('created_at', '>=', $since)->count();
    }

    private function integrationStepFailures(string $system, Carbon $since): int
    {
        $table = match ($system) {
            'flex' => 'flex_integration_logs',
            'rentman' => 'rentman_integration_logs',
            'hirehop' => 'hirehop_integration_logs',
        };

        return (int) DB::table($table)->where('status', 'FAILED')->where('created_at', '>=', $since)->count();
    }

    private function integrationInProgress(string $system, ?Carbon $olderThan): int
    {
        $tables = match ($system) {
            'flex' => [
                'flex_sales_quote_sync_logs' => ['PENDING', 'PROCESSING'],
                'flex_integration_logs' => ['PROCESSING'],
            ],
            'rentman' => [
                'rentman_project_request_sync_logs' => ['PENDING', 'PROCESSING'],
                'rentman_integration_logs' => ['PROCESSING'],
            ],
            'hirehop' => [
                'hirehop_job_sync_logs' => ['pending', 'processing'],
                'hirehop_integration_logs' => ['PROCESSING'],
            ],
        };

        $total = 0;
        foreach ($tables as $table => $statuses) {
            $query = DB::table($table)->whereIn('status', $statuses);
            if ($olderThan) {
                $query->where('created_at', '<', $olderThan);
            }
            $total += (int) $query->count();
        }

        return $total;
    }

    private function supplySyncFailures(string $system): int
    {
        $column = match ($system) {
            'flex' => 'flex_sync_status',
            'rentman' => 'rentman_sync_status',
            'hirehop' => 'hirehop_sync_status',
        };
        $statuses = $system === 'hirehop' ? ['failed', 'FAILED'] : ['FAILED'];

        return (int) DB::table('supply_jobs')->whereIn($column, $statuses)->count();
    }

    private function charts(Carbon $start, Carbon $end, $subscriptionStatus, array $rentalCounts, array $supplyCounts): array
    {
        $subscriptionLabels = [];
        $subscriptionData = [];
        foreach (['active', 'trialing', 'past_due', 'unpaid', 'canceled'] as $status) {
            $count = (int) ($subscriptionStatus[$status] ?? 0);
            if ($count === 0) {
                continue;
            }
            $subscriptionLabels[] = str_replace('_', ' ', $status);
            $subscriptionData[] = $count;
        }
        foreach ($subscriptionStatus as $status => $total) {
            if (! in_array($status, ['active', 'trialing', 'past_due', 'unpaid', 'canceled'], true) && (int) $total > 0) {
                $subscriptionLabels[] = str_replace('_', ' ', (string) $status);
                $subscriptionData[] = (int) $total;
            }
        }

        $plans = Subscription::query()
            ->inForce()
            ->select('plan_name')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('plan_name')
            ->orderByDesc('total')
            ->get();

        [$bucketSql, $buckets] = $this->buckets($start, $end);

        return [
            'subscription_status' => $this->chart($subscriptionLabels, $subscriptionData),
            'subscription_plans' => $this->chart(
                $plans->pluck('plan_name')->map(fn ($name) => (string) $name)->all(),
                $plans->pluck('total')->map(fn ($total) => (int) $total)->all()
            ),
            'subscription_trend' => $this->singleSeries($bucketSql, $buckets, 'subscriptions', $start, $end),
            'rental_status' => $this->statusChart($rentalCounts),
            'rental_trend' => $this->singleSeries($bucketSql, $buckets, 'rental_jobs', $start, $end),
            'supply_status' => $this->statusChart($supplyCounts),
            'user_trend' => $this->singleSeries($bucketSql, $buckets, 'users', $start, $end, function ($query) {
                $query->where('role', '!=', 'super_admin');
            }),
            'company_trend' => $this->companySeries($bucketSql, $buckets, $start, $end),
            'login_trend' => $this->loginSeries($bucketSql, $buckets, $start, $end),
        ];
    }

    private function singleSeries(string $bucketSql, array $buckets, string $table, Carbon $start, Carbon $end, ?callable $constrain = null): array
    {
        $query = DB::table($table)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw($bucketSql.' as bucket, COUNT(*) as total')
            ->groupByRaw($bucketSql);

        if ($constrain) {
            $constrain($query);
        }

        $values = array_fill_keys(array_keys($buckets), 0);
        foreach ($query->get() as $row) {
            $bucket = $this->normalizeBucket($row->bucket, $buckets);
            if ($bucket !== null) {
                $values[$bucket] = (int) $row->total;
            }
        }

        return $this->chart(array_column($buckets, 'label') ? $this->bucketLabels($buckets) : [], array_values($values));
    }

    private function companySeries(string $bucketSql, array $buckets, Carbon $start, Carbon $end): array
    {
        $rows = DB::table('companies')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw($bucketSql.' as bucket')
            ->selectRaw("CASE WHEN LOWER(account_type) = 'provider' THEN 'provider' WHEN LOWER(account_type) = 'user' THEN 'user' ELSE 'other' END as company_type")
            ->selectRaw('COUNT(*) as total')
            ->groupByRaw($bucketSql.", CASE WHEN LOWER(account_type) = 'provider' THEN 'provider' WHEN LOWER(account_type) = 'user' THEN 'user' ELSE 'other' END")
            ->get();

        $provider = array_fill_keys(array_keys($buckets), 0);
        $user = array_fill_keys(array_keys($buckets), 0);
        foreach ($rows as $row) {
            $bucket = $this->normalizeBucket($row->bucket, $buckets);
            if ($bucket === null) {
                continue;
            }
            if ($row->company_type === 'provider') {
                $provider[$bucket] = (int) $row->total;
            } elseif ($row->company_type === 'user') {
                $user[$bucket] = (int) $row->total;
            }
        }

        return [
            'labels' => $this->bucketLabels($buckets),
            'provider' => array_values($provider),
            'user' => array_values($user),
            'empty' => array_sum($provider) + array_sum($user) === 0,
        ];
    }

    private function loginSeries(string $bucketSql, array $buckets, Carbon $start, Carbon $end): array
    {
        $rows = DB::table('user_auth_events')
            ->where('event_type', UserAuthEvent::EVENT_LOGIN)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw($bucketSql.' as bucket, channel, COUNT(*) as total')
            ->groupByRaw($bucketSql.', channel')
            ->get();

        $web = array_fill_keys(array_keys($buckets), 0);
        $api = array_fill_keys(array_keys($buckets), 0);
        foreach ($rows as $row) {
            $bucket = $this->normalizeBucket($row->bucket, $buckets);
            if ($bucket === null) {
                continue;
            }
            if ($row->channel === UserAuthEvent::CHANNEL_API) {
                $api[$bucket] = (int) $row->total;
            } else {
                $web[$bucket] += (int) $row->total;
            }
        }

        return [
            'labels' => $this->bucketLabels($buckets),
            'web' => array_values($web),
            'api' => array_values($api),
            'empty' => array_sum($web) + array_sum($api) === 0,
        ];
    }

    private function statusChart(array $counts): array
    {
        $labels = [];
        $data = [];
        foreach ($counts as $status => $total) {
            if ((int) $total === 0) {
                continue;
            }
            $labels[] = ucfirst(str_replace('_', ' ', (string) $status));
            $data[] = (int) $total;
        }

        return $this->chart($labels, $data);
    }

    private function chart(array $labels, array $data): array
    {
        return [
            'labels' => array_values($labels),
            'data' => array_values($data),
            'empty' => array_sum($data) === 0,
        ];
    }

    private function normalizeBucket(mixed $value, array $buckets): ?string
    {
        $raw = substr((string) $value, 0, 10);
        if (array_key_exists($raw, $buckets)) {
            return $raw;
        }

        $month = substr($raw, 0, 7);

        return array_key_exists($month, $buckets) ? $month : null;
    }

    private function bucketLabels(array $buckets): array
    {
        // Date keys must not survive JSON encoding, or Chart.js calls .slice() on an object.
        return array_values(array_map(fn ($bucket) => $bucket['label'], $buckets));
    }

    private function buckets(Carbon $start, Carbon $end): array
    {
        $effectiveEnd = $end->gt(now()) ? now()->copy() : $end->copy();
        $days = (int) abs($start->diffInDays($effectiveEnd));
        $points = [];

        if ($days <= 45) {
            $cursor = $start->copy()->startOfDay();
            $last = $effectiveEnd->copy()->startOfDay();
            while ($cursor <= $last) {
                $points[$cursor->format('Y-m-d')] = ['label' => $cursor->format('M j')];
                $cursor->addDay();
            }

            return ['DATE(created_at)', $points];
        }

        $cursor = $start->copy()->startOfMonth();
        $last = $effectiveEnd->copy()->startOfMonth();
        while ($cursor <= $last) {
            $points[$cursor->format('Y-m')] = ['label' => $cursor->format('M Y')];
            $cursor->addMonth();
        }

        return ["DATE_FORMAT(created_at, '%Y-%m')", $points];
    }

    private function statusCounts(string $table, array $known, Carbon $start, Carbon $end): array
    {
        $raw = DB::table($table)
            ->whereBetween('created_at', [$start, $end])
            ->select('status')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];
        foreach ($known as $status) {
            $counts[$status] = (int) ($raw[$status] ?? 0);
        }
        $other = 0;
        foreach ($raw as $status => $total) {
            if (! array_key_exists((string) $status, $counts)) {
                $other += (int) $total;
            }
        }
        if ($other > 0) {
            $counts['other'] = $other;
        }

        return ['counts' => $counts];
    }

    private function companyTypeCounts(?Carbon $start = null, ?Carbon $end = null)
    {
        $query = DB::table('companies')
            ->selectRaw("CASE WHEN LOWER(account_type) = 'provider' THEN 'provider' WHEN LOWER(account_type) = 'user' THEN 'user' ELSE 'other' END as company_type, COUNT(*) as total")
            ->groupByRaw("CASE WHEN LOWER(account_type) = 'provider' THEN 'provider' WHEN LOWER(account_type) = 'user' THEN 'user' ELSE 'other' END");

        if ($start && $end) {
            $query->whereBetween('created_at', [$start, $end]);
        }

        return $query->pluck('total', 'company_type');
    }

    private function registeredUsers(?Carbon $start = null, ?Carbon $end = null): int
    {
        $query = User::query()->where('role', '!=', 'super_admin');
        if ($start && $end) {
            $query->whereBetween('created_at', [$start, $end]);
        }

        return $query->count();
    }

    private function typeHint($counts): string
    {
        return number_format((int) ($counts['provider'] ?? 0)).' providers · '.number_format((int) ($counts['user'] ?? 0)).' user companies';
    }

    private function trend(int $current, int $previous): array
    {
        if ($previous === 0 && $current === 0) {
            return ['direction' => 'flat', 'text' => 'No change from the previous period'];
        }
        if ($previous === 0) {
            return ['direction' => 'up', 'text' => 'Up from 0 in the previous period'];
        }

        $percent = round((($current - $previous) / $previous) * 100, 1);
        if ($percent == 0.0) {
            return ['direction' => 'flat', 'text' => 'No change from '.$previous.' previously'];
        }

        $direction = $percent > 0 ? 'up' : 'down';

        return [
            'direction' => $direction,
            'text' => number_format(abs($percent), 1).'% vs '.number_format($previous).' previously',
        ];
    }

    private function window(string $range): array
    {
        $now = Carbon::now('UTC');

        return match ($range) {
            'last_month' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            'last_3_months' => [$now->copy()->subMonthsNoOverflow(3)->startOfDay(), $now->copy()],
            'last_6_months' => [$now->copy()->subMonthsNoOverflow(6)->startOfDay(), $now->copy()],
            'last_12_months' => [$now->copy()->subMonthsNoOverflow(12)->startOfDay(), $now->copy()],
            'this_year' => [$now->copy()->startOfYear(), $now->copy()],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };
    }

    private function comparisonWindow(Carbon $start, Carbon $end): array
    {
        $effectiveEnd = $end->gt(now('UTC')) ? now('UTC') : $end->copy();
        $seconds = max(1, (int) abs($start->diffInSeconds($effectiveEnd)));
        $previousEnd = $start->copy()->subSecond();

        return [$previousEnd->copy()->subSeconds($seconds), $previousEnd];
    }

    /**
     * Referral analytics for the admin dashboard.
     *
     * Counts use company_referrals only. A row is created when a company registers
     * with a referral code or a selected referring company. Sharing a link does not
     * create a row, and referred_company_id is unique, so each referred company is
     * counted once. There is no stored invitation or pending state.
     *
     * Search, status, and referrer company filter the history table only.
     * Summary cards, top referrers, and the chart follow the date range.
     *
     * @param  array{q?: mixed, status?: mixed, company?: mixed, page?: mixed}  $filters
     */
    public function referralAnalytics(string $range, array $filters = []): array
    {
        $range = $this->normalizeRange($range);
        [$start, $end] = $this->window($range);
        [$previousStart, $previousEnd] = $this->comparisonWindow($start, $end);
        $filters = $this->referralFilters($filters);

        $total = $this->referralPeriodQuery($start, $end)->count();
        $successful = $this->referralPeriodQuery($start, $end)
            ->where('status', CompanyReferral::STATUS_REGISTERED)
            ->count();
        $referrers = (int) $this->referralPeriodQuery($start, $end)
            ->distinct()
            ->count('referrer_company_id');

        $previousTotal = $this->referralPeriodQuery($previousStart, $previousEnd)->count();
        $previousSuccessful = $this->referralPeriodQuery($previousStart, $previousEnd)
            ->where('status', CompanyReferral::STATUS_REGISTERED)
            ->count();
        $previousReferrers = (int) $this->referralPeriodQuery($previousStart, $previousEnd)
            ->distinct()
            ->count('referrer_company_id');

        $history = $this->referralPeriodQuery($start, $end)
            ->with([
                'referrerCompany',
                'referrerUser.profile',
                'referredCompany.defaultContact.profile',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($filters['status'] !== '') {
            $history->where('status', $filters['status']);
        }
        if ($filters['company'] !== null) {
            $history->where('referrer_company_id', $filters['company']);
        }
        if ($filters['q'] !== '') {
            $this->applyReferralSearch($history, $filters['q']);
        }

        $history = $history
            ->paginate(self::REFERRAL_HISTORY_PER_PAGE, ['*'], 'referral_page', $filters['page'])
            ->withQueryString()
            ->through(fn (CompanyReferral $referral) => $this->presentReferral($referral));

        [$bucketSql, $buckets] = $this->buckets($start, $end);

        return [
            'scope' => self::RANGES[$range],
            'filters' => [
                'q' => $filters['q'],
                'status' => $filters['status'],
                'company' => $filters['company'],
            ],
            'statuses' => [
                CompanyReferral::STATUS_REGISTERED => 'Registered',
                CompanyReferral::STATUS_CANCELLED => 'Cancelled',
            ],
            'companies' => $this->referrerCompanyOptions($filters['company']),
            'tracks_pending' => false,
            'history_filtered' => $filters['q'] !== '' || $filters['status'] !== '' || $filters['company'] !== null,
            'kpis' => [
                'total' => $total,
                'successful' => $successful,
                'referrers' => $referrers,
                'conversion' => $total > 0 ? round(($successful / $total) * 100, 1) : null,
                'total_trend' => $this->trend($total, $previousTotal),
                'successful_trend' => $this->trend($successful, $previousSuccessful),
                'referrers_trend' => $this->trend($referrers, $previousReferrers),
            ],
            'history' => $history,
            'top' => $this->topReferrers($start, $end),
            'chart' => $this->referralSeries($bucketSql, $buckets, $start, $end),
        ];
    }

    private function referralPeriodQuery(Carbon $start, Carbon $end)
    {
        return CompanyReferral::query()->whereBetween('created_at', [$start, $end]);
    }

    /**
     * @param  array{q?: mixed, status?: mixed, company?: mixed, page?: mixed}  $filters
     * @return array{q: string, status: string, company: ?int, page: int}
     */
    private function referralFilters(array $filters): array
    {
        $search = $filters['q'] ?? '';
        if (! is_string($search)) {
            $search = '';
        }
        $search = trim(preg_replace('/\s+/', ' ', $search) ?? '');
        if (mb_strlen($search) > 255) {
            $search = mb_substr($search, 0, 255);
        }

        $status = $filters['status'] ?? '';
        if (! is_string($status) || ! in_array($status, [
            CompanyReferral::STATUS_REGISTERED,
            CompanyReferral::STATUS_CANCELLED,
        ], true)) {
            $status = '';
        }

        $company = $filters['company'] ?? null;
        $companyId = is_numeric($company) ? (int) $company : null;
        if ($companyId === null || $companyId < 1 || ! Company::query()->whereKey($companyId)->exists()) {
            $companyId = null;
        }

        $page = $filters['page'] ?? 1;
        $page = is_numeric($page) ? (int) $page : 1;

        return [
            'q' => $search,
            'status' => $status,
            'company' => $companyId,
            'page' => min(10000, max(1, $page)),
        ];
    }

    private function applyReferralSearch($query, string $search): void
    {
        $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        $nameMatch = function ($profile) use ($like) {
            $profile->whereRaw('LOWER(COALESCE(first_name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(last_name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(full_name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
        };

        $query->where(function ($query) use ($like, $nameMatch) {
            $query->whereHas('referrerCompany', function ($company) use ($like) {
                $company->whereRaw('LOWER(name) LIKE ?', [$like]);
            })->orWhereHas('referrerUser', function ($user) use ($like) {
                $user->whereRaw('LOWER(COALESCE(username, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
            })->orWhereHas('referrerUser.profile', $nameMatch)
                ->orWhereHas('referredCompany', function ($company) use ($like) {
                    $company->whereRaw('LOWER(name) LIKE ?', [$like]);
                })->orWhereHas('referredCompany.defaultContact', function ($user) use ($like) {
                    $user->whereRaw('LOWER(COALESCE(username, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
                })->orWhereHas('referredCompany.defaultContact.profile', $nameMatch);
        });
    }

    /**
     * Companies that have at least one referral record.
     * Not limited to the dashboard date range, so the filter stays usable
     * when the selected period has no referrals.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function referrerCompanyOptions(?int $selectedId): array
    {
        $options = DB::table('company_referrals')
            ->join('companies', 'companies.id', '=', 'company_referrals.referrer_company_id')
            ->select('companies.id', 'companies.name')
            ->distinct()
            ->orderBy('companies.name')
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        if ($selectedId !== null && ! collect($options)->contains(fn (array $row) => $row['id'] === $selectedId)) {
            $company = Company::query()->find($selectedId);
            if ($company) {
                $options[] = ['id' => (int) $company->id, 'name' => (string) $company->name];
                usort($options, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
            }
        }

        return $options;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function topReferrers(Carbon $start, Carbon $end): array
    {
        $rows = DB::table('company_referrals')
            ->whereBetween('created_at', [$start, $end])
            ->select('referrer_company_id')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as successful', [CompanyReferral::STATUS_REGISTERED])
            ->groupBy('referrer_company_id')
            ->orderByDesc('total')
            ->orderByDesc('successful')
            ->orderBy('referrer_company_id')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $companyIds = $rows->pluck('referrer_company_id')->map(fn ($id) => (int) $id)->all();
        $companies = Company::query()
            ->with('defaultContact.profile')
            ->whereIn('id', $companyIds)
            ->get()
            ->keyBy('id');

        $primaryUserId = [];
        $userCounts = DB::table('company_referrals')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('referrer_company_id', $companyIds)
            ->whereNotNull('referrer_user_id')
            ->select('referrer_company_id', 'referrer_user_id')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('referrer_company_id', 'referrer_user_id')
            ->orderByDesc('total')
            ->orderByDesc('referrer_user_id')
            ->get();

        foreach ($userCounts as $row) {
            $companyId = (int) $row->referrer_company_id;
            if (! array_key_exists($companyId, $primaryUserId)) {
                $primaryUserId[$companyId] = (int) $row->referrer_user_id;
            }
        }

        $users = User::query()
            ->with('profile')
            ->whereIn('id', array_values($primaryUserId))
            ->get()
            ->keyBy('id');

        return $rows->map(function ($row) use ($companies, $primaryUserId, $users) {
            $companyId = (int) $row->referrer_company_id;
            $company = $companies->get($companyId);
            $user = $users->get($primaryUserId[$companyId] ?? 0);
            if (! $user && $company?->defaultContact) {
                $user = $company->defaultContact;
            }

            $total = (int) $row->total;
            $successful = (int) $row->successful;

            return [
                'referrer_name' => $this->personName($user),
                'referrer_url' => $user ? route('admin.users.show', $user) : null,
                'company_name' => $company?->name,
                'company_url' => $company ? route('admin.companies.show', $company) : null,
                'total' => $total,
                'successful' => $successful,
                'conversion' => $total > 0 ? round(($successful / $total) * 100, 1) : null,
            ];
        })->all();
    }

    /**
     * @param  array<string, array{label: string}>  $buckets
     * @return array{labels: array<int, string>, created: array<int, int>, successful: array<int, int>, empty: bool}
     */
    private function referralSeries(string $bucketSql, array $buckets, Carbon $start, Carbon $end): array
    {
        $rows = DB::table('company_referrals')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw($bucketSql.' as bucket')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as successful', [CompanyReferral::STATUS_REGISTERED])
            ->groupByRaw($bucketSql)
            ->get();

        $created = array_fill_keys(array_keys($buckets), 0);
        $successful = array_fill_keys(array_keys($buckets), 0);
        foreach ($rows as $row) {
            $bucket = $this->normalizeBucket($row->bucket, $buckets);
            if ($bucket === null) {
                continue;
            }
            $created[$bucket] = (int) $row->total;
            $successful[$bucket] = (int) $row->successful;
        }

        return [
            'labels' => $this->bucketLabels($buckets),
            'created' => array_values($created),
            'successful' => array_values($successful),
            'empty' => array_sum($created) === 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentReferral(CompanyReferral $referral): array
    {
        $referrerUser = $referral->referrerUser;
        $referrerCompany = $referral->referrerCompany;
        $referredCompany = $referral->referredCompany;
        $referredUser = $referredCompany?->defaultContact;
        $status = (string) $referral->status;

        return [
            'id' => (int) $referral->id,
            'referrer_name' => $this->personName($referrerUser),
            'referrer_url' => $referrerUser ? route('admin.users.show', $referrerUser) : null,
            'referrer_company' => $referrerCompany?->name,
            'referrer_company_url' => $referrerCompany ? route('admin.companies.show', $referrerCompany) : null,
            'referred_name' => $this->personName($referredUser),
            'referred_url' => $referredUser ? route('admin.users.show', $referredUser) : null,
            'referred_email' => $this->personEmail($referredUser),
            'referred_company' => $referredCompany?->name,
            'referred_company_url' => $referredCompany ? route('admin.companies.show', $referredCompany) : null,
            'referral_date' => $referral->created_at?->timezone('UTC')->format('M j, Y') ?? 'Not recorded',
            'registration_date' => $referredCompany?->created_at?->timezone('UTC')->format('M j, Y') ?? 'Not recorded',
            'status' => $status,
            'status_label' => $referral->statusLabel(),
            'status_tone' => in_array($status, [
                CompanyReferral::STATUS_REGISTERED,
                CompanyReferral::STATUS_CANCELLED,
            ], true) ? $status : 'other',
        ];
    }

    private function personName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        $name = trim((string) ($user->profile?->full_name ?? ''));
        if ($name !== '') {
            return $name;
        }

        $username = trim((string) $user->username);

        return $username !== '' ? $username : null;
    }

    private function personEmail(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        $email = trim((string) ($user->profile?->email ?: $user->email ?: ''));

        return $email !== '' ? $email : null;
    }
}
