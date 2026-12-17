<?php

namespace Tests\Feature;

use App\Services\Monitoring\SchedulerHealthService;
use App\Support\ScheduledTaskCatalog;
use App\Support\ScheduledTaskMetrics;
use Tests\TestCase;

class ScheduledTaskCatalogTest extends TestCase
{
    public function test_catalog_identifiers_descriptions_and_live_schedule_are_stable(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $tasks = collect(app(SchedulerHealthService::class)->monitoredTasks())->keyBy('key');

        $this->assertEqualsCanonicalizing([
            'completion-reminders',
            'renter-rating-reminders',
            'stale-email-cleanup',
            'trial-incentives',
            'supplier-sms-notifications',
            'queue-worker',
        ], $tasks->keys()->all());

        $this->assertSame('0 0 * * *', $tasks['completion-reminders']['expression']);
        $this->assertSame('0 0 * * *', $tasks['renter-rating-reminders']['expression']);
        $this->assertSame('0 0 * * *', $tasks['trial-incentives']['expression']);
        $this->assertSame('0 * * * *', $tasks['stale-email-cleanup']['expression']);
        $this->assertSame('15 0 * * *', $tasks['supplier-sms-notifications']['expression']);
        $this->assertSame('* * * * *', $tasks['queue-worker']['expression']);

        $this->assertSame('Daily at 00:00 UTC', $tasks['completion-reminders']['schedule_label']);
        $this->assertSame('Hourly', $tasks['stale-email-cleanup']['schedule_label']);
        $this->assertSame('Daily at 00:15 UTC', $tasks['supplier-sms-notifications']['schedule_label']);
        $this->assertSame('Every minute', $tasks['queue-worker']['schedule_label']);
        $this->assertSame('supply-jobs:send-completion-reminders', $tasks['completion-reminders']['command']);
        $this->assertStringStartsWith('queue:work', $tasks['queue-worker']['command']);
        $this->assertNotSame('', $tasks['completion-reminders']['purpose']);
        $this->assertNotSame('', $tasks['queue-worker']['action']);
    }

    public function test_historical_commands_and_unknown_commands_resolve_without_a_stored_key(): void
    {
        $this->assertSame('completion-reminders', ScheduledTaskCatalog::resolve('supply-jobs:send-completion-reminders')['key']);
        $this->assertSame('queue-worker', ScheduledTaskCatalog::resolve('queue:work --queue=default --stop-when-empty --tries=3 --max-time=50')['key']);
        $this->assertSame('stale-email-cleanup', ScheduledTaskCatalog::resolve('email-logs:mark-stale-failed --minutes=60')['key']);

        $unknown = ScheduledTaskCatalog::resolve('custom:not-a-job', ['job_key' => 'not-a-real-key']);
        $this->assertNull($unknown['key']);
        $this->assertSame('custom:not-a-job', $unknown['name']);

        $stored = ScheduledTaskCatalog::resolve('queue:work', ['job_key' => 'completion-reminders']);
        $this->assertSame('completion-reminders', $stored['key']);
        $this->assertSame('Provider completion reminders', $stored['name']);
    }

    public function test_eligible_count_is_read_only_when_the_metric_exists(): void
    {
        $reminders = ScheduledTaskMetrics::counts('supply-jobs:send-completion-reminders', [
            'records_checked' => 15,
            'eligible' => 8,
            'sent' => 8,
            'skipped' => 7,
            'failed' => 0,
        ]);
        $this->assertSame(8, $reminders['eligible']);
        $this->assertSame(8, $reminders['successful']);

        $sms = ScheduledTaskMetrics::counts('sms:send-eligible-supplier-notifications', [
            'suppliers_checked' => 20,
            'eligible_suppliers' => 6,
            'suppliers_skipped' => 14,
        ]);
        $this->assertSame(6, $sms['eligible']);

        $cleanup = ScheduledTaskMetrics::counts('email-logs:mark-stale-failed --minutes=60', [
            'records_checked' => 4,
            'records_marked_failed' => 1,
            'records_skipped' => 3,
            'records_failed' => 0,
        ]);
        $this->assertNull($cleanup['eligible']);

        $worker = ScheduledTaskMetrics::counts('queue:work --queue=default --stop-when-empty --tries=3 --max-time=50', [
            'jobs_processed' => 2,
            'jobs_failed' => 0,
            'pending_jobs_remaining' => 0,
            'queue' => 'default',
            'job_key' => 'queue-worker',
        ]);
        $this->assertNull($worker['eligible']);
        $this->assertSame(2, $worker['successful']);
        $this->assertSame(0, $worker['failed']);
    }

    public function test_stamping_a_job_key_preserves_measured_metrics(): void
    {
        $stamped = ScheduledTaskCatalog::stamp([
            'records_checked' => 4,
            'sent' => 1,
            'skipped' => 1,
            'failed' => 1,
        ], 'supply-jobs:send-completion-reminders --supply-job=9 --as-of=2026-01-01');

        $this->assertSame([
            'records_checked' => 4,
            'sent' => 1,
            'skipped' => 1,
            'failed' => 1,
            'job_key' => 'completion-reminders',
        ], $stamped);

        $unknown = ScheduledTaskCatalog::stamp(['records_checked' => 2, 'sent' => 1], 'monitoring:explode-metrics');
        $this->assertSame(['records_checked' => 2, 'sent' => 1], $unknown);
    }
}
