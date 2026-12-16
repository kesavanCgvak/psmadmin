<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Helpers\EmailHelper;
use App\Models\EmailLog;
use App\Models\ScheduledTaskRun;
use App\Models\SupplyJob;
use App\Models\SupplyJobCompletionReminder;
use App\Support\ReminderEvaluationScope;
use Carbon\Carbon;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class SendSupplyJobCompletionReminders extends Command
{
    use RecordsScheduledExecution;

    /**
     * Reminder schedule: days after unpack date (follow-up up to 30 days).
     */
    protected const REMINDER_DAYS = [2, 7, 14, 21, 30];

    protected $signature = 'supply-jobs:send-completion-reminders
                            {--supply-job= : Limit this run to one supply job. Disabled in production.}
                            {--as-of= : Evaluate eligibility as of Y-m-d without changing the clock. Requires --supply-job. Disabled in production.}';

    protected $description = 'Send reminder emails to providers to complete the job (2, 7, 14, 21, 30 days after unpack date)';

    protected function scheduledCommandLabel(): string
    {
        return $this->reminderCommandLabel();
    }

    public function handle(): int
    {
        return $this->recordScheduledExecution(function ($report): int {
            try {
                $scope = ReminderEvaluationScope::fromInput(
                    $this->option('supply-job'),
                    $this->option('as-of'),
                    (string) config('app.env')
                );
            } catch (RuntimeException $e) {
                return $this->refuseReminderScope($report, $e->getMessage());
            }

            if ($scope->simulated || $scope->supplyJobId !== null) {
                $this->warn($scope->summaryPrefix().'No database timestamps were changed.');
            }

            $today = $scope->evaluationDate;
            $checked = 0;
            $eligible = 0;
            $sent = 0;
            $skipped = 0;
            $failed = 0;
            $alreadySent = 0;
            $notDue = 0;
            $missingRecipient = 0;
            $notSent = 0;
            $report->metrics = [
                'records_checked' => 0,
                'eligible' => 0,
                'sent' => 0,
                'skipped' => 0,
                'failed' => 0,
            ];

            $jobsQuery = SupplyJob::with(['provider.defaultContact.profile', 'rentalJob'])
                ->where('status', 'accepted')
                ->whereNotNull('unpacking_date');
            if ($scope->supplyJobId !== null) {
                $jobsQuery->whereKey($scope->supplyJobId);
            }
            $jobs = $jobsQuery->get();

            foreach ($jobs as $supplyJob) {
                $checked++;
                $unpackDate = Carbon::parse($supplyJob->unpacking_date)->startOfDay();
                if ($unpackDate->isFuture()) {
                    $notDue++;
                    continue;
                }

                $email = data_get($supplyJob, 'provider.defaultContact.profile.email');
                $sentReminderDays = $supplyJob->completionReminders()->pluck('days_after_unpack')->all();

                foreach (self::REMINDER_DAYS as $days) {
                    if (in_array($days, $sentReminderDays, true)) {
                        $alreadySent++;
                        continue;
                    }
                    $reminderDate = $unpackDate->copy()->addDays($days);
                    if ($today->lt($reminderDate)) {
                        $notDue++;
                        continue;
                    }

                    $eligible++;
                    if (! $email) {
                        $skipped++;
                        $missingRecipient++;
                        continue;
                    }

                    $beforeLogId = (int) (EmailLog::query()->max('id') ?? 0);
                    try {
                        $delivered = $this->sendReminder($supplyJob, $days, $unpackDate, $email, $today);
                    } catch (Throwable $e) {
                        $failed++;
                        $report->addError($e->getMessage());
                        continue;
                    }

                    if ($delivered) {
                        SupplyJobCompletionReminder::create([
                            'supply_job_id' => $supplyJob->id,
                            'days_after_unpack' => $days,
                            'sent_at' => now(),
                        ]);
                        $sent++;
                        $sentReminderDays[] = $days;
                        continue;
                    }

                    $failure = EmailLog::query()
                        ->where('id', '>', $beforeLogId)
                        ->where('status', EmailLog::STATUS_FAILED)
                        ->orderByDesc('id')
                        ->value('failure_reason');

                    if (is_string($failure) && $failure !== '') {
                        $failed++;
                        $report->addError($failure);
                    } else {
                        $skipped++;
                        $notSent++;
                    }
                }
            }

            $metrics = [
                'records_checked' => $checked,
                'eligible' => $eligible,
                'sent' => $sent,
                'skipped' => $skipped,
                'failed' => $failed,
                'already_sent' => $alreadySent,
                'not_due' => $notDue,
                'missing_recipient' => $missingRecipient,
                'template_disabled' => $notSent,
            ] + $scope->metrics();
            $report->metrics = $metrics;
            $summary = $scope->summaryPrefix()."Checked {$checked} jobs. {$eligible} eligible reminders: {$sent} sent, {$skipped} skipped, {$failed} failed.";
            $outcome = $this->businessOutcome($sent, $failed);
            $report->summary = $summary;
            $report->outcome = $outcome;

            if ($sent > 0) {
                $this->info("Sent {$sent} completion reminder(s).");
            }

            return self::SUCCESS;
        });
    }

    private function businessOutcome(int $sent, int $failed): string
    {
        if ($failed > 0 && $sent > 0) {
            return ScheduledTaskRun::STATUS_PARTIAL;
        }
        if ($failed > 0 && $sent === 0) {
            return ScheduledTaskRun::STATUS_FAILED;
        }

        return ScheduledTaskRun::STATUS_SUCCESS;
    }

    private function reminderCommandLabel(): string
    {
        $label = $this->getName();
        $supplyJob = trim((string) $this->option('supply-job'));
        $asOf = trim((string) $this->option('as-of'));
        if ($supplyJob !== '') {
            $label .= ' --supply-job='.$supplyJob;
        }
        if ($asOf !== '') {
            $label .= ' --as-of='.$asOf;
        }

        return $label;
    }

    private function refuseReminderScope($report, string $message): int
    {
        $report->metrics = [
            'records_checked' => 0,
            'eligible' => 0,
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'simulated_eligibility' => false,
        ];
        $report->summary = $message;
        $report->outcome = ScheduledTaskRun::STATUS_FAILED;
        $report->addError($message);
        $this->error($message);

        return self::FAILURE;
    }

    private function sendReminder(SupplyJob $supplyJob, int $daysAfterUnpack, Carbon $unpackDate, string $email, Carbon $evaluationDate): bool
    {
        $rentalJob = $supplyJob->rentalJob;
        $daysSinceUnpack = $unpackDate->diffInDays($evaluationDate);
        $labels = [
            2 => 'first',
            7 => 'second',
            14 => 'third',
            21 => 'fourth',
            30 => 'final',
        ];

        $mailContent = [
            'rental_job_name' => $rentalJob->name ?? 'Rental Job',
            'unpack_date' => $unpackDate->format('d M Y'),
            'days_since_unpack' => $daysSinceUnpack,
            'reminder_label' => $labels[$daysAfterUnpack] ?? 'follow-up',
            'current_year' => (string) date('Y'),
        ];

        return EmailHelper::send('jobCompletionReminder', $mailContent, function ($message) use ($email) {
            $message->to($email)
                ->from(config('mail.from.address'), config('mail.from.name'));
        });
    }
}
