<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Models\EmailLog;
use App\Models\ScheduledTaskRun;
use Illuminate\Console\Command;

class MarkStaleEmailLogsAsFailed extends Command
{
    use RecordsScheduledExecution;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'email-logs:mark-stale-failed
                            {--minutes=60 : Minutes after which pending logs are considered stale}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Mark emails that have been pending for too long as failed (likely delivery failure)';

    protected function scheduledCommandLabel(): string
    {
        return 'email-logs:mark-stale-failed --minutes='.(int) $this->option('minutes');
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->recordScheduledExecution(function ($report): int {
            $minutes = (int) $this->option('minutes');
            $cutoff = now()->subMinutes($minutes);

            $stale = EmailLog::where('status', EmailLog::STATUS_PENDING)
                ->where('created_at', '<', $cutoff)
                ->count();
            $fresh = EmailLog::where('status', EmailLog::STATUS_PENDING)
                ->where('created_at', '>=', $cutoff)
                ->count();

            $report->metrics = [
                'records_checked' => $stale + $fresh,
                'records_marked_failed' => 0,
                'records_skipped' => $fresh,
                'records_failed' => 0,
                'stale_minutes' => $minutes,
            ];

            $updated = EmailLog::where('status', EmailLog::STATUS_PENDING)
                ->where('created_at', '<', $cutoff)
                ->update([
                    'status' => EmailLog::STATUS_FAILED,
                    'failure_reason' => 'Marked as failed: delivery may have failed (pending for '.$minutes.'+ minutes)',
                ]);

            $notUpdated = max(0, $stale - $updated);
            $report->metrics = [
                'records_checked' => $stale + $fresh,
                'records_marked_failed' => $updated,
                'records_skipped' => $fresh + $notUpdated,
                'records_failed' => 0,
                'stale_minutes' => $minutes,
            ];
            $report->summary = "Checked ".($stale + $fresh)." pending email logs. Marked {$updated} as failed. Skipped ".($fresh + $notUpdated)." that were not stale.";
            $report->outcome = ScheduledTaskRun::STATUS_SUCCESS;

            if ($updated > 0) {
                $this->info("Marked {$updated} stale email log(s) as failed.");
            }

            return self::SUCCESS;
        });
    }
}
