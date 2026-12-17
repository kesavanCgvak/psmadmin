<?php

namespace App\Services\Monitoring;

use App\Models\HubSpotSyncLog;
use App\Models\ScheduledTaskRun;
use App\Models\SchedulerHeartbeat;
use App\Support\ScheduledCommandName;
use App\Support\ScheduledTaskCatalog;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SchedulerHealthService
{
    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $snapshot = $this->snapshot();

        return [
            'status' => $snapshot['status'],
            'heartbeat_at' => $snapshot['heartbeat_at'],
            'heartbeat_label' => $snapshot['heartbeat_at'] instanceof Carbon
                ? $snapshot['heartbeat_at']->diffForHumans()
                : 'Never',
            'failed_task_runs_24h' => $snapshot['failed_task_runs_24h'],
            'overdue_count' => count($snapshot['overdue']),
            'hubspot_failed_24h' => $snapshot['hubspot_failed_24h'],
            'scheduler_url' => route('admin.monitoring.scheduler'),
            'tasks_url' => route('admin.monitoring.tasks.index'),
            'hubspot_url' => route('admin.integrations.hubspot.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $heartbeat = $this->heartbeat();
        $healthySeconds = (int) config('monitoring.heartbeat_healthy_seconds', 180);
        $startedAt = $heartbeat?->last_started_at;
        $age = $startedAt instanceof Carbon ? (int) abs($startedAt->diffInSeconds(now())) : null;
        $heartbeatFresh = $startedAt instanceof Carbon && $age !== null && $age <= $healthySeconds;

        $tasks = $this->monitoredTasks();
        $overdue = $this->overdueTasks($tasks);
        $stale = $this->staleRuns($tasks);
        $queue = $this->queueStatus();
        $queueIssue = $heartbeatFresh && (
            ($queue['last_worker_status'] ?? null) === ScheduledTaskRun::STATUS_SKIPPED
            || ($queue['stale_pending_jobs'] ?? 0) > 0
            || $this->workerIsStale($stale)
        );

        $status = 'down';
        if ($heartbeatFresh && ($queueIssue || $overdue !== [] || $stale !== [])) {
            $status = 'degraded';
        } elseif ($heartbeatFresh) {
            $status = 'healthy';
        }

        return [
            'status' => $status,
            'heartbeat_at' => $startedAt,
            'finished_at' => $heartbeat?->last_finished_at,
            'age_seconds' => $age,
            'host' => $heartbeat?->host,
            'expected_interval_seconds' => (int) config('monitoring.expected_interval_seconds', 60),
            'healthy_within_seconds' => $healthySeconds,
            'tasks' => $tasks,
            'overdue' => $overdue,
            'stale_runs' => $stale,
            'failed_task_runs_24h' => $this->failedTaskRunsSince(now()->subDay()),
            'hubspot_failed_24h' => $this->hubSpotFailuresSince(now()->subDay()),
            'queue' => $queue,
            'queue_issue' => $queueIssue,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function monitoredTasks(): array
    {
        $this->ensureConsoleScheduleLoaded();

        $commands = [];
        foreach (app(Schedule::class)->events() as $event) {
            if ($event instanceof CallbackEvent) {
                continue;
            }

            $command = ScheduledCommandName::fromEvent($event);
            $expression = (string) $event->expression;
            $cadence = $this->cadence($expression);
            $job = ScheduledTaskCatalog::resolve($command);
            $commands[$command] = [
                'command' => $command,
                'key' => $job['key'],
                'name' => $job['name'],
                'summary' => $job['summary'],
                'purpose' => $job['purpose'],
                'action' => $job['action'],
                'conditions' => $job['conditions'],
                'impact' => $job['impact'],
                'expression' => $expression,
                'schedule_label' => ScheduledTaskCatalog::scheduleLabel($expression),
                'cadence' => $cadence,
            ];
        }

        $commandNames = array_keys($commands);
        $lastSuccess = $this->lastFinishedByCommand($commandNames, ScheduledTaskRun::STATUS_SUCCESS);
        $lastRun = $this->lastFinishedByCommand($commandNames, null);
        $tasks = [];
        foreach ($commands as $command => $task) {
            $successAt = $lastSuccess[$command] ?? null;
            $ranAt = $lastRun[$command] ?? null;
            $threshold = $this->overdueAfterSeconds($task['cadence']);
            $overdue = $ranAt instanceof Carbon && $ranAt->lt(now()->subSeconds($threshold));
            $tasks[] = array_merge($task, [
                'last_success_at' => $successAt,
                'last_run_at' => $ranAt,
                'overdue' => $overdue,
                'unknown' => $ranAt === null,
            ]);
        }

        return $tasks;
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return list<array<string, mixed>>
     */
    public function overdueTasks(?array $tasks = null): array
    {
        $tasks ??= $this->monitoredTasks();

        return array_values(array_filter($tasks, fn (array $task): bool => (bool) ($task['overdue'] ?? false)));
    }

    /**
     * @param  list<array<string, mixed>>|null  $tasks
     * @return list<ScheduledTaskRun>
     */
    public function staleRuns(?array $tasks = null): array
    {
        if (! Schema::hasTable('scheduled_task_runs')) {
            return [];
        }

        $cadenceByCommand = [];
        foreach ($tasks ?? $this->monitoredTasks() as $task) {
            $cadenceByCommand[$task['command']] = $task['cadence'];
        }

        $runs = ScheduledTaskRun::query()
            ->where('status', ScheduledTaskRun::STATUS_STARTED)
            ->whereNull('finished_at')
            ->orderBy('started_at')
            ->get();

        return $runs->filter(function (ScheduledTaskRun $run) use ($cadenceByCommand): bool {
            if (! $run->started_at instanceof Carbon) {
                return false;
            }

            $cadence = $cadenceByCommand[$run->command] ?? $this->cadenceForCommand($run->command);
            $seconds = (int) config('monitoring.stale_started_seconds.'.$cadence, 180);

            return $run->started_at->lt(now()->subSeconds($seconds));
        })->values()->all();
    }

    /**
     * @param  list<string>  $commands
     * @return array<string, Carbon>
     */
    private function lastFinishedByCommand(array $commands, ?string $status): array
    {
        if ($commands === [] || ! Schema::hasTable('scheduled_task_runs')) {
            return [];
        }

        $query = ScheduledTaskRun::query()
            ->select('command', DB::raw('MAX(finished_at) as last_finished_at'))
            ->whereNotNull('finished_at')
            ->whereIn('command', $commands);

        if ($status !== null) {
            $query->where('status', $status);
        } else {
            $query->where('status', '!=', ScheduledTaskRun::STATUS_STARTED);
        }

        $rows = $query->groupBy('command')->get();

        $mapped = [];
        foreach ($rows as $row) {
            if ($row->last_finished_at) {
                $mapped[$row->command] = Carbon::parse($row->last_finished_at);
            }
        }

        return $mapped;
    }

    private function heartbeat(): ?SchedulerHeartbeat
    {
        if (! Schema::hasTable('scheduler_heartbeats')) {
            return null;
        }

        return SchedulerHeartbeat::query()->orderBy('id')->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function queueStatus(): array
    {
        $pending = null;
        $stalePending = 0;
        $failed = null;

        try {
            if (Schema::hasTable('jobs')) {
                $pending = (int) DB::table('jobs')->count();
                $cutoff = now()->subSeconds((int) config('monitoring.queue_pending_stale_seconds', 180))->getTimestamp();
                $stalePending = (int) DB::table('jobs')->where('available_at', '<=', $cutoff)->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failed = (int) DB::table('failed_jobs')->count();
            }
        } catch (Throwable $e) {
            report($e);
        }

        $worker = null;
        if (Schema::hasTable('scheduled_task_runs')) {
            $worker = ScheduledTaskRun::query()
                ->where('command', 'like', 'queue:work%')
                ->where('status', '!=', ScheduledTaskRun::STATUS_STARTED)
                ->orderByDesc('id')
                ->first();
        }

        return [
            'pending_jobs' => $pending,
            'stale_pending_jobs' => $stalePending,
            'failed_jobs' => $failed,
            'last_worker_status' => $worker?->status,
            'last_worker_finished_at' => $worker?->finished_at,
            'note' => 'A successful queue worker run means the worker process exited. It does not mean every queued job succeeded.',
        ];
    }

    /**
     * @param  list<ScheduledTaskRun>  $stale
     */
    private function workerIsStale(array $stale): bool
    {
        foreach ($stale as $run) {
            if ($run->isQueueWorker()) {
                return true;
            }
        }

        return false;
    }

    private function failedTaskRunsSince(Carbon $since): int
    {
        if (! Schema::hasTable('scheduled_task_runs')) {
            return 0;
        }

        return (int) ScheduledTaskRun::query()
            ->where('status', ScheduledTaskRun::STATUS_FAILED)
            ->where('created_at', '>=', $since)
            ->count();
    }

    private function hubSpotFailuresSince(Carbon $since): int
    {
        if (! Schema::hasTable('hubspot_sync_logs')) {
            return 0;
        }

        return (int) HubSpotSyncLog::query()
            ->where('status', HubSpotSyncLog::STATUS_FAILED)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /**
     * HTTP requests do not boot the console kernel, so the shared schedule
     * is empty until the console routes are loaded. This only reads the
     * schedule. It does not run due tasks.
     */
    private function ensureConsoleScheduleLoaded(): void
    {
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        if (method_exists($kernel, 'bootstrap')) {
            $kernel->bootstrap();
        }
    }

    private function cadence(string $expression): string
    {
        $parts = preg_split('/\s+/', trim($expression)) ?: [];
        $minute = $parts[0] ?? '*';
        $hour = $parts[1] ?? '*';

        if ($minute === '*' && $hour === '*') {
            return 'every_minute';
        }

        if ($hour === '*') {
            return 'hourly';
        }

        return 'daily';
    }

    private function cadenceForCommand(string $command): string
    {
        if (str_starts_with($command, 'queue:work')) {
            return 'every_minute';
        }

        if (str_starts_with($command, 'email-logs:mark-stale-failed')) {
            return 'hourly';
        }

        return 'daily';
    }

    private function overdueAfterSeconds(string $cadence): int
    {
        return match ($cadence) {
            'every_minute' => (int) config('monitoring.overdue.every_minute_seconds', 180),
            'hourly' => (int) config('monitoring.overdue.hourly_minutes', 90) * 60,
            default => (int) config('monitoring.overdue.daily_hours', 26) * 3600,
        };
    }
}
