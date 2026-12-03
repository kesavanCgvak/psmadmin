<?php

namespace App\Services;

use App\Exceptions\HireHopApiException;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\RentalJob;
use App\Models\RentalJobComment;
use App\Models\SupplyJob;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\RentalShippingMethods;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * HireHop rental-job push for marketplace rental requests (mirrors Flex/Rentman integration services).
 */
class HireHopIntegrationService
{
    public const SYNC_PENDING = 'pending';

    public const SYNC_PROCESSING = 'processing';

    public const SYNC_COMPLETED = 'completed';

    public const SYNC_PARTIALLY_COMPLETED = 'partially_completed';

    public const SYNC_FAILED = 'failed';

    public const SYNC_SKIPPED = 'skipped';

    /** Job create timed out / connection lost before a job ID was confirmed. */
    public const SYNC_REQUIRES_INVESTIGATION = 'requires_investigation';

    protected int $providerCompanyId;

    protected HireHopService $api;

    protected function __construct(int $providerCompanyId, HireHopService $api)
    {
        $this->providerCompanyId = $providerCompanyId;
        $this->api = $api;
    }

    public static function forProviderCompany(int $providerCompanyId): ?self
    {
        $integration = CompanyIntegration::query()
            ->where('company_id', $providerCompanyId)
            ->where('integration_type', 'hirehop')
            ->first();

        if (!$integration || !$integration->isConnected()) {
            return null;
        }

        try {
            return new self($providerCompanyId, HireHopService::forCompany($providerCompanyId));
        } catch (HireHopApiException $e) {
            Log::info('HireHop integration credentials unavailable.', [
                'provider_company_id' => $providerCompanyId,
                'error_code' => $e->errorCode(),
            ]);

            return null;
        }
    }

    public static function isHireHopSoftware(?string $name): bool
    {
        $softwareName = strtolower(trim((string) $name));

        return $softwareName !== '' && str_contains($softwareName, 'hirehop');
    }

    public static function checkCompanyIntegration(int $providerCompanyId): bool
    {
        $company = Company::with('rentalSoftware')->find($providerCompanyId);
        if (!$company) {
            Log::info('HireHop integration: provider company not found.', [
                'provider_company_id' => $providerCompanyId,
            ]);

            return false;
        }

        $softwareName = $company->rentalSoftware->name ?? null;
        if (!self::isHireHopSoftware($softwareName)) {
            Log::info('Provider does not use HireHop rental software. Skipping HireHop job creation.', [
                'provider_company_id' => $providerCompanyId,
                'rental_software' => $softwareName,
            ]);

            return false;
        }

        if (!CompanyIntegration::query()
            ->where('company_id', $providerCompanyId)
            ->where('integration_type', 'hirehop')
            ->exists()) {
            Log::info('Provider does not have HireHop integration. Skipping HireHop job creation.', [
                'provider_company_id' => $providerCompanyId,
                'reason' => 'no_hirehop_company_integration',
            ]);

            return false;
        }

        return true;
    }

    public function getBaseUrlForLogging(): string
    {
        return $this->api->baseUrlForLogging();
    }

    public function api(): HireHopService
    {
        return $this->api;
    }

    /**
     * Resolve or create the HireHop address-book client for the PSM requester.
     *
     * Search: verified name_autocomplete.php with email / company / person terms.
     * Match: exact email, or company+name, or unique company when email empty —
     * never the first row merely because a name matched. Ambiguous sets fail safely.
     * Create: verified job_save_contact.php (lowercase id response).
     *
     * @return array{client_id: string, person_id: ?string, created: bool}
     */
    public function getOrCreateClient(User $requester): array
    {
        $profile = $requester->profile ?? UserProfile::where('user_id', $requester->id)->first();
        $requester->loadMissing(['company.country', 'company.state', 'company.city']);

        $email = trim((string) ($profile->email ?? $requester->email ?? ''));
        $companyName = trim((string) ($requester->company?->name ?? ''));
        $telephone = trim((string) ($profile->mobile ?? ''));
        $personName = self::resolveRequesterDisplayName($requester, $profile);
        if ($personName === '') {
            $personName = $companyName !== '' ? $companyName : 'Customer';
        }

        $candidates = $this->collectAutocompleteCandidates($email, $companyName, $personName);
        $resolved = $this->resolveUniqueContact(
            $candidates,
            $email,
            $companyName,
            $personName,
            $telephone,
        );
        if ($resolved !== null) {
            return [
                'client_id' => $resolved['client_id'],
                'person_id' => $resolved['person_id'],
                'created' => false,
            ];
        }

        $created = $this->api->createContact([
            'name' => $personName,
            'company' => $companyName !== '' ? $companyName : null,
            'email' => $email !== '' ? $email : null,
            'mobile' => $telephone,
            'telephone' => $telephone,
            'address' => self::formatCompanyAddress($requester->company),
        ]);

        return [
            'client_id' => $created['client_id'],
            'person_id' => $created['person_id'],
            'created' => true,
        ];
    }

    /**
     * Whether a supply job may be safely retried without risking a duplicate HireHop job.
     */
    public static function canRetrySync(
        ?string $status,
        ?string $hirehopJobId,
        mixed $lastAttemptAt = null,
    ): bool {
        $status = trim((string) $status);
        if ($status === self::SYNC_COMPLETED || $status === self::SYNC_SKIPPED || $status === '') {
            return false;
        }

        if ($status === self::SYNC_REQUIRES_INVESTIGATION && ($hirehopJobId === null || $hirehopJobId === '')) {
            // No verified client_ref job lookup — refuse automatic recreate.
            return false;
        }

        if ($status === self::SYNC_PROCESSING && ($hirehopJobId === null || $hirehopJobId === '')) {
            $lockSeconds = max(60, (int) config('hirehop.processing_lock_seconds', 300));
            if ($lastAttemptAt === null || $lastAttemptAt === '') {
                return true;
            }
            try {
                $attempt = $lastAttemptAt instanceof CarbonInterface
                    ? $lastAttemptAt->copy()
                    : Carbon::parse((string) $lastAttemptAt);

                return $attempt->lt(now()->subSeconds($lockSeconds));
            } catch (\Throwable $e) {
                return true;
            }
        }

        if ($status === self::SYNC_PROCESSING) {
            return false;
        }

        return in_array($status, [
            self::SYNC_FAILED,
            self::SYNC_PARTIALLY_COMPLETED,
            self::SYNC_PENDING,
        ], true);
    }

    public static function isUncertainJobCreation(?string $status, ?string $hirehopJobId): bool
    {
        return $status === self::SYNC_REQUIRES_INVESTIGATION
            && ($hirehopJobId === null || trim((string) $hirehopJobId) === '');
    }

    /**
     * Build confirmed job_save.php fields from the PSM rental request.
     *
     * @return array<string, mixed>
     */
    public function buildJobPayload(
        RentalJob $rentalJob,
        SupplyJob $supplyJob,
        User $requester,
        string $clientId,
    ): array {
        $profile = $requester->profile ?? UserProfile::where('user_id', $requester->id)->first();
        $requester->loadMissing(['company']);

        $personName = self::resolveRequesterDisplayName($requester, $profile);
        $companyName = trim((string) ($requester->company?->name ?? ''));
        if ($personName === '') {
            $personName = $companyName !== '' ? $companyName : 'Customer';
        }

        $out = self::formatHireHopDateTime($rentalJob->from_date, false);
        $start = $out;
        $end = self::formatHireHopDateTime($rentalJob->to_date, true);
        $to = $end;

        $jobName = trim((string) ($rentalJob->name ?? ''));
        if ($jobName === '') {
            $jobName = 'PSM Rental #'.$rentalJob->id;
        }

        $deliveryAddress = trim((string) ($rentalJob->delivery_address ?? ''));
        $shippingMethod = $rentalJob->shipping_method ?? RentalShippingMethods::default();
        $isPickup = $shippingMethod === RentalShippingMethods::PICKUP;

        $details = self::buildJobDetails($rentalJob, $supplyJob);

        $payload = [
            'name' => $personName,
            'company' => $companyName !== '' ? $companyName : null,
            'email' => trim((string) ($profile->email ?? $requester->email ?? '')),
            'mobile' => trim((string) ($profile->mobile ?? '')),
            'telephone' => trim((string) ($profile->mobile ?? '')),
            'address' => self::formatCompanyAddress($requester->company),
            'inv_address' => self::formatCompanyAddress($requester->company),
            'client_id' => (int) $clientId,
            'client_ref' => 'PSM-'.$rentalJob->id.'-SJ-'.$supplyJob->id,
            'job_name' => $jobName,
            'details' => $details !== '' ? $details : null,
            'out' => $out,
            'start' => $start,
            'end' => $end,
            'to' => $to,
            'type' => 'Rental',
            'collect' => $isPickup ? 0 : 1,
            'deliver' => $isPickup ? 0 : 1,
        ];

        if (!$isPickup && $deliveryAddress !== '') {
            $payload['venue'] = $deliveryAddress;
            $payload['venue_address'] = $deliveryAddress;
            $payload['collection_from'] = $deliveryAddress;
            $payload['collection_address'] = $deliveryAddress;
            $payload['use_at'] = $deliveryAddress;
            $payload['use_at_address'] = $deliveryAddress;
        }

        return $payload;
    }

    /**
     * @return array{job_id: string, payload: array<string, mixed>}
     */
    public function createJob(array $payload): array
    {
        return $this->api->createJob($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function addHireItem(string $jobId, string $hirehopStockId, int|float $quantity): array
    {
        return $this->api->addHireItems($jobId, [$hirehopStockId => $quantity]);
    }

    public static function productDisplayName(Product $product): string
    {
        $product->loadMissing('brand');
        $brand = $product->brand->name ?? '';

        return trim($brand.' '.($product->model ?? ''));
    }

    /**
     * @return list<int>
     */
    public static function alreadySyncedProductIds(?array $synced): array
    {
        if (!is_array($synced) || $synced === []) {
            return [];
        }

        $ids = [];
        foreach ($synced as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            if ($productId > 0) {
                $ids[] = $productId;
            }
        }

        return array_values(array_unique($ids));
    }

    public static function resolveHireHopStockId(?Equipment $inventory): ?string
    {
        if (!$inventory) {
            return null;
        }

        return HireHopService::canonicalStockId($inventory->hirehop_stock_id);
    }

    public static function formatHireHopDateTime(mixed $date, bool $endOfDay): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        $carbon = $date instanceof CarbonInterface
            ? $date->copy()
            : Carbon::parse((string) $date);

        if ($endOfDay) {
            $carbon->setTime(17, 0, 0);
        } else {
            $carbon->setTime(9, 0, 0);
        }

        return $carbon->format('Y-m-d H:i');
    }

    public static function resolveRequesterDisplayName(User $requester, ?UserProfile $profile): string
    {
        $full = trim((string) ($profile?->full_name ?? ''));
        if ($full !== '') {
            return $full;
        }

        $first = trim((string) ($profile?->first_name ?? ''));
        $last = trim((string) ($profile?->last_name ?? ''));
        $combined = trim($first.' '.$last);
        if ($combined !== '') {
            return $combined;
        }

        return trim((string) ($requester->username ?? $requester->name ?? ''));
    }

    public static function formatCompanyAddress(?Company $company): ?string
    {
        if (!$company) {
            return null;
        }

        $company->loadMissing(['city', 'state', 'country']);

        $parts = array_filter([
            trim((string) ($company->address_line_1 ?? '')),
            trim((string) ($company->address_line_2 ?? '')),
            trim((string) ($company->city?->name ?? '')),
            trim((string) ($company->state?->name ?? '')),
            trim((string) ($company->country?->name ?? '')),
            trim((string) ($company->postal_code ?? '')),
        ], fn ($part) => $part !== '');

        if ($parts === []) {
            return null;
        }

        return implode(', ', $parts);
    }

    protected static function buildJobDetails(RentalJob $rentalJob, SupplyJob $supplyJob): string
    {
        $chunks = [];
        $global = trim((string) ($rentalJob->global_message ?? ''));
        if ($global !== '') {
            $chunks[] = 'Global message: '.$global;
        }
        $requirements = trim((string) ($rentalJob->offer_requirements ?? ''));
        if ($requirements !== '') {
            $chunks[] = 'Offer requirements: '.$requirements;
        }

        $private = RentalJobComment::query()
            ->where('supply_job_id', $supplyJob->id)
            ->where('is_private', true)
            ->orderBy('id')
            ->value('message');
        $private = trim((string) ($private ?? ''));
        if ($private !== '') {
            $chunks[] = 'Private message: '.$private;
        }

        if (!empty($supplyJob->is_similar_request)) {
            $chunks[] = 'Similar/equivalent products are acceptable.';
        }

        $shipping = RentalShippingMethods::label($rentalJob->shipping_method ?? null);
        if ($shipping !== '' && $shipping !== 'N/A') {
            $chunks[] = 'Shipping method: '.$shipping;
        }

        $chunks[] = 'ProSubMarket rental request #'.$rentalJob->id.' / supply job #'.$supplyJob->id;

        return implode("\n", $chunks);
    }

    /**
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address?: ?string}>
     */
    protected function collectAutocompleteCandidates(string $email, string $companyName, string $personName): array
    {
        $terms = [];
        foreach ([$email, $companyName, $personName] as $term) {
            $term = trim($term);
            if ($term !== '' && !in_array($term, $terms, true)) {
                $terms[] = $term;
            }
        }

        $byClientId = [];
        foreach ($terms as $term) {
            foreach ($this->api->searchContactsAutocomplete($term) as $contact) {
                $clientId = (string) ($contact['client_id'] ?? '');
                if ($clientId === '') {
                    continue;
                }
                $byClientId[$clientId] = $contact;
            }
        }

        return array_values($byClientId);
    }

    /**
     * Pick a single confident contact match or throw when results are ambiguous.
     * Returns null when no confident match exists (caller may create).
     *
     * @param  list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address?: ?string}>  $contacts
     * @return array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address?: ?string}|null
     */
    protected function resolveUniqueContact(
        array $contacts,
        string $email,
        string $companyName,
        string $personName,
        string $telephone,
    ): ?array {
        if ($contacts === []) {
            return null;
        }

        $emailLower = strtolower($email);
        $companyLower = strtolower($companyName);
        $nameLower = strtolower($personName);
        $telephoneDigits = preg_replace('/\D+/', '', $telephone) ?? '';

        if ($emailLower !== '') {
            $emailMatches = array_values(array_filter(
                $contacts,
                static fn (array $c): bool => strtolower((string) ($c['email'] ?? '')) === $emailLower
            ));
            $unique = $this->uniqueContactsByClientId($emailMatches);
            if (count($unique) === 1) {
                return $unique[0];
            }
            if (count($unique) > 1) {
                throw new HireHopApiException(
                    'Multiple HireHop contacts share this email; link the customer manually.',
                    422,
                    'AMBIGUOUS_CONTACT'
                );
            }
        }

        if ($companyLower !== '' && $nameLower !== '') {
            $both = array_values(array_filter(
                $contacts,
                static function (array $c) use ($companyLower, $nameLower): bool {
                    return strtolower((string) ($c['company'] ?? '')) === $companyLower
                        && strtolower((string) ($c['name'] ?? '')) === $nameLower;
                }
            ));
            $unique = $this->uniqueContactsByClientId($both);
            if (count($unique) === 1) {
                return $unique[0];
            }
            if (count($unique) > 1) {
                throw new HireHopApiException(
                    'Multiple HireHop contacts match this name and company; link the customer manually.',
                    422,
                    'AMBIGUOUS_CONTACT'
                );
            }
        }

        if ($companyLower !== '' && $emailLower === '') {
            $companyMatches = array_values(array_filter(
                $contacts,
                static fn (array $c): bool => strtolower((string) ($c['company'] ?? '')) === $companyLower
            ));
            $unique = $this->uniqueContactsByClientId($companyMatches);
            if (count($unique) === 1) {
                $only = $unique[0];
                $remoteEmail = strtolower((string) ($only['email'] ?? ''));
                // Unique company match is accepted only when HireHop has no conflicting email.
                if ($remoteEmail === '' || $remoteEmail === $emailLower) {
                    return $only;
                }
            }
            if (count($unique) > 1) {
                throw new HireHopApiException(
                    'Multiple HireHop contacts match this company; link the customer manually.',
                    422,
                    'AMBIGUOUS_CONTACT'
                );
            }
        }

        if ($telephoneDigits !== '' && strlen($telephoneDigits) >= 7) {
            $phoneMatches = array_values(array_filter(
                $contacts,
                static function (array $c) use ($telephoneDigits): bool {
                    $remote = preg_replace('/\D+/', '', (string) ($c['telephone'] ?? '')) ?? '';

                    return $remote !== '' && $remote === $telephoneDigits;
                }
            ));
            $unique = $this->uniqueContactsByClientId($phoneMatches);
            if (count($unique) === 1) {
                return $unique[0];
            }
            if (count($unique) > 1) {
                throw new HireHopApiException(
                    'Multiple HireHop contacts match this telephone; link the customer manually.',
                    422,
                    'AMBIGUOUS_CONTACT'
                );
            }
        }

        // Name-only matches are intentionally ignored to avoid linking the wrong customer.
        return null;
    }

    /**
     * @param  list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address?: ?string}>  $contacts
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address?: ?string}>
     */
    protected function uniqueContactsByClientId(array $contacts): array
    {
        $byId = [];
        foreach ($contacts as $contact) {
            $id = (string) ($contact['client_id'] ?? '');
            if ($id !== '') {
                $byId[$id] = $contact;
            }
        }

        return array_values($byId);
    }
}
