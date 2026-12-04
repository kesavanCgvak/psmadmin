<?php

namespace App\Exceptions;

use RuntimeException;

class HireHopApiException extends RuntimeException
{
    /**
     * @param  array{
     *     hirehop_error_code?: int|string|null,
     *     x_request_count?: string|null,
     *     x_rate_limit_available?: string|null,
     *     retry_attempt?: int|null,
     *     delay_ms?: int|null,
     *     endpoint?: string|null,
     * }  $context
     */
    public function __construct(
        string $message,
        private readonly int $httpStatus = 422,
        private readonly ?string $errorCode = null,
        private readonly bool $retryable = false,
        private readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function retryable(): bool
    {
        return $this->retryable;
    }

    /**
     * @return array{
     *     hirehop_error_code?: int|string|null,
     *     x_request_count?: string|null,
     *     x_rate_limit_available?: string|null,
     *     retry_attempt?: int|null,
     *     delay_ms?: int|null,
     *     endpoint?: string|null,
     * }
     */
    public function context(): array
    {
        return $this->context;
    }

    public function withContext(array $context): self
    {
        return new self(
            $this->getMessage(),
            $this->httpStatus,
            $this->errorCode,
            $this->retryable,
            array_merge($this->context, $context),
        );
    }
}
