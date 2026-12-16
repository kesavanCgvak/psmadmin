<?php

namespace App\Support;

use App\Models\User;

class MonitoringAccess
{
    public const OWNER_EMAIL = 'kesavan@cgvak.com';

    public static function allows(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $emails = [
            strtolower(trim((string) $user->email)),
            strtolower(trim((string) ($user->profile?->email ?? ''))),
        ];

        return in_array(self::OWNER_EMAIL, $emails, true);
    }
}
