<?php

namespace App\Services;

use App\Exceptions\HireHopApiException;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\HireHopIntegrationLog;
use App\Models\Product;
use App\Models\RentalJob;
use App\Models\RentalJobComment;
use App\Models\SupplyJob;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\CompanyInventorySpecs;
use App\Support\ProductNormalizer;
use App\Support\RentalShippingMethods;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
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
     * Match: exact email, or exact company+name only — never name/company/phone alone.
     * Ambiguous sets fail safely. Create: verified job_save_contact.php (lowercase id).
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

        if ($status === self::SYNC_PROCESSING) {
            // Active processing must not be retried. Stale processing without a job ID is
            // converted to requires_investigation by the sync job (not retryable here).
            // Stale processing with a job ID may resume product attachment only.
            if ($hirehopJobId === null || $hirehopJobId === '') {
                return false;
            }

            $lockSeconds = max(60, (int) config('hirehop.processing_lock_seconds', 300));
            if ($lastAttemptAt === null || $lastAttemptAt === '') {
                return false;
            }
            try {
                $attempt = $lastAttemptAt instanceof CarbonInterface
                    ? $lastAttemptAt->copy()
                    : Carbon::parse((string) $lastAttemptAt);

                return $attempt->lt(now()->subSeconds($lockSeconds));
            } catch (\Throwable $e) {
                return false;
            }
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
     * Create a HireHop job note (type=1) for an existing HireHop job.
     *
     * @return array{note_id: string, payload: array<string, mixed>}
     */
    public function createJobNote(string $jobId, string $note): array
    {
        return $this->api->createJobNote($jobId, $note);
    }

    /**
     * @return array<string, mixed>
     */
    public function addHireItem(string $jobId, string $hirehopStockId, int|float $quantity): array
    {
        return $this->api->addHireItems($jobId, [$hirehopStockId => $quantity]);
    }

    /**
     * Provider-scoped private message for a supply job.
     * Stored as rental_job_comments.message with is_private=true.
     */
    public static function resolvePrivateMessage(SupplyJob $supplyJob): ?string
    {
        $message = RentalJobComment::query()
            ->where('supply_job_id', $supplyJob->id)
            ->where('is_private', true)
            ->orderBy('id')
            ->value('message');

        $message = trim((string) ($message ?? ''));

        return $message !== '' ? $message : null;
    }

    /**
     * Rental-request offer requirements (rental_jobs.offer_requirements).
     */
    public static function resolveOfferRequirements(RentalJob $rentalJob): ?string
    {
        $text = trim((string) ($rentalJob->offer_requirements ?? ''));

        return $text !== '' ? $text : null;
    }

    /**
     * HireHop notes_save has a single compulsory `note` field (no title).
     * Send the original PSM text only — do not invent titles or tracking metadata.
     */
    public static function formatJobNote(string $title, string $body): string
    {
        return $body;
    }

    /**
     * Whether a note of this action was already created successfully for the supply job.
     */
    public static function noteAlreadyCreated(int $supplyJobId, string $action): bool
    {
        return HireHopIntegrationLog::query()
            ->where('supply_job_id', $supplyJobId)
            ->where('action', $action)
            ->where('status', HireHopIntegrationLog::STATUS_SUCCESS)
            ->exists();
    }

    /**
     * Prior note create timed out / response lost — do not auto-retry create.
     */
    public static function noteCreateUncertain(int $supplyJobId, string $action): bool
    {
        if (self::noteAlreadyCreated($supplyJobId, $action)) {
            return false;
        }

        return HireHopIntegrationLog::query()
            ->where('supply_job_id', $supplyJobId)
            ->where('action', $action)
            ->where('status', HireHopIntegrationLog::STATUS_FAILED)
            ->where('error_message', 'like', 'note_creation_uncertain%')
            ->exists();
    }

    /**
     * Create a HireHop hire-stock item for the provider catalogue.
     *
     * @param  array<string, mixed>  $fields
     * @return array{stock_id: string, payload: array<string, mixed>}
     */
    public function createHireStock(array $fields): array
    {
        return $this->api->createHireStock($fields);
    }

    /**
     * Resolve an existing company_inventory.hirehop_stock_id or create hire stock and persist it.
     *
     * Uses a row lock so concurrent syncs for the same inventory row do not double-create.
     * Persists the stock ID immediately after a successful create (before job attachment).
     *
     * @return array{stock_id: string, created: bool}
     */
    public function ensureHireHopStockMapped(Equipment $inventory, Product $product): array
    {
        return DB::transaction(function () use ($inventory, $product) {
            /** @var Equipment|null $locked */
            $locked = Equipment::query()
                ->whereKey($inventory->id)
                ->where('company_id', $this->providerCompanyId)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                throw new HireHopApiException(
                    'Provider inventory row was not found for HireHop stock mapping.',
                    422,
                    'MISSING_INVENTORY'
                );
            }

            $existing = self::resolveHireHopStockId($locked);
            if ($existing !== null && $existing !== '0') {
                return [
                    'stock_id' => $existing,
                    'created' => false,
                ];
            }

            $payload = $this->buildHireStockPayload($locked, $product);
            $created = $this->api->createHireStock($payload);
            $stockId = HireHopService::canonicalStockId($created['stock_id'] ?? null);
            if ($stockId === null || $stockId === '0') {
                throw new HireHopApiException(
                    'HireHop stock was created but no stock ID was returned.',
                    502,
                    'INVALID_RESPONSE'
                );
            }

            $locked->hirehop_stock_id = $stockId;
            $locked->save();

            return [
                'stock_id' => $stockId,
                'created' => true,
            ];
        });
    }

    /**
     * Reuse a saved HireHop stock id, link a unique catalogue match, or create stock.
     *
     * Catalogue search uses the verified TITLE filter on asset_assign_list. A match is
     * linked through HireHopInventoryImportService so the provider inventory row and
     * the existing master product are reused. Stock is created only when that search
     * is complete and finds no exact match.
     *
     * @return array{stock_id: string, created: bool, linked: bool}
     */
    public function resolveStockForRentalLine(?Equipment $inventory, Product $product, int $quantity): array
    {
        $product->loadMissing('brand');
        $inventory = $this->reloadProviderInventory($inventory, (int) $product->id);
        $existing = self::resolveHireHopStockId($inventory);
        if ($existing !== null && $existing !== '0') {
            return [
                'stock_id' => $existing,
                'created' => false,
                'linked' => false,
            ];
        }

        $matchedStockId = $this->findUniqueCatalogueStockId($product, $inventory);
        if ($matchedStockId !== null) {
            return [
                'stock_id' => $this->persistExistingHireHopStock($inventory, $product, $matchedStockId, $quantity),
                'created' => false,
                'linked' => true,
            ];
        }

        $inventory = $this->ensureLocalInventory($inventory, $product, $quantity);
        $created = $this->ensureHireHopStockMapped($inventory, $product);

        return [
            'stock_id' => $created['stock_id'],
            'created' => $created['created'],
            'linked' => false,
        ];
    }

    private function reloadProviderInventory(?Equipment $inventory, int $productId): ?Equipment
    {
        if ($inventory !== null) {
            $locked = Equipment::query()
                ->whereKey($inventory->id)
                ->where('company_id', $this->providerCompanyId)
                ->first();
            if ($locked) {
                return $locked;
            }
        }

        return Equipment::query()
            ->where('company_id', $this->providerCompanyId)
            ->where('product_id', $productId)
            ->first();
    }

    /**
     * Exact part number / barcode, then exact normalized title. Null when nothing matches.
     * Ambiguous or incomplete catalogue pages throw and must not create stock.
     */
    private function findUniqueCatalogueStockId(Product $product, ?Equipment $inventory): ?string
    {
        $catalogue = $this->catalogueCandidates($product, $inventory);
        if ($catalogue['complete'] !== true) {
            throw new HireHopApiException(
                'HireHop catalogue search was incomplete; manual review required.',
                422,
                'INCOMPLETE_HIRE_STOCK_SEARCH'
            );
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $catalogue['products'];
        $code = trim((string) ($inventory->software_code ?? ''));
        if ($code !== '') {
            $identifierHits = [];
            foreach ($rows as $row) {
                $part = trim((string) ($row['part_number'] ?? ''));
                $barcode = trim((string) ($row['barcode'] ?? ''));
                $partMatch = $part !== '' && strcasecmp($part, $code) === 0;
                $barcodeMatch = $barcode !== '' && strcasecmp($barcode, $code) === 0;
                if (!$partMatch && !$barcodeMatch) {
                    continue;
                }
                $stockId = (string) ($row['hirehop_stock_id'] ?? '');
                if ($stockId !== '') {
                    $identifierHits[$stockId] = $stockId;
                }
            }
            if (count($identifierHits) > 1) {
                throw new HireHopApiException(
                    'Multiple possible HireHop stock matches.',
                    422,
                    'AMBIGUOUS_HIRE_STOCK'
                );
            }
            if (count($identifierHits) === 1) {
                return (string) array_key_first($identifierHits);
            }
        }

        $expected = ProductNormalizer::normalizeFullName(
            (string) ($product->brand->name ?? ''),
            (string) ($product->model ?? '')
        );
        if ($expected === null || strlen($expected) < 3) {
            return null;
        }

        $titleHits = [];
        foreach ($rows as $row) {
            $normalized = ProductNormalizer::normalizeFullName(null, (string) ($row['name'] ?? ''));
            if ($normalized === null || $normalized !== $expected) {
                continue;
            }
            $stockId = (string) ($row['hirehop_stock_id'] ?? '');
            if ($stockId !== '') {
                $titleHits[$stockId] = $stockId;
            }
        }
        if (count($titleHits) > 1) {
            throw new HireHopApiException(
                'Multiple possible HireHop stock matches.',
                422,
                'AMBIGUOUS_HIRE_STOCK'
            );
        }
        if (count($titleHits) === 1) {
            return (string) array_key_first($titleHits);
        }

        return null;
    }

    /**
     * @return array{products: list<array<string, mixed>>, complete: bool}
     */
    private function catalogueCandidates(Product $product, ?Equipment $inventory): array
    {
        $terms = [];
        $title = self::productDisplayName($product);
        if (mb_strlen($title) >= 2) {
            $terms[] = $title;
        }
        $code = trim((string) ($inventory->software_code ?? ''));
        if ($code !== '' && mb_strlen($code) >= 2 && strcasecmp($code, $title) !== 0) {
            $terms[] = $code;
        }
        if ($terms === []) {
            return ['products' => [], 'complete' => true];
        }

        $byId = [];
        $complete = true;
        $rows = max(1, (int) config('hirehop.list_rows_max', 200));
        foreach ($terms as $term) {
            try {
                $page = $this->api->listRentalProducts(1, $rows, $term);
            } catch (HireHopApiException $e) {
                throw new HireHopApiException(
                    'HireHop API temporarily unavailable.',
                    $e->httpStatus() > 0 ? $e->httpStatus() : 502,
                    'HIRE_STOCK_SEARCH_FAILED'
                );
            }

            $products = is_array($page['products'] ?? null) ? $page['products'] : [];
            $total = $page['total_records'] ?? null;
            $pageRows = max(1, (int) ($page['rows'] ?? $rows));
            if ($total === null) {
                if (count($products) >= $pageRows) {
                    $complete = false;
                }
            } elseif ((int) $total > count($products)) {
                $complete = false;
            }

            foreach ($products as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $stockId = (string) ($row['hirehop_stock_id'] ?? '');
                if ($stockId !== '') {
                    $byId[$stockId] = $row;
                }
            }
        }

        return [
            'products' => array_values($byId),
            'complete' => $complete,
        ];
    }

    private function persistExistingHireHopStock(
        ?Equipment $inventory,
        Product $product,
        string $stockId,
        int $quantity,
    ): string {
        $stockId = HireHopService::canonicalStockId($stockId) ?? '';
        if ($stockId === '' || $stockId === '0') {
            throw new HireHopApiException('HireHop stock id is invalid.', 422, 'INVALID_RESPONSE');
        }

        $companyId = $this->providerCompanyId;
        $productId = (int) $product->id;

        $prepared = DB::transaction(function () use ($inventory, $productId, $stockId, $companyId) {
            Product::query()->whereKey($productId)->lockForUpdate()->first();

            $locked = null;
            if ($inventory !== null) {
                $locked = Equipment::query()
                    ->whereKey($inventory->id)
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->first();
            }
            if (!$locked) {
                $locked = Equipment::query()
                    ->where('company_id', $companyId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
            }

            if ($locked) {
                $current = self::resolveHireHopStockId($locked);
                if ($current !== null && $current !== '0') {
                    if ($current !== $stockId) {
                        throw new HireHopApiException(
                            'This inventory is already linked to a different HireHop product.',
                            422,
                            'PRODUCT_IMPORT_FAILED'
                        );
                    }

                    return ['stock_id' => $current, 'inventory_id' => (int) $locked->id, 'needs_import' => false];
                }
            }

            $taken = Equipment::query()
                ->where('company_id', $companyId)
                ->where('hirehop_stock_id', $stockId)
                ->lockForUpdate()
                ->first();
            if ($taken && (int) $taken->product_id === $productId) {
                return [
                    'stock_id' => $stockId,
                    'inventory_id' => (int) $taken->id,
                    'needs_import' => false,
                ];
            }
            if ($taken) {
                throw new HireHopApiException(
                    'This HireHop product is already linked to a different product.',
                    422,
                    'PRODUCT_IMPORT_FAILED'
                );
            }

            return [
                'stock_id' => null,
                'inventory_id' => $locked ? (int) $locked->id : null,
                'needs_import' => true,
                'user_id' => (int) ($locked->user_id ?? 0),
            ];
        });

        if (($prepared['needs_import'] ?? false) !== true && !empty($prepared['stock_id'])) {
            return (string) $prepared['stock_id'];
        }

        $inventoryId = isset($prepared['inventory_id']) ? (int) $prepared['inventory_id'] : 0;
        if ($inventoryId > 0) {
            $result = HireHopInventoryImportService::link(
                $companyId,
                $inventoryId,
                $stockId,
                null,
                null,
            );
        } else {
            $userId = (int) ($prepared['user_id'] ?? 0);
            if ($userId < 1) {
                $userId = (int) User::query()
                    ->where('company_id', $companyId)
                    ->orderBy('id')
                    ->value('id');
            }
            if ($userId < 1) {
                throw new HireHopApiException(
                    'Product import failed: no provider user owns this inventory.',
                    422,
                    'PRODUCT_IMPORT_FAILED'
                );
            }

            $result = HireHopInventoryImportService::import(
                $companyId,
                $userId,
                $stockId,
                max(1, $quantity),
                null,
                true,
                $productId,
            );
        }

        $saved = HireHopService::canonicalStockId($result['body']['hirehop_stock_id'] ?? null);
        if (($result['body']['success'] ?? false) === true && $saved !== null && $saved !== '0') {
            return $saved;
        }

        $again = Equipment::query()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('hirehop_stock_id', $stockId)
            ->first();
        if ($again) {
            return $stockId;
        }

        $message = trim((string) ($result['body']['message'] ?? 'Product import failed.'));
        throw new HireHopApiException(
            $message !== '' ? $message : 'Product import failed.',
            422,
            'PRODUCT_IMPORT_FAILED'
        );
    }

    private function ensureLocalInventory(?Equipment $inventory, Product $product, int $quantity): Equipment
    {
        return DB::transaction(function () use ($inventory, $product, $quantity) {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();

            $locked = null;
            if ($inventory !== null) {
                $locked = Equipment::query()
                    ->whereKey($inventory->id)
                    ->where('company_id', $this->providerCompanyId)
                    ->lockForUpdate()
                    ->first();
            }
            if (!$locked) {
                $locked = Equipment::query()
                    ->where('company_id', $this->providerCompanyId)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->first();
            }
            if ($locked) {
                return $locked;
            }

            $userId = (int) User::query()
                ->where('company_id', $this->providerCompanyId)
                ->orderBy('id')
                ->value('id');
            if ($userId < 1) {
                throw new HireHopApiException(
                    'Product import failed: no provider user owns this inventory.',
                    422,
                    'PRODUCT_IMPORT_FAILED'
                );
            }

            return Equipment::query()->create(array_merge([
                'user_id' => $userId,
                'company_id' => $this->providerCompanyId,
                'product_id' => $product->id,
                'quantity' => max(1, $quantity),
                'rental_price' => 0,
            ], CompanyInventorySpecs::attributesFromProduct($product)));
        });
    }

    /**
     * Map PSM provider inventory + product fields onto HireHop hire-stock save fields.
     * Omits unverified / empty values. Does not send PSM IDs, images, HS_CODE, or PRICES.
     *
     * @return array<string, mixed>
     */
    public function buildHireStockPayload(Equipment $inventory, Product $product): array
    {
        $product->loadMissing(['brand', 'linearUnit', 'weightUnit']);
        $inventory->loadMissing(['linearUnit', 'weightUnit']);

        $title = self::productDisplayName($product);
        if ($title === '') {
            $title = trim((string) ($product->psm_code ?? $product->model ?? ''));
        }
        if ($title === '') {
            // TITLE is mandatory for HireHop create; use a stable non-empty fallback.
            $title = 'PSM product '.$product->id;
        }

        $payload = [
            'ID' => 0,
            'TITLE' => mb_substr($title, 0, 85),
            // Documented default: 0 = Active
            'STATUS' => 0,
            // Live HireHop stock/save requires a verified hire-stock CATEGORY_ID.
            'CATEGORY_ID' => (int) $this->resolveHireStockCategoryId($product),
        ];

        $altTitle = trim((string) ($product->model ?? ''));
        if ($altTitle !== '' && strcasecmp($altTitle, $title) !== 0) {
            $payload['ALT_TITLE'] = mb_substr($altTitle, 0, 85);
        }

        $description = trim((string) ($inventory->description ?? ''));
        if ($description !== '') {
            $payload['DESCRIPTION'] = $description;
        }

        $partNumber = trim((string) ($inventory->software_code ?? ''));
        if ($partNumber === '') {
            $partNumber = trim((string) ($product->psm_code ?? ''));
        }
        if ($partNumber !== '') {
            $payload['PART_NUMBER'] = mb_substr($partNumber, 0, 25);
        }

        $rentalPrice = $inventory->rental_price;
        if ($rentalPrice !== null && is_numeric($rentalPrice) && (float) $rentalPrice > 0) {
            // PRICE1 is documented for hire stock. PRICE_TYPE1 omitted: PSM rental_price
            // has no verified HireHop period (0=one-off … 3=weekly).
            $payload['PRICE1'] = (float) $rentalPrice;
        }

        $replaceCost = $inventory->replacement_price ?? $product->replacement_price;
        if ($replaceCost !== null && is_numeric($replaceCost) && (float) $replaceCost > 0) {
            $payload['REPLACE_COST'] = (float) $replaceCost;
        }

        $origin = trim((string) ($inventory->country_of_origin ?? $product->country_of_origin ?? ''));
        if ($origin !== '') {
            $payload['COUNTRY_ORIGIN'] = mb_substr($origin, 0, 45);
        }

        // HireHop expects WEIGHT in KG and WIDTH/LENGTH/HEIGHT in metres.
        $linearCode = self::unitCode($inventory->linearUnit ?? $product->linearUnit ?? null);
        $weightCode = self::unitCode($inventory->weightUnit ?? $product->weightUnit ?? null);

        $width = self::toMeters(
            self::firstNumeric($inventory->width, $product->width),
            $linearCode
        );
        $length = self::toMeters(
            self::firstNumeric($inventory->length, $product->length),
            $linearCode
        );
        $height = self::toMeters(
            self::firstNumeric($inventory->height, $product->height),
            $linearCode
        );
        $weight = self::toKilograms(
            self::firstNumeric($inventory->weight, $product->weight),
            $weightCode
        );

        if ($width !== null) {
            $payload['WIDTH'] = $width;
        }
        if ($length !== null) {
            $payload['LENGTH'] = $length;
        }
        if ($height !== null) {
            $payload['HEIGHT'] = $height;
        }
        if ($weight !== null) {
            $payload['WEIGHT'] = $weight;
        }

        // Never include PSM internal identifiers in the HireHop body.
        unset(
            $payload['product_id'],
            $payload['company_inventory_id'],
            $payload['company_id'],
        );

        return $payload;
    }

    public static function productDisplayName(Product $product): string
    {
        $product->loadMissing('brand');
        $brand = $product->brand->name ?? '';

        return trim($brand.' '.($product->model ?? ''));
    }

    /**
     * Resolve a HireHop hire-stock CATEGORY_ID for automatic stock create.
     *
     * Prefer provider settings (company_integrations.settings.hirehop):
     * - default_stock_category_id (verified against IS_STOCK categories)
     * - default_stock_category_name (exact unique match among IS_STOCK)
     * Then unique PSM category/sub-category name match.
     * Then the sole IS_STOCK category when only one exists.
     * Never pick an arbitrary category when multiple hire-stock categories exist.
     *
     * When a stock item still has no suitable category, reuse or create that
     * provider's rental "PSM Import" category. Configured ids, configured names,
     * and ambiguous name matches still fail exactly as before.
     */
    public function resolveHireStockCategoryId(?Product $product = null): string
    {
        $listed = $this->api->listCategories();
        $hireCategories = array_values(array_filter(
            $listed['categories'],
            static fn (array $category): bool => $category['is_stock'] === true
        ));

        if ($hireCategories === []) {
            if ($product !== null) {
                return $this->psmImportCategoryId($listed['categories']);
            }

            throw new HireHopApiException(
                'No HireHop hire-stock categories (IS_STOCK) are available for stock creation.',
                422,
                'MISSING_HIRE_CATEGORY'
            );
        }

        $settings = $this->api->hirehopSettings();
        $configuredId = HireHopService::canonicalStockId($settings['default_stock_category_id'] ?? null);
        if ($configuredId !== null && $configuredId !== '0') {
            foreach ($hireCategories as $category) {
                if ($category['id'] === $configuredId) {
                    return $configuredId;
                }
            }

            throw new HireHopApiException(
                'Configured HireHop default_stock_category_id is not a hire-stock category.',
                422,
                'INVALID_CATEGORY_ID'
            );
        }

        $configuredName = trim((string) ($settings['default_stock_category_name'] ?? ''));
        if ($configuredName !== '') {
            return $this->uniqueCategoryIdByName($hireCategories, $configuredName, 'configured default_stock_category_name');
        }

        if ($product !== null) {
            $product->loadMissing(['category', 'subCategory']);
            foreach ([
                trim((string) ($product->subCategory->name ?? '')),
                trim((string) ($product->category->name ?? '')),
            ] as $candidate) {
                if ($candidate === '') {
                    continue;
                }
                $matches = $this->categoriesMatchingName($hireCategories, $candidate);
                if (count($matches) === 1) {
                    return (string) $matches[0]['id'];
                }
                if (count($matches) > 1) {
                    throw new HireHopApiException(
                        'Multiple HireHop hire-stock categories match "'.$candidate.'"; set default_stock_category_id.',
                        422,
                        'AMBIGUOUS_HIRE_CATEGORY'
                    );
                }
            }
        }

        if (count($hireCategories) === 1) {
            return (string) $hireCategories[0]['id'];
        }

        if ($product !== null) {
            return $this->psmImportCategoryId($listed['categories']);
        }

        $names = array_values(array_filter(array_map(
            static fn (array $category): string => trim((string) ($category['name'] ?? '')),
            $hireCategories
        )));

        throw new HireHopApiException(
            'Multiple HireHop hire-stock categories exist ('.implode(', ', $names)
            .'); set company_integrations.settings.hirehop.default_stock_category_id.',
            422,
            'AMBIGUOUS_HIRE_CATEGORY'
        );
    }

    /**
     * Provider-scoped rental category named "PSM Import".
     * A same-named category with IS_STOCK=0 is ignored. One stock match is reused.
     * None is created on this company's HireHop account.
     *
     * @param  list<array{id: string, name: string, is_stock?: bool}>  $categories
     */
    private function psmImportCategoryId(array $categories): string
    {
        $matches = array_values(array_filter(
            $categories,
            static fn (array $category): bool => ($category['is_stock'] ?? false) === true
                && HireHopService::isPsmImportCategoryName((string) ($category['name'] ?? ''))
        ));

        if (count($matches) === 1) {
            return (string) $matches[0]['id'];
        }

        if (count($matches) > 1) {
            throw new HireHopApiException(
                'Multiple HireHop hire-stock categories are named "PSM Import".',
                422,
                'AMBIGUOUS_HIRE_CATEGORY'
            );
        }

        return $this->api->createPsmImportCategory();
    }

    /**
     * @param  list<array{id: string, name: string}>  $categories
     */
    private function uniqueCategoryIdByName(array $categories, string $name, string $context): string
    {
        $matches = $this->categoriesMatchingName($categories, $name);
        if (count($matches) === 1) {
            return (string) $matches[0]['id'];
        }
        if ($matches === []) {
            throw new HireHopApiException(
                'No HireHop hire-stock category matches '.$context.' "'.$name.'".',
                422,
                'NO_MATCHING_CATEGORY'
            );
        }

        throw new HireHopApiException(
            'Multiple HireHop hire-stock categories match '.$context.' "'.$name.'".',
            422,
            'AMBIGUOUS_HIRE_CATEGORY'
        );
    }

    /**
     * @param  list<array{id: string, name: string}>  $categories
     * @return list<array{id: string, name: string}>
     */
    private function categoriesMatchingName(array $categories, string $name): array
    {
        return array_values(array_filter(
            $categories,
            static fn (array $category): bool => strcasecmp(trim((string) ($category['name'] ?? '')), $name) === 0
        ));
    }

    /**
     * Product IDs previously marked as uncertain HireHop stock creates (do not auto-retry create).
     *
     * @param  list<array<string, mixed>>|null  $missing
     * @return list<int>
     */
    public static function uncertainStockCreateProductIds(?array $missing): array
    {
        if (!is_array($missing) || $missing === []) {
            return [];
        }

        $ids = [];
        foreach ($missing as $row) {
            if (!is_array($row)) {
                continue;
            }
            $reason = strtolower((string) ($row['reason'] ?? ''));
            if (!str_contains($reason, 'stock_creation_uncertain')) {
                continue;
            }
            $productId = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            if ($productId > 0) {
                $ids[] = $productId;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function unitCode(mixed $unit): ?string
    {
        if (!is_object($unit)) {
            return null;
        }

        $code = strtolower(trim((string) ($unit->code ?? '')));
        if ($code !== '') {
            return $code;
        }

        $name = strtolower(trim((string) ($unit->name ?? '')));

        return $name !== '' ? $name : null;
    }

    private static function firstNumeric(mixed ...$values): ?float
    {
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return null;
    }

    /**
     * Convert a linear measure to metres for HireHop WIDTH/LENGTH/HEIGHT.
     * Returns null when the unit is unknown so we omit rather than send wrong values.
     */
    private static function toMeters(?float $value, ?string $unit): ?float
    {
        if ($value === null) {
            return null;
        }

        $u = strtolower(trim((string) $unit));
        if ($u === '' || in_array($u, ['m', 'meter', 'metre', 'meters', 'metres'], true)) {
            return round($value, 4);
        }
        if (in_array($u, ['cm', 'centimeter', 'centimetre', 'centimeters', 'centimetres'], true)) {
            return round($value / 100, 4);
        }
        if (in_array($u, ['mm', 'millimeter', 'millimetre', 'millimeters', 'millimetres'], true)) {
            return round($value / 1000, 4);
        }
        if (in_array($u, ['in', 'inch', 'inches'], true)) {
            return round($value * 0.0254, 4);
        }
        if (in_array($u, ['ft', 'foot', 'feet'], true)) {
            return round($value * 0.3048, 4);
        }

        return null;
    }

    /**
     * Convert weight to kilograms for HireHop WEIGHT.
     */
    private static function toKilograms(?float $value, ?string $unit): ?float
    {
        if ($value === null) {
            return null;
        }

        $u = strtolower(trim((string) $unit));
        if ($u === '' || in_array($u, ['kg', 'kilogram', 'kilograms'], true)) {
            return round($value, 4);
        }
        if (in_array($u, ['g', 'gram', 'grams'], true)) {
            return round($value / 1000, 4);
        }
        if (in_array($u, ['lb', 'lbs', 'pound', 'pounds'], true)) {
            return round($value * 0.45359237, 4);
        }

        return null;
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

    /**
     * Job memo (HireHop "details") — must NOT include Private Message or Offer Requirements.
     * Those are transferred as separate HireHop Notes via notes_save.php.
     */
    protected static function buildJobDetails(RentalJob $rentalJob, SupplyJob $supplyJob): string
    {
        $chunks = [];
        $global = trim((string) ($rentalJob->global_message ?? ''));
        if ($global !== '') {
            $chunks[] = 'Global message: '.$global;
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

        // Company-only, telephone-only, and name-only matches are intentionally ignored.
        // Require exact email or exact company+name to avoid linking the wrong customer.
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
