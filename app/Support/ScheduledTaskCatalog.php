<?php

namespace App\Support;

class ScheduledTaskCatalog
{
    /**
     * Display names for the tasks registered in routes/console.php.
     *
     * @var array<string, string>
     */
    public const NAMES = [
        'supply-jobs:send-completion-reminders' => 'Provider completion reminders',
        'supply-jobs:send-renter-rating-reminders' => 'Renter rating reminders',
        'email-logs:mark-stale-failed --minutes=60' => 'Stale email log cleanup',
        'subscriptions:evaluate-trial-incentives' => 'Trial incentive reconciliation',
        'sms:send-eligible-supplier-notifications' => 'Eligible supplier SMS',
        'queue:work' => 'Database queue worker',
    ];

    public static function name(string $command): string
    {
        if (isset(self::NAMES[$command])) {
            return self::NAMES[$command];
        }

        if (str_starts_with($command, 'queue:work')) {
            return self::NAMES['queue:work'];
        }

        if (str_starts_with($command, 'email-logs:mark-stale-failed')) {
            return self::NAMES['email-logs:mark-stale-failed --minutes=60'];
        }

        return $command;
    }
}
