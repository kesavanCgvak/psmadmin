<?php

namespace App\Services\Monitoring;

use App\Models\ScheduledTaskRun;
use App\Services\HubSpotService;
use App\Support\ScheduledCommandName;
use App\Support\ScheduledTaskCatalog;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ScheduledTaskMonitor
{
    /** @var array<int, int> */
    private array $openRuns = [];

    /** @var array<int, int> */
    private array $runIds = [];

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->safely(function () use ($event): void {
            $run = ScheduledTaskRun::query()->create([
                'command' => ScheduledCommandName::fromEvent($event->task),
                'status' => ScheduledTaskRun::STATUS_STARTED,
                'started_at' => now(),
            ]);
            $this->remember($event->task, $run->id);
        });
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $this->safely(function () use ($event): void {
            $durationMs = (int) round($event->runtime * 1000);
            $command = ScheduledCommandName::fromEvent($event->task);
            $recorded = $this->openRun($event->task);

            if ($this->skippedForOverlap($event->task)) {
                $this->complete($event->task, [
                    'command' => $command,
                    'status' => ScheduledTaskRun::STATUS_SKIPPED,
                    'finished_at' => now(),
                    'duration_ms' => $durationMs,
                    'exit_code' => null,
                    'error_message' => 'Skipped because an overlapping run still holds the lock.',
                    'output' => null,
                ]);

                return;
            }

            $exitCode = $event->task->exitCode;
            $exitFailed = $exitCode !== null && (int) $exitCode !== 0;
            [$metrics, $outcome] = $this->metricsFrom($recorded);
            [$metrics, $summary] = $this->queuePresentation($command, $metrics, $recorded?->summary, $durationMs);
            if ($summary === null) {
                $summary = $recorded?->summary;
            }

            $status = ScheduledTaskRun::STATUS_SUCCESS;
            if ($exitFailed || $outcome === ScheduledTaskRun::STATUS_FAILED) {
                $status = ScheduledTaskRun::STATUS_FAILED;
            } elseif ($outcome === ScheduledTaskRun::STATUS_PARTIAL) {
                $status = ScheduledTaskRun::STATUS_PARTIAL;
            } elseif ($outcome === ScheduledTaskRun::STATUS_SKIPPED) {
                $status = ScheduledTaskRun::STATUS_SKIPPED;
            }

            if (! $exitFailed && str_starts_with($command, 'queue:work') && (int) ($metrics['jobs_failed'] ?? 0) > 0) {
                $status = ScheduledTaskRun::STATUS_PARTIAL;
            }

            $error = $recorded?->error_message;
            if ($status === ScheduledTaskRun::STATUS_SUCCESS) {
                $error = null;
            } elseif (($error === null || $error === '') && $exitFailed) {
                $error = 'Scheduled command exited with code '.$exitCode.'.';
            }

            $this->complete($event->task, $this->withMetrics([
                'command' => $command,
                'status' => $status,
                'finished_at' => now(),
                'duration_ms' => $durationMs,
                'exit_code' => $exitCode === null ? null : (int) $exitCode,
                'error_message' => $error,
                'output' => $this->outputFor($command),
            ], $metrics, $summary));
        });
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $this->safely(function () use ($event): void {
            $run = $this->openRun($event->task);
            if ($run && $run->status === ScheduledTaskRun::STATUS_SKIPPED) {
                return;
            }

            if ($this->skippedForOverlap($event->task)) {
                $this->complete($event->task, [
                    'command' => ScheduledCommandName::fromEvent($event->task),
                    'status' => ScheduledTaskRun::STATUS_SKIPPED,
                    'finished_at' => now(),
                    'error_message' => 'Skipped because an overlapping run still holds the lock.',
                ]);

                return;
            }

            $recorded = $this->openRun($event->task);
            $message = $this->errorText($event->exception->getMessage());
            $generic = str_contains($message, 'failed with exit code');
            $error = ($generic && filled($recorded?->error_message))
                ? $recorded->error_message
                : $message;
            [$metrics, $outcome] = $this->metricsFrom($recorded);
            unset($outcome);

            $this->complete($event->task, $this->withMetrics([
                'command' => ScheduledCommandName::fromEvent($event->task),
                'status' => ScheduledTaskRun::STATUS_FAILED,
                'finished_at' => $recorded?->finished_at ?? now(),
                'exit_code' => $event->task->exitCode === null ? null : (int) $event->task->exitCode,
                'error_message' => $error,
            ], $metrics, $recorded?->summary));
        });
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->safely(function () use ($event): void {
            $overlap = $event->task->withoutOverlapping && $event->task->mutex->exists($event->task);

            ScheduledTaskRun::query()->create([
                'command' => ScheduledCommandName::fromEvent($event->task),
                'status' => ScheduledTaskRun::STATUS_SKIPPED,
                'started_at' => now(),
                'finished_at' => now(),
                'duration_ms' => 0,
                'error_message' => $overlap
                    ? 'Skipped because an overlapping run still holds the lock.'
                    : 'Skipped because a schedule filter rejected the task.',
            ]);
        });
    }

    private function skippedForOverlap(Event $task): bool
    {
        return $task->withoutOverlapping && $task->exitCode === null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function complete(Event $task, array $attributes): void
    {
        $key = spl_object_id($task);
        $id = $this->openRuns[$key] ?? $this->runIds[$key] ?? null;
        unset($this->openRuns[$key]);

        if ($id !== null) {
            $run = ScheduledTaskRun::query()->find($id);
            if ($run) {
                $run->fill($attributes)->save();

                return;
            }
        }

        ScheduledTaskRun::query()->create(array_merge([
            'started_at' => now(),
        ], $attributes));
    }

    private function remember(Event $task, int $id): void
    {
        $key = spl_object_id($task);
        $this->openRuns[$key] = $id;
        $this->runIds[$key] = $id;
    }

    private function openRun(Event $task): ?ScheduledTaskRun
    {
        $key = spl_object_id($task);
        $id = $this->openRuns[$key] ?? $this->runIds[$key] ?? null;
        if ($id === null) {
            return null;
        }

        return ScheduledTaskRun::query()->find($id);
    }

    /**
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function metricsFrom(?ScheduledTaskRun $run): array
    {
        if (! $run || ! is_array($run->metrics)) {
            return [null, null];
        }

        $metrics = $run->metrics;
        $outcome = isset($metrics['_outcome']) ? (string) $metrics['_outcome'] : null;
        unset($metrics['_outcome']);

        return [$metrics, $outcome];
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function queuePresentation(string $command, ?array $metrics, ?string $summary, int $durationMs): array
    {
        if (! str_starts_with($command, 'queue:work')) {
            return [$metrics, $summary];
        }

        $queue = 'default';
        if (preg_match('/--queue=([^\s]+)/', $command, $matches) === 1) {
            $queue = $matches[1];
        }

        $pending = null;
        try {
            if (Schema::hasTable('jobs')) {
                $names = array_values(array_filter(explode(',', $queue)));
                $pending = (int) DB::table('jobs')->whereIn('queue', $names === [] ? [$queue] : $names)->count();
            }
        } catch (Throwable $e) {
            report($e);
        }

        $processed = (int) ($metrics['jobs_processed'] ?? 0);
        $failed = (int) ($metrics['jobs_failed'] ?? 0);
        $metrics = [
            'jobs_processed' => $processed,
            'jobs_failed' => $failed,
            'pending_jobs_remaining' => $pending,
            'queue' => $queue,
            'duration_ms' => $durationMs,
        ];

        return [$metrics, QueueWorkerRunMetrics::summary($processed, $failed, $pending, $queue)];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $metrics
     * @return array<string, mixed>
     */
    private function withMetrics(array $attributes, ?array $metrics, ?string $summary): array
    {
        if (! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
            return $attributes;
        }

        if ($metrics !== null) {
            $attributes['metrics'] = ScheduledTaskCatalog::stamp($metrics, (string) ($attributes['command'] ?? ''));
        }
        if ($summary !== null && Schema::hasColumn('scheduled_task_runs', 'summary')) {
            $attributes['summary'] = $summary;
        }

        return $attributes;
    }

    private function outputFor(string $command): ?string
    {
        if (! str_starts_with($command, 'queue:work')) {
            return null;
        }

        $pending = null;
        if (Schema::hasTable('jobs')) {
            $pending = (int) DB::table('jobs')->count();
        }

        $text = 'Queue worker process finished. A successful worker exit does not mean every queued job succeeded. Job results are on failed_jobs, sms_logs, and hubspot_sync_logs.';
        if ($pending !== null) {
            $text .= ' Pending jobs after this run: '.$pending.'.';
        }

        return $text;
    }

    private function errorText(string $message): string
    {
        return substr(HubSpotService::sanitize($message), 0, 2000);
    }

    private function safely(callable $callback): void
    {
        try {
            if (! Schema::hasTable('scheduled_task_runs')) {
                return;
            }

            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
