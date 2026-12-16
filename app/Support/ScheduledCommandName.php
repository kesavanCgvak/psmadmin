<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Event;

class ScheduledCommandName
{
    public static function fromEvent(Event $event): string
    {
        $summary = $event->getSummaryForDisplay();
        if (is_string($event->description) && $event->description !== '' && ! str_contains($summary, 'artisan')) {
            return self::normalize($event->description);
        }

        return self::normalize((string) $event->command);
    }

    public static function normalize(string $command): string
    {
        $command = trim($command);
        if (preg_match('/artisan["\']?\s+(.+)$/is', $command, $matches) === 1) {
            $command = $matches[1];
        }

        $command = preg_replace('/\s+(>>?|2>&1).*/', '', $command) ?? $command;

        return trim($command, " \t\"'");
    }
}
