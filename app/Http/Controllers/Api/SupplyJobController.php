<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\CreateHireHopJobFromRentalRequestJob;
use App\Services\HireHopIntegrationService;
use Illuminate\Http\Request;
use App\Models\SupplyJob;
use App\Models\RentalJob;
use App\Models\RentalJobProduct;
use App\Models\JobOffer;
use App\Models\Currency;
use App\Models\SupplyJobProduct;
use App\Models\JobRating;
use App\Models\JobRatingReply;
use App\Models\RenterRating;
use App\Models\Company;
use App\Models\CompanyRating;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Auth;
use Log;

class SupplyJobController extends Controller
{

    /**
     * List supply jobs for a company (lightweight) with filters and pagination.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // Validate query params
        $validated = $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
            'status' => 'nullable|string|in:pending,negotiating,accepted,cancelled,admin_cancelled,closed,partially_accepted,completed,completed_pending_rating,rated',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $companyId = (int) $request->input('company_id');
        $status = $request->input('status');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        // $perPage = $request->input('per_page', 20); // default 20 per page

        // Security check
        if ($user->company_id !== $companyId && !$user->is_admin) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you do not belong to this company.'
            ], 403);
        }

        try {
            // Build query
            $query = SupplyJob::with([
                'rentalJob:id,name,from_date,to_date,user_id',
                'rentalJob.user:id,company_id',
                'rentalJob.user.company:id,name',
                'cancelledByUser:id,is_admin',
                'jobRating',
                'ratingReply',
                'renterRating',
                'products:id,supply_job_id,product_id',
                'products.product:id,model,brand_id',
                'products.product.brand:id,name'
            ])
                ->select([
                    'id',
                    'rental_job_id',
                    'provider_id',
                    'status',
                    'created_at',
                    'hirehop_job_id',
                    'hirehop_sync_status',
                    'hirehop_sync_error',
                    'hirehop_last_sync_attempt_at',
                    'hirehop_synced_at',
                    'hirehop_products_synced',
                    'hirehop_products_missing',
                ])
                ->where('provider_id', $companyId)
                ->orderBy('created_at', 'desc'); // newest first

            // Apply filters
            if ($status) {
                if ($status === 'admin_cancelled') {
                    $query->where('status', 'cancelled')
                        ->whereHas('cancelledByUser', function ($q) {
                            $q->where('is_admin', 1);
                        });
                } else {
                    $query->where('status', $status);
                }
            }
            if ($startDate) {
                $query->whereHas('rentalJob', function ($q) use ($startDate) {
                    $q->where('from_date', '>=', $startDate);
                });
            }
            if ($endDate) {
                $query->whereHas('rentalJob', function ($q) use ($endDate) {
                    $q->where('to_date', '<=', $endDate);
                });
            }

            // Paginate
            //Pagination decision
            $perPage = $validated['per_page'] ?? null;

            if ($perPage) {
                $paginator = $query->paginate($perPage);
                $collection = $paginator->getCollection();
            } else {
                $collection = $query->get();
                $paginator = null;
            }

            //Transform data (works for both cases)
            $data = $collection->map(function (SupplyJob $job) {
                $effectiveStatus = $this->effectiveSupplyJobStatus($job);
                $row = [
                    'id' => $job->id,
                    'name' => $job->rentalJob?->name ?? '',
                    'rental_job_id' => $job->rentalJob?->id,
                    'start_date' => $job->rentalJob?->from_date,
                    'end_date' => $job->rentalJob?->to_date,
                    'status' => $effectiveStatus,
                    'products' => $job->products->map(function ($sp) {
                        $brand = $sp->product?->brand?->name ?? '';
                        $model = $sp->product?->model ?? '';

                        return [
                            'id' => $sp->product_id,
                            'name' => trim("{$brand} - {$model}", ' -'),
                        ];
                    })->values(),
                ];
                if ($job->rentalJob?->user?->company) {
                    $row['renter_company_name'] = $job->rentalJob->user->company->name;
                }
                if ($effectiveStatus === 'rated' && $job->jobRating?->rated_at) {
                    $jr = $job->jobRating;
                    $reply = $job->ratingReply;
                    $row['job_rating'] = [
                        'rating' => (int) $jr->rating,
                        'comment' => $jr->comment,
                        'rated_at' => $jr->rated_at->toIso8601String(),
                        'provider_reply' => $reply?->reply,
                        'provider_replied_at' => $reply?->replied_at?->toIso8601String(),
                    ];
                }
                if ($job->renterRating && $job->renterRating->rated_at) {
                    $rr = $job->renterRating;
                    $row['renter_rating'] = [
                        'rating' => (int) $rr->rating,
                        'comment' => $rr->comment,
                        'rated_at' => $rr->rated_at->toIso8601String(),
                    ];
                } else {
                    $row['renter_rating'] = null;
                }
                foreach ($this->hireHopSyncPayload($job) as $key => $value) {
                    $row[$key] = $value;
                }
                return $row;
            })->values();

            //Response
            $response = [
                'success' => true,
                'data' => $data,
            ];

            //Pagination meta only when paginated
            if ($paginator) {
                $response['meta'] = [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ];
            }

            return response()->json($response);

        } catch (\Throwable $e) {
            \Log::error("Failed to fetch supply jobs", [
                'company_id' => $companyId,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch supply jobs',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }


    /**
     * Show detailed supply job info for a provider.
     */
    public function show(Request $request, int $id)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
        ]);

        $companyId = (int) $request->query('company_id');

        if ($user->company_id !== $companyId && !$user->is_admin) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you do not belong to this company.'
            ], 403);
        }

        try {
            $supplyJob = SupplyJob::with([
                'rentalJob:id,name,from_date,to_date,delivery_address',
                'cancelledByUser:id,is_admin',
                'jobRating',
                'ratingReply',
                'renterRating',
                'products.product:id,model,brand_id',
                'products.product.brand:id,name',
                'offers:id,supply_job_id,version,total_price,status',
                'providerCompany:id,name,currency_id',
                'providerCompany.currency:id,name,code,symbol',
            ])
                ->where('id', $id)
                ->where('provider_id', $companyId)
                ->firstOrFail();

            $products = $supplyJob->products->map(function ($sp) use ($supplyJob) {
                $requestedQuantity = RentalJobProduct::where('rental_job_id', $supplyJob->rental_job_id)
                    ->where('product_id', $sp->product_id)
                    ->value('requested_quantity');

                $brandName = $sp->product->brand->name ?? '';
                $productName = $sp->product->model ?? '';

                return [
                    'id' => $sp->product_id,
                    'name' => trim("{$brandName} - {$productName}", ' -'),
                    'requested_quantity' => (int) $requestedQuantity,
                    'offered_quantity' => (int) ($sp->offered_quantity ?? 0),
                    'price_per_unit' => $sp->price_per_unit !== null ? (float) $sp->price_per_unit : null,
                ];
            });

            $rentalJob = RentalJob::with(['user.company'])
                ->where('id', $supplyJob->rental_job_id)
                ->first();


            $company = $supplyJob->providerCompany;
            $currency = $company?->currency;
            $latestOffer = JobOffer::where('rental_job_id', $supplyJob->rental_job_id)
                ->where('supply_job_id', $supplyJob->id)
                ->orderBy('version', 'desc')
                ->select([
                    'id',
                    'rental_job_id',
                    'supply_job_id',
                    'version',
                    'total_price',
                    'status',
                    'sender_company_id',
                    'receiver_company_id',
                    'last_offer_by',
                    'currency_id',
                    'created_at'
                ])
                ->first();

            $loggedInCompany = $user->company_id;

            // Default values
            $canSendOffer = true;
            $canCancelNegotiation = true;
            $canHandshake = true;

            // If we have an offer, adjust permission
            if ($latestOffer) {

                // If latest offer is accepted/cancelled, disable everything
                if (in_array($latestOffer->status, ['accepted', 'cancelled'])) {
                    $canSendOffer = false;
                    $canCancelNegotiation = false;
                    $canHandshake = false;

                } else {
                    // Latest offer is pending
                    if ($latestOffer->sender_company_id == $loggedInCompany) {
                        // User sent last offer -> cannot send again
                        $canSendOffer = false;
                        $canCancelNegotiation = false;
                        $canHandshake = false;
                    } else {
                        // Other company sent the last offer -> can reply
                        $canSendOffer = true;
                        $canCancelNegotiation = true;
                        $canHandshake = true;
                    }
                }
            }


            $effectiveStatus = $this->effectiveSupplyJobStatus($supplyJob);

            // Renter company's average rating and count: only for THIS renter company (from this supply job's rental job)
            $renterCompanyId = $rentalJob->user?->company_id ?? null;
            $renterCompanyRating = null;
            $renterCompanyRatingCount = null;
            if ($renterCompanyId) {
                // Supply job IDs that belong to this renter company (rental job owner's company)
                $supplyJobIdsForRenter = DB::table('supply_jobs')
                    ->join('rental_jobs', 'supply_jobs.rental_job_id', '=', 'rental_jobs.id')
                    ->whereIn('rental_jobs.user_id', function ($q) use ($renterCompanyId) {
                        $q->select('id')->from('users')->where('company_id', $renterCompanyId);
                    })
                    ->pluck('supply_jobs.id');
                $avgFromRenterRatings = null;
                $countFromRenterRatings = 0;
                if ($supplyJobIdsForRenter->isNotEmpty()) {
                    $query = DB::table('renter_ratings')
                        ->whereIn('supply_job_id', $supplyJobIdsForRenter)
                        ->whereNotNull('rated_at')
                        ->whereNotNull('rating');
                    $avgFromRenterRatings = $query->avg('rating');
                    $countFromRenterRatings = $query->count();
                }
                if ($avgFromRenterRatings !== null) {
                    $renterCompanyRating = round((float) $avgFromRenterRatings, 1);
                    $renterCompanyRatingCount = (int) $countFromRenterRatings;
                } else {
                    $avgFromCompanyRatings = CompanyRating::where('company_id', $renterCompanyId)->avg('rating');
                    if ($avgFromCompanyRatings !== null) {
                        $renterCompanyRating = round((float) $avgFromCompanyRatings, 1);
                        $renterCompanyRatingCount = (int) CompanyRating::where('company_id', $renterCompanyId)->count();
                    }
                }

                // If admin has set an override rating for this company, prefer that for the displayed overall rating.
                $renterCompany = Company::select(['id', 'rating_override'])->find($renterCompanyId);
                if ($renterCompany && $renterCompany->rating_override !== null) {
                    $renterCompanyRating = round((float) $renterCompany->rating_override, 1);
                }
            }

            $data = [
                'id' => $supplyJob->id,
                'name' => $supplyJob->rentalJob->name,
                'rental_job_id' => $supplyJob->rentalJob->id,
                'renter_company_name' => optional($rentalJob->user->company)->name,
                'renter_company_rating' => $renterCompanyRating,
                'renter_company_rating_count' => $renterCompanyRatingCount,
                'start_date' => $supplyJob->rentalJob->from_date,
                'end_date' => $supplyJob->rentalJob->to_date,
                'packing_date' => $supplyJob->packing_date,
                'delivery_date' => $supplyJob->delivery_date,
                'return_date' => $supplyJob->return_date,
                'unpacking_date' => $supplyJob->unpacking_date,
                'delivery_address' => $supplyJob->rentalJob->delivery_address,
                'shipping_method' => $supplyJob->rentalJob->shipping_method,
                'shipping_method_label' => \App\Support\RentalShippingMethods::label($supplyJob->rentalJob->shipping_method),
                'global_message' => $rentalJob->global_message ?? null,
                'offer_requirements' => $rentalJob->offer_requirements ?? null,
                'status' => $effectiveStatus,
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'currency' => $currency ? [
                        'id' => $currency->id,
                        'name' => $currency->name,
                        'code' => $currency->code,
                        'symbol' => $currency->symbol,
                    ] : null,
                ],
                'products' => $products,
                'offers' => $latestOffer ? [
                    'id' => $latestOffer->id,
                    'version' => $latestOffer->version,
                    'total_price' => (string) $latestOffer->total_price,
                    'status' => $latestOffer->status,
                    'sender_company_id' => $latestOffer->sender_company_id,
                    'receiver_company_id' => $latestOffer->receiver_company_id,
                    'last_offer_by' => $latestOffer->last_offer_by,
                    'currency_id' => $latestOffer->currency_id,
                ] : null,
                'negotiation_controls' => [
                    'can_handshake' => $canHandshake,
                    'can_send_offer' => $canSendOffer,
                    'can_cancel_negotiation' => $canCancelNegotiation,
                ],
            ];

            if ($effectiveStatus === 'rated' && $supplyJob->jobRating?->rated_at) {
                $jobRating = $supplyJob->jobRating;
                $reply = $supplyJob->ratingReply;
                $data['job_rating'] = [
                    'rating' => (int) $jobRating->rating,
                    'comment' => $jobRating->comment,
                    'rated_at' => $jobRating->rated_at->toIso8601String(),
                    'provider_reply' => $reply?->reply,
                    'provider_replied_at' => $reply?->replied_at?->toIso8601String(),
                ];
            }
            if ($supplyJob->renterRating && $supplyJob->renterRating->rated_at) {
                $rr = $supplyJob->renterRating;
                $data['renter_rating'] = [
                    'rating' => (int) $rr->rating,
                    'comment' => $rr->comment,
                    'rated_at' => $rr->rated_at->toIso8601String(),
                ];
            } else {
                $data['renter_rating'] = null;
            }

            foreach ($this->hireHopSyncPayload($supplyJob) as $key => $value) {
                $data[$key] = $value;
            }

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Supply job not found.'
            ], 404);
        } catch (\Throwable $e) {
            \Log::error("Failed to fetch supply job details", [
                'supply_job_id' => $id,
                'company_id' => $companyId,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch supply job details',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    /**
     * Retry HireHop synchronization for a provider supply job.
     * POST /api/supply-jobs/{id}/hirehop-sync/retry?company_id=
     */
    public function retryHireHopSync(Request $request, int $id)
    {
        $user = Auth::user();

        $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
        ]);

        $companyId = (int) $request->input('company_id');

        if ((int) $user->company_id !== $companyId && !$user->is_admin) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you do not belong to this company.',
            ], 403);
        }

        try {
            $supplyJob = SupplyJob::query()
                ->whereKey($id)
                ->where('provider_id', $companyId)
                ->firstOrFail();

            if (!HireHopIntegrationService::checkCompanyIntegration($companyId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'HireHop integration is not configured for this company.',
                ], 422);
            }

            if (HireHopIntegrationService::isUncertainJobCreation(
                $supplyJob->hirehop_sync_status,
                $supplyJob->hirehop_job_id ? (string) $supplyJob->hirehop_job_id : null,
            )) {
                return response()->json([
                    'success' => false,
                    'message' => 'HireHop job creation is uncertain. Investigate in HireHop before creating another job.',
                    'data' => $this->hireHopSyncPayload($supplyJob),
                ], 422);
            }

            $jobId = $supplyJob->hirehop_job_id ? (string) $supplyJob->hirehop_job_id : null;
            if (!HireHopIntegrationService::canRetrySync(
                $supplyJob->hirehop_sync_status,
                $jobId,
                $supplyJob->hirehop_last_sync_attempt_at,
            )) {
                $inProgress = $supplyJob->hirehop_sync_status === HireHopIntegrationService::SYNC_PROCESSING
                    && empty($jobId);

                return response()->json([
                    'success' => false,
                    'message' => $inProgress
                        ? 'HireHop synchronization is already in progress.'
                        : 'HireHop synchronization cannot be retried in its current state.',
                    'data' => $this->hireHopSyncPayload($supplyJob),
                ], $inProgress ? 409 : 422);
            }

            // Retry only this provider supply job — never re-run sibling providers.
            CreateHireHopJobFromRentalRequestJob::dispatch(
                (int) $supplyJob->rental_job_id,
                (int) $supplyJob->id,
            );

            $supplyJob->refresh();

            return response()->json([
                'success' => true,
                'message' => 'HireHop synchronization retry completed.',
                'data' => $this->hireHopSyncPayload($supplyJob),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Supply job not found.',
            ], 404);
        } catch (\Throwable $e) {
            Log::error('HireHop sync retry failed', [
                'supply_job_id' => $id,
                'company_id' => $companyId,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retry HireHop synchronization',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal Server Error',
            ], 500);
        }
    }

    /**
     * Provider-facing HireHop sync fields (no credentials).
     *
     * @return array<string, mixed>
     */
    private function hireHopSyncPayload(SupplyJob $supplyJob): array
    {
        if ($supplyJob->hirehop_sync_status === null || $supplyJob->hirehop_sync_status === '') {
            return [];
        }

        $mapProductRows = static function (?array $rows): array {
            if (!is_array($rows)) {
                return [];
            }

            $mapped = array_map(static function ($row) {
                if (!is_array($row)) {
                    return null;
                }

                return [
                    'product_id' => isset($row['product_id']) ? (int) $row['product_id'] : null,
                    'name' => isset($row['name']) ? (string) $row['name'] : null,
                    'quantity' => isset($row['quantity']) ? (int) $row['quantity'] : null,
                    'hirehop_stock_id' => isset($row['hirehop_stock_id'])
                        ? (string) $row['hirehop_stock_id']
                        : null,
                    'reason' => isset($row['reason']) ? (string) $row['reason'] : null,
                ];
            }, $rows);

            return array_values(array_filter($mapped));
        };

        $syncedProducts = $mapProductRows(
            is_array($supplyJob->hirehop_products_synced) ? $supplyJob->hirehop_products_synced : null
        );
        $missingProducts = $mapProductRows(
            is_array($supplyJob->hirehop_products_missing) ? $supplyJob->hirehop_products_missing : null
        );

        $jobId = $supplyJob->hirehop_job_id !== null && $supplyJob->hirehop_job_id !== ''
            ? (string) $supplyJob->hirehop_job_id
            : null;
        $status = (string) $supplyJob->hirehop_sync_status;

        return [
            'hirehop_sync_status' => $status,
            'hirehop_job_id' => $jobId,
            'hirehop_sync_error' => $supplyJob->hirehop_sync_error !== null && $supplyJob->hirehop_sync_error !== ''
                ? (string) $supplyJob->hirehop_sync_error
                : null,
            'hirehop_last_sync_attempt_at' => $supplyJob->hirehop_last_sync_attempt_at
                ? $supplyJob->hirehop_last_sync_attempt_at->toIso8601String()
                : null,
            'hirehop_synced_at' => $supplyJob->hirehop_synced_at
                ? $supplyJob->hirehop_synced_at->toIso8601String()
                : null,
            'hirehop_products_synced' => $syncedProducts,
            'hirehop_products_synced_count' => count($syncedProducts),
            'hirehop_products_missing' => $missingProducts,
            'hirehop_products_missing_count' => count($missingProducts),
            'hirehop_job_creation_uncertain' => HireHopIntegrationService::isUncertainJobCreation($status, $jobId),
            'hirehop_retry_available' => HireHopIntegrationService::canRetrySync(
                $status,
                $jobId,
                $supplyJob->hirehop_last_sync_attempt_at,
            ),
        ];
    }

    /**
     * Cancel a supply job directly (no active negotiation).
     * Only the provider or the requester of the rental job can cancel.
     */
    public function cancelSupplyJob(Request $request, $supplyJobId)
    {
        $user = auth('api')->user();

        try {
            $supplyJob = SupplyJob::with([
                'provider.defaultContact.profile',
                'rentalJob.user.company.defaultContact.profile'
            ])->findOrFail($supplyJobId);

            Log::info('Cancel Supply Job - Supply Job Found', ['supply_job_id' => $supplyJobId]);
            Log::info($supplyJob->toArray());

            DB::transaction(function () use ($supplyJob, $request, $user) {

                // Cancel the supply job
                // Cancel the supply job
                $supplyJob->status = 'cancelled';
                $supplyJob->notes = $request->reason;
                $supplyJob->cancelled_by = $user->id;
                $supplyJob->save();

                // Also cancel related job offers
                JobOffer::where('supply_job_id', $supplyJob->id)->update(['status' => 'cancelled']);
            });

            // ===================================================
            // EMAIL NOTIFICATION TO RENTAL JOB REQUESTER COMPANY
            // ===================================================
            $rentalJob = $supplyJob->rentalJob;
            $requesterCompany = $rentalJob?->user?->company;
            $requesterEmail = $requesterCompany?->defaultContact?->profile?->email;

            //Currency
            $currencySymbol = '';
            if ($supplyJob->provider->currency_id) {
                $currency = Currency::find($supplyJob->provider->currency_id);
                $currencySymbol = $currency ? $currency->symbol : '₹';
            }

            //Get products offered in the supply job
            $offerProducts = SupplyJobProduct::with(['product.getEquipment'])
                ->where('supply_job_id', $supplyJob->id)
                ->get()
                ->map(function ($item) {
                    return [
                        'psm_code' => $item->product->psm_code ?? '—',
                        'model' => $item->product->model ?? '—',
                        'software_code' => $item->product->getEquipment->software_code ?? '—',
                        'quantity' => $item->offered_quantity ?? $item->quantity ?? 0,
                        'price' => $item->price_per_unit ?? $item->price ?? 0,
                    ];
                })
                ->toArray();

            // Build reason line (HTML or empty)
            $reasonDisplay = '';
            if (!empty($request->reason)) {
                $reasonDisplay = '<p><strong>Reason:</strong> ' . e($request->reason) . '</p>';
            }

            // Build products table HTML for DB template compatibility
            $productsSection = '';
            if (!empty($offerProducts)) {
                $grandTotal = 0;
                $currencySymbol = $currencySymbol ?: '';
                $rows = '';
                foreach ($offerProducts as $p) {
                    $qty = (int) ($p['quantity'] ?? 0);
                    $price = (float) ($p['price'] ?? 0);
                    $total = $qty * $price;
                    $grandTotal += $total;
                    $rows .= '<tr style="border-bottom: 1px solid #eee;">';
                    $rows .= '<td>' . e($p['psm_code'] ?? '—') . '</td>';
                    $rows .= '<td>' . e($p['model'] ?? '-') . '</td>';
                    $rows .= '<td>' . e($p['software_code'] ?? '—') . '</td>';
                    $rows .= '<td>' . $qty . '</td>';
                    $rows .= '<td>' . $currencySymbol . number_format($price, 2) . '</td>';
                    $rows .= '<td>' . $currencySymbol . number_format($total, 2) . '</td>';
                    $rows .= '</tr>';
                }
                $productsSection = '<h3 style="color: #1a73e8; margin-top: 25px;">Cancelled Equipment Details</h3>'
                    . '<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse: collapse; margin-top: 10px; font-size: 14px;">'
                    . '<thead style="background-color: #f0f0f0; border-bottom: 2px solid #ddd;">'
                    . '<tr><th align="left">PSM Code</th><th align="left">Model</th><th align="left">Software Code</th><th align="left">Qty</th><th align="left">Price</th><th align="left">Total Price</th></tr>'
                    . '</thead><tbody>' . $rows
                    . '<tr style="font-weight: bold; background-color: #fafafa;"><td colspan="5" align="right">Grand Total</td><td>' . $currencySymbol . number_format($grandTotal, 2) . '</td></tr>'
                    . '</tbody></table>';
            }

            $mailData = [
                'provider' => $supplyJob->provider->name ?? '-',
                'supply_job_name' => $rentalJob->name ?? '-',
                'status' => 'Cancelled',
                'reason_display' => $reasonDisplay,
                'date' => now()->format('d M Y, h:i A'),
                'products_section' => $productsSection,
            ];

            //Log to verify
            Log::info('Cancel Supply Job - Recipient email', ['email' => $requesterEmail]);
            Log::info('Cancel Supply Job - Mail Data', $mailData);

            //Send email if requester contact exists
            if ($requesterEmail) {
                \App\Helpers\EmailHelper::send('supplyJobCancelled', $mailData, function ($message) use ($requesterEmail) {
                    $message->to($requesterEmail)
                        ->from(config('mail.from.address'), config('mail.from.name'));
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Supply job cancelled successfully.',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to cancel supply job.'], 500);
        }
    }

    /**
     * Provider marks a supply job as completed.
     * Updates supply job and linked rental job to completed_pending_rating.
     * Triggers rating request to renter.
     */
    public function complete(Request $request, int $id)
    {
        $user = Auth::user();

        try {
            $supplyJob = SupplyJob::with('rentalJob')->findOrFail($id);

            if ((int) $user->company_id !== (int) $supplyJob->provider_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized for this supply job.'
                ], 403);
            }

            if (!in_array($supplyJob->status, ['accepted', 'partially_accepted'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only jobs in accepted or partially accepted status can be marked as completed.'
                ], 400);
            }

            DB::transaction(function () use ($supplyJob) {
                $supplyJob->update([
                    'status' => 'completed_pending_rating',
                    'completed_at' => now(),
                ]);

                if ($supplyJob->rentalJob) {
                    $rentalJob = $supplyJob->rentalJob;
                    // Rental = completed_pending_rating only when ALL suppliers have completed. Any in pending/negotiating/accepted/partially_accepted → stay partially_accepted.
                    $anyNotCompleted = SupplyJob::where('rental_job_id', $rentalJob->id)
                        ->whereIn('status', ['pending', 'negotiating', 'accepted', 'partially_accepted'])
                        ->exists();
                    $rentalJob->update([
                        'status' => $anyNotCompleted ? 'partially_accepted' : 'completed_pending_rating',
                    ]);
                }
            });

            $supplyJob->refresh();
            $supplyJob->load(['rentalJob:id,name,from_date,to_date,user_id', 'providerCompany:id,name']);

            $emails = [];
            $rentalJob = $supplyJob->rentalJob;
            if ($rentalJob) {
                $rentalUser = User::with('profile')->find($rentalJob->user_id);
                if ($rentalUser?->profile?->email) {
                    $emails[] = $rentalUser->profile->email;
                }
                $companyId = $rentalUser?->company_id ?? null;
                if ($companyId) {
                    $requesterCompany = Company::with('defaultContact.profile')->find($companyId);
                    if ($requesterCompany?->defaultContact?->profile?->email) {
                        $emails[] = $requesterCompany->defaultContact->profile->email;
                    }
                }
                $emails = array_unique(array_filter($emails));
                foreach ($emails as $email) {
                    \App\Helpers\EmailHelper::send('jobRatingRequest', [
                        'rental_job_name' => $rentalJob->name,
                        'provider_name' => $supplyJob->providerCompany->name ?? 'Provider',
                        'supply_job_name' => $supplyJob->name ?? '',
                        'provider_company_name' => $supplyJob->providerCompany->name ?? 'Provider',
                    ], function ($message) use ($email) {
                        $message->to($email)
                            ->from(config('mail.from.address'), config('mail.from.name'));
                    });
                }
            }

            $data = [
                'id' => $supplyJob->id,
                'status' => $supplyJob->status,
                'name' => $supplyJob->rentalJob?->name ?? '',
                'rental_job_id' => $supplyJob->rental_job_id,
            ];

            return response()->json([
                'success' => true,
                'message' => 'Job marked as completed. Renter will be asked to rate.',
                'data' => $data,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to mark job as completed.'], 500);
        }
    }

    /**
     * Renter rates this provider (supply job). Delegates to job-level rating with same logic.
     * Auth: current user's company must be the renter of the rental job that owns this supply job.
     */
    public function rate(Request $request, int $id)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
        ]);

        try {
            $supplyJob = SupplyJob::with('rentalJob.user')->findOrFail($id);
            $rentalJob = $supplyJob->rentalJob;
            if (!$rentalJob) {
                return response()->json(['success' => false, 'message' => 'Rental job not found.'], 404);
            }

            if ((int) $rentalJob->user->company_id !== (int) $user->company_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only the renter can rate this job.',
                ], 403);
            }

            // Allow rating as soon as this supplier's job is completed (per-supplier rating).
            // Also allow rating after skip: renter can change their mind and submit a rating later (reminders encourage this).
            if ($supplyJob->status !== 'completed_pending_rating') {
                return response()->json([
                    'success' => false,
                    'message' => 'This provider has not been marked as completed yet, or has already been rated.',
                ], 400);
            }

            DB::transaction(function () use ($supplyJob, $rentalJob, $validated) {
                JobRating::updateOrCreate(
                    ['supply_job_id' => $supplyJob->id],
                    [
                        'rental_job_id' => $rentalJob->id,
                        'rating' => $validated['rating'],
                        'comment' => $validated['comment'] ?? null,
                        'rated_at' => now(),
                        'skipped_at' => null,
                    ]
                );
                $supplyJob->update(['status' => 'rated']);
                $pendingRatingCount = SupplyJob::where('rental_job_id', $rentalJob->id)
                    ->where('status', 'completed_pending_rating')
                    ->count();
                // Only set rental to "rated" when ALL suppliers have completed AND all have been rated/skipped (no supplier still pending/negotiating/accepted/partially_accepted or completed_pending_rating)
                $allSuppliersDone = ! SupplyJob::where('rental_job_id', $rentalJob->id)
                    ->whereIn('status', ['pending', 'negotiating', 'accepted', 'partially_accepted', 'completed_pending_rating'])
                    ->exists();
                if ($pendingRatingCount === 0 && $rentalJob->status === 'completed_pending_rating' && $allSuppliersDone) {
                    $rentalJob->update(['status' => 'rated']);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Rating submitted successfully',
                'data' => [],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to submit rating.'], 500);
        }
    }

    /**
     * Renter skips rating for this provider (supply job). Delegates to job-level skip; marks job as rated.
     * Auth: current user's company must be the renter of the rental job that owns this supply job.
     */
    public function rateSkip(Request $request, int $id)
    {
        $user = Auth::user();

        try {
            $supplyJob = SupplyJob::with('rentalJob.user')->findOrFail($id);
            $rentalJob = $supplyJob->rentalJob;
            if (!$rentalJob) {
                return response()->json(['success' => false, 'message' => 'Rental job not found.'], 404);
            }

            if ((int) $rentalJob->user->company_id !== (int) $user->company_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only the renter can skip rating for this job.',
                ], 403);
            }

            // Allow skip as soon as this supplier's job is completed (per-supplier rating/skip)
            if ($supplyJob->status !== 'completed_pending_rating') {
                return response()->json([
                    'success' => false,
                    'message' => 'This provider has not been marked as completed yet, or has already been rated.',
                ], 400);
            }

            // Record skip only; do not change supply job or rental job status (stay completed_pending_rating / partially_accepted).
            // Skip can be done multiple times; reminders will still be sent per schedule so the renter can rate later.
            JobRating::updateOrCreate(
                ['supply_job_id' => $supplyJob->id],
                [
                    'rental_job_id' => $rentalJob->id,
                    'rated_at' => null,
                    'skipped_at' => now(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Rating skipped.',
                'data' => [],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to skip rating.'], 500);
        }
    }

    /**
     * Provider rates the renter for this supply job.
     * Allowed when status is accepted, partially_accepted, completed_pending_rating, or rated.
     * At most one provider→renter rating per supply job (idempotent update).
     */
    public function rateRenter(Request $request, int $id)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
        ]);

        $allowedStatuses = ['accepted', 'partially_accepted', 'completed_pending_rating', 'rated'];

        try {
            $supplyJob = SupplyJob::with('rentalJob')->findOrFail($id);

            if ((int) $user->company_id !== (int) $supplyJob->provider_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only the provider can rate the renter for this job.',
                ], 403);
            }

            if (!in_array($supplyJob->status, $allowedStatuses)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This job is not in a state that allows rating the renter.',
                ], 400);
            }

            RenterRating::updateOrCreate(
                ['supply_job_id' => $supplyJob->id],
                [
                    'rating' => $validated['rating'],
                    'comment' => $validated['comment'] ?? null,
                    'rated_at' => now(),
                    'skipped_at' => null,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Rating submitted successfully.',
                'data' => [],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to submit rating.'], 500);
        }
    }

    /**
     * Provider skips rating the renter for this supply job.
     * Same auth and status rules as rateRenter; records skipped_at so provider is not prompted again.
     */
    public function rateRenterSkip(Request $request, int $id)
    {
        $user = Auth::user();

        $allowedStatuses = ['accepted', 'partially_accepted', 'completed_pending_rating', 'rated'];

        try {
            $supplyJob = SupplyJob::with('rentalJob')->findOrFail($id);

            if ((int) $user->company_id !== (int) $supplyJob->provider_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only the provider can skip rating the renter for this job.',
                ], 403);
            }

            if (!in_array($supplyJob->status, $allowedStatuses)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This job is not in a state that allows rating the renter.',
                ], 400);
            }

            RenterRating::updateOrCreate(
                ['supply_job_id' => $supplyJob->id],
                [
                    'rating' => null,
                    'comment' => null,
                    'rated_at' => null,
                    'skipped_at' => now(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Rating skipped.',
                'data' => [],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to skip rating.'], 500);
        }
    }

    /**
     * Provider replies to the renter's rating comment.
     */
    public function ratingReply(Request $request, int $id)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'reply' => 'required|string|max:2000',
        ]);

        $reply = trim($validated['reply']);
        if ($reply === '') {
            return response()->json([
                'success' => false,
                'message' => 'Reply cannot be empty.'
            ], 422);
        }

        try {
            $supplyJob = SupplyJob::with(['jobRating'])->findOrFail($id);

            if ((int) $user->company_id !== (int) $supplyJob->provider_id && !$user->is_admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized for this supply job.'
                ], 403);
            }

            if ($supplyJob->status !== 'rated') {
                return response()->json([
                    'success' => false,
                    'message' => 'Job must be in rated status to submit a reply.'
                ], 400);
            }

            $jobRating = $supplyJob->jobRating;
            if (!$jobRating || !$jobRating->rated_at) {
                return response()->json([
                    'success' => false,
                    'message' => 'No rating exists for this job.'
                ], 400);
            }

            $replyModel = JobRatingReply::updateOrCreate(
                ['supply_job_id' => $supplyJob->id],
                [
                    'job_rating_id' => $jobRating->id,
                    'reply' => $reply,
                    'replied_at' => now(),
                ]
            );

            $jobRatingArray = [
                'rating' => (int) $jobRating->rating,
                'comment' => $jobRating->comment,
                'rated_at' => $jobRating->rated_at->toIso8601String(),
                'provider_reply' => $replyModel->reply,
                'provider_replied_at' => $replyModel->replied_at->toIso8601String(),
            ];

            return response()->json([
                'success' => true,
                'message' => 'Reply submitted successfully',
                'data' => ['job_rating' => $jobRatingArray],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Supply job not found.'], 404);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Failed to submit reply.'], 500);
        }
    }

    /**
     * Return effective supply job status for display.
     * "rated" is only shown when the renter has actually submitted a rating or skipped (job_rating has rated_at or skipped_at).
     * Fixes inconsistency where status could be "rated" in DB but no rating was given.
     */
    private function effectiveSupplyJobStatus(SupplyJob $supplyJob): string
    {
        if (
            $supplyJob->status === 'cancelled'
            && $supplyJob->cancelledByUser
            && (bool) $supplyJob->cancelledByUser->is_admin
        ) {
            return 'admin_cancelled';
        }

        $status = $supplyJob->status;
        $jobRating = $supplyJob->jobRating;

        if ($status !== 'rated') {
            return $status;
        }
        if (!$jobRating) {
            return 'completed_pending_rating';
        }
        if ($jobRating->rated_at || $jobRating->skipped_at) {
            return 'rated';
        }
        return 'completed_pending_rating';
    }
}
