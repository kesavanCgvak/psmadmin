<?php

namespace App\Jobs;

use App\Exceptions\HubSpotSyncException;
use App\Models\User;
use App\Services\HubSpotService;
use App\Services\HubSpotSyncLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SyncUserToHubSpot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /**
     * Stay below the database queue retry_after (90s) while allowing
     * a search plus a create or update.
     */
    public int $timeout = 70;

    public int $userId;

    public ?string $correlationId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $userId, ?string $correlationId = null)
    {
        $this->userId = $userId;
        $this->correlationId = $correlationId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 60, 180, 600];
    }

    /**
     * Execute the job.
     */
    public function handle(HubSpotService $hubSpotService): void
    {
        $started = microtime(true);
        $correlationId = $this->correlationId ?: (string) Str::uuid();
        $context = [
            'correlation_id' => $correlationId,
            'user_id' => $this->userId,
            'retry_attempt' => $this->attempts(),
            'timestamp' => now()->toIso8601String(),
        ];

        $user = User::with(['profile', 'company'])->find($this->userId);
        if (! $user) {
            Log::warning('HubSpot contact creation skipped: user not found.', array_merge($context, [
                'final_status' => 'skipped_user_not_found',
            ]));
            $this->trace(function (HubSpotSyncLogger $logger) use ($correlationId): void {
                $logger->started($this->userId, null, $correlationId, $this->attempts());
                $logger->skipped($this->userId, null, $correlationId, $this->attempts(), 'User not found.');
            });

            return;
        }

        $this->trace(fn (HubSpotSyncLogger $logger) => $logger->started(
            $user->id,
            $user->company_id,
            $correlationId,
            $this->attempts(),
        ));

        $context = array_merge($context, [
            'company_id' => $user->company_id,
            'email' => $user->preferred_email ?? $user->email,
            'account_type' => $user->account_type,
        ]);

        if (! $user->email_verified) {
            $this->mark($user, 'skipped', 'User is not email-verified.');
            Log::info('HubSpot contact creation skipped: user not email-verified.', array_merge($context, [
                'final_status' => 'skipped_not_verified',
            ]));
            $this->trace(fn (HubSpotSyncLogger $logger) => $logger->skipped(
                $user->id,
                $user->company_id,
                $correlationId,
                $this->attempts(),
                'User is not email-verified.',
            ));

            return;
        }

        $email = trim((string) ($user->preferred_email ?? ''));
        if ($email === '') {
            $this->mark($user, 'skipped', 'User has no email.');
            Log::warning('HubSpot contact creation skipped: user has no email.', array_merge($context, [
                'final_status' => 'skipped_no_email',
            ]));
            $this->trace(fn (HubSpotSyncLogger $logger) => $logger->skipped(
                $user->id,
                $user->company_id,
                $correlationId,
                $this->attempts(),
                'User has no email.',
            ));

            return;
        }

        $context['email'] = $email;

        if (! $hubSpotService->isConfigured()) {
            $this->mark($user, 'failed', 'HubSpot access token is not configured.');
            Log::error('HubSpot API request failed.', array_merge($context, [
                'status' => 0,
                'error' => 'HubSpot access token is not configured.',
                'duration_ms' => $this->durationMs($started),
                'final_status' => 'failed_not_configured',
            ]));
            $this->trace(fn (HubSpotSyncLogger $logger) => $logger->failed(
                $user->id,
                $user->company_id,
                $correlationId,
                $this->attempts(),
                0,
                'HubSpot access token is not configured.',
                null,
            ));

            return;
        }

        try {
            $result = $hubSpotService->upsertContact(
                $email,
                $this->contactProperties($user, $email),
                $user->hubspot_contact_id,
                $context
            );
        } catch (HubSpotSyncException $e) {
            $this->handleSyncFailure($user, $e, $context, $started);

            return;
        }

        $this->mark($user, 'synced', null, $result['id']);

        Log::info(
            $result['reused']
                ? 'Existing contact found and updated/reused.'
                : 'HubSpot contact successfully created.',
            array_merge($context, [
                'hubspot_contact_id' => $result['id'],
                'duration_ms' => $this->durationMs($started),
                'final_status' => $result['reused'] ? 'reused' : 'created',
            ])
        );
        $this->trace(fn (HubSpotSyncLogger $logger) => $logger->succeeded(
            $user->id,
            $user->company_id,
            $correlationId,
            $this->attempts(),
            $result['id'],
            $this->durationMs($started),
        ));
    }

    public function failed(Throwable $e): void
    {
        $user = User::find($this->userId);
        if (! $user || $user->hubspot_sync_status === 'synced') {
            return;
        }

        $this->mark($user, 'failed', HubSpotService::sanitize($e->getMessage()));

        Log::error('HubSpot API request failed.', [
            'correlation_id' => $this->correlationId,
            'user_id' => $this->userId,
            'company_id' => $user->company_id,
            'email' => $user->preferred_email ?? $user->email,
            'error' => HubSpotService::sanitize($e->getMessage()),
            'exception_class' => $e::class,
            'retry_attempt' => $this->attempts(),
            'final_status' => 'failed',
        ]);
        $this->trace(fn (HubSpotSyncLogger $logger) => $logger->finalFailure(
            $user->id,
            $user->company_id,
            $this->correlationId,
            $this->attempts(),
            $e->getMessage(),
        ));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function handleSyncFailure(User $user, HubSpotSyncException $e, array $context, float $started): void
    {
        $error = HubSpotService::sanitize($e->getMessage());
        $attempt = $this->attempts();

        if ($e->retryable && $attempt < $this->tries) {
            $this->mark($user, 'retrying', $error);
            $delays = $this->backoff();
            $delay = $delays[min($attempt - 1, count($delays) - 1)] ?? 600;

            Log::warning('HubSpot synchronization requires retry.', array_merge($context, [
                'status' => $e->status,
                'error' => $error,
                'hubspot_contact_id' => $e->contactId,
                'retry_attempt' => $attempt,
                'retry_delay_seconds' => $delay,
                'duration_ms' => $this->durationMs($started),
                'final_status' => 'retrying',
            ]));
            $this->trace(fn (HubSpotSyncLogger $logger) => $logger->retrying(
                $user->id,
                $user->company_id,
                $context['correlation_id'] ?? null,
                $attempt,
                $e->status,
                $error,
                $e->contactId,
            ));

            $this->release($delay);

            return;
        }

        $this->mark($user, 'failed', $error);
        Log::error('HubSpot API request failed.', array_merge($context, [
            'status' => $e->status,
            'error' => $error,
            'hubspot_contact_id' => $e->contactId,
            'retry_attempt' => $attempt,
            'duration_ms' => $this->durationMs($started),
            'final_status' => 'failed',
        ]));
        $this->trace(fn (HubSpotSyncLogger $logger) => $logger->failed(
            $user->id,
            $user->company_id,
            $context['correlation_id'] ?? null,
            $attempt,
            $e->status,
            $error,
            $e->contactId,
        ));
    }

    private function trace(callable $callback): void
    {
        try {
            $callback(app(HubSpotSyncLogger::class));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function mark(User $user, string $status, ?string $error = null, ?string $contactId = null): void
    {
        if ($contactId !== null) {
            $user->hubspot_contact_id = $contactId;
        }
        $user->hubspot_sync_status = $status;
        $user->hubspot_sync_error = $error === null ? null : HubSpotService::sanitize($error);
        $user->hubspot_synced_at = $status === 'synced' ? now() : $user->hubspot_synced_at;
        $user->save();
    }

    /**
     * @return array<string, string>
     */
    private function contactProperties(User $user, string $email): array
    {
        $configProps = Config::get('hubspot.properties', []);
        $profile = $user->profile;
        $firstName = $profile ? trim((string) $profile->getRawOriginal('first_name')) : '';
        $lastName = $profile ? trim((string) $profile->getRawOriginal('last_name')) : '';

        if ($firstName === '' && $lastName === '') {
            $fullName = trim((string) ($profile?->getRawOriginal('full_name') ?? $user->username ?? ''));
            if ($fullName !== '') {
                $parts = preg_split('/\s+/', $fullName, 2) ?: [];
                $firstName = trim((string) ($parts[0] ?? ''));
                $lastName = trim((string) ($parts[1] ?? ''));
            }
        }

        $properties = [
            $configProps['email'] ?? 'email' => $email,
        ];

        if ($firstName !== '' && ! empty($configProps['firstname'])) {
            $properties[$configProps['firstname']] = $firstName;
        }

        if ($lastName !== '' && ! empty($configProps['lastname'])) {
            $properties[$configProps['lastname']] = $lastName;
        }

        $phone = trim((string) ($profile?->mobile ?? ''));
        if ($phone !== '' && ! empty($configProps['phone'])) {
            $properties[$configProps['phone']] = $phone;
        }

        $userType = $this->hubSpotContactType($user->account_type ?? $user->company?->account_type);
        if ($userType !== null && ! empty($configProps['user_type'])) {
            $properties[$configProps['user_type']] = $userType;
        }

        $legalBasisProperty = Config::get('hubspot.legal_basis.property', 'hs_legal_basis');
        $legalBasisValue = Config::get('hubspot.legal_basis.value');
        if (! empty($legalBasisProperty) && ! empty($legalBasisValue)) {
            $properties[$legalBasisProperty] = $legalBasisValue;
        }

        return $properties;
    }

    /**
     * HubSpot's contact_type enumeration accepts "Provider" and "User".
     * Registration stores the lowercase account type.
     */
    private function hubSpotContactType(mixed $accountType): ?string
    {
        $normalized = strtolower(trim((string) $accountType));

        return match ($normalized) {
            'provider' => 'Provider',
            'user' => 'User',
            '' => null,
            default => trim((string) $accountType),
        };
    }

    private function durationMs(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
