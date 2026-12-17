<?php

namespace App\Services\Monitoring;

use App\Models\ScheduledTaskRun;
use App\Support\ScheduledTaskCatalog;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class QueueWorkerRunMetrics
{
    private static int $processed = 0;

    private static int $failed = 0;

    private static ?int $runId = null;

    private static bool $lookedUp = false;

    public function processed(JobProcessed $event): void
    {
        unset($event);
        $this->recordProcessed();
    }

    public function failed(JobFailed $event): void
    {
        unset($event);
        $this->recordFailed();
    }

    public function stopping(WorkerStopping $event): void
    {
        unset($event);
        $this->write();
    }

    public function recordProcessed(): void
    {
        if (! $this->isQueueWorkerProcess()) {
            return;
        }

        self::$processed++;
        $this->write();
    }

    public function recordFailed(): void
    {
        if (! $this->isQueueWorkerProcess()) {
            return;
        }

        self::$failed++;
        $this->write();
    }

    public static function resetState(): void
    {
        self::$processed = 0;
        self::$failed = 0;
        self::$runId = null;
        self::$lookedUp = false;
    }

    private function write(): void
    {
        if (! $this->isQueueWorkerProcess()) {
            return;
        }

        try {
            $runId = $this->runId();
            if ($runId === null) {
                return;
            }

            $queue = $this->queueName();
            $pending = null;
            if (Schema::hasTable('jobs')) {
                $names = array_values(array_filter(explode(',', $queue)));
                $pending = (int) DB::table('jobs')->whereIn('queue', $names === [] ? [$queue] : $names)->count();
            }

            $outcome = self::$failed > 0
                ? ScheduledTaskRun::STATUS_PARTIAL
                : ScheduledTaskRun::STATUS_SUCCESS;

            $run = ScheduledTaskRun::query()->find($runId);
            if (! $run || $run->status !== ScheduledTaskRun::STATUS_STARTED) {
                return;
            }

            $run->update([
                'metrics' => ScheduledTaskCatalog::stamp([
                    'jobs_processed' => self::$processed,
                    'jobs_failed' => self::$failed,
                    'pending_jobs_remaining' => $pending,
                    'queue' => $queue,
                    '_outcome' => $outcome,
                ], (string) $run->command),
                'summary' => self::summary(self::$processed, self::$failed, $pending, $queue),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function summary(int $processed, int $failed, ?int $pending, string $queue): string
    {
        $pendingText = $pending === null ? 'unknown' : (string) $pending;

        return "Queue {$queue}. Processed {$processed} jobs successfully, {$failed} failed. Pending jobs remaining: {$pendingText}.";
    }

    private function runId(): ?int
    {
        if (self::$lookedUp) {
            return self::$runId;
        }

        self::$lookedUp = true;

        try {
            if (! Schema::hasTable('scheduled_task_runs') || ! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
                return null;
            }

            self::$runId = ScheduledTaskRun::query()
                ->where('status', ScheduledTaskRun::STATUS_STARTED)
                ->where('command', 'like', 'queue:work%')
                ->where('started_at', '>=', now()->subMinutes(3))
                ->orderByDesc('id')
                ->value('id');
        } catch (Throwable $e) {
            report($e);
            self::$runId = null;
        }

        return self::$runId === null ? null : (int) self::$runId;
    }

    private function isQueueWorkerProcess(): bool
    {
        foreach ($_SERVER['argv'] ?? [] as $argument) {
            $argument = (string) $argument;
            if ($argument === 'queue:work' || str_ends_with($argument, 'queue:work')) {
                return true;
            }
        }

        return false;
    }

    private function queueName(): string
    {
        foreach ($_SERVER['argv'] ?? [] as $argument) {
            $argument = (string) $argument;
            if (str_starts_with($argument, '--queue=')) {
                $name = substr($argument, 8);

                return $name !== '' ? $name : 'default';
            }
        }

        return 'default';
    }
}
