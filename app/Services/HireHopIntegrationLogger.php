<?php

namespace App\Services;

use App\Models\HireHopIntegrationLog;
use App\Support\HireHopIntegrationDebugLog;

/**
 * Persists hirehop_integration_logs rows and writes structured debug lines.
 */
class HireHopIntegrationLogger
{
    public function __construct(
        protected int $rentalRequestId,
        protected int $providerId,
        protected ?int $supplyJobId = null,
    ) {}

    public function log(
        string $action,
        string $status,
        ?string $requestUrl = null,
        mixed $requestPayload = null,
        mixed $responsePayload = null,
        ?string $errorMessage = null,
        ?string $hirehopJobId = null,
        ?string $hirehopStockId = null,
    ): void {
        $normalizedRequest = $this->normalizePayload($requestPayload);
        $normalizedResponse = $this->normalizePayload($responsePayload);

        HireHopIntegrationLog::query()->create([
            'rental_request_id' => $this->rentalRequestId,
            'provider_id' => $this->providerId,
            'supply_job_id' => $this->supplyJobId,
            'action' => $action,
            'status' => $status,
            'request_url' => $requestUrl,
            'request_payload' => $normalizedRequest,
            'response_payload' => $normalizedResponse,
            'error_message' => $errorMessage,
            'hirehop_job_id' => $hirehopJobId,
            'hirehop_stock_id' => $hirehopStockId,
        ]);

        $previewLimit = (int) config('hirehop.log_response_preview_max', 8000);

        $details = array_filter([
            'supply_job_id' => $this->supplyJobId,
            'request_url' => $requestUrl,
            'error_message' => $errorMessage,
            'hirehop_job_id' => $hirehopJobId,
            'hirehop_stock_id' => $hirehopStockId,
        ], fn ($v) => $v !== null && $v !== '');

        if ($normalizedRequest !== null) {
            $details['request_payload_json'] = self::truncateJson($normalizedRequest, $previewLimit);
        }
        if ($normalizedResponse !== null) {
            $details['response_payload_json'] = self::truncateJson($normalizedResponse, $previewLimit);
        }

        $level = match ($status) {
            HireHopIntegrationLog::STATUS_FAILED => 'error',
            HireHopIntegrationLog::STATUS_SKIPPED => 'warning',
            HireHopIntegrationLog::STATUS_PROCESSING => 'debug',
            default => 'info',
        };

        HireHopIntegrationDebugLog::write(
            $level,
            $this->rentalRequestId,
            $this->providerId,
            $action,
            $status,
            $details,
        );
    }

    protected static function truncateJson(?array $data, int $maxChars): string
    {
        if ($data === null) {
            return '';
        }

        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return '(json_encode failed)';
        }

        if (strlen($encoded) <= $maxChars) {
            return $encoded;
        }

        return substr($encoded, 0, $maxChars).'… [truncated, total '.strlen($encoded).' chars]';
    }

    protected function normalizePayload(mixed $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        if (is_array($payload)) {
            return $payload;
        }

        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            return ['raw' => $payload];
        }

        if (is_object($payload)) {
            $encoded = json_encode($payload);
            $decoded = is_string($encoded) ? json_decode($encoded, true) : null;

            return is_array($decoded) ? $decoded : ['raw' => (string) $encoded];
        }

        return ['value' => $payload];
    }
}
