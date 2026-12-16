<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Models\Company;
use App\Models\ScheduledTaskRun;
use App\Models\Subscription;
use App\Services\TrialIncentiveService;
use Illuminate\Console\Command;
use Throwable;

class EvaluateTrialIncentives extends Command
{
    use RecordsScheduledExecution;

    protected $signature = 'subscriptions:evaluate-trial-incentives';

    protected $description = 'Reconcile provider inventory milestones and extend trials when earned';

    public function handle(TrialIncentiveService $trialIncentiveService): int
    {
        return $this->recordScheduledExecution(function ($report) use ($trialIncentiveService): int {
            if (! $trialIncentiveService->isEnabled()) {
                $report->metrics = [
                    'subscriptions_evaluated' => 0,
                    'eligible' => 0,
                    'incentives_granted' => 0,
                    'subscriptions_skipped' => 0,
                    'evaluations_failed' => 0,
                ];
                $report->summary = 'Trial incentives are disabled or payment is off. No subscriptions were evaluated.';
                $report->outcome = ScheduledTaskRun::STATUS_SKIPPED;
                $this->info('Trial incentives are disabled or payment is off. Skipping.');

                return self::SUCCESS;
            }

            $companyIds = Subscription::query()
                ->where('account_type', 'provider')
                ->where('stripe_status', 'trialing')
                ->whereNotNull('company_id')
                ->pluck('company_id')
                ->unique()
                ->filter();

            $evaluated = 0;
            $eligible = 0;
            $granted = 0;
            $skipped = 0;
            $failed = 0;

            foreach ($companyIds as $companyId) {
                $evaluated++;
                $company = Company::query()->find($companyId);
                if (! $company || strtolower($company->account_type ?? '') !== 'provider' || ($company->subscription_mode ?? 'paid') === 'free') {
                    $skipped++;
                    $this->remember($report, $evaluated, $eligible, $granted, $skipped, $failed);
                    continue;
                }

                try {
                    $result = $trialIncentiveService->evaluateAndApply((int) $companyId);
                } catch (Throwable $e) {
                    $failed++;
                    $report->addError('Company '.$companyId.': '.$e->getMessage());
                    $this->remember($report, $evaluated, $eligible, $granted, $skipped, $failed);
                    continue;
                }

                if (! empty($result['eligible'])) {
                    $eligible++;
                }
                if (! empty($result['applied'])) {
                    $granted++;
                    $this->line("Company {$companyId}: +{$result['bonus_months_applied']} month(s) at {$result['product_count']} products");
                } else {
                    $skipped++;
                }
                $this->remember($report, $evaluated, $eligible, $granted, $skipped, $failed);
            }

            $report->summary = "Evaluated {$evaluated} subscriptions. {$eligible} eligible, {$granted} incentives granted, {$skipped} skipped, {$failed} failed.";
            $report->outcome = $failed > 0 && $granted > 0
                ? ScheduledTaskRun::STATUS_PARTIAL
                : ($failed > 0 ? ScheduledTaskRun::STATUS_FAILED : ScheduledTaskRun::STATUS_SUCCESS);
            $this->info("Trial incentive reconciliation complete. Companies updated: {$granted}");

            return self::SUCCESS;
        });
    }

    private function remember($report, int $evaluated, int $eligible, int $granted, int $skipped, int $failed): void
    {
        $report->metrics = [
            'subscriptions_evaluated' => $evaluated,
            'eligible' => $eligible,
            'incentives_granted' => $granted,
            'subscriptions_skipped' => $skipped,
            'evaluations_failed' => $failed,
        ];
    }
}
