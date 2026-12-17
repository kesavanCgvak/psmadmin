<?php

namespace App\Support;

use App\Models\ScheduledTaskRun;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ScheduledTaskExecutionReport
{
    /** @var array<string, mixed> */
    public array $metrics = [];

    /** @var list<string> */
    public array $errors = [];

    public ?string $summary = null;

    public ?string $error = null;

    public string $outcome = ScheduledTaskRun::STATUS_SUCCESS;

    public function addError(string $message): void
    {
        $clean = ExecutionErrorSanitizer::clean($message);
        if ($clean === '' || count($this->errors) >= 5) {
            return;
        }

        $this->errors[] = $clean;
        $this->error = implode("\n", $this->errors);
    }

    /**
     * Attach this report to the scheduler's open row, or store a finished row
     * when the command was run directly. Logging must not break the command.
     */
    public function publish(string $command, float $startedAt): void
    {
        try {
            if (! Schema::hasTable('scheduled_task_runs') || ! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
                return;
            }

            $metrics = ScheduledTaskCatalog::stamp($this->metrics, $command);
            unset($metrics['_outcome']);
            if ($this->errors !== []) {
                $metrics['errors'] = $this->errors;
            }

            $error = $this->error ?: ($this->errors !== [] ? implode("\n", $this->errors) : null);
            if ($error !== null) {
                $error = mb_substr($error, 0, 2000);
            }

            $open = ScheduledTaskRun::query()
                ->where('status', ScheduledTaskRun::STATUS_STARTED)
                ->where('started_at', '>=', now()->subMinutes(3))
                ->where(function ($query) use ($command): void {
                    $query->where('command', $command);
                    $base = strtok($command, ' ') ?: $command;
                    if ($base !== $command) {
                        $query->orWhere('command', 'like', $base.' %');
                    }
                })
                ->orderByDesc('id')
                ->first();

            if ($open) {
                $open->update([
                    'metrics' => $metrics + ['_outcome' => $this->outcome],
                    'summary' => $this->summary,
                    'error_message' => $error,
                ]);

                return;
            }

            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));

            ScheduledTaskRun::query()->create([
                'command' => $command,
                'status' => $this->outcome,
                'started_at' => now()->subMilliseconds($durationMs),
                'finished_at' => now(),
                'duration_ms' => $durationMs,
                'exit_code' => $this->outcome === ScheduledTaskRun::STATUS_FAILED ? 1 : 0,
                'error_message' => $error,
                'summary' => $this->summary,
                'metrics' => $metrics,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
