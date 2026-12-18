<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\AdminDashboardService;
use App\Services\StripeSubscriptionService;
use App\Services\TrialIncentiveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SubscriptionManagementController extends Controller
{
    protected $stripeService;

    protected $trialIncentiveService;

    protected $dashboardService;

    public function __construct(
        StripeSubscriptionService $stripeService,
        TrialIncentiveService $trialIncentiveService,
        AdminDashboardService $dashboardService
    ) {
        $this->stripeService = $stripeService;
        $this->trialIncentiveService = $trialIncentiveService;
        $this->dashboardService = $dashboardService;
    }

    /**
     * Display a listing of subscriptions.
     */
    public function index(Request $request)
    {
        // Build query with filters
        $query = Subscription::with(['user.profile', 'user.company']);

        // The dashboard trial KPI asks for current trials only. The status
        // dropdown still filters the raw Stripe status, so expired trials remain
        // available from the normal listing.
        $statusFilter = $request->filled('status') && $request->status !== 'all';
        if ($request->input('book') === 'current_trial' && ! $statusFilter) {
            $query->currentTrial();
        } elseif ($statusFilter) {
            $query->where('stripe_status', $request->status);
        }

        // Filter by account type
        if ($request->filled('account_type') && $request->account_type !== 'all') {
            $query->where('account_type', $request->account_type);
        }

        // Filter by plan
        if ($request->filled('plan') && $request->plan !== 'all') {
            $query->where('plan_name', $request->plan);
        }

        // Filter by payment status
        if ($request->filled('payment_status') && $request->payment_status !== 'all') {
            if ($request->payment_status === 'failed') {
                $query->whereIn('stripe_status', ['past_due', 'unpaid']);
            } elseif ($request->payment_status === 'active') {
                $query->inForce();
            }
        }

        // Search functionality
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('username', 'like', "%{$search}%")
                              ->orWhere('email', 'like', "%{$search}%")
                              ->orWhereHas('profile', function ($profileQuery) use ($search) {
                                  $profileQuery->where('full_name', 'like', "%{$search}%")
                                      ->orWhere('first_name', 'like', "%{$search}%")
                                      ->orWhere('last_name', 'like', "%{$search}%");
                              });
                })
                ->orWhereHas('user.company', function ($companyQuery) use ($search) {
                    $companyQuery->where('name', 'like', "%{$search}%");
                })
                ->orWhere('stripe_subscription_id', 'like', "%{$search}%")
                ->orWhere('stripe_customer_id', 'like', "%{$search}%");
            });
        }

        // Order by created_at descending
        $query->orderBy('created_at', 'desc');

        // Paginate results
        $subscriptions = $query->paginate(25)->withQueryString();

        $revenue = $this->dashboardService->paidMonthlyRevenue();
        $revenueDisplay = $revenue['totals'] === []
            ? '$0.00'
            : collect($revenue['totals'])->pluck('amount')->implode(' · ');
        $revenueUnnormalized = collect($revenue['unnormalized'])
            ->map(fn (array $money) => $money['amount'].' uses interval “'.$money['interval'].'” and is not included in MRR.')
            ->all();

        // Calculate statistics. Same book as the dashboard: paid active rows and
        // current trials, both requiring a user that still exists.
        $stats = [
            'total' => Subscription::count(),
            'active' => Subscription::query()->activePaid()->count(),
            'trialing' => Subscription::query()->currentTrial()->count(),
            'payment_failed' => Subscription::whereIn('stripe_status', ['past_due', 'unpaid'])->count(),
            'canceled' => Subscription::where('stripe_status', 'canceled')->count(),
            'revenue_display' => $revenueDisplay,
            'revenue_unnormalized' => $revenueUnnormalized,
        ];

        // Get unique values for filters
        $statuses = Subscription::distinct()->pluck('stripe_status')->sort()->values();
        $accountTypes = Subscription::distinct()->pluck('account_type')->sort()->values();
        $plans = Subscription::distinct()->pluck('plan_name')->sort()->values();

        return view('admin.subscriptions.index', compact(
            'subscriptions',
            'stats',
            'statuses',
            'accountTypes',
            'plans'
        ));
    }

    /**
     * Display the specified subscription.
     */
    public function show($id)
    {
        $subscription = Subscription::with(['user.profile', 'user.company', 'trialIncentiveGrants'])
            ->findOrFail($id);

        $trialIncentive = null;
        if ($subscription->company_id && strtolower($subscription->account_type ?? '') === 'provider') {
            $trialIncentive = $this->trialIncentiveService->getProgressForCompany((int) $subscription->company_id);
        }

        // Calculate days until trial end
        $daysUntilTrialEnd = null;
        if ($subscription->trial_ends_at && $subscription->trial_ends_at->isFuture()) {
            $daysUntilTrialEnd = now()->diffInDays($subscription->trial_ends_at);
        }

        // Calculate days until period end
        $daysUntilPeriodEnd = null;
        if ($subscription->current_period_end && $subscription->current_period_end->isFuture()) {
            $daysUntilPeriodEnd = now()->diffInDays($subscription->current_period_end);
        }

        // Stripe dashboard URLs
        $stripeSubscriptionUrl = "https://dashboard.stripe.com/subscriptions/{$subscription->stripe_subscription_id}";
        $stripeCustomerUrl = "https://dashboard.stripe.com/customers/{$subscription->stripe_customer_id}";

        return view('admin.subscriptions.show', compact(
            'subscription',
            'daysUntilTrialEnd',
            'daysUntilPeriodEnd',
            'stripeSubscriptionUrl',
            'stripeCustomerUrl',
            'trialIncentive'
        ));
    }

    /**
     * Sync subscription data from Stripe.
     */
    public function sync(Request $request, $id)
    {
        try {
            $subscription = Subscription::findOrFail($id);
            
            $syncedSubscription = $this->stripeService->syncSubscriptionFromStripe(
                $subscription->stripe_subscription_id
            );

            if ($syncedSubscription) {
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'status' => 'success',
                        'message' => 'Subscription synced successfully',
                        'subscription' => $syncedSubscription->fresh(['user.profile', 'user.company']),
                    ]);
                }

                return redirect()
                    ->route('admin.subscriptions.show', $id)
                    ->with('success', 'Subscription synced successfully from Stripe.');
            }

            throw new \Exception('Failed to sync subscription');
        } catch (\Exception $e) {
            Log::error('Failed to sync subscription', [
                'subscription_id' => $id,
                'error' => $e->getMessage(),
            ]);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to sync subscription: ' . $e->getMessage(),
                ], 500);
            }

            return redirect()
                ->route('admin.subscriptions.show', $id)
                ->with('error', 'Failed to sync subscription: ' . $e->getMessage());
        }
    }
}

