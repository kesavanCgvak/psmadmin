<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HireHopIntegrationLog extends Model
{
    public const STATUS_SUCCESS = 'SUCCESS';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_SKIPPED = 'SKIPPED';

    public const STATUS_PROCESSING = 'PROCESSING';

    public const ACTION_CHECK_INTEGRATION = 'CHECK_INTEGRATION';

    public const ACTION_SEARCH_CONTACT = 'SEARCH_CONTACT';

    public const ACTION_CREATE_CONTACT = 'CREATE_CONTACT';

    public const ACTION_CREATE_JOB = 'CREATE_JOB';

    public const ACTION_ADD_PRODUCT_TO_JOB = 'ADD_PRODUCT_TO_JOB';

    public const ACTION_PRODUCT_NOT_MAPPED = 'PRODUCT_NOT_MAPPED';

    public const ACTION_CREATE_STOCK = 'CREATE_STOCK';

    public const ACTION_CREATE_NOTE_PRIVATE_MESSAGE = 'CREATE_NOTE_PRIVATE_MESSAGE';

    public const ACTION_CREATE_NOTE_OFFER_REQUIREMENTS = 'CREATE_NOTE_OFFER_REQUIREMENTS';

    public const ACTION_API_ERROR = 'API_ERROR';

    public $timestamps = false;

    protected $table = 'hirehop_integration_logs';

    protected $fillable = [
        'rental_request_id',
        'provider_id',
        'supply_job_id',
        'action',
        'status',
        'request_url',
        'request_payload',
        'response_payload',
        'error_message',
        'hirehop_job_id',
        'hirehop_stock_id',
        'created_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if ($model->created_at === null) {
                $model->created_at = now();
            }
        });
    }

    public function rentalRequest(): BelongsTo
    {
        return $this->belongsTo(RentalJob::class, 'rental_request_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'provider_id');
    }

    public function supplyJob(): BelongsTo
    {
        return $this->belongsTo(SupplyJob::class, 'supply_job_id');
    }
}
