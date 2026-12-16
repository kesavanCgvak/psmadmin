<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Helpers\EmailHelper;
use App\Models\EmailLog;
use App\Models\ScheduledTaskRun;
use App\Models\SupplyJob;
use App\Models\SupplyJobRatingReminder;
use App\Support\ReminderEvaluationScope;
use Carbon\Carbon;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class SendRenterRatingReminders extends Command
{
    use RecordsScheduledExecution;

    /**
     * Reminder schedule: every 7 days after completed_at (up to 30 days).
     */
    protected const REMINDER_DAYS = [7, 14, 21, 30];

    protected $signature = 'supply-jobs:send-renter-rating-reminders
                            {--supply-job= : Limit this run to one supply job. Disabled in production.}
                            {--as-of= : Evaluate eligibility as of Y-m-d without changing the clock. Requires --supply-job. Disabled in production.}';

    protected $description = 'Send reminder emails to renters to rate the job (every 7 days: 7, 14, 21, 30 days after completed date)';

    protected function scheduledCommandLabel(): string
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
                $report->metrics = [
                    'records_checked' => 0,
                    'eligible' => 0,
                    'sent' => 0,
                    'skipped' => 0,
                    'failed' => 0,
                    'simulated_eligibility' => false,
                ];
                $report->summary = $e->getMessage();
                $report->outcome = ScheduledTaskRun::STATUS_FAILED;
                $report->addError($e->getMessage());
                $this->error($e->getMessage());

                return self::FAILURE;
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
            $alreadyRated = 0;
            $report->metrics = [
                'records_checked' => 0,
                'eligible' => 0,
                'sent' => 0,
                'skipped' => 0,
                'failed' => 0,
            ];

            $jobsQuery = SupplyJob::with([
                'rentalJob.user.profile',
                'rentalJob.user.company.defaultContact.profile',
                'providerCompany:id,name',
                'jobRating',
            ])
                ->where('status', 'completed_pending_rating')
                ->whereNotNull('completed_at');
            if ($scope->supplyJobId !== null) {
                $jobsQuery->whereKey($scope->supplyJobId);
            }
            $jobs = $jobsQuery->get();

            foreach ($jobs as $supplyJob) {
                $checked++;
                if ($supplyJob->jobRating && $supplyJob->jobRating->rated_at) {
                    $alreadyRated++;
                    continue;
                }

                $completedAt = Carbon::parse($supplyJob->completed_at)->startOfDay();
                if ($completedAt->isFuture()) {
                    $notDue++;
                    continue;
                }

                $email = $this->getRenterEmail($supplyJob);
                $sentReminderDays = $supplyJob->ratingReminders()->pluck('days_after_completed')->all();

                foreach (self::REMINDER_DAYS as $days) {
                    if (in_array($days, $sentReminderDays, true)) {
                        $alreadySent++;
                        continue;
                    }
                    $reminderDate = $completedAt->copy()->addDays($days);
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
                        $delivered = $this->sendReminder($supplyJob, $days, $completedAt, $email, $today);
                    } catch (Throwable $e) {
                        $failed++;
                        $report->addError($e->getMessage());
                        continue;
                    }

                    if ($delivered) {
                        SupplyJobRatingReminder::create([
                            'supply_job_id' => $supplyJob->id,
                            'days_after_completed' => $days,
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

            $report->metrics = [
                'records_checked' => $checked,
                'eligible' => $eligible,
                'sent' => $sent,
                'skipped' => $skipped,
                'failed' => $failed,
                'already_sent' => $alreadySent,
                'not_due' => $notDue,
                'missing_recipient' => $missingRecipient,
                'template_disabled' => $notSent,
                'already_rated' => $alreadyRated,
            ] + $scope->metrics();
            $report->summary = $scope->summaryPrefix()."Checked {$checked} jobs. {$eligible} eligible reminders: {$sent} sent, {$skipped} skipped, {$failed} failed.";
            $report->outcome = $failed > 0 && $sent > 0
                ? ScheduledTaskRun::STATUS_PARTIAL
                : ($failed > 0 ? ScheduledTaskRun::STATUS_FAILED : ScheduledTaskRun::STATUS_SUCCESS);

            if ($sent > 0) {
                $this->info("Sent {$sent} renter rating reminder(s).");
            }

            return self::SUCCESS;
        });
    }

    private function getRenterEmail(SupplyJob $supplyJob): ?string
    {
        $rentalJob = $supplyJob->rentalJob;
        if (! $rentalJob) {
            return null;
        }
        $user = $rentalJob->user;
        if ($user?->profile?->email) {
            return $user->profile->email;
        }
        if ($user?->company_id) {
            $company = $user->company;

            return data_get($company, 'defaultContact.profile.email');
        }

        return null;
    }

    private function sendReminder(SupplyJob $supplyJob, int $daysAfterCompleted, Carbon $completedAt, string $email, Carbon $evaluationDate): bool
    {
        $rentalJob = $supplyJob->rentalJob;
        $daysSinceCompleted = $completedAt->diffInDays($evaluationDate);
        $labels = [
            7 => 'first',
            14 => 'second',
            21 => 'third',
            30 => 'final',
        ];

        $mailContent = [
            'rental_job_name' => $rentalJob->name ?? 'Rental Job',
            'provider_name' => $supplyJob->providerCompany->name ?? 'Provider',
            'completed_date' => $completedAt->format('d M Y'),
            'days_since_completed' => $daysSinceCompleted,
            'reminder_label' => $labels[$daysAfterCompleted] ?? 'follow-up',
            'current_year' => (string) date('Y'),
        ];

        return EmailHelper::send('jobRatingReminder', $mailContent, function ($message) use ($email) {
            $message->to($email)
                ->from(config('mail.from.address'), config('mail.from.name'));
        });
    }
}
