<?php

namespace Tests\Feature;

use App\Jobs\CreateFlexQuoteFromRentalRequestJob;
use App\Jobs\CreateHireHopJobFromRentalRequestJob;
use App\Jobs\CreateHireTrackCsvFromRentalRequestJob;
use App\Jobs\CreateRentmanProjectRequestFromRentalRequestJob;
use App\Models\Brand;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\HireHopIntegrationLog;
use App\Models\HireHopJobSyncLog;
use App\Models\Product;
use App\Models\RentalJob;
use App\Models\RentalJobComment;
use App\Models\RentalSoftware;
use App\Models\SupplyJob;
use App\Models\SupplyJobProduct;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\HireHopIntegrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HireHopRentalJobCreationTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'hirehop-live-token-9f3c1a7e-DO-NOT-LEAK';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hirehop.base_url' => 'https://myhirehop.com',
            'hirehop.timeout' => 15,
            'hirehop.contacts_list_path' => '/modules/contacts/list.php',
            'hirehop.contacts_save_path' => '/modules/contacts/save.php',
            'hirehop.contacts_autocomplete_path' => '/modules/contacts/name_autocomplete.php',
            'hirehop.job_save_contact_path' => '/php_functions/job_save_contact.php',
            'hirehop.job_save_path' => '/php_functions/job_save.php',
            'hirehop.save_job_path' => '/api/save_job.php',
            'hirehop.stock_list_path' => '/modules/stock/asset_assign_list.php',
            'hirehop.stock_save_path' => '/modules/stock/save.php',
            'hirehop.categories_list_path' => '/php_functions/categories_list.php',
            'hirehop.notes_save_path' => '/php_functions/notes_save.php',
            'hirehop.notes_job_type' => 1,
            'hirehop.contacts_list_rows' => 25,
            'hirehop.processing_lock_seconds' => 300,
            'hirehop.retry_delay_ms' => 0,
            'hirehop.retry_max_delay_ms' => 0,
            'hirehop.max_retries' => 3,
            'hirehop.list_cache_seconds' => 0,
            'hirehop.categories_cache_seconds' => 0,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.max_requests_per_second' => 1000,
            'hirehop.rate_wait_timeout_seconds' => 1,
        ]);

        $this->ensureTestingSchema();
    }

    /**
     * psmadmin_testing is a trimmed schema; add only columns this suite needs.
     */
    private function ensureTestingSchema(): void
    {
        if (!Schema::hasColumn('supply_jobs', 'hirehop_job_id')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_01_100000_hirehop_rental_job_sync.php',
                '--force' => true,
            ]);
        }

        if (!Schema::hasColumn('supply_jobs', 'hirehop_products_missing')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_03_100000_add_hirehop_products_missing_to_supply_jobs.php',
                '--force' => true,
            ]);
        }

        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'is_admin')) {
                $table->boolean('is_admin')->default(0);
            }
            if (!Schema::hasColumn('users', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable();
            }
        });

        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'rental_software_id')) {
                $table->unsignedBigInteger('rental_software_id')->nullable();
            }
            if (!Schema::hasColumn('companies', 'address_line_1')) {
                $table->string('address_line_1')->nullable();
            }
            if (!Schema::hasColumn('companies', 'address_line_2')) {
                $table->string('address_line_2')->nullable();
            }
            if (!Schema::hasColumn('companies', 'postal_code')) {
                $table->string('postal_code')->nullable();
            }
        });

        Schema::table('rental_jobs', function (Blueprint $table) {
            if (!Schema::hasColumn('rental_jobs', 'delivery_address')) {
                $table->string('delivery_address')->nullable();
            }
            if (!Schema::hasColumn('rental_jobs', 'shipping_method')) {
                $table->string('shipping_method')->nullable();
            }
            if (!Schema::hasColumn('rental_jobs', 'global_message')) {
                $table->text('global_message')->nullable();
            }
            if (!Schema::hasColumn('rental_jobs', 'offer_requirements')) {
                $table->text('offer_requirements')->nullable();
            }
        });

        if (!Schema::hasTable('rental_softwares')) {
            Schema::create('rental_softwares', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('description')->nullable();
                $table->string('version')->nullable();
                $table->decimal('price', 10, 2)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('company_integrations')) {
            Schema::create('company_integrations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('integration_type');
                $table->string('api_base_url')->nullable();
                $table->text('api_key')->nullable();
                $table->text('client_id')->nullable();
                $table->text('client_secret')->nullable();
                $table->timestamp('last_fetched_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->string('active_integration_key')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('company_inventory')) {
            Schema::create('company_inventory', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('product_id');
                $table->integer('quantity')->default(0);
                $table->decimal('rental_price', 10, 2)->nullable();
                $table->string('software_code')->nullable();
                $table->string('hirehop_stock_id')->nullable();
                $table->string('flex_resource_id')->nullable();
                $table->string('rentman_equipment_id')->nullable();
                $table->string('active_hirehop_key')->nullable();
                $table->string('active_flex_key')->nullable();
                $table->string('active_rentman_key')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        } else {
            Schema::table('company_inventory', function (Blueprint $table) {
                foreach ([
                    'hirehop_stock_id' => 'string',
                    'active_hirehop_key' => 'string',
                    'flex_resource_id' => 'string',
                    'rentman_equipment_id' => 'string',
                    'active_flex_key' => 'string',
                    'active_rentman_key' => 'string',
                    'deleted_at' => 'timestamp',
                ] as $col => $type) {
                    if (Schema::hasColumn('company_inventory', $col)) {
                        continue;
                    }
                    if ($type === 'timestamp') {
                        $table->timestamp($col)->nullable();
                    } else {
                        $table->string($col)->nullable();
                    }
                }
            });
        }

        if (!Schema::hasTable('supply_job_products')) {
            Schema::create('supply_job_products', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('supply_job_id');
                $table->unsignedBigInteger('product_id');
                $table->integer('required_quantity')->default(0);
                $table->integer('offered_quantity')->default(0);
                $table->decimal('price_per_unit', 10, 2)->nullable();
                $table->boolean('is_similar')->default(false);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('inventory_master')) {
            Schema::create('inventory_master', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('brand_id')->nullable();
                $table->string('model')->nullable();
                $table->string('psm_code')->nullable();
                $table->boolean('is_verified')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('rental_request_provider_quotes')) {
            Schema::create('rental_request_provider_quotes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rental_request_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('supply_job_id')->nullable();
                $table->string('flex_quote_id', 100)->nullable();
                $table->string('flex_quote_number', 100)->nullable();
                $table->string('rentman_project_request_id', 100)->nullable();
                $table->string('rentman_project_request_displayname', 100)->nullable();
                $table->string('hirehop_job_id', 100)->nullable();
                $table->string('hirehop_client_id', 100)->nullable();
                $table->string('status', 32)->nullable();
                $table->timestamps();
            });
        } else {
            Schema::table('rental_request_provider_quotes', function (Blueprint $table) {
                if (!Schema::hasColumn('rental_request_provider_quotes', 'hirehop_job_id')) {
                    $table->string('hirehop_job_id', 100)->nullable();
                }
                if (!Schema::hasColumn('rental_request_provider_quotes', 'hirehop_client_id')) {
                    $table->string('hirehop_client_id', 100)->nullable();
                }
            });
        }

        if (!Schema::hasTable('hirehop_job_sync_logs')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_01_100000_hirehop_rental_job_sync.php',
                '--force' => true,
            ]);
        }
    }

    public function test_provider_without_hirehop_integration_is_skipped(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: false);
        Http::preventStrayRequests();
        Http::fake();

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_SKIPPED, $supplyJob->hirehop_sync_status);
        $this->assertNull($supplyJob->hirehop_job_id);
        Http::assertNothingSent();
    }

    public function test_provider_with_active_hirehop_integration_creates_job_and_products(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $this->fakeSuccessfulHireHopFlow();

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('901', $supplyJob->hirehop_job_id);
        $this->assertSame('77', $supplyJob->hirehop_client_id);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertNotNull($supplyJob->hirehop_synced_at);
        $this->assertSame($product->id, $supplyJob->hirehop_products_synced[0]['product_id'] ?? null);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/modules/contacts/name_autocomplete.php'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/php_functions/job_save.php'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/save_job.php'));
        $this->assertStringNotContainsString(self::TOKEN, json_encode(Http::recorded()));
    }

    public function test_existing_customer_contact_is_reused(): void
    {
        [$rentalJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true, requesterEmail: 'rita@example.com');
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(12, 44, 'Contact Rita Co', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $body = $request->data();
                $this->assertSame(44, (int) ($body['client_id'] ?? 0));

                return Http::response(['ID' => 501], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 501, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/php_functions/job_save_contact.php'));
        $this->assertSame('44', SupplyJob::query()->where('rental_job_id', $rentalJob->id)->value('hirehop_client_id'));
    }

    public function test_new_customer_contact_is_created_when_not_found(): void
    {
        [$rentalJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true, requesterEmail: 'new@example.com');
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save_contact.php')) {
                return Http::response(['id' => 88], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $body = $request->data();
                $this->assertSame(88, (int) ($body['client_id'] ?? 0));

                return Http::response(['ID' => 700], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 700, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/php_functions/job_save_contact.php'));
        $this->assertSame('88', SupplyJob::query()->where('rental_job_id', $rentalJob->id)->value('hirehop_client_id'));
    }

    public function test_ambiguous_contacts_do_not_link_wrong_customer(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(
            hirehop: true,
            mapped: true,
            requesterEmail: 'shared@example.com',
        );

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 10, 'A', 'Rita Co', 'shared@example.com'),
                    $this->autocompleteContact(2, 11, 'B', 'Other Co', 'shared@example.com'),
                ], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertNull($supplyJob->hirehop_job_id);
        $this->assertNull($supplyJob->hirehop_client_id);
        $this->assertStringContainsString('Multiple HireHop contacts', (string) $supplyJob->hirehop_sync_error);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/php_functions/job_save.php'));
    }

    public function test_name_only_autocomplete_match_does_not_auto_link(): void
    {
        [$rentalJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true, requesterEmail: 'unique@example.com');
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                // Same person name, different companies, no email — must not pick first row.
                return Http::response([
                    $this->autocompleteContact(3, 3, 'Contact Rita Co', 'TestOrganization', ''),
                    $this->autocompleteContact(4, 4, 'Contact Rita Co', 'SecondwareHouse', ''),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save_contact.php')) {
                return Http::response(['id' => 55], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $this->assertSame(55, (int) ($request->data()['client_id'] ?? 0));

                return Http::response(['ID' => 800], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 800, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/php_functions/job_save_contact.php'));
        $this->assertSame('55', SupplyJob::query()->where('rental_job_id', $rentalJob->id)->value('hirehop_client_id'));
    }

    public function test_missing_mapping_creates_stock_then_attaches(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertNull(HireHopIntegrationService::resolveHireHopStockId($inventory));

        $stockCreateCalls = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$stockCreateCalls) {
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 333], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $stockCreateCalls++;
                $this->assertTrue($request->hasHeader('X-TOKEN', self::TOKEN));
                $this->assertStringContainsString('application/json', (string) ($request->header('Content-Type')[0] ?? ''));
                $data = $request->data();
                $this->assertSame(0, (int) ($data['ID'] ?? -1));
                $this->assertNotSame('', trim((string) ($data['TITLE'] ?? '')));
                $this->assertGreaterThan(0, (int) ($data['CATEGORY_ID'] ?? 0));
                $this->assertStringContainsString('"ID":0', $request->body());
                $this->assertArrayNotHasKey('product_id', $data);
                $this->assertArrayNotHasKey('company_inventory_id', $data);

                return Http::response([
                    'rows' => [['data' => ['ID' => 5551]]],
                ], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $data = $request->data();
                $this->assertSame(333, (int) ($data['job'] ?? 0));
                $this->assertSame(['b5551'], array_keys($data['items'] ?? []));
                $this->assertEquals(2, $data['items']['b5551'] ?? null);

                return Http::response(['ID' => 333, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $inventory->refresh();
        $this->assertSame(1, $stockCreateCalls);
        $this->assertSame('5551', $inventory->hirehop_stock_id);
        $this->assertSame('333', $supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertSame('5551', $supplyJob->hirehop_products_synced[0]['hirehop_stock_id'] ?? null);
    }

    public function test_existing_mapping_skips_stock_create(): void
    {
        [$rentalJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $this->fakeSuccessfulHireHopFlow(jobId: 334);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/modules/stock/save.php'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/save_job.php')
            && array_key_exists('b100', $r->data()['items'] ?? [])
            && (float) ($r->data()['items']['b100'] ?? 0) === 2.0);
    }

    public function test_attach_failure_after_stock_create_reuses_mapping_on_retry(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $stockCreateCalls = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$stockCreateCalls) {
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 340], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $stockCreateCalls++;

                return Http::response(['rows' => [['id' => 7777]]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['error' => 'attach failed'], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $inventory->refresh();
        $this->assertSame(1, $stockCreateCalls);
        $this->assertSame('7777', $inventory->hirehop_stock_id);
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertSame('340', $supplyJob->hirehop_job_id);

        $retryStockCreates = 0;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$retryStockCreates) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $retryStockCreates++;

                return Http::response(['rows' => [['data' => ['ID' => 9999]]]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $items = $request->data()['items'] ?? [];
                $this->assertSame(['b7777'], array_keys($items));
                $this->assertEquals(2, $items['b7777'] ?? null);

                return Http::response(['ID' => 340, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $inventory->refresh();
        $this->assertSame(0, $retryStockCreates);
        $this->assertSame('7777', $inventory->hirehop_stock_id);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
    }

    public function test_stock_create_timeout_does_not_blindly_retry_create(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 341], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('341', $supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertStringContainsString('stock_creation_uncertain', (string) json_encode($supplyJob->hirehop_products_missing));

        $retryStockCreates = 0;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$retryStockCreates) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $retryStockCreates++;

                return Http::response(['rows' => [['data' => ['ID' => 8888]]]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 341, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(0, $retryStockCreates);
        $this->assertNull(
            Equipment::query()
                ->where('company_id', $supplyJob->provider_id)
                ->where('product_id', $product->id)
                ->value('hirehop_stock_id')
        );
        $this->assertStringContainsString('stock_creation_uncertain', (string) json_encode($supplyJob->hirehop_products_missing));
    }

    public function test_missing_inventory_without_catalogue_match_creates_stock_on_the_master_product(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->forceDelete();

        $this->fakeSuccessfulHireHopFlow(jobId: 342);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $created = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->first();
        $this->assertSame('342', $supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertNotNull($created);
        $this->assertSame($product->id, (int) $created->product_id);
        $this->assertSame('5551', (string) $created->hirehop_stock_id);
        $this->assertSame(1, Product::query()->whereKey($product->id)->count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/modules/stock/save.php'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/save_job.php')
            && array_key_exists('b5551', $r->data()['items'] ?? []));
    }

    public function test_providers_use_own_token_and_stock_mapping_on_create(): void
    {
        $software = $this->software('HireHop Cloud');
        [$requester] = $this->companyUser('Rita Co', 'user', 'rita@example.com');
        [$providerUserA, $providerA] = $this->companyUser('Provider A', 'provider');
        [$providerUserB, $providerB] = $this->companyUser('Provider B', 'provider');
        $providerA->update(['rental_software_id' => $software->id]);
        $providerB->update(['rental_software_id' => $software->id]);

        CompanyIntegration::create([
            'company_id' => $providerA->id,
            'integration_type' => 'hirehop',
            'api_key' => 'token-provider-a-AAAA',
            'api_base_url' => 'https://myhirehop.com',
        ]);
        CompanyIntegration::create([
            'company_id' => $providerB->id,
            'integration_type' => 'hirehop',
            'api_key' => 'token-provider-b-BBBB',
            'api_base_url' => 'https://myhirehop.com',
        ]);

        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Shared '.uniqid(),
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);

        Equipment::create([
            'user_id' => $providerUserA->id,
            'company_id' => $providerA->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'hirehop_stock_id' => null,
            'rental_price' => 10,
        ]);
        Equipment::create([
            'user_id' => $providerUserB->id,
            'company_id' => $providerB->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'hirehop_stock_id' => null,
            'rental_price' => 12,
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Multi provider',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '10 Delivery St',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);
        $sjA = SupplyJob::create(['rental_job_id' => $rentalJob->id, 'provider_id' => $providerA->id, 'status' => 'pending']);
        $sjB = SupplyJob::create(['rental_job_id' => $rentalJob->id, 'provider_id' => $providerB->id, 'status' => 'pending']);
        SupplyJobProduct::create(['supply_job_id' => $sjA->id, 'product_id' => $product->id, 'required_quantity' => 1, 'offered_quantity' => 1]);
        SupplyJobProduct::create(['supply_job_id' => $sjB->id, 'product_id' => $product->id, 'required_quantity' => 1, 'offered_quantity' => 1]);

        $tokensByStock = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$tokensByStock) {
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            $token = $request->header('X-TOKEN')[0] ?? '';
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 10, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $jobId = str_contains($token, 'AAAA') ? 501 : 502;

                return Http::response(['ID' => $jobId], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $stockId = str_contains($token, 'AAAA') ? 6001 : 6002;
                $tokensByStock[(string) $stockId] = $token;

                return Http::response(['rows' => [['data' => ['ID' => $stockId]]]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => $request->data()['job'] ?? 0, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $sjA->refresh();
        $sjB->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $sjA->hirehop_sync_status);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $sjB->hirehop_sync_status);
        $this->assertSame('6001', Equipment::query()->where('company_id', $providerA->id)->where('product_id', $product->id)->value('hirehop_stock_id'));
        $this->assertSame('6002', Equipment::query()->where('company_id', $providerB->id)->where('product_id', $product->id)->value('hirehop_stock_id'));
        $this->assertSame('token-provider-a-AAAA', $tokensByStock['6001'] ?? null);
        $this->assertSame('token-provider-b-BBBB', $tokensByStock['6002'] ?? null);
    }

    public function test_private_message_and_offer_requirements_create_separate_job_notes(): void
    {
        [$rentalJob, $supplyJob, $product, $requester] = $this->seedRentalWithNotes(
            privateMessage: "Line one\nLine two",
            offerRequirements: "Must include spare lamps",
        );

        $noteBodies = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$noteBodies) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $data = $request->data();
                $details = (string) ($data['details'] ?? '');
                $this->assertStringNotContainsString('Private message', $details);
                $this->assertStringNotContainsString('Offer requirements', $details);
                $this->assertStringNotContainsString('Line one', $details);
                $this->assertStringNotContainsString('Must include spare lamps', $details);
                $this->assertArrayNotHasKey('memo', $data);
                $this->assertArrayNotHasKey('MEMO', $data);

                return Http::response(['ID' => 701], 200);
            }
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                $this->assertTrue($request->hasHeader('X-TOKEN', self::TOKEN));
                $contentType = (string) ($request->header('Content-Type')[0] ?? '');
                $this->assertStringContainsString('application/json', $contentType);
                $data = $request->data();
                $this->assertSame(701, (int) ($data['MAIN_ID'] ?? 0));
                $this->assertSame(1, (int) ($data['TYPE'] ?? 0));
                $this->assertSame(0, (int) ($data['ID'] ?? -1));
                $this->assertArrayHasKey('NOTE', $data);
                $this->assertNotSame('', trim((string) ($data['NOTE'] ?? '')));
                $this->assertStringContainsString('"NOTE":', $request->body());
                $this->assertArrayNotHasKey('note_type', $data);
                $this->assertArrayNotHasKey('note_length', $data);
                $this->assertArrayNotHasKey('note_kind', $data);
                $noteBodies[] = (string) ($data['NOTE'] ?? '');

                return Http::response([
                    'rows' => [[
                        'id' => 1000 + count($noteBodies),
                        'cells' => [
                            'id' => 1000 + count($noteBodies),
                            'note' => '<p>saved</p>',
                            'job' => 701,
                        ],
                    ]],
                ], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 701, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertCount(2, $noteBodies);
        $this->assertSame("Line one\nLine two", $noteBodies[0]);
        $this->assertSame('Must include spare lamps', $noteBodies[1]);
        $this->assertTrue(
            HireHopIntegrationService::noteAlreadyCreated(
                (int) $supplyJob->id,
                HireHopIntegrationLog::ACTION_CREATE_NOTE_PRIVATE_MESSAGE
            )
        );
        $this->assertTrue(
            HireHopIntegrationService::noteAlreadyCreated(
                (int) $supplyJob->id,
                HireHopIntegrationLog::ACTION_CREATE_NOTE_OFFER_REQUIREMENTS
            )
        );
        $logged = HireHopIntegrationLog::query()
            ->where('supply_job_id', $supplyJob->id)
            ->where('action', HireHopIntegrationLog::ACTION_CREATE_NOTE_PRIVATE_MESSAGE)
            ->where('status', HireHopIntegrationLog::STATUS_SUCCESS)
            ->first();
        $this->assertNotNull($logged);
        $payload = $logged->request_payload;
        $this->assertIsArray($payload);
        $this->assertArrayNotHasKey('note', $payload);
        $this->assertArrayNotHasKey('note_type', $payload);
        $this->assertArrayNotHasKey('note_length', $payload);
        $this->assertSame('private_message', $payload['note_kind'] ?? null);
        $this->assertStringNotContainsString('Line one', json_encode($payload) ?: '');
        $this->assertNotNull($product);
        $this->assertNotNull($requester);
    }

    public function test_empty_private_message_and_offer_requirements_skip_notes(): void
    {
        [$rentalJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $rentalJob->update(['offer_requirements' => null, 'global_message' => 'Keep global only']);
        $this->fakeSuccessfulHireHopFlow(jobId: 702);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/php_functions/notes_save.php'));
        Http::assertSent(function (Request $r) {
            if (!str_contains($r->url(), '/php_functions/job_save.php')) {
                return false;
            }
            $details = (string) ($r->data()['details'] ?? '');

            return str_contains($details, 'Global message: Keep global only')
                && !str_contains($details, 'Private message')
                && !str_contains($details, 'Offer requirements');
        });
    }

    public function test_one_note_can_fail_while_other_succeeds_and_retry_skips_success(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithNotes(
            privateMessage: 'Secret for provider',
            offerRequirements: 'Need overnight tech',
        );

        $noteCalls = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$noteCalls) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 703], 200);
            }
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                $noteCalls++;
                $data = $request->data();
                $this->assertArrayHasKey('NOTE', $data);
                $this->assertArrayNotHasKey('note_type', $data);
                $this->assertArrayNotHasKey('note_length', $data);
                $note = (string) ($data['NOTE'] ?? '');
                if ($note === 'Secret for provider') {
                    return Http::response([
                        'rows' => [['id' => 11, 'cells' => ['id' => 11, 'job' => 703]]],
                    ], 200);
                }

                return Http::response(['error' => 321], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 703, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('703', $supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertSame(2, $noteCalls);
        $this->assertTrue(
            HireHopIntegrationService::noteAlreadyCreated(
                (int) $supplyJob->id,
                HireHopIntegrationLog::ACTION_CREATE_NOTE_PRIVATE_MESSAGE
            )
        );
        $this->assertFalse(
            HireHopIntegrationService::noteAlreadyCreated(
                (int) $supplyJob->id,
                HireHopIntegrationLog::ACTION_CREATE_NOTE_OFFER_REQUIREMENTS
            )
        );

        $retryNoteTypes = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$retryNoteTypes) {
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                $note = (string) ($request->data()['NOTE'] ?? '');
                if ($note === 'Secret for provider') {
                    $retryNoteTypes[] = 'private';
                } elseif ($note === 'Need overnight tech') {
                    $retryNoteTypes[] = 'offer';
                }

                return Http::response([
                    'rows' => [['id' => 22, 'cells' => ['id' => 22, 'job' => 703]]],
                ], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 703, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(['offer'], $retryNoteTypes);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertSame('703', $supplyJob->fresh()->hirehop_job_id);
    }

    public function test_note_timeout_does_not_blindly_retry_create(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithNotes(
            privateMessage: 'Sensitive private text',
            offerRequirements: null,
        );

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 704], 200);
            }
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 704, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('704', $supplyJob->hirehop_job_id);
        $this->assertStringContainsString('note_creation_uncertain', (string) json_encode($supplyJob->hirehop_products_missing));

        $retryNotes = 0;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$retryNotes) {
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                $retryNotes++;

                return Http::response(['rows' => ['id' => 33]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 704, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame(0, $retryNotes);
        $this->assertSame('704', $supplyJob->fresh()->hirehop_job_id);
    }

    public function test_invalid_api_credentials_are_recorded_without_removing_psm_job(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/*' => Http::response(['message' => 'unauthorized'], 401),
        ]);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertDatabaseHas('rental_jobs', ['id' => $rentalJob->id]);
        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertNull($supplyJob->hirehop_job_id);
    }

    public function test_hirehop_job_creation_failure_is_recorded(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 2, 'Contact Rita Co', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['error' => 3], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertNotEmpty($supplyJob->hirehop_sync_error);
    }

    public function test_job_creation_timeout_marks_requires_investigation(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 2, 'Contact Rita Co', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->hirehop_job_id);
        $this->assertSame(
            HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION,
            $supplyJob->hirehop_sync_status
        );
        $this->assertStringContainsString('uncertain', (string) $supplyJob->hirehop_sync_error);

        // Automatic second pass must not create a duplicate job.
        Http::fake(function (Request $request) {
            return Http::response(['error' => 'should not call '.$request->url()], 500);
        });
        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);
        Http::assertNothingSent();
        $this->assertNull($supplyJob->fresh()->hirehop_job_id);
    }

    public function test_concurrent_processing_lock_aborts_second_creator(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $supplyJob->update([
            'hirehop_sync_status' => HireHopIntegrationService::SYNC_PROCESSING,
            'hirehop_job_id' => null,
            'hirehop_last_sync_attempt_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake();

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNothingSent();
        $this->assertSame(
            HireHopIntegrationService::SYNC_PROCESSING,
            $supplyJob->fresh()->hirehop_sync_status
        );
        $this->assertNull($supplyJob->fresh()->hirehop_job_id);
    }

    public function test_stale_processing_without_job_id_becomes_requires_investigation(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $supplyJob->update([
            'hirehop_sync_status' => HireHopIntegrationService::SYNC_PROCESSING,
            'hirehop_job_id' => null,
            'hirehop_last_sync_attempt_at' => now()->subSeconds(301),
        ]);
        Http::preventStrayRequests();
        Http::fake();

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNothingSent();
        $supplyJob->refresh();
        $this->assertSame(
            HireHopIntegrationService::SYNC_REQUIRES_INVESTIGATION,
            $supplyJob->hirehop_sync_status
        );
        $this->assertNull($supplyJob->hirehop_job_id);
        $this->assertStringContainsString('uncertain', (string) $supplyJob->hirehop_sync_error);
    }

    public function test_retry_dispatch_can_target_single_supply_job(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $other = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $supplyJob->provider_id,
            'status' => 'pending',
            'hirehop_sync_status' => HireHopIntegrationService::SYNC_FAILED,
            'hirehop_sync_error' => 'should not be touched',
        ]);

        $supplyJob->update([
            'hirehop_sync_status' => HireHopIntegrationService::SYNC_FAILED,
            'hirehop_sync_error' => 'retry me',
        ]);

        $this->fakeSuccessfulHireHopFlow(jobId: 777, clientId: 77);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id, $supplyJob->id);

        $this->assertSame('777', $supplyJob->fresh()->hirehop_job_id);
        $this->assertSame(
            HireHopIntegrationService::SYNC_FAILED,
            $other->fresh()->hirehop_sync_status
        );
        $this->assertSame('should not be touched', $other->fresh()->hirehop_sync_error);
    }

    public function test_partial_product_sync_and_retry_skips_already_synced_products(): void
    {
        [$rentalJob, $supplyJob, $productA, $provider, $requester] = $this->seedRentalWithTwoProducts();
        $calls = ['save_job' => 0];

        $this->assertSame(2, $supplyJob->products()->count());
        $this->assertDatabaseHas('company_inventory', [
            'company_id' => $provider->id,
            'product_id' => $productA->id,
            'hirehop_stock_id' => '100',
        ]);
        $productBId = (int) $supplyJob->products()->where('product_id', '!=', $productA->id)->value('product_id');
        $this->assertGreaterThan(0, $productBId);
        $this->assertDatabaseHas('company_inventory', [
            'company_id' => $provider->id,
            'product_id' => $productBId,
            'hirehop_stock_id' => '200',
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$calls) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 10, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 450], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $calls['save_job']++;
                // Succeed the first product attach; fail subsequent attaches.
                if ($calls['save_job'] === 1) {
                    return Http::response(['ID' => 450, 'items' => []], 200);
                }

                return Http::response(['error' => 'stock unavailable'], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('450', $supplyJob->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertCount(1, $supplyJob->hirehop_products_synced ?? []);
        $this->assertSame(2, $calls['save_job']);
        $syncedProductId = (int) ($supplyJob->hirehop_products_synced[0]['product_id'] ?? 0);
        $syncedStockId = (string) ($supplyJob->hirehop_products_synced[0]['hirehop_stock_id'] ?? '');
        $this->assertNotSame(0, $syncedProductId);
        $this->assertNotSame('', $syncedStockId);

        // Retry: already synced product must not be re-posted.
        $retryCalls = 0;
        $postedStocks = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$retryCalls, &$postedStocks) {
            if (str_contains($request->url(), '/api/save_job.php')) {
                $retryCalls++;
                $items = $request->data()['items'] ?? [];
                if (is_array($items)) {
                    foreach (array_keys($items) as $key) {
                        $postedStocks[] = $key;
                    }
                }

                return Http::response(['ID' => 450, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(1, $retryCalls);
        $this->assertSame(
            ['b'.(($syncedStockId === '100') ? '200' : '100')],
            $postedStocks
        );
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertCount(2, $supplyJob->hirehop_products_synced ?? []);
        $this->assertNotNull($provider);
        $this->assertNotNull($requester);
        $this->assertNotNull($productA);
    }

    public function test_duplicate_job_prevention_when_already_completed(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $supplyJob->update([
            'hirehop_job_id' => '999',
            'hirehop_client_id' => '55',
            'hirehop_sync_status' => HireHopIntegrationService::SYNC_COMPLETED,
            'hirehop_products_synced' => [['product_id' => 1, 'hirehop_stock_id' => '1', 'quantity' => 1]],
        ]);
        Http::preventStrayRequests();
        Http::fake();

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNothingSent();
        $this->assertSame('999', $supplyJob->fresh()->hirehop_job_id);
    }

    public function test_multiple_providers_and_isolated_failures(): void
    {
        $hirehopSoftware = $this->software('HireHop');
        $otherSoftware = $this->software('Flex');

        [$requester] = $this->companyUser('Rita Co', 'user', 'rita@example.com');
        [$providerOkUser, $providerOk] = $this->companyUser('HH Provider', 'provider');
        $providerOk->update(['rental_software_id' => $hirehopSoftware->id]);
        $this->connectHireHop($providerOk);

        [, $providerOther] = $this->companyUser('Flex Provider', 'provider');
        $providerOther->update(['rental_software_id' => $otherSoftware->id]);

        [$providerFailUser, $providerFail] = $this->companyUser('HH Fail Provider', 'provider');
        $providerFail->update(['rental_software_id' => $hirehopSoftware->id]);
        $this->connectHireHop($providerFail);

        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Cam '.uniqid(),
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);

        Equipment::create([
            'user_id' => $providerOkUser->id,
            'company_id' => $providerOk->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'hirehop_stock_id' => '321',
        ]);
        Equipment::create([
            'user_id' => $providerFailUser->id,
            'company_id' => $providerFail->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'hirehop_stock_id' => '322',
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Multi provider job',
            'from_date' => now()->addDays(2)->toDateString(),
            'to_date' => now()->addDays(5)->toDateString(),
            'delivery_address' => '1 Stage Rd',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);

        $sjOk = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $providerOk->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $sjOk->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        $sjOther = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $providerOther->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $sjOther->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        $sjFail = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $providerFail->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $sjFail->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        $failSupplyJobId = (int) $sjFail->id;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($failSupplyJobId) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 10, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $ref = (string) ($request->data()['client_ref'] ?? '');
                if (str_contains($ref, 'SJ-'.$failSupplyJobId)) {
                    return Http::response(['error' => 0], 200);
                }

                return Http::response(['ID' => 800 + random_int(1, 50)], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 1, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $sjOk->refresh();
        $sjOther->refresh();
        $sjFail->refresh();

        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $sjOk->hirehop_sync_status);
        $this->assertNotNull($sjOk->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_SKIPPED, $sjOther->hirehop_sync_status);
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $sjFail->hirehop_sync_status);
        $this->assertDatabaseHas('rental_jobs', ['id' => $rentalJob->id, 'status' => 'open']);
    }

    public function test_controller_still_dispatches_flex_rentman_hiretrack_and_hirehop(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Api/RentalRequestController.php'));
        $this->assertNotFalse($source);
        $this->assertStringContainsString(CreateFlexQuoteFromRentalRequestJob::class, $source);
        $this->assertStringContainsString(CreateRentmanProjectRequestFromRentalRequestJob::class, $source);
        $this->assertStringContainsString(CreateHireTrackCsvFromRentalRequestJob::class, $source);
        $this->assertStringContainsString(CreateHireHopJobFromRentalRequestJob::class, $source);
        $this->assertStringContainsString('DB::afterCommit', $source);
    }

    public function test_hirehop_failure_does_not_roll_back_psm_rental_request(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/*' => Http::response(['error' => 1], 200),
        ]);

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertDatabaseHas('rental_jobs', [
            'id' => $rentalJob->id,
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('supply_jobs', [
            'id' => $supplyJob->id,
            'rental_job_id' => $rentalJob->id,
        ]);
        $this->assertGreaterThan(
            0,
            HireHopJobSyncLog::query()->where('rental_job_id', $rentalJob->id)->count()
        );
    }

    public function test_existing_hirehop_stock_is_linked_without_creating_stock(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $product->load('brand');
        $title = trim($product->brand->name.' '.$product->model);
        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $inventory->software_code = 'KEEP-ME';
        $inventory->quantity = 9;
        $inventory->save();
        $masterCount = Product::query()->count();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(4242, $title, 'OTHER'),
                ], 1), 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                return Http::response(['error' => 'stock create should not run'], 500);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 910], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $this->assertSame(['b4242'], array_keys($request->data()['items'] ?? []));
                $this->assertEquals(2, $request->data()['items']['b4242'] ?? null);

                return Http::response(['ID' => 910, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $inventory->refresh();
        $supplyJob->refresh();
        $this->assertSame('4242', (string) $inventory->hirehop_stock_id);
        $this->assertSame(9, (int) $inventory->quantity);
        $this->assertSame('KEEP-ME', $inventory->software_code);
        $this->assertSame($masterCount, Product::query()->count());
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supplyJob->hirehop_sync_status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    public function test_catalogue_match_imports_onto_existing_master_when_inventory_is_missing(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->forceDelete();
        $product->load('brand');
        $title = trim($product->brand->name.' '.$product->model);
        $masterCount = Product::query()->count();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(5151, $title),
                ], 1), 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                return Http::response(['error' => 'stock create should not run'], 500);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 911], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $this->assertArrayHasKey('b5151', $request->data()['items'] ?? []);

                return Http::response(['ID' => 911, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->first();
        $this->assertNotNull($inventory);
        $this->assertSame('5151', (string) $inventory->hirehop_stock_id);
        $this->assertSame($product->id, (int) $inventory->product_id);
        $this->assertSame($masterCount, Product::query()->count());
        $this->assertSame(1, Equipment::query()->where('company_id', $supplyJob->provider_id)->where('hirehop_stock_id', '5151')->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    public function test_part_number_match_wins_over_a_different_title(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $product->load('brand');
        $title = trim($product->brand->name.' '.$product->model);
        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $inventory->software_code = 'PN-100';
        $inventory->save();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                $filter = json_decode((string) ($this->hireHopQuery($request)['pq_filter'] ?? ''), true);
                $index = $filter['data'][0]['dataIndx'] ?? null;
                $value = (string) ($filter['data'][0]['value'] ?? '');
                if ($index === 'TITLE' && $value === 'PN-100') {
                    return Http::response($this->hireHopStockListPayload([
                        $this->hireHopStockRow(77, 'Unrelated HireHop Title', 'PN-100'),
                    ], 1), 200);
                }
                if ($index === 'TITLE') {
                    return Http::response($this->hireHopStockListPayload([
                        $this->hireHopStockRow(11, $title, 'OTHER'),
                    ], 1), 200);
                }

                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(77, 'Unrelated HireHop Title', 'PN-100'),
                ], 1), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 912], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $this->assertArrayHasKey('b77', $request->data()['items'] ?? []);

                return Http::response(['ID' => 912, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $inventory->refresh();
        $this->assertSame('77', (string) $inventory->hirehop_stock_id);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    public function test_ambiguous_catalogue_matches_are_not_linked_or_created(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $product->load('brand');
        $title = trim($product->brand->name.' '.$product->model);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(1, $title),
                    $this->hireHopStockRow(2, $title),
                ], 2), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 913], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_FAILED, $supplyJob->hirehop_sync_status);
        $this->assertStringContainsString('Multiple possible HireHop stock matches.', (string) $supplyJob->hirehop_sync_error);
        $this->assertNull(Equipment::query()->where('product_id', $product->id)->value('hirehop_stock_id'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/api/save_job.php'));
    }

    public function test_incomplete_catalogue_search_does_not_create_stock(): void
    {
        [$rentalJob, $supplyJob] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $product = Product::query()->findOrFail(
            Equipment::query()->where('company_id', $supplyJob->provider_id)->value('product_id')
        );
        $product->load('brand');
        $title = trim($product->brand->name.' '.$product->model);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(8, $title),
                ], 50), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 914], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertStringContainsString('manual review required', (string) $supplyJob->hirehop_sync_error);
        $this->assertNull(Equipment::query()->where('product_id', $product->id)->value('hirehop_stock_id'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    public function test_catalogue_search_failure_does_not_create_stock(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, 77, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 915], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('915', $supplyJob->hirehop_job_id);
        $this->assertStringContainsString('HireHop API temporarily unavailable', (string) $supplyJob->hirehop_sync_error);
        $this->assertStringNotContainsString('stock_creation_uncertain', (string) json_encode($supplyJob->hirehop_products_missing));
        $this->assertNull(Equipment::query()->where('product_id', $product->id)->value('hirehop_stock_id'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    public function test_second_resolve_reuses_saved_stock_id_without_another_create(): void
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: false);
        $inventory = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $creates = 0;

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$creates) {
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                $creates++;

                return Http::response(['rows' => [['data' => ['ID' => 6060]]]], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        $service = HireHopIntegrationService::forProviderCompany((int) $supplyJob->provider_id);
        $this->assertNotNull($service);
        $first = $service->resolveStockForRentalLine($inventory, $product, 2);
        $second = $service->resolveStockForRentalLine($inventory->fresh(), $product, 2);

        $this->assertSame('6060', $first['stock_id']);
        $this->assertTrue($first['created']);
        $this->assertSame('6060', $second['stock_id']);
        $this->assertFalse($second['created']);
        $this->assertSame(1, $creates);
        $this->assertSame(1, Equipment::query()->where('company_id', $supplyJob->provider_id)->where('product_id', $product->id)->count());
        $this->assertSame($product->id, (int) $rentalJob->supplyJobs()->first()->products()->value('product_id'));
    }

    public function test_ambiguous_line_does_not_block_an_already_mapped_product(): void
    {
        [$rentalJob, $supplyJob, $productA] = $this->seedRentalWithTwoProducts();
        $providerId = (int) $supplyJob->provider_id;
        $productBId = (int) $supplyJob->products()->where('product_id', '!=', $productA->id)->value('product_id');
        Equipment::query()
            ->where('company_id', $providerId)
            ->where('product_id', $productBId)
            ->update(['hirehop_stock_id' => null]);
        $productB = Product::query()->with('brand')->findOrFail($productBId);
        $title = trim($productB->brand->name.' '.$productB->model);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($title) {
            if (str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
                return Http::response($this->hireHopStockListPayload([
                    $this->hireHopStockRow(1, $title),
                    $this->hireHopStockRow(2, $title),
                ], 2), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(1, 10, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                return Http::response(['ID' => 450], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                return Http::response(['ID' => 450, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame(HireHopIntegrationService::SYNC_PARTIALLY_COMPLETED, $supplyJob->hirehop_sync_status);
        $this->assertCount(1, $supplyJob->hirehop_products_synced ?? []);
        $this->assertSame('100', (string) ($supplyJob->hirehop_products_synced[0]['hirehop_stock_id'] ?? ''));
        $this->assertStringContainsString('Multiple possible HireHop stock matches.', (string) $supplyJob->hirehop_sync_error);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/modules/stock/save.php'));
    }

    /**
     * @return array<string, mixed>
     */
    private function hireHopQuery(Request $request): array
    {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @return array{0: RentalJob, 1: SupplyJob, 2?: Product}
     */
    private function seedRentalWithProvider(
        bool $hirehop,
        bool $mapped = true,
        string $requesterEmail = 'rita@example.com',
    ): array {
        $software = $this->software($hirehop ? 'HireHop Cloud' : 'Other Soft');
        [$requester] = $this->companyUser('Rita Co', 'user', $requesterEmail);
        [$providerUser, $provider] = $this->companyUser('Provider Co', 'provider');
        $provider->update(['rental_software_id' => $software->id]);
        if ($hirehop) {
            $this->connectHireHop($provider);
        }

        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Model '.uniqid(),
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);

        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $provider->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'hirehop_stock_id' => $mapped ? '100' : null,
            'rental_price' => 10,
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Test rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '10 Delivery St',
            'shipping_method' => 'deliver_to_me',
            'global_message' => 'Please confirm ASAP',
            'status' => 'open',
        ]);

        $supplyJob = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $provider->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $supplyJob->id,
            'product_id' => $product->id,
            'required_quantity' => 2,
            'offered_quantity' => 2,
        ]);

        return [$rentalJob, $supplyJob, $product];
    }

    /**
     * @return array{0: RentalJob, 1: SupplyJob, 2: Product, 3: Company, 4: User}
     */
    private function seedRentalWithTwoProducts(): array
    {
        $software = $this->software('HireHop');
        [$requester] = $this->companyUser('Rita Co', 'user', 'rita@example.com');
        [$providerUser, $provider] = $this->companyUser('Provider Co', 'provider');
        $provider->update(['rental_software_id' => $software->id]);
        $this->connectHireHop($provider);

        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $productA = Product::create([
            'brand_id' => $brand->id,
            'model' => 'A '.uniqid(),
            'psm_code' => 'PSMA'.strtoupper(bin2hex(random_bytes(2))),
            'is_verified' => 1,
        ]);
        $productB = Product::create([
            'brand_id' => $brand->id,
            'model' => 'B '.uniqid(),
            'psm_code' => 'PSMB'.strtoupper(bin2hex(random_bytes(2))),
            'is_verified' => 1,
        ]);

        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $provider->id,
            'product_id' => $productA->id,
            'quantity' => 2,
            'hirehop_stock_id' => '100',
        ]);
        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $provider->id,
            'product_id' => $productB->id,
            'quantity' => 2,
            'hirehop_stock_id' => '200',
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Two product rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '10 Delivery St',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);
        $supplyJob = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $provider->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $supplyJob->id,
            'product_id' => $productA->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $supplyJob->id,
            'product_id' => $productB->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        return [$rentalJob, $supplyJob, $productA, $provider, $requester];
    }

    /**
     * @return array{0: RentalJob, 1: SupplyJob, 2: Product, 3: User}
     */
    private function seedRentalWithNotes(?string $privateMessage, ?string $offerRequirements): array
    {
        [$rentalJob, $supplyJob, $product] = $this->seedRentalWithProvider(hirehop: true, mapped: true);
        $rentalJob->update([
            'offer_requirements' => $offerRequirements,
            'global_message' => 'Visible global message',
        ]);

        if ($privateMessage !== null && trim($privateMessage) !== '') {
            $requester = User::query()->findOrFail($rentalJob->user_id);
            RentalJobComment::create([
                'rental_job_id' => $rentalJob->id,
                'supply_job_id' => $supplyJob->id,
                'sender_id' => $requester->id,
                'message' => $privateMessage,
                'is_private' => true,
            ]);
        }

        return [$rentalJob->fresh(), $supplyJob->fresh(), $product, User::query()->findOrFail($rentalJob->user_id)];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return \Illuminate\Http\Client\Response|null
     */
    private function emptyHireHopCatalogue(Request $request)
    {
        if (!str_contains($request->url(), '/modules/stock/asset_assign_list.php')) {
            return null;
        }

        return Http::response([
            'data' => [],
            'page' => 1,
            'total' => 1,
            'totalRecords' => 0,
        ], 200);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function hireHopStockListPayload(array $rows, int $totalRecords): array
    {
        return [
            'data' => $rows,
            'page' => 1,
            'total' => 1,
            'totalRecords' => $totalRecords,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function hireHopStockRow(int $id, string $title, ?string $partNumber = null, ?string $barcode = null): array
    {
        return [
            'ID' => $id,
            'TITLE' => $title,
            'PART_NUMBER' => $partNumber,
            'BARCODE' => $barcode,
            'TYPE' => 2,
        ];
    }

    private function hireHopCategoriesListPayload(): array
    {
        return [
            'data' => [[
                'ID' => 2,
                'NAME' => 'Speakers',
                'IS_STOCK' => 1,
                'IS_LABOUR' => 0,
                'IS_CONSUMABLE' => 0,
                'LFT' => 1,
                'RGT' => 2,
            ]],
        ];
    }

    private function fakeSuccessfulHireHopFlow(int $jobId = 901, int $clientId = 77): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($jobId, $clientId) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response($this->hireHopCategoriesListPayload(), 200);
            }
            if (str_contains($request->url(), '/modules/contacts/name_autocomplete.php')) {
                return Http::response([
                    $this->autocompleteContact(5, $clientId, 'Rita', 'Rita Co', 'rita@example.com'),
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/job_save.php')) {
                $data = $request->data();
                $this->assertSame(0, (int) ($data['job'] ?? -1));
                $this->assertNotEmpty($data['out'] ?? null);
                $this->assertNotEmpty($data['start'] ?? null);
                $this->assertSame($clientId, (int) ($data['client_id'] ?? 0));
                $this->assertNotEmpty($data['client_ref'] ?? null);

                return Http::response(['ID' => $jobId], 200);
            }
            if (str_contains($request->url(), '/php_functions/notes_save.php')) {
                return Http::response(['rows' => ['id' => 1]], 200);
            }
            if ($catalogue = $this->emptyHireHopCatalogue($request)) {
                return $catalogue;
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                return Http::response(['rows' => [['data' => ['ID' => 5551]]]], 200);
            }
            if (str_contains($request->url(), '/api/save_job.php')) {
                $data = $request->data();
                $this->assertSame($jobId, (int) ($data['job'] ?? 0));
                $this->assertIsArray($data['items'] ?? null);

                return Http::response(['ID' => $jobId, 'items' => []], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });
    }

    private function software(string $name): RentalSoftware
    {
        return RentalSoftware::create([
            'name' => $name.' '.uniqid(),
            'description' => $name,
        ]);
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function companyUser(string $companyName, string $accountType, ?string $email = null): array
    {
        $company = Company::create([
            'name' => $companyName.' '.uniqid(),
            'account_type' => $accountType,
            'address_line_1' => '100 Main St',
        ]);

        $userAttrs = [
            'account_type' => $accountType,
            'username' => strtolower(str_replace(' ', '_', $companyName)).'_'.uniqid(),
            'email' => $email ?? (uniqid('user_', true).'@example.com'),
            'password' => 'password',
            'company_id' => $company->id,
            'role' => 'user',
            'email_verified' => true,
        ];
        if (Schema::hasColumn('users', 'is_admin')) {
            $userAttrs['is_admin'] = 0;
        }
        if (Schema::hasColumn('users', 'email_verified_at')) {
            $userAttrs['email_verified_at'] = now();
        }
        $user = User::create($userAttrs);

        UserProfile::create([
            'user_id' => $user->id,
            'full_name' => 'Contact '.$companyName,
            'email' => $user->email,
            'mobile' => '5550100',
        ]);

        $company->default_contact_id = $user->id;
        $company->save();

        return [$user, $company];
    }

    private function connectHireHop(Company $company): void
    {
        CompanyIntegration::create([
            'company_id' => $company->id,
            'integration_type' => 'hirehop',
            'api_key' => self::TOKEN,
            'api_base_url' => 'https://myhirehop.com',
        ]);
    }

    /**
     * Verified name_autocomplete.php row shape.
     *
     * @return array<string, mixed>
     */
    private function autocompleteContact(
        int $personId,
        int $clientId,
        string $name,
        string $company,
        string $email,
    ): array {
        return [
            'ID' => $personId,
            'NAME' => $name,
            'COMPANY' => $company,
            'CLIENT_ID' => (string) $clientId,
            'EMAIL' => $email,
            'ADDRESS' => '',
        ];
    }
}
