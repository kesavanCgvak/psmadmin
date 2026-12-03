<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\RentalJobProduct;
use App\Models\RentalJobComment;
use App\Models\User;

class SupplyJob extends Model
{
    use HasFactory;

    protected $fillable = [
        'rental_job_id',
        'provider_id',
        'status',
        'flex_sales_quote_id',
        'flex_sales_quote_number',
        'flex_sync_status',
        'rentman_project_request_id',
        'rentman_project_request_displayname',
        'rentman_sync_status',
        'hirehop_job_id',
        'hirehop_client_id',
        'hirehop_sync_status',
        'hirehop_sync_error',
        'hirehop_last_sync_attempt_at',
        'hirehop_synced_at',
        'hirehop_products_synced',
        'hirehop_products_missing',
        'is_similar_request',
        'quote_price',
        'notes',
        'packing_date',
        'delivery_date',
        'return_date',
        'unpacking_date',
        'completed_at',
        'accepted_price',
        'handshake_status',
        'cancelled_by',
        'fulfilled_quantity',
    ];

    protected $casts = [
        'is_similar_request' => 'boolean',
        'completed_at' => 'datetime',
        'packing_date' => 'date',
        'delivery_date' => 'date',
        'return_date' => 'date',
        'unpacking_date' => 'date',
        'hirehop_last_sync_attempt_at' => 'datetime',
        'hirehop_synced_at' => 'datetime',
        'hirehop_products_synced' => 'array',
        'hirehop_products_missing' => 'array',
    ];

    public function rentalJob()
    {
        return $this->belongsTo(RentalJob::class, 'rental_job_id');
    }

    public function provider()
    {
        return $this->belongsTo(Company::class, 'provider_id');
    }

    public function providerCompany()
    {
        return $this->belongsTo(Company::class, 'provider_id');
    }

    public function products()
    {
        return $this->hasMany(SupplyJobProduct::class);
    }

    public function offers()
    {
        return $this->hasMany(JobOffer::class, 'rental_job_id');
    }

    public function supplyJobOffers()
    {
        return $this->hasMany(JobOffer::class, 'supply_job_id', 'id');
    }


    public function comments()
    {
        return $this->hasMany(RentalJobComment::class);
    }

    /** Rating for this supply job only (one per provider). */
    public function jobRating()
    {
        return $this->hasOne(JobRating::class, 'supply_job_id');
    }

    public function ratingReply()
    {
        return $this->hasOne(JobRatingReply::class, 'supply_job_id');
    }

    public function completionReminders()
    {
        return $this->hasMany(SupplyJobCompletionReminder::class, 'supply_job_id');
    }

    public function ratingReminders()
    {
        return $this->hasMany(SupplyJobRatingReminder::class, 'supply_job_id');
    }

    /** Provider's rating of the renter for this supply job (one per supply job). */
    public function renterRating()
    {
        return $this->hasOne(RenterRating::class, 'supply_job_id');
    }

    public function cancelledByUser()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

}

