<?php

namespace App\Services\Monitoring;

use App\Models\SchedulerHeartbeat;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SchedulerHeartbeatRecorder
{
    public function markStarted(): void
    {
        $this->write(function (SchedulerHeartbeat $row): void {
            $row->last_started_at = now();
            $row->host = $this->host();
        });
    }

    public function markFinished(): void
    {
        $this->write(function (SchedulerHeartbeat $row): void {
            $row->last_finished_at = now();
            if ($row->host === null || $row->host === '') {
                $row->host = $this->host();
            }
        });
    }

    private function write(callable $mutate): void
    {
        try {
            if (! Schema::hasTable('scheduler_heartbeats')) {
                return;
            }

            $row = SchedulerHeartbeat::query()->orderBy('id')->first() ?? new SchedulerHeartbeat;
            $mutate($row);
            $row->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function host(): string
    {
        $host = gethostname();
        if (! is_string($host) || $host === '') {
            $host = php_uname('n');
        }

        return substr($host, 0, 255);
    }
}
