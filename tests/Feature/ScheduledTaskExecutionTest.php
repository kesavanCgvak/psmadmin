<?php

namespace Tests\Feature;

use App\Console\Commands\Concerns\RecordsScheduledExecution;
use App\Models\EmailLog;
use App\Models\ScheduledTaskRun;
use Illuminate\Console\Command;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class ScheduledTaskExecutionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('scheduler_heartbeats')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_15_180000_create_monitoring_tables.php',
                '--force' => true,
            ]);
        }

        if (Schema::hasTable('scheduled_task_runs') && ! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_16_160000_add_execution_metrics_to_scheduled_task_runs.php',
                '--force' => true,
            ]);
        }
    }

    public function test_completion_reminders_record_balanced_counts(): void
    {
        $this->ensureColumn('supply_jobs', 'unpacking_date', 'date');
        $this->artisan('supply-jobs:send-completion-reminders')->assertSuccessful();

        $run = $this->latestRun('supply-jobs:send-completion-reminders');
        $this->assertNotNull($run->summary);
        $this->assertSame(
            $run->metrics['eligible'],
            $run->metrics['sent'] + $run->metrics['skipped'] + $run->metrics['failed']
        );
        $this->assertStringNotContainsString('@', (string) $run->summary);
        $this->assertStringNotContainsString('@', json_encode($run->metrics));
    }

    public function test_renter_rating_reminders_record_balanced_counts(): void
    {
        $this->ensureColumn('supply_jobs', 'completed_at', 'timestamp');
        $this->artisan('supply-jobs:send-renter-rating-reminders')->assertSuccessful();

        $run = $this->latestRun('supply-jobs:send-renter-rating-reminders');
        $this->assertSame(
            $run->metrics['eligible'],
            $run->metrics['sent'] + $run->metrics['skipped'] + $run->metrics['failed']
        );
        $this->assertStringContainsString('Checked', (string) $run->summary);
    }

    public function test_stale_email_cleanup_counts_marked_and_skipped_logs(): void
    {
        $stale = EmailLog::query()->create([
            'from_email' => 'noreply@example.com',
            'to_email' => 'stale.customer@example.com',
            'subject' => 'Pending too long',
            'status' => EmailLog::STATUS_PENDING,
        ]);
        $stale->forceFill(['created_at' => now()->subHours(3)])->save();

        EmailLog::query()->create([
            'from_email' => 'noreply@example.com',
            'to_email' => 'fresh.customer@example.com',
            'subject' => 'Still pending',
            'status' => EmailLog::STATUS_PENDING,
        ]);

        $this->artisan('email-logs:mark-stale-failed --minutes=60')->assertSuccessful();

        $stale->refresh();
        $this->assertSame(EmailLog::STATUS_FAILED, $stale->status);

        $run = $this->latestRun('email-logs:mark-stale-failed --minutes=60');
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $run->status);
        $this->assertGreaterThanOrEqual(2, $run->metrics['records_checked']);
        $this->assertGreaterThanOrEqual(1, $run->metrics['records_marked_failed']);
        $this->assertGreaterThanOrEqual(1, $run->metrics['records_skipped']);
        $this->assertSame(0, $run->metrics['records_failed']);
        $this->assertStringContainsString('Marked', (string) $run->summary);
        $this->assertStringNotContainsString('stale.customer@example.com', json_encode($run->metrics));
        $this->assertStringNotContainsString('stale.customer@example.com', (string) $run->summary);
    }

    public function test_trial_incentive_command_is_skipped_when_disabled(): void
    {
        config(['subscription_incentives.enabled' => false]);

        $this->artisan('subscriptions:evaluate-trial-incentives')->assertSuccessful();

        $run = $this->latestRun('subscriptions:evaluate-trial-incentives');
        $this->assertSame(ScheduledTaskRun::STATUS_SKIPPED, $run->status);
        $this->assertSame(0, $run->metrics['subscriptions_evaluated']);
        $this->assertSame(0, $run->metrics['incentives_granted']);
        $this->assertStringContainsString('disabled', (string) $run->summary);
    }

    public function test_supplier_sms_command_does_not_treat_queued_as_sent(): void
    {
        $this->ensureColumn('rental_jobs', 'from_date', 'date');
        $this->artisan('sms:send-eligible-supplier-notifications')->assertSuccessful();

        $run = $this->latestRun('sms:send-eligible-supplier-notifications');
        $this->assertArrayHasKey('sms_queued', $run->metrics);
        $this->assertArrayHasKey('sms_sent', $run->metrics);
        $this->assertArrayHasKey('sms_delivered', $run->metrics);
        $this->assertStringContainsString('Queued', (string) $run->summary);
        $this->assertStringContainsString('Sent:', (string) $run->summary);
        $this->assertStringContainsString('Delivered:', (string) $run->summary);
        $this->assertStringContainsString('Queued means a send job was dispatched', (string) $run->metrics['delivery_note']);
        $this->assertStringContainsString('Sent means the provider accepted', (string) $run->metrics['delivery_note']);
        $this->assertStringContainsString('Delivered is recorded only when', (string) $run->metrics['delivery_note']);
    }

    public function test_exception_keeps_counts_and_strips_personal_data(): void
    {
        /** @var Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);
        $kernel->registerCommand(new ExplodingMetricsCommand);

        try {
            $code = $kernel->call('monitoring:explode-metrics');
        } catch (Throwable $e) {
            $code = 1;
            $this->assertNotNull(
                ScheduledTaskRun::query()->where('command', 'monitoring:explode-metrics')->orderByDesc('id')->first(),
                $e::class.': '.$e->getMessage()
            );
        }

        $this->assertSame(1, $code);
        $run = $this->latestRun('monitoring:explode-metrics');
        $this->assertSame(ScheduledTaskRun::STATUS_FAILED, $run->status);
        $this->assertSame(2, $run->metrics['records_checked']);
        $this->assertSame(1, $run->metrics['sent']);
        $stored = json_encode($run->metrics).' '.$run->summary.' '.$run->error_message;
        $this->assertStringNotContainsString('user@example.com', $stored);
        $this->assertStringNotContainsString('pat-secret-token', $stored);
        $this->assertStringContainsString('Checked 2 jobs', (string) $run->summary);
    }

    private function ensureColumn(string $table, string $column, string $type): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function ($blueprint) use ($column, $type): void {
            if ($type === 'date') {
                $blueprint->date($column)->nullable();
            } else {
                $blueprint->timestamp($column)->nullable();
            }
        });
    }

    private function latestRun(string $command): ScheduledTaskRun
    {
        $run = ScheduledTaskRun::query()->where('command', $command)->orderByDesc('id')->first();
        $this->assertNotNull($run, 'Expected a scheduled task run for '.$command);

        return $run;
    }
}

class ExplodingMetricsCommand extends Command
{
    use RecordsScheduledExecution;

    protected $signature = 'monitoring:explode-metrics';

    protected $description = 'Test command';

    public function handle(): int
    {
        return $this->recordScheduledExecution(function ($report): int {
            $report->metrics = [
                'records_checked' => 2,
                'sent' => 1,
                'skipped' => 0,
                'failed' => 1,
            ];
            $report->summary = 'Checked 2 jobs before the error.';

            throw new RuntimeException('boom user@example.com pat-secret-token');
        });
    }
}
