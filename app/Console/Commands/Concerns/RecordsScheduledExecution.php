<?php

namespace App\Console\Commands\Concerns;

use App\Models\ScheduledTaskRun;
use App\Support\ExecutionErrorSanitizer;
use App\Support\ScheduledTaskExecutionReport;
use Throwable;

trait RecordsScheduledExecution
{
    /**
     * @param  callable(ScheduledTaskExecutionReport): int  $callback
     */
    protected function recordScheduledExecution(callable $callback): int
    {
        $startedAt = microtime(true);
        $report = new ScheduledTaskExecutionReport;

        try {
            return $callback($report);
        } catch (Throwable $e) {
            $report->outcome = ScheduledTaskRun::STATUS_FAILED;
            $report->addError($e->getMessage());
            if ($report->summary === null || $report->summary === '') {
                $report->summary = 'The command stopped because of an error. Counts below are what finished before the error.';
            }
            $report->error = ExecutionErrorSanitizer::clean($e->getMessage());
            if ($report->errors !== []) {
                $report->error = implode("\n", $report->errors);
            }

            throw $e;
        } finally {
            try {
                $report->publish($this->scheduledCommandLabel(), $startedAt);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    protected function scheduledCommandLabel(): string
    {
        return $this->getName();
    }
}
