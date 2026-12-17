<?php

namespace App\Models;

use App\Support\ScheduledTaskMetrics;
use Illuminate\Database\Eloquent\Model;

class ScheduledTaskRun extends Model
{
    public const STATUS_STARTED = 'started';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_PARTIAL = 'partial_success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'command',
        'status',
        'started_at',
        'finished_at',
        'duration_ms',
        'exit_code',
        'error_message',
        'output',
        'summary',
        'metrics',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
            'exit_code' => 'integer',
            'metrics' => 'array',
        ];
    }

    public static function labelFor(?string $status): string
    {
        return match ($status) {
            self::STATUS_SUCCESS => 'Success',
            self::STATUS_PARTIAL => 'Partial success',
            self::STATUS_FAILED => 'Failed',
            self::STATUS_SKIPPED => 'Skipped',
            self::STATUS_STARTED => 'Started',
            default => ucfirst((string) $status),
        };
    }

    public function statusLabel(): string
    {
        return self::labelFor($this->status);
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_SUCCESS => 'success',
            self::STATUS_PARTIAL => 'warning',
            self::STATUS_FAILED => 'danger',
            self::STATUS_SKIPPED => 'secondary',
            self::STATUS_STARTED => 'info',
            default => 'secondary',
        };
    }

    /**
     * @return array{processed: ?int, successful: ?int, skipped: ?int, failed: ?int, eligible: ?int}
     */
    public function executionCounts(): array
    {
        return ScheduledTaskMetrics::counts($this->command, $this->metrics);
    }

    public function durationLabel(): string
    {
        if ($this->duration_ms === null) {
            return '—';
        }

        if ($this->duration_ms < 1000) {
            return $this->duration_ms.' ms';
        }

        return number_format($this->duration_ms / 1000, 2).' s';
    }

    public function isQueueWorker(): bool
    {
        return str_starts_with($this->command, 'queue:work');
    }
}
