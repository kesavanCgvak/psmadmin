<?php

namespace App\Jobs;

use App\Exceptions\HireHopApiException;
use App\Models\Equipment;
use App\Models\HireHopIntegrationLog;
use App\Models\HireHopJobSyncLog;
use App\Models\RentalJob;
use App\Models\RentalRequestProviderQuote;
use App\Models\SupplyJob;
use App\Services\HireHopIntegrationLogger;
use App\Services\HireHopIntegrationService;
use App\Support\HireHopIntegrationDebugLog;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Runs synchronously when dispatched (does not implement ShouldQueue).
 * HireHop job creation is not queued — mirrors Flex/Rentman create-rental jobs.
 */
class CreateHireHopJobFromRentalRequestJob
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public int $rentalJobId,
        public ?int $supplyJobId = null,
    ) {}

    public function handle(): void
    {
        $rentalJob = RentalJob::query()
            ->with([
                'user.profile',
                'user.company.country',
                'user.company.state',
                'user.company.city',
                'supplyJobs.provider.rentalSoftware',
                'supplyJobs.products.product.brand',
            ])
            ->find($this->rentalJobId);

        if (!$rentalJob || !$rentalJob->user) {
            HireHopIntegrationDebugLog::warning($this->rentalJobId, null, 'HIREHOP_JOB', 'ABORTED', [
                'reason' => 'rental_job_or_requester_missing',
            ]);

            return;
        }

        $supplyJobs = $rentalJob->supplyJobs;
        if ($this->supplyJobId !== null) {
            $supplyJobs = $supplyJobs->where('id', $this->supplyJobId)->values();
            if ($supplyJobs->isEmpty()) {
                HireHopIntegrationDebugLog::warning($this->rentalJobId, null, 'HIREHOP_JOB', 'ABORTED', [
                    'reason' => 'supply_job_not_on_rental',
                    'supply_job_id' => $this->supplyJobId,
                ]);

                return;
            }
        }

        HireHopIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'HIREHOP_JOB',
            'STARTED',
            [
                'supply_jobs_count' => $supplyJobs->count(),
                'supply_job_id_filter' => $this->supplyJobId,
                'execution' => 'synchronous',
            ],
            'Process each supply job: check HireHop integration, create contact/job, attach products',
        );

        foreach ($supplyJobs as $supplyJob) {
            $this->processSupplyJob($rentalJob, $supplyJob);
        }

        HireHopIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'HIREHOP_JOB',
            'SUMMARY',
            [],
            'Roll up hirehop_sync_status onto rental_jobs',
        );

        $this->refreshRentalJobHireHopSummary($rentalJob->id);

        HireHopIntegrationDebugLog::step(
            $rentalJob->id,
            null,
            'HIREHOP_JOB',
            'ALL_PROVIDERS_DONE',
            [],
            'Done — inspect storage/logs/hirehop-integration.log and hirehop_integration_logs table',
        );
    }

    protected function processSupplyJob(RentalJob $rentalJob, SupplyJob $supplyJob): void
    {
        $steps = [];
        $appendStep = function (string $message) use (&$steps) {
            $steps[] = $message;
        };

        $providerId = (int) $supplyJob->provider_id;
        $ilog = new HireHopIntegrationLogger($rentalJob->id, $providerId, (int) $supplyJob->id);

        HireHopIntegrationDebugLog::resetStepCounter($rentalJob->id, $providerId);

        HireHopIntegrationDebugLog::step(
            $rentalJob->id,
            $providerId,
            'PROVIDER_PROCESSING',
            'STARTED',
            ['supply_job_id' => $supplyJob->id],
            'Check whether provider uses HireHop rental software and has company_integrations row',
        );

        $appendStep('HireHop integration started for provider supply job');

        $ilog->log(
            HireHopIntegrationLog::ACTION_CHECK_INTEGRATION,
            HireHopIntegrationLog::STATUS_PROCESSING,
            null,
            ['supply_job_id' => $supplyJob->id],
            null,
        );

        $syncLog = HireHopJobSyncLog::query()->create([
            'rental_job_id' => $rentalJob->id,
            'supply_job_id' => $supplyJob->id,
            'provider_company_id' => $providerId,
            'status' => HireHopIntegrationService::SYNC_PENDING,
            'steps' => $steps,
        ]);

        if (!HireHopIntegrationService::checkCompanyIntegration($providerId)) {
            HireHopIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CHECK_INTEGRATION',
                'SKIPPED',
                ['reason' => 'not_hirehop_provider_or_no_integration_row'],
                'Skip HireHop for this provider; process next supply job',
            );
            $appendStep('Skipped: provider has no HireHop integration');
            $ilog->log(
                HireHopIntegrationLog::ACTION_CHECK_INTEGRATION,
                HireHopIntegrationLog::STATUS_SKIPPED,
                null,
                ['reason' => 'rental_software_or_integration'],
                null,
            );

            $supplyJob->hirehop_sync_status = HireHopIntegrationService::SYNC_SKIPPED;
            $supplyJob->hirehop_last_sync_attempt_at = now();
            $supplyJob->hirehop_sync_error = null;
            $supplyJob->save();

            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_SKIPPED,
                'steps' => $steps,
            ]);

            return;
        }

        HireHopIntegrationDebugLog::step(
            $rentalJob->id,
            $providerId,
            'CHECK_INTEGRATION',
            'SUCCESS',
            ['supply_job_id' => $supplyJob->id],
            'Load HireHop credentials and continue',
        );

        $ilog->log(
            HireHopIntegrationLog::ACTION_CHECK_INTEGRATION,
            HireHopIntegrationLog::STATUS_SUCCESS,
            null,
            ['supply_job_id' => $supplyJob->id],
            null,
        );

        $service = HireHopIntegrationService::forProviderCompany($providerId);
        if (!$service) {
            HireHopIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CHECK_INTEGRATION',
                'SKIPPED',
                ['reason' => 'incomplete_or_invalid_hirehop_credentials'],
                'Skip HireHop for this provider; process next supply job',
            );
            $appendStep('Skipped: HireHop credentials incomplete or invalid');
            $ilog->log(
                HireHopIntegrationLog::ACTION_CHECK_INTEGRATION,
                HireHopIntegrationLog::STATUS_SKIPPED,
                null,
                ['reason' => 'incomplete_credentials'],
                null,
            );

            $supplyJob->hirehop_sync_status = HireHopIntegrationService::SYNC_FAILED;
            $supplyJob->hirehop_last_sync_attempt_at = now();
            $supplyJob->hirehop_sync_error = 'HireHop credentials unavailable';
            $supplyJob->save();

            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_FAILED,
                'error_message' => 'HireHop credentials unavailable',
                'steps' => $steps,
            ]);

            return;
        }

        // Concurrent duplicate protection + durable job-id short-circuit.
        $lockResult = DB::transaction(function () use ($supplyJob) {
            /** @var SupplyJob|null $row */
            $row = SupplyJob::query()->whereKey($supplyJob->id)->lockForUpdate()->first();
            if (!$row) {
                return ['action' => 'missing', 'row' => null];
            }

            if ($row->hirehop_sync_status === HireHopIntegrationService::SYNC_COMPLETED
                && !empty($row->hirehop_job_id)
            ) {
                return ['action' => 'already_completed', 'row' => $row];
            }

            if (HireHopIntegrationService::isUncertainJobCreation(
                $row->hirehop_sync_status,
                $row->hirehop_job_id ? (string) $row->hirehop_job_id : null,
            )) {
                // Do not auto-create another HireHop job; client_ref lookup is not verified.
                return ['action' => 'requires_investigation', 'row' => $row];
            }

            if ($row->hirehop_sync_status === HireHopIntegrationService::SYNC_PROCESSING) {
                $lockSeconds = max(60, (int) config('hirehop.processing_lock_seconds', 300));
                $attemptAt = $row->hirehop_last_sync_attempt_at;
                $stale = $attemptAt === null || $attemptAt->lt(now()->subSeconds($lockSeconds));

                if (!$stale) {
                    // Active processing: DB lock is released before HireHop HTTP calls, so
                    // another request must not start a parallel create/attach.
                    return ['action' => 'in_progress', 'row' => $row];
                }

                if (empty($row->hirehop_job_id)) {
                    // Stale without a confirmed job ID: original HTTP may still have created
                    // a HireHop job. Do not reclaim for automatic recreate.
                    $uncertainMessage = 'HireHop job creation was interrupted and the outcome is uncertain. '
                        .'Investigate in HireHop before retrying to avoid duplicate jobs.';
                    $row->hirehop_sync_status = HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION;
                    $row->hirehop_sync_error = $uncertainMessage;
                    $row->hirehop_last_sync_attempt_at = now();
                    $row->save();

                    return ['action' => 'requires_investigation', 'row' => $row];
                }

                // Stale with an existing HireHop job ID: safe to reclaim for product resume only.
            }

            $row->hirehop_sync_status = HireHopIntegrationService::SYNC_PROCESSING;
            $row->hirehop_last_sync_attempt_at = now();
            $row->hirehop_sync_error = null;
            $row->save();

            return ['action' => 'proceed', 'row' => $row];
        });

        $locked = $lockResult['row'] ?? null;
        $lockAction = (string) ($lockResult['action'] ?? 'missing');

        if ($lockAction === 'missing' || !$locked) {
            $appendStep('Aborted: supply job missing during lock');
            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_FAILED,
                'error_message' => 'Supply job missing',
                'steps' => $steps,
            ]);

            return;
        }

        if ($lockAction === 'in_progress') {
            $appendStep('Aborted: another HireHop sync is already creating a job for this supply job');
            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_PROCESSING,
                'error_message' => 'Sync already in progress',
                'steps' => $steps,
            ]);

            return;
        }

        if ($lockAction === 'requires_investigation') {
            $appendStep('Aborted: prior HireHop job creation is uncertain; refusing automatic recreate');
            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION,
                'error_message' => $locked->hirehop_sync_error
                    ?: 'HireHop job creation outcome is uncertain; investigate before retrying',
                'steps' => $steps,
            ]);

            return;
        }

        // Reload so product sync state (JSON) and relations are current after the lock write.
        $supplyJob = SupplyJob::query()
            ->with(['products.product.brand', 'provider'])
            ->find($locked->id) ?? $locked;

        if ($lockAction === 'already_completed'
            || ($supplyJob->hirehop_sync_status === HireHopIntegrationService::SYNC_COMPLETED
                && !empty($supplyJob->hirehop_job_id))
        ) {
            HireHopIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'CREATE_JOB',
                'SKIPPED',
                [
                    'reason' => 'hirehop_job_already_completed',
                    'existing_hirehop_job_id' => $supplyJob->hirehop_job_id,
                ],
                'Skip; process next supply job',
            );
            $appendStep('Skipped: HireHop job already completed (duplicate prevention)');
            $ilog->log(
                HireHopIntegrationLog::ACTION_CREATE_JOB,
                HireHopIntegrationLog::STATUS_SKIPPED,
                null,
                ['existing_hirehop_job_id' => $supplyJob->hirehop_job_id],
                null,
                null,
                (string) $supplyJob->hirehop_job_id,
            );
            $syncLog->update([
                'status' => HireHopIntegrationService::SYNC_COMPLETED,
                'hirehop_client_id' => $supplyJob->hirehop_client_id,
                'hirehop_job_id' => $supplyJob->hirehop_job_id,
                'products_attached' => $supplyJob->hirehop_products_synced,
                'steps' => $steps,
            ]);

            return;
        }

        $clientId = $supplyJob->hirehop_client_id ? (string) $supplyJob->hirehop_client_id : null;
        $jobId = $supplyJob->hirehop_job_id ? (string) $supplyJob->hirehop_job_id : null;
        $attached = is_array($supplyJob->hirehop_products_synced) ? $supplyJob->hirehop_products_synced : [];
        $missing = [];
        $uncertainStockCreates = HireHopIntegrationService::uncertainStockCreateProductIds(
            is_array($supplyJob->hirehop_products_missing) ? $supplyJob->hirehop_products_missing : null
        );

        try {
            if ($clientId === null) {
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'CREATE_CONTACT',
                    'STARTED',
                    ['supply_job_id' => $supplyJob->id],
                    'Search HireHop contacts, create if missing',
                );

                $resolved = $service->getOrCreateClient($rentalJob->user);
                $clientId = $resolved['client_id'];
                $appendStep($resolved['created']
                    ? 'Created HireHop contact/client'
                    : 'Reused existing HireHop contact/client');

                $ilog->log(
                    $resolved['created']
                        ? HireHopIntegrationLog::ACTION_CREATE_CONTACT
                        : HireHopIntegrationLog::ACTION_SEARCH_CONTACT,
                    HireHopIntegrationLog::STATUS_SUCCESS,
                    null,
                    ['created' => $resolved['created']],
                    ['client_id' => $clientId, 'person_id' => $resolved['person_id'] ?? null],
                    null,
                );

                $supplyJob->hirehop_client_id = $clientId;
                $supplyJob->save();

                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'CREATE_CONTACT',
                    'SUCCESS',
                    [
                        'hirehop_client_id' => $clientId,
                        'created' => $resolved['created'],
                    ],
                    'Create HireHop job when not already saved',
                );
            }

            if ($jobId === null) {
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'CREATE_JOB',
                    'STARTED',
                    [
                        'hirehop_client_id' => $clientId,
                        'supply_job_id' => $supplyJob->id,
                    ],
                    'POST /php_functions/job_save.php then persist job ID before products',
                );

                $jobPayload = $service->buildJobPayload(
                    $rentalJob,
                    $supplyJob,
                    $rentalJob->user,
                    $clientId,
                );

                try {
                    $createdJob = $service->createJob($jobPayload);
                    $jobId = $createdJob['job_id'];
                } catch (HireHopApiException $e) {
                    // Timeout/connection loss after HireHop may have created the job.
                    if ($e->errorCode() === 'NETWORK_TIMEOUT') {
                        $uncertainMessage = 'HireHop job creation outcome is uncertain (network/timeout). '
                            .'Investigate in HireHop before retrying to avoid duplicate jobs.';
                        $appendStep($uncertainMessage);
                        $ilog->log(
                            HireHopIntegrationLog::ACTION_CREATE_JOB,
                            HireHopIntegrationLog::STATUS_FAILED,
                            $service->getBaseUrlForLogging().'/php_functions/job_save.php',
                            [
                                'job' => 0,
                                'client_id' => $clientId,
                                'client_ref' => $jobPayload['client_ref'] ?? null,
                            ],
                            null,
                            $uncertainMessage,
                            null,
                        );

                        $supplyJob->hirehop_client_id = $clientId;
                        $supplyJob->hirehop_sync_status = HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION;
                        $supplyJob->hirehop_last_sync_attempt_at = now();
                        $supplyJob->hirehop_sync_error = $uncertainMessage;
                        $supplyJob->save();

                        $syncLog->update([
                            'status' => HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION,
                            'hirehop_client_id' => $clientId,
                            'error_message' => $uncertainMessage,
                            'steps' => $steps,
                        ]);

                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_JOB',
                            'REQUIRES_INVESTIGATION',
                            [
                                'supply_job_id' => $supplyJob->id,
                                'error' => $uncertainMessage,
                            ],
                            'Do not auto-recreate; no verified client_ref job lookup',
                        );

                        return;
                    }

                    throw $e;
                }

                // Critical: persist HireHop job ID immediately before product sync.
                $supplyJob->hirehop_job_id = $jobId;
                $supplyJob->hirehop_client_id = $clientId;
                $supplyJob->hirehop_sync_status = HireHopIntegrationService::SYNC_PROCESSING;
                $supplyJob->hirehop_last_sync_attempt_at = now();
                $supplyJob->save();

                $appendStep('HireHop job created: '.$jobId);
                $ilog->log(
                    HireHopIntegrationLog::ACTION_CREATE_JOB,
                    HireHopIntegrationLog::STATUS_SUCCESS,
                    $service->getBaseUrlForLogging().'/php_functions/job_save.php',
                    ['job' => 0, 'client_id' => $clientId, 'client_ref' => $jobPayload['client_ref'] ?? null],
                    ['ID' => $jobId],
                    null,
                    $jobId,
                );

                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'CREATE_JOB',
                    'SUCCESS',
                    [
                        'hirehop_job_id' => $jobId,
                        'supply_job_id' => $supplyJob->id,
                    ],
                    'Attach mapped hire products',
                );

                $syncLog->update([
                    'hirehop_client_id' => $clientId,
                    'hirehop_job_id' => $jobId,
                    'steps' => $steps,
                ]);
            } else {
                $appendStep('Resuming product sync for existing HireHop job '.$jobId);
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    'CREATE_JOB',
                    'SKIPPED',
                    [
                        'reason' => 'hirehop_job_id_already_set',
                        'existing_hirehop_job_id' => $jobId,
                    ],
                    'Sync job notes then attach remaining products',
                );
            }

            $noteIssues = $this->syncHireHopJobNotes(
                $service,
                $ilog,
                $rentalJob,
                $supplyJob,
                $providerId,
                $jobId,
                $appendStep,
            );

            $alreadySynced = HireHopIntegrationService::alreadySyncedProductIds($attached);

            foreach ($supplyJob->products as $line) {
                $product = $line->product;
                if (!$product) {
                    continue;
                }

                $productId = (int) $product->id;
                if (in_array($productId, $alreadySynced, true)) {
                    $appendStep('Skipped already synced product #'.$productId);
                    continue;
                }

                $qty = (int) ($line->required_quantity ?? $line->offered_quantity ?? 0);
                if ($qty < 1) {
                    continue;
                }

                $displayName = HireHopIntegrationService::productDisplayName($product);

                $inventory = Equipment::query()
                    ->where('company_id', $providerId)
                    ->where('product_id', $productId)
                    ->first();

                $stockId = HireHopIntegrationService::resolveHireHopStockId($inventory);
                if ($stockId === null) {
                    if (!$inventory) {
                        $ilog->log(
                            HireHopIntegrationLog::ACTION_PRODUCT_NOT_MAPPED,
                            HireHopIntegrationLog::STATUS_SKIPPED,
                            null,
                            [
                                'product_id' => $productId,
                                'name' => $displayName,
                                'quantity' => $qty,
                            ],
                            null,
                            'No provider company_inventory row to create HireHop stock from',
                            $jobId,
                        );
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'PRODUCT_NOT_MAPPED',
                            'SKIPPED',
                            [
                                'product_id' => $productId,
                                'name' => $displayName,
                                'quantity' => $qty,
                                'hirehop_job_id' => $jobId,
                                'reason' => 'missing_inventory_row',
                            ],
                            'Continue with next product',
                        );
                        $missing[] = [
                            'product_id' => $productId,
                            'name' => $displayName,
                            'quantity' => $qty,
                            'reason' => 'no provider inventory row for HireHop stock create',
                        ];
                        $appendStep('Missing provider inventory for HireHop stock create: '.$displayName);
                        continue;
                    }

                    if (in_array($productId, $uncertainStockCreates, true)) {
                        $ilog->log(
                            HireHopIntegrationLog::ACTION_CREATE_STOCK,
                            HireHopIntegrationLog::STATUS_SKIPPED,
                            null,
                            [
                                'product_id' => $productId,
                                'name' => $displayName,
                                'quantity' => $qty,
                            ],
                            null,
                            'Prior HireHop stock create outcome uncertain; manual investigation required',
                            $jobId,
                        );
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_STOCK',
                            'REQUIRES_INVESTIGATION',
                            [
                                'product_id' => $productId,
                                'name' => $displayName,
                                'hirehop_job_id' => $jobId,
                                'reason' => 'stock_creation_uncertain_prior',
                            ],
                            'Do not auto-retry create; continue with next product',
                        );
                        $missing[] = [
                            'product_id' => $productId,
                            'name' => $displayName,
                            'quantity' => $qty,
                            'reason' => 'stock_creation_uncertain: prior create response lost; do not auto-retry',
                        ];
                        $appendStep('HireHop stock create uncertain (skipped retry): '.$displayName);
                        continue;
                    }

                    try {
                        // Log metadata only — never log as if product_id were HireHop API fields.
                        $stockMeta = [
                            'psm_product_id' => $productId,
                            'psm_company_inventory_id' => $inventory->id,
                            'hirehop_job_id' => $jobId,
                            'api_fields' => ['ID', 'TITLE'],
                        ];
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_STOCK',
                            'STARTED',
                            $stockMeta,
                            'POST /modules/stock/save.php with HireHop TITLE/ID fields then persist hirehop_stock_id',
                        );

                        $mapped = $service->ensureHireHopStockMapped($inventory, $product);
                        $stockId = $mapped['stock_id'];
                        $inventory->refresh();

                        $ilog->log(
                            HireHopIntegrationLog::ACTION_CREATE_STOCK,
                            HireHopIntegrationLog::STATUS_SUCCESS,
                            $service->getBaseUrlForLogging().'/modules/stock/save.php',
                            array_merge($stockMeta, [
                                'created' => $mapped['created'],
                                'hirehop_stock_id' => $stockId,
                            ]),
                            ['hirehop_stock_id' => $stockId],
                            $mapped['created'] ? null : 'Reused mapping created concurrently',
                            $jobId,
                            $stockId,
                        );
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_STOCK',
                            'SUCCESS',
                            [
                                'product_id' => $productId,
                                'hirehop_stock_id' => $stockId,
                                'created' => $mapped['created'],
                                'hirehop_job_id' => $jobId,
                            ],
                            'Attach hire item with b{stockId}',
                        );
                        $appendStep(
                            ($mapped['created'] ? 'Created' : 'Resolved').' HireHop stock '.$stockId.' for '.$displayName
                        );
                    } catch (HireHopApiException $e) {
                        $uncertain = $e->errorCode() === 'NETWORK_TIMEOUT'
                            || $e->errorCode() === 'STOCK_CREATE_UNCERTAIN';
                        $reason = $uncertain
                            ? 'stock_creation_uncertain: '.$e->getMessage()
                            : 'stock create failed: '.$e->getMessage();

                        $ilog->log(
                            HireHopIntegrationLog::ACTION_CREATE_STOCK,
                            HireHopIntegrationLog::STATUS_FAILED,
                            $service->getBaseUrlForLogging().'/modules/stock/save.php',
                            [
                                'psm_product_id' => $productId,
                                'psm_company_inventory_id' => $inventory->id,
                                'hirehop_job_id' => $jobId,
                            ],
                            null,
                            $reason,
                            $jobId,
                        );
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_STOCK',
                            $uncertain ? 'REQUIRES_INVESTIGATION' : 'FAILED',
                            [
                                'psm_product_id' => $productId,
                                'error' => $e->getMessage(),
                                'error_code' => $e->errorCode(),
                                'hirehop_job_id' => $jobId,
                            ],
                            $uncertain
                                ? 'Do not auto-retry create; continue with next product'
                                : 'Continue with next product',
                        );
                        $missing[] = [
                            'product_id' => $productId,
                            'name' => $displayName,
                            'quantity' => $qty,
                            'reason' => $reason,
                        ];
                        $appendStep(
                            $uncertain
                                ? 'HireHop stock create uncertain: '.$displayName
                                : 'HireHop stock create failed: '.$e->getMessage()
                        );
                        continue;
                    } catch (\Throwable $e) {
                        $ilog->log(
                            HireHopIntegrationLog::ACTION_CREATE_STOCK,
                            HireHopIntegrationLog::STATUS_FAILED,
                            $service->getBaseUrlForLogging().'/modules/stock/save.php',
                            [
                                'psm_product_id' => $productId,
                                'psm_company_inventory_id' => $inventory->id,
                                'hirehop_job_id' => $jobId,
                            ],
                            null,
                            'stock create failed: '.$e->getMessage(),
                            $jobId,
                        );
                        HireHopIntegrationDebugLog::step(
                            $rentalJob->id,
                            $providerId,
                            'CREATE_STOCK',
                            'FAILED',
                            [
                                'psm_product_id' => $productId,
                                'error' => $e->getMessage(),
                                'hirehop_job_id' => $jobId,
                            ],
                            'Continue with next product',
                        );
                        $missing[] = [
                            'product_id' => $productId,
                            'name' => $displayName,
                            'quantity' => $qty,
                            'reason' => 'stock create failed: '.$e->getMessage(),
                        ];
                        $appendStep('HireHop stock create failed: '.$e->getMessage());
                        continue;
                    }
                }

                try {
                    HireHopIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_JOB',
                        'STARTED',
                        [
                            'product_id' => $productId,
                            'hirehop_stock_id' => $stockId,
                            'quantity' => $qty,
                            'hirehop_job_id' => $jobId,
                        ],
                        'POST /api/save_job.php with hire item key b{stockId}',
                    );

                    $service->addHireItem($jobId, $stockId, $qty);

                    $row = [
                        'product_id' => $productId,
                        'name' => $displayName,
                        'quantity' => $qty,
                        'hirehop_stock_id' => $stockId,
                    ];
                    $attached[] = $row;
                    $alreadySynced[] = $productId;

                    // Persist each successful product immediately for retry safety.
                    $supplyJob->hirehop_products_synced = $attached;
                    $supplyJob->save();

                    $ilog->log(
                        HireHopIntegrationLog::ACTION_ADD_PRODUCT_TO_JOB,
                        HireHopIntegrationLog::STATUS_SUCCESS,
                        $service->getBaseUrlForLogging().'/api/save_job.php',
                        ['job' => $jobId, 'items' => ['b'.$stockId => $qty]],
                        ['ok' => true],
                        null,
                        $jobId,
                        $stockId,
                    );

                    HireHopIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_JOB',
                        'SUCCESS',
                        [
                            'product_id' => $productId,
                            'hirehop_stock_id' => $stockId,
                            'hirehop_job_id' => $jobId,
                        ],
                        'Process next product line or finalize sync status',
                    );
                    $appendStep('Added HireHop product: '.$displayName);
                } catch (\Throwable $e) {
                    HireHopIntegrationDebugLog::step(
                        $rentalJob->id,
                        $providerId,
                        'ADD_PRODUCT_TO_JOB',
                        'FAILED',
                        [
                            'product_id' => $productId,
                            'hirehop_stock_id' => $stockId,
                            'error' => $e->getMessage(),
                            'hirehop_job_id' => $jobId,
                        ],
                        'Continue with next product line; mark this product as missing',
                    );
                    $ilog->log(
                        HireHopIntegrationLog::ACTION_ADD_PRODUCT_TO_JOB,
                        HireHopIntegrationLog::STATUS_FAILED,
                        $service->getBaseUrlForLogging().'/api/save_job.php',
                        ['job' => $jobId, 'hirehop_stock_id' => $stockId, 'quantity' => $qty],
                        null,
                        $e->getMessage(),
                        $jobId,
                        $stockId,
                    );
                    $missing[] = [
                        'product_id' => $productId,
                        'name' => $displayName,
                        'quantity' => $qty,
                        'hirehop_stock_id' => $stockId,
                        'reason' => 'attach failed: '.$e->getMessage(),
                    ];
                    $appendStep('HireHop error attaching product: '.$e->getMessage());
                }
            }

            $allIssues = array_merge($missing, $noteIssues);
            if ($allIssues === []) {
                $syncStatus = HireHopIntegrationService::SYNC_COMPLETED;
            } elseif ($attached === [] && $noteIssues !== [] && $missing === []) {
                // Job + notes attempted but notes failed and nothing else attached yet.
                $syncStatus = HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED;
            } elseif ($attached === []) {
                $syncStatus = HireHopIntegrationService::SYNC_FAILED;
            } else {
                $syncStatus = HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED;
            }

            $missingSummary = $this->summarizeMissingProducts($allIssues);

            $supplyJob->hirehop_job_id = $jobId;
            $supplyJob->hirehop_client_id = $clientId;
            $supplyJob->hirehop_sync_status = $syncStatus;
            $supplyJob->hirehop_products_synced = $attached;
            $supplyJob->hirehop_products_missing = $allIssues === [] ? null : $allIssues;
            $supplyJob->hirehop_last_sync_attempt_at = now();
            $supplyJob->hirehop_sync_error = $missingSummary;
            if ($syncStatus === HireHopIntegrationService::SYNC_COMPLETED) {
                $supplyJob->hirehop_synced_at = now();
            }
            $supplyJob->save();

            RentalRequestProviderQuote::query()->updateOrCreate(
                [
                    'rental_request_id' => $rentalJob->id,
                    'provider_id' => $providerId,
                ],
                [
                    'supply_job_id' => $supplyJob->id,
                    'hirehop_job_id' => $jobId,
                    'hirehop_client_id' => $clientId,
                    'status' => $syncStatus,
                ],
            );

            $syncLog->update([
                'status' => $syncStatus,
                'hirehop_client_id' => $clientId,
                'hirehop_job_id' => $jobId,
                'products_attached' => $attached,
                'products_missing' => $allIssues,
                'error_message' => $supplyJob->hirehop_sync_error,
                'steps' => $steps,
            ]);

            HireHopIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'PROVIDER_PROCESSING',
                'FINISHED',
                [
                    'sync_status' => $syncStatus,
                    'hirehop_job_id' => $jobId,
                    'attached_count' => count($attached),
                    'missing_count' => count($allIssues),
                    'supply_job_id' => $supplyJob->id,
                ],
                'Process next supply job or refresh rental job HireHop summary',
            );
        } catch (\Throwable $e) {
            $message = $e instanceof HireHopApiException
                ? $e->getMessage()
                : $e->getMessage();

            HireHopIntegrationDebugLog::step(
                $rentalJob->id,
                $providerId,
                'HIREHOP_JOB_FLOW',
                'FAILED',
                [
                    'supply_job_id' => $supplyJob->id,
                    'hirehop_job_id' => $jobId,
                    'error' => $message,
                ],
                'Mark supply job failed/partial and continue with next provider',
            );

            $appendStep('HireHop error: '.$message);

            $errorContext = $e instanceof HireHopApiException
                ? array_filter([
                    'error_code' => $e->errorCode(),
                    'http_status' => $e->httpStatus(),
                    'hirehop_error_code' => $e->context()['hirehop_error_code'] ?? null,
                    'x_request_count' => $e->context()['x_request_count'] ?? null,
                    'x_rate_limit_available' => $e->context()['x_rate_limit_available'] ?? null,
                    'retry_attempt' => $e->context()['retry_attempt'] ?? null,
                    'delay_ms' => $e->context()['delay_ms'] ?? null,
                    'endpoint' => $e->context()['endpoint'] ?? null,
                ], static fn ($v) => $v !== null && $v !== '')
                : null;

            $ilog->log(
                HireHopIntegrationLog::ACTION_API_ERROR,
                HireHopIntegrationLog::STATUS_FAILED,
                is_array($errorContext) && isset($errorContext['endpoint'])
                    ? $service->getBaseUrlForLogging().(string) $errorContext['endpoint']
                    : null,
                $errorContext,
                null,
                $message,
                $jobId,
            );

            $syncStatus = $jobId !== null && $attached !== []
                ? HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED
                : HireHopIntegrationService::SYNC_FAILED;

            $supplyJob->hirehop_job_id = $jobId;
            $supplyJob->hirehop_client_id = $clientId;
            $supplyJob->hirehop_sync_status = $syncStatus;
            $supplyJob->hirehop_products_synced = $attached;
            $supplyJob->hirehop_products_missing = $missing === [] ? null : $missing;
            $supplyJob->hirehop_last_sync_attempt_at = now();
            $supplyJob->hirehop_sync_error = $message;
            $supplyJob->save();

            RentalRequestProviderQuote::query()->updateOrCreate(
                [
                    'rental_request_id' => $rentalJob->id,
                    'provider_id' => $providerId,
                ],
                [
                    'supply_job_id' => $supplyJob->id,
                    'hirehop_job_id' => $jobId,
                    'hirehop_client_id' => $clientId,
                    'status' => $syncStatus,
                ],
            );

            $syncLog->update([
                'status' => $syncStatus,
                'hirehop_client_id' => $clientId,
                'hirehop_job_id' => $jobId,
                'products_attached' => $attached,
                'products_missing' => $missing,
                'error_message' => $message,
                'steps' => $steps,
            ]);
        }
    }

    /**
     * Create HireHop job Notes for Private Message and Offer Requirements after job ID exists.
     * Skips empty values, successful prior notes, and uncertain prior creates.
     * Never logs note body content.
     *
     * @return list<array<string, mixed>>
     */
    protected function syncHireHopJobNotes(
        HireHopIntegrationService $service,
        HireHopIntegrationLogger $ilog,
        RentalJob $rentalJob,
        SupplyJob $supplyJob,
        int $providerId,
        string $jobId,
        callable $appendStep,
    ): array {
        $issues = [];

        $targets = [
            [
                'key' => 'private_message',
                'action' => HireHopIntegrationLog::ACTION_CREATE_NOTE_PRIVATE_MESSAGE,
                'title' => 'Private Message',
                'body' => HireHopIntegrationService::resolvePrivateMessage($supplyJob),
            ],
            [
                'key' => 'offer_requirements',
                'action' => HireHopIntegrationLog::ACTION_CREATE_NOTE_OFFER_REQUIREMENTS,
                'title' => 'Offer Requirements',
                'body' => HireHopIntegrationService::resolveOfferRequirements($rentalJob),
            ],
        ];

        foreach ($targets as $target) {
            $body = $target['body'];
            if ($body === null || $body === '') {
                continue;
            }

            $action = $target['action'];
            $title = $target['title'];
            $key = $target['key'];

            if (HireHopIntegrationService::noteAlreadyCreated((int) $supplyJob->id, $action)) {
                $appendStep('Skipped existing HireHop note: '.$title);
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    'SKIPPED',
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                        'reason' => 'already_created',
                    ],
                    'Continue with next note or products',
                );
                continue;
            }

            if (HireHopIntegrationService::noteCreateUncertain((int) $supplyJob->id, $action)) {
                $reason = 'note_creation_uncertain: prior create response lost; do not auto-retry';
                $ilog->log(
                    $action,
                    HireHopIntegrationLog::STATUS_SKIPPED,
                    null,
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                        'content_length' => strlen($body),
                    ],
                    null,
                    $reason,
                    $jobId,
                );
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    'REQUIRES_INVESTIGATION',
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                        'reason' => 'note_creation_uncertain_prior',
                    ],
                    'Do not auto-retry note create',
                );
                $issues[] = [
                    'name' => $title,
                    'note_kind' => $key,
                    'reason' => $reason,
                ];
                $appendStep('HireHop note create uncertain (skipped retry): '.$title);
                continue;
            }

                    // Actual API body uses live-accepted keys MAIN_ID/TYPE/ID/NOTE.
            // Logs must never include note content — keep metadata separate.
            $noteText = $body;
            $safeMeta = [
                'hirehop_job_id' => $jobId,
                'note_kind' => $key,
                'has_note' => true,
                'content_length' => strlen($noteText),
            ];

            try {
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    'STARTED',
                    $safeMeta,
                    'POST /php_functions/notes_save.php with documented note field',
                );

                $created = $service->createJobNote($jobId, $noteText);
                $noteId = (string) ($created['note_id'] ?? '');

                // Persist success immediately so retries skip this note even if later steps fail.
                $ilog->log(
                    $action,
                    HireHopIntegrationLog::STATUS_SUCCESS,
                    $service->getBaseUrlForLogging().'/php_functions/notes_save.php',
                    $safeMeta,
                    ['note_id' => $noteId, 'hirehop_job_id' => $jobId],
                    null,
                    $jobId,
                );
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    'SUCCESS',
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                        'note_id' => $noteId,
                    ],
                    'Continue with next note or products',
                );
                $appendStep('Created HireHop note: '.$title);
            } catch (HireHopApiException $e) {
                $uncertain = $e->errorCode() === 'NETWORK_TIMEOUT';
                $reason = $uncertain
                    ? 'note_creation_uncertain: '.$e->getMessage()
                    : 'note create failed: '.$e->getMessage();

                $ilog->log(
                    $action,
                    HireHopIntegrationLog::STATUS_FAILED,
                    $service->getBaseUrlForLogging().'/php_functions/notes_save.php',
                    $safeMeta,
                    null,
                    $reason,
                    $jobId,
                );
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    $uncertain ? 'REQUIRES_INVESTIGATION' : 'FAILED',
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                        'error_code' => $e->errorCode(),
                    ],
                    $uncertain
                        ? 'Do not auto-retry note create; continue'
                        : 'Continue; retry can recreate this note later',
                );
                $issues[] = [
                    'name' => $title,
                    'note_kind' => $key,
                    'reason' => $reason,
                ];
                $appendStep(
                    $uncertain
                        ? 'HireHop note create uncertain: '.$title
                        : 'HireHop note create failed: '.$title
                );
            } catch (\Throwable $e) {
                $reason = 'note create failed: '.$e->getMessage();
                $ilog->log(
                    $action,
                    HireHopIntegrationLog::STATUS_FAILED,
                    $service->getBaseUrlForLogging().'/php_functions/notes_save.php',
                    $safeMeta,
                    null,
                    $reason,
                    $jobId,
                );
                HireHopIntegrationDebugLog::step(
                    $rentalJob->id,
                    $providerId,
                    $action,
                    'FAILED',
                    [
                        'hirehop_job_id' => $jobId,
                        'note_kind' => $key,
                    ],
                    'Continue; retry can recreate this note later',
                );
                $issues[] = [
                    'name' => $title,
                    'note_kind' => $key,
                    'reason' => $reason,
                ];
                $appendStep('HireHop note create failed: '.$title);
            }
        }

        return $issues;
    }

    /**
     * @param  list<array{product_id?: int, name?: string, reason?: string}|string>  $missing
     */
    protected function summarizeMissingProducts(array $missing): ?string
    {
        if ($missing === []) {
            return null;
        }

        $parts = [];
        foreach (array_slice($missing, 0, 20) as $row) {
            if (is_string($row)) {
                $parts[] = $row;
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? 'product'));
            $reason = trim((string) ($row['reason'] ?? 'failed'));
            $parts[] = $name.' ('.$reason.')';
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    protected function refreshRentalJobHireHopSummary(int $rentalJobId): void
    {
        $supplyJobs = SupplyJob::query()
            ->where('rental_job_id', $rentalJobId)
            ->get();

        $withStatus = $supplyJobs->filter(
            fn (SupplyJob $sj) => $sj->hirehop_sync_status !== null && $sj->hirehop_sync_status !== ''
        );
        if ($withStatus->isEmpty()) {
            return;
        }

        $values = $withStatus->pluck('hirehop_sync_status')->unique()->values()->all();

        $overall = HireHopIntegrationService::SYNC_COMPLETED;
        if (in_array(HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION, $values, true)) {
            $overall = HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION;
        } elseif (in_array(HireHopIntegrationService::SYNC_FAILED, $values, true)) {
            if (in_array(HireHopIntegrationService::SYNC_COMPLETED, $values, true)
                || in_array(HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED, $values, true)
            ) {
                $overall = HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED;
            } else {
                $overall = HireHopIntegrationService::SYNC_FAILED;
            }
        } elseif (in_array(HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED, $values, true)) {
            $overall = HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED;
        } elseif (in_array(HireHopIntegrationService::SYNC_PROCESSING, $values, true)) {
            $overall = HireHopIntegrationService::SYNC_PROCESSING;
        } elseif (count(array_diff($values, [HireHopIntegrationService::SYNC_SKIPPED])) === 0) {
            $overall = HireHopIntegrationService::SYNC_SKIPPED;
        }

        $withJobs = $supplyJobs->filter(fn (SupplyJob $sj) => !empty($sj->hirehop_job_id));
        $rentalJob = RentalJob::query()->find($rentalJobId);
        if (!$rentalJob) {
            return;
        }

        if ($withJobs->count() === 1) {
            $rentalJob->hirehop_job_id = $withJobs->first()->hirehop_job_id;
        } else {
            $rentalJob->hirehop_job_id = null;
        }

        $rentalJob->hirehop_sync_status = $overall;
        $rentalJob->save();
    }
}
