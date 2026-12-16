<?php

namespace App\Support;

use Carbon\Carbon;
use RuntimeException;

/**
 * Optional reminder-command scope. The scheduled cron call does not pass
 * these options, so the daily run stays unscoped and uses the real date.
 * A simulated date never changes the clock or stored timestamps.
 */
class ReminderEvaluationScope
{
    public function __construct(
        public readonly Carbon $evaluationDate,
        public readonly Carbon $systemDate,
        public readonly ?int $supplyJobId,
        public readonly bool $simulated,
    ) {}

    public static function fromInput(mixed $supplyJob, mixed $asOf, string $environment): self
    {
        $supplyJobText = is_string($supplyJob) || is_int($supplyJob) ? trim((string) $supplyJob) : '';
        $asOfText = is_string($asOf) ? trim($asOf) : '';
        $hasSupplyJob = $supplyJobText !== '';
        $hasAsOf = $asOfText !== '';
        $systemDate = Carbon::today();

        if (! $hasSupplyJob && ! $hasAsOf) {
            return new self($systemDate->copy(), $systemDate, null, false);
        }

        if (self::isProduction($environment)) {
            throw new RuntimeException(
                'Refused before any supply job was read. The --supply-job and --as-of options are disabled when the application environment is production.'
            );
        }

        if ($hasAsOf && ! $hasSupplyJob) {
            throw new RuntimeException(
                'Refused before any supply job was read. --as-of requires --supply-job so a simulated date cannot be applied to every supply job.'
            );
        }

        if (! ctype_digit($supplyJobText) || (int) $supplyJobText < 1) {
            throw new RuntimeException(
                'Refused before any supply job was read. --supply-job must be a positive supply job id.'
            );
        }

        $evaluationDate = $systemDate->copy();
        if ($hasAsOf) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfText) !== 1) {
                throw new RuntimeException(
                    'Refused before any supply job was read. --as-of must be a real date in Y-m-d form.'
                );
            }

            $parsed = Carbon::createFromFormat('!Y-m-d', $asOfText);
            if (! $parsed || $parsed->format('Y-m-d') !== $asOfText) {
                throw new RuntimeException(
                    'Refused before any supply job was read. --as-of must be a real date in Y-m-d form.'
                );
            }

            $evaluationDate = $parsed->startOfDay();
        }

        return new self($evaluationDate, $systemDate, (int) $supplyJobText, $hasAsOf);
    }

    public function summaryPrefix(): string
    {
        if ($this->simulated) {
            return 'Simulated eligibility as of '.$this->evaluationDate->toDateString()
                .' for supply job '.$this->supplyJobId
                .' only. The system date '.$this->systemDate->toDateString()
                .' was not changed. ';
        }

        if ($this->supplyJobId !== null) {
            return 'Scoped to supply job '.$this->supplyJobId.' only. ';
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    public function metrics(): array
    {
        return [
            'simulated_eligibility' => $this->simulated,
            'evaluation_date' => $this->evaluationDate->toDateString(),
            'system_date' => $this->systemDate->toDateString(),
            'supply_job_id' => $this->supplyJobId,
        ];
    }

    public static function isProduction(string $environment): bool
    {
        return in_array(strtolower(trim($environment)), ['', 'production', 'prod', 'live'], true);
    }
}
