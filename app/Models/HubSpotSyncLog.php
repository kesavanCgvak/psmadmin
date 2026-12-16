<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HubSpotSyncLog extends Model
{
    protected $table = 'hubspot_sync_logs';

    public const UPDATED_AT = null;

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_STARTED = 'started';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_RETRYING = 'retrying';

    public const STATUS_SKIPPED = 'skipped';

    public const OPERATION_UPSERT = 'upsert';

    public const OPERATION_SEARCH = 'search';

    public const OPERATION_CREATE = 'create';

    public const OPERATION_UPDATE = 'update';

    protected $fillable = [
        'user_id',
        'company_id',
        'correlation_id',
        'operation',
        'status',
        'http_status',
        'hubspot_contact_id',
        'retry_attempt',
        'duration_ms',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'http_status' => 'integer',
            'retry_attempt' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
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
}
