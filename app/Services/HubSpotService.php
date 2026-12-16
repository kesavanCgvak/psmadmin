<?php

namespace App\Services;

use App\Exceptions\HubSpotSyncException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class HubSpotService
{
    protected string $baseUrl;

    protected ?string $accessToken;

    protected int $timeout;

    protected int $connectTimeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) Config::get('hubspot.base_url', 'https://api.hubapi.com'), '/');
        $this->accessToken = Config::get('hubspot.access_token');
        $this->timeout = max(1, (int) Config::get('hubspot.timeout', 15));
        $this->connectTimeout = max(1, (int) Config::get('hubspot.connect_timeout', 5));
    }

    /**
     * Check if HubSpot is properly configured.
     */
    public function isConfigured(): bool
    {
        return ! empty($this->accessToken);
    }

    /**
     * Remove tokens and authorization material from text that may be logged.
     */
    public static function sanitize(?string $value): string
    {
        $value = (string) $value;
        $value = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $value) ?? $value;
        $value = preg_replace('/pat-[A-Za-z0-9\-]+/i', '[redacted]', $value) ?? $value;
        $value = preg_replace('/(access_token|authorization)(["\'\s:=]+)[^\s,"\']+/i', '$1$2[redacted]', $value) ?? $value;

        return mb_substr($value, 0, 2000);
    }

    /**
     * Create a contact or update the contact that already uses this email.
     *
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $context
     * @return array{id: string, reused: bool}
     */
    public function upsertContact(string $email, array $properties, ?string $knownContactId, array $context = []): array
    {
        if (! $this->isConfigured()) {
            throw new HubSpotSyncException('HubSpot access token is not configured.', 0, false);
        }

        if ($knownContactId !== null && $knownContactId !== '') {
            try {
                $this->updateContact($knownContactId, $properties, $context);

                return ['id' => $knownContactId, 'reused' => true];
            } catch (HubSpotSyncException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }

        $existingId = $this->findContactIdByEmail($email, $context);
        if ($existingId !== null) {
            $this->updateContact($existingId, $properties, $context);

            return ['id' => $existingId, 'reused' => true];
        }

        try {
            return ['id' => $this->createContact($properties, $context), 'reused' => false];
        } catch (HubSpotSyncException $e) {
            if ($e->status !== 409) {
                throw $e;
            }

            $conflictId = $e->contactId ?: $this->findContactIdByEmail($email, $context);
            if ($conflictId === null) {
                throw $e;
            }

            $this->updateContact($conflictId, $properties, $context);

            return ['id' => $conflictId, 'reused' => true];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function findContactIdByEmail(string $email, array $context = []): ?string
    {
        $payload = [
            'filterGroups' => [
                [
                    'filters' => [
                        [
                            'propertyName' => 'email',
                            'operator' => 'EQ',
                            'value' => $email,
                        ],
                    ],
                ],
            ],
            'limit' => 1,
            'properties' => ['email'],
        ];

        $response = $this->request('POST', '/crm/v3/objects/contacts/search', $payload, $context, 'contact_search');
        $results = $response->json('results');
        if (! is_array($results) || $results === []) {
            return null;
        }

        $id = $results[0]['id'] ?? null;

        return $id === null || $id === '' ? null : (string) $id;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $context
     */
    public function createContact(array $properties, array $context = []): string
    {
        $response = $this->request(
            'POST',
            '/crm/v3/objects/contacts',
            ['properties' => $properties],
            $context,
            'contact_create'
        );

        $id = $response->json('id');
        if ($id === null || $id === '') {
            throw new HubSpotSyncException('HubSpot create contact response did not include a contact id.', $response->status(), false);
        }

        return (string) $id;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $context
     */
    public function updateContact(string $contactId, array $properties, array $context = []): void
    {
        $this->request(
            'PATCH',
            '/crm/v3/objects/contacts/'.rawurlencode($contactId),
            ['properties' => $properties],
            $context,
            'contact_update'
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    private function request(string $method, string $path, array $payload, array $context, string $operation): Response
    {
        $started = microtime(true);
        $logContext = array_merge($context, [
            'operation' => $operation,
            'url' => $this->baseUrl.$path,
            'timestamp' => now()->toIso8601String(),
        ]);

        Log::info('HubSpot API request initiated.', array_merge($logContext, [
            'payload' => $payload,
        ]));

        try {
            $pending = Http::withToken((string) $this->accessToken)
                ->acceptJson()
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->baseUrl($this->baseUrl);

            $response = match (strtoupper($method)) {
                'PATCH' => $pending->patch($path, $payload),
                'GET' => $pending->get($path, $payload),
                default => $pending->post($path, $payload),
            };
        } catch (ConnectionException $e) {
            $this->logFailed($logContext, $started, 0, $e->getMessage());
            throw new HubSpotSyncException(self::sanitize($e->getMessage()), 0, true);
        } catch (Throwable $e) {
            $this->logFailed($logContext, $started, 0, $e->getMessage());
            throw new HubSpotSyncException(self::sanitize($e->getMessage()), 0, true);
        }

        $durationMs = $this->durationMs($started);
        $status = $response->status();

        if ($response->failed()) {
            $message = $this->responseMessage($response);
            $this->logFailed($logContext, $started, $status, $message, $response->json('id'));

            throw new HubSpotSyncException(
                self::sanitize($message),
                $status,
                $this->isRetryableStatus($status),
                $status === 409 ? $this->conflictContactId($response) : null,
            );
        }

        $contactId = $response->json('id') ?? ($response->json('results.0.id') ?? null);
        $contactId = $contactId === null || $contactId === '' ? null : (string) $contactId;

        Log::info('HubSpot API request completed.', array_merge($logContext, [
            'status' => $status,
            'duration_ms' => $durationMs,
            'hubspot_contact_id' => $contactId,
        ]));

        $this->recordApiLog($logContext, $operation, 'success', $status, $contactId, $durationMs, null);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $logContext
     */
    private function logFailed(array $logContext, float $started, int $status, string $message, mixed $contactId = null): void
    {
        $cleanContactId = $contactId !== null && $contactId !== '' ? (string) $contactId : null;
        $durationMs = $this->durationMs($started);

        Log::error('HubSpot API request failed.', array_merge($logContext, [
            'status' => $status,
            'duration_ms' => $durationMs,
            'error' => self::sanitize($message),
            'hubspot_contact_id' => $cleanContactId,
        ]));

        $this->recordApiLog(
            $logContext,
            (string) ($logContext['operation'] ?? 'upsert'),
            'failed',
            $status,
            $cleanContactId,
            $durationMs,
            $message,
        );
    }

    /**
     * @param  array<string, mixed>  $logContext
     */
    private function recordApiLog(
        array $logContext,
        string $operation,
        string $status,
        int $httpStatus,
        ?string $contactId,
        int $durationMs,
        ?string $error,
    ): void {
        try {
            app(HubSpotSyncLogger::class)->apiAttempt(
                $logContext,
                $operation,
                $status,
                $httpStatus,
                $contactId,
                $durationMs,
                $error,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function durationMs(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    private function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 425 || $status === 429 || $status >= 500;
    }

    private function responseMessage(Response $response): string
    {
        $message = $response->json('message');
        if (is_string($message) && $message !== '') {
            return $message;
        }

        return 'HubSpot request failed with HTTP '.$response->status();
    }

    private function conflictContactId(Response $response): ?string
    {
        $message = $response->json('message');
        $message = is_string($message) ? $message : $response->body();
        if (preg_match('/Existing ID:\s*(\d+)/i', $message, $matches) === 1) {
            return $matches[1];
        }

        $id = $response->json('id') ?? $response->json('identityProfile.vid');

        return $id === null || $id === '' ? null : (string) $id;
    }
}
