<?php

namespace App\Jobs;

use App\Exceptions\FlexSearchUnavailableException;
use App\Models\Equipment;
use App\Models\FlexIntegrationLog;
use App\Models\FlexSalesQuoteSyncLog;
use App\Models\RentalJob;
use App\Models\RentalRequestProviderQuote;
use App\Models\SupplyJob;
use App\Services\FlexIntegrationLogger;
use App\Services\FlexIntegrationService;
use App\Support\FlexIntegrationDebugLog;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Runs synchronously when dispatched (does not implement ShouldQueue).
 * Flex quote creation is not queued.
 */
class CreateFlexQuoteFromRentalRequestJob
{
    use Dispatchable, SerializesModels;

    public function __construct(public int $rentalJobId) {}

    public function handle(): void
    {
        $rentalJob = RentalJob::query()
            ->with([
                'user.profile',
                'supplyJobs.provider',
                'supplyJobs.products.product.brand',
            ])
            ->find($this->rentalJobId);

        if (!$rentalJob || !$rentalJob->user) {
            FlexIntegrationDebugLog::warning($this->rentalJobId, null, 'FLEX_QUOTE_JOB', 'ABORTED', [
                'reason' => 'rental_job_or_requester_missing',
            ]);

            return;
        }

        FlexIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'FLEX_QUOTE_JOB',
            'STARTED',
            [
                'supply_jobs_count' => $rentalJob->supplyJobs->count(),
                'execution' => 'synchronous',
            ],
            'Process each supply job: check Flex integration, create client/quote, attach products',
        );

        foreach ($rentalJob->supplyJobs as $supplyJob) {
            $this->processSupplyJob($rentalJob, $supplyJob);
        }

        FlexIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'FLEX_QUOTE_JOB',
            'SUMMARY',
            [],
            'Roll up flex_sync_status onto rental_jobs',
        );

        $this->refreshRentalJobFlexSummary($rentalJob->id);

        FlexIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'FLEX_QUOTE_JOB',
            'ALL_PROVIDERS_DONE',
            [],
            'Done — inspect storage/logs/flex-integration.log and flex_integration_logs table',
        );
    }

    protected function processSupplyJob(RentalJob $rentalJob, SupplyJob $supplyJob): void
    {
        $steps = [];
        $appendStep = function (string $message) use (&$steps) {
            $steps[] = $message;
        };

        $providerId = (int) $supplyJob->provider_id;
        $ilog = new FlexIntegrationLogger($rentalJob->id, $providerId);

        FlexIntegrationDebugLog::resetStepCounter($rentalJob->id, $providerId);

        FlexIntegrationDebugLog::step(
            $rentalJob->id,
            $providerId,
            'PROVIDER_PROCESSING',
            'STARTED',
            ['supply_job_id' => $supplyJob->id],
            'Check whether provider uses Flex rental software and has company_integrations row',
        );

        $appendStep('Flex integration started for provider supply job');

        $ilog->log(
            FlexIntegrationLog::ACTION_CHECK_INTEGRATION,
            FlexIntegrationLog::STATUS_PROCESSING,
            null,
            ['supply_job_id' => $supplyJob->id],
            null,
        );

        $syncLog = FlexSalesQuoteSyncLog::query()->create([
            'rental_job_id' => $rentalJob->id,
            'supply_job_id' => $supplyJob->id,
            'provider_company_id' => $providerId,
            'status' => FlexIntegrationService::SYNC_PENDING,
            'steps' => $steps,
        ]);

        if (!FlexIntegrationService::checkCompanyIntegration($providerId)) {
            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CHECK_INTEGRATION',
                'SKIPPED',
                ['reason' => 'not_flex_provider_or_no_integration_row'],
                'Skip Flex for this provider; process next supply job',
            );
            $appendStep('Skipped: provider has no Flex integration');
            $ilog->log(
                FlexIntegrationLog::ACTION_CHECK_INTEGRATION,
                FlexIntegrationLog::STATUS_SKIPPED,
                null,
                ['reason' => 'rental_software_or_integration'],
                null,
            );
            $syncLog->update(['status' => FlexIntegrationService::SYNC_COMPLETED, 'steps' => $steps]);

            return;
        }

        FlexIntegrationDebugLog::step(
            $rentalJob->id,
            $providerId,
            'CHECK_INTEGRATION',
            'SUCCESS',
            ['supply_job_id' => $supplyJob->id],
            'Load Flex credentials from company_integrations and run pre-flight diagnostics',
        );

        $ilog->log(
            FlexIntegrationLog::ACTION_CHECK_INTEGRATION,
            FlexIntegrationLog::STATUS_SUCCESS,
            null,
            ['supply_job_id' => $supplyJob->id],
            null,
        );

        if ($supplyJob->flex_sales_quote_id) {
            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_QUOTE',
                'SKIPPED',
                [
                    'reason' => 'flex_sales_quote_id_already_set',
                    'existing_flex_quote_id' => $supplyJob->flex_sales_quote_id,
                ],
                'Skip quote creation; process next supply job',
            );
            $appendStep('Skipped: flex_sales_quote_id already set (duplicate prevention)');
            $ilog->log(
                FlexIntegrationLog::ACTION_CREATE_QUOTE,
                FlexIntegrationLog::STATUS_SKIPPED,
                null,
                ['existing_flex_quote_id' => $supplyJob->flex_sales_quote_id],
                null,
                null,
                $supplyJob->flex_sales_quote_id,
            );
            $syncLog->update([
                'status' => FlexIntegrationService::SYNC_COMPLETED,
                'flex_sales_quote_id' => $supplyJob->flex_sales_quote_id,
                'flex_sales_quote_number' => $supplyJob->flex_sales_quote_number,
                'steps' => $steps,
            ]);

            return;
        }

        $service = FlexIntegrationService::forProviderCompany($providerId);
        if (!$service) {
            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CHECK_INTEGRATION',
                'SKIPPED',
                ['reason' => 'incomplete_flex_api_credentials'],
                'Skip Flex for this provider; process next supply job',
            );
            $appendStep('Skipped: Flex credentials incomplete');
            $ilog->log(
                FlexIntegrationLog::ACTION_CHECK_INTEGRATION,
                FlexIntegrationLog::STATUS_SKIPPED,
                null,
                ['reason' => 'incomplete_credentials'],
                null,
            );
            $syncLog->update(['status' => FlexIntegrationService::SYNC_COMPLETED, 'steps' => $steps]);

            return;
        }

        $service->setFlexLogger($ilog);
        $service->setRentalRequestId($rentalJob->id);

        $service->logPreFlightDiagnostics($rentalJob->id);

        $supplyJob->flex_sync_status = FlexIntegrationService::SYNC_PROCESSING;
        $supplyJob->save();

        $attached = [];
        $missing = [];
        $missingForEmail = [];
        $flexClientId = null;
        $quoteId = null;
        $quoteNumber = null;

        try {
            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_CLIENT',
                'STARTED',
                [],
                'Search Flex contact by requester name only, then create sales quote',
            );

            $flexClientId = $service->getOrCreateClient($rentalJob->user);
            $appendStep('Client resolved in Flex');

            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_CLIENT',
                'SUCCESS',
                ['flex_client_id' => $flexClientId],
                'Create Flex sales quote with clientId, dates, and referral source',
            );

            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_QUOTE',
                'STARTED',
                ['flex_client_id' => $flexClientId],
                'POST /f5/api/element/ to create sales quote',
            );

            $quote = $service->createSalesQuote($rentalJob, $flexClientId);
            $quoteId = $quote['id'];
            $quoteNumber = $quote['number'];
            // Commit the quote id before venue, notes, or equipment calls.
            $this->persistFlexQuoteIdentity($supplyJob, $quoteId, $quoteNumber);
            $appendStep('Sales quote created in Flex');

            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_QUOTE',
                'SUCCESS',
                [
                    'flex_quote_id' => $quoteId,
                    'flex_quote_number' => $quoteNumber,
                ],
                'Set quote venue address and optional notes, then attach products',
            );

            $venueSet = $service->setQuoteVenueAddress($quoteId, $rentalJob);
            if ($venueSet) {
                $appendStep('Quote venue address set in Flex');
            }

            $noteAdded = $service->addQuoteNoteFromRentalMessages($quoteId, $rentalJob, $supplyJob);
            if ($noteAdded) {
                $appendStep('Quote note added from rental request messages');
            }

            foreach ($supplyJob->products as $line) {
                $product = $line->product;
                if (!$product) {
                    continue;
                }

                $qty = (int) ($line->required_quantity ?? $line->offered_quantity ?? 0);
                if ($qty < 1) {
                    continue;
                }

                $displayName = FlexIntegrationService::productDisplayName($product);

                FlexIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'PRODUCT_LINE',
                    'STARTED',
                    [
                        'product_id' => $product->id,
                        'name' => $displayName,
                        'quantity' => $qty,
                    ],
                    'Resolve flex_resource_id from equipment cache or Flex inventory search',
                );

                $inventory = Equipment::query()
                    ->where('company_id', $providerId)
                    ->where('product_id', $product->id)
                    ->first();

                $cachedFlexResourceId = $inventory?->flex_resource_id;

                try {
                    $flexResourceId = $service->resolveFlexResourceForProduct(
                        $displayName,
                        $cachedFlexResourceId !== null && $cachedFlexResourceId !== '' ? (string) $cachedFlexResourceId : null,
                        (int) $product->id,
                    );
                } catch (FlexSearchUnavailableException $e) {
                    $missing[] = $displayName . ' (Flex search failed)';
                    $ilog->log(
                        FlexIntegrationLog::ACTION_SEARCH_PRODUCT,
                        FlexIntegrationLog::STATUS_FAILED,
                        null,
                        [
                            'operation' => 'product_search',
                            'product_id' => $product->id,
                            'supply_job_id' => $supplyJob->id,
                            'rental_request_id' => $rentalJob->id,
                            'quantity' => $qty,
                        ],
                        ['skipped_creation' => true],
                        $e->getMessage(),
                    );
                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'PRODUCT_SEARCH',
                        'FAILED',
                        [
                            'product_id' => $product->id,
                            'quantity' => $qty,
                            'error' => $e->getMessage(),
                        ],
                        'Skip inventory creation for this line; continue with the next product',
                    );
                    $appendStep('Flex product search failed; inventory creation skipped: ' . $displayName);

                    continue;
                }

                if (!$flexResourceId) {
                    $missing[] = $displayName;
                    $missingForEmail[] = ['name' => $displayName, 'quantity' => $qty];
                    $ilog->log(
                        FlexIntegrationLog::ACTION_PRODUCT_NOT_FOUND,
                        FlexIntegrationLog::STATUS_FAILED,
                        null,
                        ['product_id' => $product->id, 'name' => $displayName, 'quantity' => $qty],
                        null,
                        'Not found or created in Flex inventory',
                    );
                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'PRODUCT_NOT_FOUND',
                        'FAILED',
                        [
                            'product_id' => $product->id,
                            'name' => $displayName,
                            'quantity' => $qty,
                        ],
                        'Skip this product; continue with next supply job product line',
                    );
                    $appendStep('Product missing in Flex: ' . $displayName);

                    continue;
                }

                FlexIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'PRODUCT_RESOLVED',
                    'READY',
                    [
                        'product_id' => $product->id,
                        'flex_resource_id' => $flexResourceId,
                        'name' => $displayName,
                    ],
                    'POST financial-document-line-item add-resource for this product',
                );

                try {
                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_QUOTE',
                        'STARTED',
                        [
                            'product_id' => $product->id,
                            'flex_resource_id' => $flexResourceId,
                            'quantity' => $qty,
                            'flex_quote_id' => $quoteId,
                        ],
                        'POST add-resource then track fin-doc-quick-line-added',
                    );

                    $attachResult = $service->attachProductToSalesQuote($quoteId, $flexResourceId, $qty);
                    $service->trackFinDocQuickLineAdded();

                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_QUOTE',
                        'SUCCESS',
                        [
                            'product_id' => $product->id,
                            'flex_line_item_id' => $attachResult['flex_product_id'],
                        ],
                        'Process next product line or finalize sync status',
                    );

                    $attached[] = [
                        'product_id' => $product->id,
                        'name' => $displayName,
                        'quantity' => $qty,
                        'flex_resource_id' => $flexResourceId,
                        'flex_line_item_id' => $attachResult['flex_product_id'],
                    ];
                } catch (\Throwable $e) {
                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_QUOTE',
                        'FAILED',
                        [
                            'product_id' => $product->id,
                            'error' => $e->getMessage(),
                        ],
                        'Continue with next product line; mark this product as missing',
                    );
                    $missing[] = $displayName . ' (attach failed)';
                    $missingForEmail[] = ['name' => $displayName . ' (attach failed)', 'quantity' => $qty];
                    $appendStep('Flex error attaching product: ' . $e->getMessage());
                }
            }

            if ($missingForEmail !== []) {
                $supplyJob->provider?->loadMissing('getDefaultcontact');
                if ($supplyJob->provider) {
                    FlexIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'MISSING_PRODUCTS_EMAIL',
                        'STARTED',
                        ['missing_count' => count($missingForEmail)],
                        'Email provider about products not found in Flex inventory',
                    );
                    $service->sendMissingProductsEmail($supplyJob->provider, $rentalJob, $missingForEmail);
                }
            }

            if ($missing === []) {
                $syncStatus = FlexIntegrationService::SYNC_COMPLETED;
            } elseif ($attached === []) {
                $syncStatus = FlexIntegrationService::SYNC_FAILED;
            } else {
                $syncStatus = FlexIntegrationService::SYNC_PARTIAL;
            }

            $this->persistFlexQuoteIdentity($supplyJob, $quoteId, $quoteNumber);
            $supplyJob->flex_sync_status = $syncStatus;
            $supplyJob->save();

            $recordedQuoteId = $this->preferStoredExternalId($quoteId, $supplyJob->flex_sales_quote_id);
            $recordedQuoteNumber = $this->preferStoredExternalId($quoteNumber, $supplyJob->flex_sales_quote_number);

            RentalRequestProviderQuote::query()->updateOrCreate(
                [
                    'rental_request_id' => $rentalJob->id,
                    'provider_id' => $providerId,
                ],
                [
                    'supply_job_id' => $supplyJob->id,
                    'flex_quote_id' => $recordedQuoteId,
                    'flex_quote_number' => $recordedQuoteNumber,
                    'status' => $syncStatus,
                ],
            );

            $syncLog->update([
                'status' => $syncStatus,
                'flex_client_id' => $flexClientId,
                'flex_sales_quote_id' => $recordedQuoteId,
                'flex_sales_quote_number' => $recordedQuoteNumber,
                'products_attached' => $attached,
                'products_missing' => $missing,
                'steps' => $steps,
            ]);

            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'PROVIDER_PROCESSING',
                'FINISHED',
                [
                    'sync_status' => $syncStatus,
                    'flex_quote_id' => $quoteId,
                    'attached_count' => count($attached),
                    'missing_count' => count($missing),
                    'rental_request_id' => $rentalJob->id,
                    'provider_id' => $providerId,
                ],
                'Process next supply job or refresh rental job Flex summary',
            );

            \Illuminate\Support\Facades\Log::info('Flex Integration: Provider sync final success', [
                'rental_request_id' => $rentalJob->id,
                'provider_id' => $providerId,
                'flex_company_base_url' => $service->getBaseUrlForLogging(),
                'sync_status' => $syncStatus,
                'flex_quote_id' => $quoteId,
                'flex_quote_number' => $quoteNumber,
                'attached_count' => count($attached),
                'missing_count' => count($missing),
            ]);
        } catch (\Throwable $e) {
            FlexIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'FLEX_QUOTE_FLOW',
                'FAILED',
                [
                    'supply_job_id' => $supplyJob->id,
                    'error' => $e->getMessage(),
                ],
                'Mark supply job FAILED and continue with next provider',
            );

            $appendStep('Flex error: ' . $e->getMessage());

            $ilog->log(
                FlexIntegrationLog::ACTION_API_ERROR,
                FlexIntegrationLog::STATUS_FAILED,
                null,
                [
                    'supply_job_id' => $supplyJob->id,
                    'rental_request_id' => $rentalJob->id,
                    'operation' => $e instanceof FlexSearchUnavailableException ? 'contact_search' : 'flex_sync',
                ],
                null,
                $e->getMessage(),
                $quoteId,
            );

            $supplyJob->flex_sync_status = FlexIntegrationService::SYNC_FAILED;
            $supplyJob->save();

            $recordedQuoteId = $this->preferStoredExternalId($quoteId, $supplyJob->flex_sales_quote_id);
            $recordedQuoteNumber = $this->preferStoredExternalId($quoteNumber, $supplyJob->flex_sales_quote_number);

            RentalRequestProviderQuote::query()->updateOrCreate(
                [
                    'rental_request_id' => $rentalJob->id,
                    'provider_id' => $providerId,
                ],
                [
                    'supply_job_id' => $supplyJob->id,
                    'flex_quote_id' => $recordedQuoteId,
                    'flex_quote_number' => $recordedQuoteNumber,
                    'status' => FlexIntegrationService::SYNC_FAILED,
                ],
            );

            $syncLog->update([
                'status' => FlexIntegrationService::SYNC_FAILED,
                'flex_client_id' => $flexClientId,
                'flex_sales_quote_id' => $recordedQuoteId,
                'flex_sales_quote_number' => $recordedQuoteNumber,
                'products_attached' => $attached,
                'products_missing' => $missing,
                'error_message' => $e->getMessage(),
                'steps' => $steps,
            ]);
        }
    }

    /**
     * Store a validated Flex quote id on the supply job before later API calls.
     * Empty values are ignored. A different id already stored on the row is left unchanged.
     */
    protected function persistFlexQuoteIdentity(SupplyJob $supplyJob, ?string $quoteId, ?string $quoteNumber): void
    {
        $quoteId = trim((string) $quoteId);
        if ($quoteId === '') {
            return;
        }

        $existing = trim((string) ($supplyJob->flex_sales_quote_id ?? ''));
        if ($existing !== '' && $existing !== $quoteId) {
            return;
        }

        $supplyJob->flex_sales_quote_id = $quoteId;
        $quoteNumber = trim((string) $quoteNumber);
        if ($quoteNumber !== '') {
            $supplyJob->flex_sales_quote_number = $quoteNumber;
        }
        $supplyJob->save();
    }

    protected function preferStoredExternalId(?string $incoming, ?string $stored): ?string
    {
        $incoming = trim((string) $incoming);
        if ($incoming !== '') {
            return $incoming;
        }

        $stored = trim((string) $stored);

        return $stored !== '' ? $stored : null;
    }

    protected function refreshRentalJobFlexSummary(int $rentalJobId): void
    {
        $supplyJobs = SupplyJob::query()
            ->where('rental_job_id', $rentalJobId)
            ->get();

        $withStatus = $supplyJobs->filter(fn (SupplyJob $sj) => $sj->flex_sync_status !== null && $sj->flex_sync_status !== '');
        if ($withStatus->isEmpty()) {
            return;
        }

        $values = $withStatus->pluck('flex_sync_status')->unique()->values()->all();

        $overall = FlexIntegrationService::SYNC_COMPLETED;
        if (in_array(FlexIntegrationService::SYNC_FAILED, $values, true)) {
            if (in_array(FlexIntegrationService::SYNC_COMPLETED, $values, true) || in_array(FlexIntegrationService::SYNC_PARTIAL, $values, true)) {
                $overall = FlexIntegrationService::SYNC_PARTIAL;
            } else {
                $overall = FlexIntegrationService::SYNC_FAILED;
            }
        } elseif (in_array(FlexIntegrationService::SYNC_PARTIAL, $values, true)) {
            $overall = FlexIntegrationService::SYNC_PARTIAL;
        }

        $quoted = $supplyJobs->filter(fn (SupplyJob $sj) => !empty($sj->flex_sales_quote_id));
        $rentalJob = RentalJob::query()->find($rentalJobId);
        if (!$rentalJob) {
            return;
        }

        if ($quoted->count() === 1) {
            $first = $quoted->first();
            $rentalJob->flex_sales_quote_id = $first->flex_sales_quote_id;
            $rentalJob->flex_sales_quote_number = $first->flex_sales_quote_number;
        } else {
            $rentalJob->flex_sales_quote_id = null;
            $rentalJob->flex_sales_quote_number = null;
        }

        $rentalJob->flex_sync_status = $overall;
        $rentalJob->save();
    }
}
