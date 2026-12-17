<?php

namespace App\Support;

class ScheduledTaskCatalog
{
    /**
     * Business descriptions for the tasks registered in routes/console.php.
     * Schedule text shown on the pages comes from the live cron expression.
     *
     * @var array<string, array{name: string, summary: string, purpose: string, action: string, conditions: string, impact: string, match: string}>
     */
    public const JOBS = [
        'completion-reminders' => [
            'name' => 'Provider completion reminders',
            'summary' => 'Emails providers to mark an accepted job complete after the unpack date.',
            'purpose' => 'Ask the provider to complete a supply job that is still accepted after the equipment was unpacked.',
            'action' => 'Checks accepted supply jobs that have an unpack date. Sends the provider email at 2, 7, 14, 21, and 30 days after unpack when that reminder has not already been sent.',
            'conditions' => 'The supply job status is accepted, unpacking_date is set, the reminder day is today or earlier, and that day is not already recorded as sent. A missing provider email is skipped. The daily schedule does not pass --supply-job or --as-of.',
            'impact' => 'The provider default-contact email address.',
            'match' => 'supply-jobs:send-completion-reminders',
        ],
        'renter-rating-reminders' => [
            'name' => 'Renter rating reminders',
            'summary' => 'Emails renters to rate a completed job.',
            'purpose' => 'Ask the renter to rate a supply job that is waiting for a rating.',
            'action' => 'Checks supply jobs in completed_pending_rating that have a completion time and no rating yet. Sends the renter email at 7, 14, 21, and 30 days after completion when that reminder has not already been sent.',
            'conditions' => 'The supply job status is completed_pending_rating, completed_at is set, the job has not been rated, the reminder day is today or earlier, and that day is not already recorded as sent. A missing renter email is skipped. The daily schedule does not pass --supply-job or --as-of.',
            'impact' => 'The renter email address on the rental.',
            'match' => 'supply-jobs:send-renter-rating-reminders',
        ],
        'stale-email-cleanup' => [
            'name' => 'Stale email log cleanup',
            'summary' => 'Marks email logs that stay pending for 60 minutes as failed.',
            'purpose' => 'Close email log rows that never left pending, so delivery failures are visible.',
            'action' => 'Counts pending email logs. Logs older than the command\'s minutes option are marked failed with a stale-delivery reason. Newer pending logs are left unchanged. This does not send email.',
            'conditions' => 'The scheduled command uses --minutes=60. A log is updated only when its status is pending and created_at is older than that cutoff.',
            'impact' => 'Email log records. Recipients are not contacted by this job.',
            'match' => 'email-logs:mark-stale-failed',
        ],
        'trial-incentives' => [
            'name' => 'Trial incentive reconciliation',
            'summary' => 'Extends a provider trial when inventory milestones are earned.',
            'purpose' => 'Catch provider trial extensions that the normal inventory hooks did not apply.',
            'action' => 'When trial incentives and payment are both enabled, reviews provider companies that have a trialing subscription and applies an earned inventory incentive. When incentives are disabled or payment is off, it records a skipped run and does not evaluate subscriptions.',
            'conditions' => 'Evaluation runs only when trial incentives are enabled and payment is on. A company is skipped when it is missing, is not a provider, or is in free subscription mode.',
            'impact' => 'Provider trial length for companies with a trialing subscription.',
            'match' => 'subscriptions:evaluate-trial-incentives',
        ],
        'supplier-sms-notifications' => [
            'name' => 'Eligible supplier SMS',
            'summary' => 'Queues an SMS to a supplier when a rental starts within 7 days.',
            'purpose' => 'Notify a supplier by SMS that a rental start date is inside the eligible window.',
            'action' => 'Checks supply jobs whose rental start date is today through seven days ahead. Eligible suppliers are queued for SMS. Sent means the provider accepted the message. Delivered is recorded only when the provider reports delivery. Pending messages have not been sent yet.',
            'conditions' => 'The rental start date must fall in the today-through-seven-days window. A job is skipped when the company, contact, or mobile number is missing or the mobile number is invalid.',
            'impact' => 'Supplier mobile numbers for those supply jobs.',
            'match' => 'sms:send-eligible-supplier-notifications',
        ],
        'queue-worker' => [
            'name' => 'Database queue worker',
            'summary' => 'Runs waiting background jobs on the default queue, then exits.',
            'purpose' => 'Drain the database queue on shared hosting, where a long-running worker cannot stay up.',
            'action' => 'Processes jobs waiting on the default queue until the queue is empty or the worker reaches its time limit, then exits. A successful row means the worker process finished. It does not mean every queued job succeeded. HubSpot sync, supplier SMS, chat notifications, trial evaluation, and rental integration work are individual queued jobs, not separate scheduled tasks.',
            'conditions' => 'The worker runs when the scheduler invokes it. It stops when the default queue is empty. An overlap lock skips a new run while a previous worker still holds the lock.',
            'impact' => 'Background jobs waiting on the default queue. This job does not choose business recipients itself.',
            'match' => 'queue:work',
        ],
    ];

    public static function name(string $command): string
    {
        return self::resolve($command)['name'];
    }

    public static function keyForCommand(string $command): ?string
    {
        $command = trim($command);
        foreach (self::JOBS as $key => $job) {
            if ($command === $job['match'] || str_starts_with($command, $job['match'].' ') || str_starts_with($command, $job['match'].'=')) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array{key: ?string, name: string, summary: ?string, purpose: ?string, action: ?string, conditions: ?string, impact: ?string}
     */
    public static function resolve(string $command, ?array $metrics = null): array
    {
        $stored = is_string($metrics['job_key'] ?? null) ? $metrics['job_key'] : null;
        $key = ($stored !== null && isset(self::JOBS[$stored])) ? $stored : self::keyForCommand($command);

        if ($key === null) {
            return [
                'key' => null,
                'name' => $command,
                'summary' => null,
                'purpose' => null,
                'action' => null,
                'conditions' => null,
                'impact' => null,
            ];
        }

        $job = self::JOBS[$key];

        return [
            'key' => $key,
            'name' => $job['name'],
            'summary' => $job['summary'],
            'purpose' => $job['purpose'],
            'action' => $job['action'],
            'conditions' => $job['conditions'],
            'impact' => $job['impact'],
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    public static function stamp(array $metrics, string $command): array
    {
        $key = self::keyForCommand($command);
        if ($key !== null) {
            $metrics['job_key'] = $key;
        }

        return $metrics;
    }

    public static function scheduleLabel(string $expression): string
    {
        $parts = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($parts) < 5) {
            return $expression;
        }

        [$minute, $hour, $day, $month, $weekday] = $parts;
        if ($day !== '*' || $month !== '*' || $weekday !== '*') {
            return $expression;
        }

        $timezone = (string) config('app.timezone');
        if ($minute === '*' && $hour === '*') {
            return 'Every minute';
        }

        if ($hour === '*' && ctype_digit((string) $minute)) {
            return (int) $minute === 0
                ? 'Hourly'
                : 'Hourly at minute '.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).' '.$timezone;
        }

        if (ctype_digit((string) $minute) && ctype_digit((string) $hour)) {
            return sprintf('Daily at %02d:%02d %s', (int) $hour, (int) $minute, $timezone);
        }

        return $expression;
    }
}
