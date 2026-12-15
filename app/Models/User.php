<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\CustomEmailVerification;
use App\Notifications\CustomResetPassword;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'account_type',
        'username',
        'email',
        'password',
        'role',
        'company_id',
        'is_company_default_contact',
        'is_admin',
        'email_verified',
        'email_verified_at',
        'is_blocked',
        'token',
        'stripe_customer_id',
        'subscription_status',
        'subscription_ends_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'hubspot_contact_id',
        'hubspot_sync_status',
        'hubspot_synced_at',
        'hubspot_sync_error',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'subscription_ends_at' => 'datetime',
            'hubspot_synced_at' => 'datetime',
        ];
    }

    public function profile()
    {
        return $this->hasOne(UserProfile::class);
    }

    public function authEvents()
    {
        return $this->hasMany(UserAuthEvent::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new CustomResetPassword($token));
    }

    /**
     * Send the email verification notification.
     *
     * @return void
     */
    public function sendEmailVerificationNotification()
    {
        $userEmail = $this->getEmailForVerification();
        $userName = $this->profile ? $this->profile->full_name : $this->username;

        // Log the email verification notification trigger
        Log::info('Email verification notification triggered', [
            'user_id' => $this->getKey(),
            'user_email' => $userEmail,
            'user_name' => $userName,
            'account_type' => $this->account_type,
            'company_id' => $this->company_id,
            'timestamp' => now()->toISOString(),
        ]);

        try {
            $this->notify(new CustomEmailVerification);

            // Log successful notification dispatch
            Log::info('Email verification notification dispatched successfully', [
                'user_id' => $this->getKey(),
                'user_email' => $userEmail,
                'user_name' => $userName,
            ]);

        } catch (\Exception $e) {
            // Log error in notification dispatch
            Log::error('Failed to dispatch email verification notification', [
                'user_id' => $this->getKey(),
                'user_email' => $userEmail,
                'user_name' => $userName,
                'error' => $e->getMessage(),
                'error_trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Get the name of the unique identifier for the user.
     *
     * @return string
     */
    public function getAuthIdentifierName()
    {
        return 'id';
    }

    /**
     * Get the user's display name for Filament.
     */
    public function getName(): string
    {
        // Ensure we always return a string
        $name = $this->username ?? 'User '.($this->id ?? 'Unknown');

        return (string) $name;
    }

    /**
     * Preferred email: from profile; fallback to users.email for backward compatibility.
     */
    public function getPreferredEmailAttribute(): ?string
    {
        return $this->profile?->email ?: $this->attributes['email'] ?? null;
    }

    /**
     * Get the username, ensuring it's never null.
     */
    public function getUsername(): string
    {
        return $this->username ?? 'user_'.$this->id;
    }

    /**
     * Get the email address that should be used for verification.
     *
     * @return string
     */
    public function getEmailForVerification()
    {
        return $this->preferred_email;
    }

    public function rentalJobs()
    {
        return $this->hasMany(RentalJob::class); // Jobs created by this user
    }

    public function supplyJobs()
    {
        return $this->hasMany(SupplyJob::class, 'provider_id'); // Jobs where user is provider
    }

    public function comments()
    {
        return $this->hasMany(RentalJobComment::class, 'sender_id');
    }

    public function chatUserStates()
    {
        return $this->hasMany(ChatConversationUserState::class);
    }

    public function chatUserSetting()
    {
        return $this->hasOne(ChatUserSetting::class);
    }

    public function routeNotificationForMail(): ?string
    {
        $email = trim((string) ($this->preferred_email ?: ''));

        return $email !== '' ? $email : null;
    }

    public function sentChatMessages()
    {
        return $this->hasMany(ChatMessage::class, 'sender_user_id');
    }

    public function subscription()
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Get the effective subscription for this user
     * For provider company users: returns company subscription
     * For regular users: returns individual subscription
     */
    public function getEffectiveSubscription()
    {
        // If user belongs to provider company, use company subscription
        if ($this->company &&
            $this->company->account_type === 'provider' &&
            $this->company->subscription) {
            return $this->company->subscription;
        }

        // Otherwise, use individual subscription (for regular users)
        return $this->subscription;
    }

    public function hasActiveSubscription(): bool
    {
        $subscription = $this->getEffectiveSubscription();

        return $subscription && $subscription->isActive();
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key-value array, containing any custom claims to be added to JWT.
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * Get the user's display description for AdminLTE.
     *
     * @return string|null
     */
    public function adminlte_desc()
    {
        return $this->role ?? 'User';
    }

    /**
     * Get the user's profile URL for AdminLTE.
     *
     * @return string
     */
    public function adminlte_profile_url()
    {
        return route('profile.edit');
    }

    public function getAccountTypeAttribute()
    {
        return $this->company->account_type ?? null;
    }
}
