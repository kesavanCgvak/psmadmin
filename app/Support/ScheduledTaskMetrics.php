<?php

namespace App\Support;

class ScheduledTaskMetrics
{
    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array{processed: ?int, successful: ?int, skipped: ?int, failed: ?int, eligible: ?int}
     */
    public static function counts(string $command, ?array $metrics): array
    {
        $metrics = self::publicMetrics($metrics);
        $empty = ['processed' => null, 'successful' => null, 'skipped' => null, 'failed' => null, 'eligible' => null];
        if ($metrics === []) {
            return $empty;
        }

        $eligible = self::eligible($metrics);

        if (str_starts_with($command, 'queue:work')) {
            $hasJobs = array_key_exists('jobs_processed', $metrics) || array_key_exists('jobs_failed', $metrics);

            return [
                'processed' => $hasJobs ? (int) ($metrics['jobs_processed'] ?? 0) + (int) ($metrics['jobs_failed'] ?? 0) : null,
                'successful' => array_key_exists('jobs_processed', $metrics) ? (int) $metrics['jobs_processed'] : null,
                'skipped' => null,
                'failed' => array_key_exists('jobs_failed', $metrics) ? (int) $metrics['jobs_failed'] : null,
                'eligible' => $eligible,
            ];
        }

        if (str_starts_with($command, 'email-logs:mark-stale-failed')) {
            return [
                'processed' => self::intOrNull($metrics, 'records_checked'),
                'successful' => self::intOrNull($metrics, 'records_marked_failed'),
                'skipped' => self::intOrNull($metrics, 'records_skipped'),
                'failed' => self::intOrNull($metrics, 'records_failed'),
                'eligible' => $eligible,
            ];
        }

        if (str_starts_with($command, 'subscriptions:evaluate-trial-incentives')) {
            return [
                'processed' => self::intOrNull($metrics, 'subscriptions_evaluated'),
                'successful' => self::intOrNull($metrics, 'incentives_granted'),
                'skipped' => self::intOrNull($metrics, 'subscriptions_skipped'),
                'failed' => self::intOrNull($metrics, 'evaluations_failed'),
                'eligible' => $eligible,
            ];
        }

        if (str_starts_with($command, 'sms:')) {
            return [
                'processed' => self::intOrNull($metrics, 'suppliers_checked'),
                'successful' => self::smsSuccessful($metrics),
                'skipped' => self::intOrNull($metrics, 'suppliers_skipped'),
                'failed' => self::intOrNull($metrics, 'sms_failed'),
                'eligible' => $eligible,
            ];
        }

        return [
            'processed' => self::intOrNull($metrics, 'records_checked'),
            'successful' => self::intOrNull($metrics, 'sent'),
            'skipped' => self::intOrNull($metrics, 'skipped'),
            'failed' => self::intOrNull($metrics, 'failed'),
            'eligible' => $eligible,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return list<array{label: string, value: string}>
     */
    public static function detailRows(string $command, ?array $metrics): array
    {
        unset($command);
        $rows = [];
        foreach (self::publicMetrics($metrics) as $key => $value) {
            if ($key === 'errors' || $key === 'job_key') {
                continue;
            }
            $rows[] = [
                'label' => self::label($key),
                'value' => self::formatValue($key, $value),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return list<string>
     */
    public static function errors(?array $metrics): array
    {
        $errors = self::publicMetrics($metrics)['errors'] ?? [];
        if (! is_array($errors)) {
            return [];
        }

        $clean = [];
        foreach ($errors as $error) {
            if (is_string($error) && $error !== '') {
                $clean[] = $error;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array<string, mixed>
     */
    public static function publicMetrics(?array $metrics): array
    {
        $metrics = $metrics ?? [];
        unset($metrics['_outcome']);

        return $metrics;
    }

    /**
     * Eligible is shown only when the execution stored that measurement.
     * The queue worker does not record an eligible count.
     *
     * @param  array<string, mixed>  $metrics
     */
    private static function eligible(array $metrics): ?int
    {
        if (array_key_exists('eligible', $metrics)) {
            return self::intOrNull($metrics, 'eligible');
        }

        if (array_key_exists('eligible_suppliers', $metrics)) {
            return self::intOrNull($metrics, 'eligible_suppliers');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private static function smsSuccessful(array $metrics): ?int
    {
        $hasSent = array_key_exists('sms_sent', $metrics) && $metrics['sms_sent'] !== null;
        $hasDelivered = array_key_exists('sms_delivered', $metrics) && $metrics['sms_delivered'] !== null;
        if (! $hasSent && ! $hasDelivered) {
            return null;
        }

        return (int) ($hasSent ? $metrics['sms_sent'] : 0) + (int) ($hasDelivered ? $metrics['sms_delivered'] : 0);
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private static function intOrNull(array $metrics, string $key): ?int
    {
        if (! array_key_exists($key, $metrics) || $metrics[$key] === null) {
            return null;
        }

        return (int) $metrics[$key];
    }

    private static function label(string $key): string
    {
        return match ($key) {
            'records_checked' => 'Records checked',
            'eligible' => 'Eligible',
            'sent' => 'Successfully sent',
            'skipped' => 'Skipped',
            'failed' => 'Failed',
            'already_sent' => 'Already sent',
            'not_due' => 'Not due yet',
            'missing_recipient' => 'Missing recipient',
            'template_disabled' => 'Template disabled or not sent',
            'already_rated' => 'Already rated',
            'simulated_eligibility' => 'Simulated eligibility',
            'evaluation_date' => 'Evaluation date',
            'system_date' => 'System date',
            'supply_job_id' => 'Supply job filter',
            'records_marked_failed' => 'Records marked as failed',
            'records_skipped' => 'Records skipped',
            'records_failed' => 'Records that could not be updated',
            'stale_minutes' => 'Stale after (minutes)',
            'subscriptions_evaluated' => 'Subscriptions evaluated',
            'incentives_granted' => 'Incentives granted',
            'subscriptions_skipped' => 'Skipped subscriptions',
            'evaluations_failed' => 'Failed evaluations',
            'suppliers_checked' => 'Suppliers checked',
            'supply_jobs_checked' => 'Supply jobs checked',
            'eligible_suppliers' => 'Eligible suppliers',
            'eligible_jobs' => 'Eligible supply jobs',
            'sms_queued' => 'SMS queued',
            'sms_sent' => 'SMS sent',
            'sms_delivered' => 'SMS delivered',
            'sms_pending' => 'SMS still pending',
            'sms_failed' => 'Failed SMS notifications',
            'sms_skipped_after_queue' => 'Queued SMS later skipped',
            'suppliers_skipped' => 'Skipped suppliers',
            'skipped_jobs' => 'Skipped supply jobs',
            'jobs_processed' => 'Jobs processed successfully',
            'jobs_failed' => 'Jobs failed',
            'pending_jobs_remaining' => 'Pending jobs remaining',
            'queue' => 'Queue',
            'duration_ms' => 'Worker duration',
            'delivery_note' => 'Delivery note',
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }

    private static function formatValue(string $key, mixed $value): string
    {
        if ($value === null) {
            return in_array($key, ['sms_sent', 'sms_delivered'], true)
                ? 'Not available yet'
                : '—';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $itemKey => $item) {
                if (is_scalar($item) || $item === null) {
                    $parts[] = self::label((string) $itemKey).': '.self::formatValue((string) $itemKey, $item);
                }
            }

            return $parts === [] ? '—' : implode('; ', $parts);
        }

        if ($key === 'duration_ms' && is_numeric($value)) {
            $ms = (int) $value;

            return $ms < 1000 ? $ms.' ms' : number_format($ms / 1000, 2).' s';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return (string) $value;
    }
}
