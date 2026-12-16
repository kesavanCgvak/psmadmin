<?php

namespace App\Support;

use App\Services\HubSpotService;

class ExecutionErrorSanitizer
{
    public static function clean(?string $message): string
    {
        $message = trim((string) $message);
        if ($message === '') {
            return '';
        }

        $message = HubSpotService::sanitize($message);
        $message = preg_replace('#Accounts/AC[0-9a-fA-F]+#', 'Accounts/[redacted]', $message) ?? $message;
        $message = preg_replace('#(auth[_ ]?token[=:]\s*)\S+#i', '$1[redacted]', $message) ?? $message;
        $message = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $message) ?? $message;
        $message = preg_replace('/\b\d{10,}\b/', '[number]', $message) ?? $message;

        return mb_substr(trim($message), 0, 500);
    }
}
