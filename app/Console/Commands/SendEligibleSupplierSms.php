<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Models\ScheduledTaskRun;
use App\Models\SmsLog;
use App\Models\SupplyJob;
use App\Services\SupplierSmsNotifier;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendEligibleSupplierSms extends Command
{
    use RecordsScheduledExecution;

    protected $signature = 'sms:send-eligible-supplier-notifications';

    protected $description = 'Send supplier SMS for rental requests whose start date is within the next 7 days';

    public function handle(): int
    {
        return $this->recordScheduledExecution(function ($report): int {
            $today = Carbon::today();
            $until = $today->copy()->addDays(7);
            $report->metrics = [
                'suppliers_checked' => 0,
                'supply_jobs_checked' => 0,
                'eligible_suppliers' => 0,
                'sms_queued' => 0,
                'sms_sent' => null,
                'sms_delivered' => null,
                'sms_failed' => 0,
                'suppliers_skipped' => 0,
            ];

            $supplyJobs = SupplyJob::query()
                ->with(['rentalJob.user.company', 'rentalJob.user.profile'])
                ->whereHas('rentalJob', function ($query) use ($today, $until) {
                    $query->whereDate('from_date', '>=', $today->toDateString())
                        ->whereDate('from_date', '<=', $until->toDateString());
                })
                ->orderBy('id')
                ->get();

            /** @var array<int, array{eligible: bool, queued: int, skipped: int, failed: int}> $suppliers */
            $suppliers = [];
            $queued = 0;
            $dispatchFailed = 0;
            $eligibleJobs = 0;
            $skippedJobs = 0;
            /** @var list<int> $logIds */
            $logIds = [];

            foreach ($supplyJobs as $supplyJob) {
                $providerId = (int) ($supplyJob->provider_id ?? 0);
                $suppliers[$providerId] ??= ['eligible' => false, 'queued' => 0, 'skipped' => 0, 'failed' => 0];

                $rentalJob = $supplyJob->rentalJob;
                $user = $rentalJob?->user;
                if (! $rentalJob || ! $user) {
                    $skippedJobs++;
                    $suppliers[$providerId]['skipped']++;
                    continue;
                }

                $decision = SupplierSmsNotifier::notifyOutcome($supplyJob, $rentalJob, $user);
                if ($decision['eligible']) {
                    $suppliers[$providerId]['eligible'] = true;
                    $eligibleJobs++;
                }

                if ($decision['outcome'] === 'queued') {
                    $queued++;
                    $suppliers[$providerId]['queued']++;
                    if ($decision['sms_log_id']) {
                        $logIds[] = (int) $decision['sms_log_id'];
                    }
                } elseif ($decision['outcome'] === 'failed') {
                    $dispatchFailed++;
                    $suppliers[$providerId]['failed']++;
                    if (! empty($decision['error'])) {
                        $report->addError((string) $decision['error']);
                    }
                } else {
                    $skippedJobs++;
                    $suppliers[$providerId]['skipped']++;
                }
            }

            $observed = $this->observeLogs($logIds);
            $smsFailed = $dispatchFailed + $observed['failed'];
            $pending = $observed['pending'];
            $sentKnown = $logIds !== [] && ($pending === 0 || $observed['sent'] > 0);
            $deliveredKnown = $logIds !== [] && ($pending === 0 || $observed['delivered'] > 0);

            $eligibleSuppliers = 0;
            $skippedSuppliers = 0;
            foreach ($suppliers as $supplier) {
                if ($supplier['eligible']) {
                    $eligibleSuppliers++;
                }
                if ($supplier['queued'] === 0 && $supplier['failed'] === 0) {
                    $skippedSuppliers++;
                }
            }

            $report->metrics = [
                'suppliers_checked' => count($suppliers),
                'supply_jobs_checked' => $supplyJobs->count(),
                'eligible_suppliers' => $eligibleSuppliers,
                'eligible_jobs' => $eligibleJobs,
                'sms_queued' => $queued,
                'sms_sent' => $sentKnown ? $observed['sent'] : null,
                'sms_delivered' => $deliveredKnown ? $observed['delivered'] : null,
                'sms_pending' => $pending,
                'sms_failed' => $smsFailed,
                'sms_skipped_after_queue' => $observed['skipped'],
                'suppliers_skipped' => $skippedSuppliers,
                'skipped_jobs' => $skippedJobs,
                'delivery_note' => 'Queued means a send job was dispatched. Sent means the provider accepted the message. Delivered is recorded only when the provider reports delivery. Pending messages have not been sent yet.',
            ];

            $sentText = $sentKnown ? (string) $observed['sent'] : 'not available yet';
            $deliveredText = $deliveredKnown ? (string) $observed['delivered'] : 'not available yet';
            $report->summary = 'Checked '.count($suppliers).' suppliers ('.$supplyJobs->count().' supply jobs). '
                .$eligibleSuppliers.' eligible. Queued '.$queued.' SMS. Sent: '.$sentText.'. Delivered: '.$deliveredText
                .'. Pending: '.$pending.'. Failed '.$smsFailed.'. Skipped '.$skippedSuppliers.' suppliers.';

            $knownSuccess = ($sentKnown ? $observed['sent'] : 0) + ($deliveredKnown ? $observed['delivered'] : 0);
            if ($smsFailed > 0 && $knownSuccess === 0 && $pending === 0) {
                $report->outcome = ScheduledTaskRun::STATUS_FAILED;
            } elseif ($smsFailed > 0) {
                $report->outcome = ScheduledTaskRun::STATUS_PARTIAL;
            } else {
                $report->outcome = ScheduledTaskRun::STATUS_SUCCESS;
            }

            $this->info("Checked {$supplyJobs->count()} supply job(s); dispatched {$queued} supplier SMS job(s).");

            return self::SUCCESS;
        });
    }

    /**
     * @param  list<int>  $logIds
     * @return array{sent: int, delivered: int, pending: int, failed: int, skipped: int}
     */
    private function observeLogs(array $logIds): array
    {
        $counts = ['sent' => 0, 'delivered' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
        if ($logIds === []) {
            return $counts;
        }

        $logs = SmsLog::query()->whereIn('id', $logIds)->get(['id', 'status', 'error_message']);
        foreach ($logs as $log) {
            if ($log->status === SmsLog::STATUS_SENT) {
                $counts['sent']++;
            } elseif ($log->status === SmsLog::STATUS_DELIVERED) {
                $counts['delivered']++;
            } elseif ($log->status === SmsLog::STATUS_PENDING) {
                $counts['pending']++;
            } elseif ($log->isSkip()) {
                $counts['skipped']++;
            } elseif ($log->status === SmsLog::STATUS_FAILED) {
                $counts['failed']++;
            }
        }

        return $counts;
    }
}
