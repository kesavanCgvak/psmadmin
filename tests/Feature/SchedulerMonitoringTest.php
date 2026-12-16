<?php

namespace Tests\Feature;

use App\Models\ScheduledTaskRun;
use App\Models\SchedulerHeartbeat;
use App\Services\Monitoring\SchedulerHealthService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class SchedulerMonitoringTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateMonitoringTables();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_heartbeat_is_recorded_and_updated_when_no_business_task_is_due(): void
    {
        Carbon::setTestNow('2026-06-15 12:30:00');
        $this->replaceScheduleEvents([]);

        $this->artisan('schedule:run')->assertSuccessful();

        $heartbeat = SchedulerHeartbeat::query()->first();
        $this->assertNotNull($heartbeat);
        $this->assertSame('2026-06-15 12:30:00', $heartbeat->last_started_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($heartbeat->last_finished_at);
        $this->assertNotSame('', (string) $heartbeat->host);
        $this->assertSame(0, ScheduledTaskRun::query()->count());

        Carbon::setTestNow('2026-06-15 12:31:00');
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(1, SchedulerHeartbeat::query()->count());
        $heartbeat->refresh();
        $this->assertSame('2026-06-15 12:31:00', $heartbeat->last_started_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($heartbeat->last_finished_at->greaterThanOrEqualTo($heartbeat->last_started_at));
    }

    public function test_successful_scheduled_callback_is_recorded(): void
    {
        $this->replaceScheduleEvents([]);
        app(Schedule::class)->call(fn () => 0)->name('monitor-success')->everyMinute();

        $this->artisan('schedule:run')->assertSuccessful();

        $run = ScheduledTaskRun::query()->where('command', 'monitor-success')->first();
        $this->assertNotNull($run);
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $run->status);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(0, $run->exit_code);
        $this->assertNotNull($run->duration_ms);
        $this->assertSame(1, ScheduledTaskRun::query()->where('command', 'monitor-success')->count());
    }

    public function test_failed_scheduled_callback_records_the_exception(): void
    {
        $this->replaceScheduleEvents([]);
        app(Schedule::class)->call(function (): void {
            throw new RuntimeException('scheduled boom');
        })->name('monitor-failure')->everyMinute();

        $this->artisan('schedule:run')->assertSuccessful();

        $run = ScheduledTaskRun::query()->where('command', 'monitor-failure')->first();
        $this->assertNotNull($run);
        $this->assertSame(ScheduledTaskRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('scheduled boom', (string) $run->error_message);
        $this->assertSame(1, ScheduledTaskRun::query()->where('command', 'monitor-failure')->count());
    }

    public function test_overlap_lock_is_recorded_as_skipped(): void
    {
        $this->replaceScheduleEvents([]);
        $event = app(Schedule::class)->call(fn () => 0)
            ->name('monitor-overlap')
            ->everyMinute()
            ->withoutOverlapping(5);
        $this->assertTrue($event->mutex->create($event));

        $this->artisan('schedule:run')->assertSuccessful();

        $run = ScheduledTaskRun::query()->where('command', 'monitor-overlap')->first();
        $this->assertNotNull($run);
        $this->assertSame(ScheduledTaskRun::STATUS_SKIPPED, $run->status);
        $this->assertStringContainsString('overlapping', (string) $run->error_message);
        $this->assertSame(1, ScheduledTaskRun::query()->where('command', 'monitor-overlap')->count());
    }

    public function test_queue_worker_overlap_lock_expires_after_five_minutes(): void
    {
        $worker = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'queue:work'));

        $this->assertNotNull($worker);
        $this->assertSame(5, $worker->expiresAt);
        $this->assertSame('* * * * *', $worker->expression);
    }

    public function test_long_running_started_rows_are_detected_without_flagging_a_fresh_daily_run(): void
    {
        $tasks = collect(app(SchedulerHealthService::class)->monitoredTasks());
        $worker = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'queue:work'));
        $daily = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'supply-jobs:send-completion-reminders'));
        $this->assertNotNull($worker);
        $this->assertNotNull($daily);

        ScheduledTaskRun::query()->create([
            'command' => $worker['command'],
            'status' => ScheduledTaskRun::STATUS_STARTED,
            'started_at' => now()->subMinutes(10),
        ]);
        ScheduledTaskRun::query()->create([
            'command' => $daily['command'],
            'status' => ScheduledTaskRun::STATUS_STARTED,
            'started_at' => now()->subMinutes(4),
        ]);

        $stale = collect(app(SchedulerHealthService::class)->staleRuns())
            ->pluck('command');

        $this->assertTrue($stale->contains($worker['command']));
        $this->assertFalse($stale->contains($daily['command']));
    }

    public function test_daily_and_hourly_tasks_are_overdue_from_execution_history_only(): void
    {
        $tasks = collect(app(SchedulerHealthService::class)->monitoredTasks())->keyBy('command');
        $daily = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'supply-jobs:send-completion-reminders'));
        $hourly = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'email-logs:mark-stale-failed'));
        $recentDaily = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'subscriptions:evaluate-trial-incentives'));
        $this->assertNotNull($daily);
        $this->assertNotNull($hourly);
        $this->assertNotNull($recentDaily);

        $this->assertFalse(collect(app(SchedulerHealthService::class)->overdueTasks())->pluck('command')->contains($daily['command']));

        ScheduledTaskRun::query()->create([
            'command' => $daily['command'],
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now()->subHours(27),
            'finished_at' => now()->subHours(27),
        ]);
        ScheduledTaskRun::query()->create([
            'command' => $hourly['command'],
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now()->subMinutes(91),
            'finished_at' => now()->subMinutes(91),
        ]);
        ScheduledTaskRun::query()->create([
            'command' => $recentDaily['command'],
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subHour(),
        ]);

        $overdue = collect(app(SchedulerHealthService::class)->overdueTasks())->pluck('command');
        $this->assertTrue($overdue->contains($daily['command']));
        $this->assertTrue($overdue->contains($hourly['command']));
        $this->assertFalse($overdue->contains($recentDaily['command']));

        $sms = $tasks->first(fn (array $task) => str_starts_with($task['command'], 'sms:send-eligible-supplier-notifications'));
        $this->assertNotNull($sms);
        $this->assertFalse($overdue->contains($sms['command']));
    }

    public function test_fresh_heartbeat_is_healthy_and_a_stale_heartbeat_is_down(): void
    {
        SchedulerHeartbeat::query()->create([
            'last_started_at' => now(),
            'last_finished_at' => now(),
            'host' => 'test-host',
        ]);

        $this->assertSame('healthy', app(SchedulerHealthService::class)->snapshot()['status']);

        SchedulerHeartbeat::query()->delete();
        SchedulerHeartbeat::query()->create([
            'last_started_at' => now()->subMinutes(10),
            'last_finished_at' => now()->subMinutes(10),
            'host' => 'test-host',
        ]);

        $this->assertSame('down', app(SchedulerHealthService::class)->snapshot()['status']);
    }

    /**
     * @param  list<\Illuminate\Console\Scheduling\Event>  $events
     */
    private function replaceScheduleEvents(array $events): void
    {
        $schedule = app(Schedule::class);
        $property = new ReflectionProperty($schedule, 'events');
        $property->setAccessible(true);
        $property->setValue($schedule, $events);
    }

    private function migrateMonitoringTables(): void
    {
        if (! Schema::hasTable('scheduler_heartbeats')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_15_180000_create_monitoring_tables.php',
                '--force' => true,
            ]);
        }
    }
}
