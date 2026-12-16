<?php

namespace App\Services\Monitoring;

use App\Models\ScheduledTaskRun;
use App\Services\HubSpotService;
use App\Support\ScheduledCommandName;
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

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->safely(function () use ($event): void {
            $run = ScheduledTaskRun::query()->create([
                'command' => ScheduledCommandName::fromEvent($event->task),
                'status' => ScheduledTaskRun::STATUS_STARTED,
                'started_at' => now(),
            ]);
            $this->openRuns[spl_object_id($event->task)] = $run->id;
        });
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $this->safely(function () use ($event): void {
            $durationMs = (int) round($event->runtime * 1000);
            $command = ScheduledCommandName::fromEvent($event->task);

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
            $failed = $exitCode !== null && (int) $exitCode !== 0;

            $this->complete($event->task, [
                'command' => $command,
                'status' => $failed ? ScheduledTaskRun::STATUS_FAILED : ScheduledTaskRun::STATUS_SUCCESS,
                'finished_at' => now(),
                'duration_ms' => $durationMs,
                'exit_code' => $exitCode === null ? null : (int) $exitCode,
                'error_message' => $failed ? 'Scheduled command exited with code '.$exitCode.'.' : null,
                'output' => $failed ? null : $this->outputFor($command),
            ]);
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

            $this->complete($event->task, [
                'command' => ScheduledCommandName::fromEvent($event->task),
                'status' => ScheduledTaskRun::STATUS_FAILED,
                'finished_at' => now(),
                'exit_code' => $event->task->exitCode === null ? null : (int) $event->task->exitCode,
                'error_message' => $this->errorText($event->exception->getMessage()),
            ]);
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
        $id = $this->openRuns[$key] ?? null;
        unset($this->openRuns[$key]);

        if ($id !== null) {
            ScheduledTaskRun::query()->whereKey($id)->update($attributes);

            return;
        }

        ScheduledTaskRun::query()->create(array_merge([
            'started_at' => now(),
        ], $attributes));
    }

    private function openRun(Event $task): ?ScheduledTaskRun
    {
        $id = $this->openRuns[spl_object_id($task)] ?? null;
        if ($id === null) {
            return null;
        }

        return ScheduledTaskRun::query()->find($id);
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
