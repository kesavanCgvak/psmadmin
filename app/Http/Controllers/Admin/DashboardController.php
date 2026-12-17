<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminDashboardService;
use App\Services\Monitoring\SchedulerHealthService;
use App\Support\MonitoringAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class DashboardController extends Controller
{
    public function __construct(private AdminDashboardService $dashboardService) {}

    public function index(Request $request)
    {
        $range = $this->dashboardService->normalizeRange((string) $request->query('range', 'this_month'));

        // Payment settings call Cache::flush(), which also clears this key.
        $dashboard = Cache::remember(
            'admin.dashboard.summary.'.$range,
            now()->addMinutes(10),
            fn () => $this->dashboardService->build($range)
        );

        $dashboard['audience']['online_now'] = $this->dashboardService->onlineNow();
        $dashboard['audience']['signed_in_today'] = $this->dashboardService->signedInToday();

        $monitoring = null;
        if (MonitoringAccess::allows($request->user())) {
            try {
                $monitoring = app(SchedulerHealthService::class)->dashboard();
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Kept outside the summary cache so referral search does not change
        // cached business totals or serve another admin's filtered history.
        $referrals = $this->dashboardService->referralAnalytics($range, [
            'q' => $request->query('referral_q'),
            'status' => $request->query('referral_status'),
            'company' => $request->query('referral_company'),
            'page' => $request->query('referral_page', 1),
        ]);

        return view('dashboard', [
            'dashboard' => $dashboard,
            'range' => $range,
            'rangeOptions' => AdminDashboardService::RANGES,
            'monitoring' => $monitoring,
            'referrals' => $referrals,
        ]);
    }
}
