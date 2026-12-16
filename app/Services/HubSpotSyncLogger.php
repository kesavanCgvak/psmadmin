<?php

namespace App\Services;

use App\Models\HubSpotSyncLog;
use App\Models\User;
use App\Services\HubSpotService;
use Illuminate\Support\Facades\Schema;
use Throwable;

class HubSpotSyncLogger
{
    private static ?bool $tableReady = null;

    public function requested(User $user, string $correlationId): void
    {
        if ($this->already($correlationId, HubSpotSyncLog::STATUS_REQUESTED, null)) {
            return;
        }

        $this->record([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_REQUESTED,
        ]);
    }

    public function started(int $userId, ?int $companyId, ?string $correlationId, int $attempt): void
    {
        if ($correlationId !== null && $this->already($correlationId, HubSpotSyncLog::STATUS_STARTED, $attempt)) {
            return;
        }

        $this->record([
            'user_id' => $userId,
            'company_id' => $companyId,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_STARTED,
            'retry_attempt' => $attempt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function apiAttempt(
        array $context,
        string $operation,
        string $status,
        ?int $httpStatus,
        ?string $contactId,
        ?int $durationMs,
        ?string $error,
    ): void {
        $mapped = match ($operation) {
            'contact_search' => HubSpotSyncLog::OPERATION_SEARCH,
            'contact_create' => HubSpotSyncLog::OPERATION_CREATE,
            'contact_update' => HubSpotSyncLog::OPERATION_UPDATE,
            default => $operation,
        };

        if (! in_array($mapped, [
            HubSpotSyncLog::OPERATION_SEARCH,
            HubSpotSyncLog::OPERATION_CREATE,
            HubSpotSyncLog::OPERATION_UPDATE,
        ], true)) {
            $mapped = HubSpotSyncLog::OPERATION_UPSERT;
        }

        $this->record([
            'user_id' => $context['user_id'] ?? null,
            'company_id' => $context['company_id'] ?? null,
            'correlation_id' => $context['correlation_id'] ?? null,
            'operation' => $mapped,
            'status' => $status,
            'http_status' => $httpStatus,
            'hubspot_contact_id' => $contactId,
            'retry_attempt' => $context['retry_attempt'] ?? null,
            'duration_ms' => $durationMs,
            'error_message' => $error,
        ]);
    }

    public function succeeded(int $userId, ?int $companyId, ?string $correlationId, int $attempt, ?string $contactId, int $durationMs): void
    {
        $this->record([
            'user_id' => $userId,
            'company_id' => $companyId,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_SUCCESS,
            'hubspot_contact_id' => $contactId,
            'retry_attempt' => $attempt,
            'duration_ms' => $durationMs,
        ]);
    }

    public function retrying(int $userId, ?int $companyId, ?string $correlationId, int $attempt, ?int $httpStatus, ?string $error, ?string $contactId): void
    {
        $this->record([
            'user_id' => $userId,
            'company_id' => $companyId,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_RETRYING,
            'http_status' => $httpStatus,
            'hubspot_contact_id' => $contactId,
            'retry_attempt' => $attempt,
            'error_message' => $error,
        ]);
    }

    public function failed(int $userId, ?int $companyId, ?string $correlationId, int $attempt, ?int $httpStatus, ?string $error, ?string $contactId): void
    {
        $this->record([
            'user_id' => $userId,
            'company_id' => $companyId,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_FAILED,
            'http_status' => $httpStatus,
            'hubspot_contact_id' => $contactId,
            'retry_attempt' => $attempt,
            'error_message' => $error,
        ]);
    }

    public function skipped(int $userId, ?int $companyId, ?string $correlationId, int $attempt, string $reason): void
    {
        $this->record([
            'user_id' => $userId,
            'company_id' => $companyId,
            'correlation_id' => $correlationId,
            'operation' => HubSpotSyncLog::OPERATION_UPSERT,
            'status' => HubSpotSyncLog::STATUS_SKIPPED,
            'retry_attempt' => $attempt,
            'error_message' => $reason,
        ]);
    }

    /**
     * Queue worker final failure. Skip when this attempt was already recorded.
     */
    public function finalFailure(int $userId, ?int $companyId, ?string $correlationId, int $attempt, string $error): void
    {
        if ($correlationId !== null && $this->already($correlationId, HubSpotSyncLog::STATUS_FAILED, $attempt)) {
            return;
        }

        $this->failed($userId, $companyId, $correlationId, $attempt, null, $error, null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): void
    {
        try {
            if (! $this->tableReady()) {
                return;
            }

            if (array_key_exists('error_message', $attributes)) {
                $attributes['error_message'] = $this->cleanError($attributes['error_message']);
            }

            if (isset($attributes['hubspot_contact_id'])) {
                $attributes['hubspot_contact_id'] = substr((string) $attributes['hubspot_contact_id'], 0, 64);
            }

            HubSpotSyncLog::query()->create($attributes);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function already(string $correlationId, string $status, ?int $attempt): bool
    {
        try {
            if (! $this->tableReady()) {
                return false;
            }

            $query = HubSpotSyncLog::query()
                ->where('correlation_id', $correlationId)
                ->where('status', $status);

            if ($attempt !== null) {
                $query->where('retry_attempt', $attempt);
            }

            return $query->exists();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function cleanError(mixed $error): ?string
    {
        if ($error === null || $error === '') {
            return null;
        }

        return substr(HubSpotService::sanitize((string) $error), 0, 2000);
    }

    private function tableReady(): bool
    {
        if (self::$tableReady === true) {
            return true;
        }

        try {
            self::$tableReady = Schema::hasTable('hubspot_sync_logs');
        } catch (Throwable) {
            self::$tableReady = false;
        }

        return self::$tableReady;
    }
}
