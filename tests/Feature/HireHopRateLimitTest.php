<?php

namespace Tests\Feature;

use App\Exceptions\HireHopApiException;
use App\Jobs\CreateHireHopJobFromRentalRequestJob;
use App\Models\Brand;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\RentalJob;
use App\Models\RentalSoftware;
use App\Models\SupplyJob;
use App\Models\SupplyJobProduct;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\HireHopIntegrationService;
use App\Services\HireHopService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HireHopRateLimitTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'hirehop-live-token-9f3c1a7e-DO-NOT-LEAK';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hirehop.base_url' => 'https://myhirehop.com',
            'hirehop.timeout' => 15,
            'hirehop.contacts_autocomplete_path' => '/modules/contacts/name_autocomplete.php',
            'hirehop.job_save_contact_path' => '/php_functions/job_save_contact.php',
            'hirehop.job_save_path' => '/php_functions/job_save.php',
            'hirehop.save_job_path' => '/api/save_job.php',
            'hirehop.stock_list_path' => '/modules/stock/asset_assign_list.php',
            'hirehop.stock_save_path' => '/modules/stock/save.php',
            'hirehop.categories_list_path' => '/php_functions/categories_list.php',
            'hirehop.notes_save_path' => '/php_functions/notes_save.php',
            'hirehop.notes_job_type' => 1,
            'hirehop.retry_delay_ms' => 0,
            'hirehop.retry_max_delay_ms' => 0,
            'hirehop.max_retries' => 3,
            'hirehop.list_cache_seconds' => 0,
            'hirehop.categories_cache_seconds' => 120,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.max_requests_per_second' => 1000,
            'hirehop.rate_wait_timeout_seconds' => 1,
            'hirehop.processing_lock_seconds' => 300,
        ]);

        $this->ensureSchema();
    }

    public function test_normal_get_request_succeeds(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::response([
                ['ID' => 1, 'CLIENT_ID' => 10, 'NAME' => 'Ada', 'EMAIL' => 'ada@example.com'],
            ], 200),
        ]);

        $contacts = HireHopService::forCompany($company->id)->searchContactsAutocomplete('ada');

        $this->assertCount(1, $contacts);
        $this->assertSame('10', $contacts[0]['client_id']);
        Http::assertSentCount(1);
    }

    public function test_http_429_is_retried_then_succeeds(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::sequence()
                ->push('Too Many Requests', 429, [
                    'X-Request-Count' => '60',
                    'X-RateLimit-Available' => '0',
                ])
                ->push([
                    ['ID' => 1, 'CLIENT_ID' => 10, 'NAME' => 'Ada', 'EMAIL' => 'ada@example.com'],
                ], 200, [
                    'X-Request-Count' => '1',
                    'X-RateLimit-Available' => '0',
                ]),
        ]);

        $contacts = HireHopService::forCompany($company->id)->searchContactsAutocomplete('ada');

        $this->assertSame('10', $contacts[0]['client_id']);
        Http::assertSentCount(2);
    }

    public function test_hirehop_error_327_is_retried_then_succeeds(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::sequence()
                ->push(['error' => 327], 200, [
                    'X-Request-Count' => '60',
                    'X-RateLimit-Available' => '0',
                ])
                ->push([
                    ['ID' => 2, 'CLIENT_ID' => 22, 'NAME' => 'Bea', 'EMAIL' => 'bea@example.com'],
                ], 200),
        ]);

        $contacts = HireHopService::forCompany($company->id)->searchContactsAutocomplete('bea');

        $this->assertSame('22', $contacts[0]['client_id']);
        Http::assertSentCount(2);
    }

    public function test_max_retries_exhausted_for_persistent_rate_limit(): void
    {
        config(['hirehop.max_retries' => 3]);
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::response(
                ['error' => 327],
                200,
                ['X-Request-Count' => '60', 'X-RateLimit-Available' => '0']
            ),
        ]);

        try {
            HireHopService::forCompany($company->id)->searchContactsAutocomplete('limit');
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('HIREHOP_RATE_LIMIT', $e->errorCode());
            $this->assertSame(429, $e->httpStatus());
            $this->assertSame(327, $e->context()['hirehop_error_code'] ?? null);
            $this->assertSame('60', $e->context()['x_request_count'] ?? null);
            $this->assertSame(3, $e->context()['retry_attempt'] ?? null);
        }

        Http::assertSentCount(3);
    }

    public function test_auth_failures_are_not_retried(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::response(['error' => 9], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->searchContactsAutocomplete('auth');
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('INVALID_API_TOKEN', $e->errorCode());
            $this->assertFalse($e->retryable());
        }

        Http::assertSentCount(1);
    }

    public function test_validation_failures_are_not_retried(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/notes_save.php' => Http::response(['error' => 321], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createJobNote('7', 'hello');
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('HIREHOP_ERROR', $e->errorCode());
            $this->assertFalse($e->retryable());
        }

        Http::assertSentCount(1);
    }

    public function test_write_rate_limit_is_retried_without_duplicate_contact(): void
    {
        [$company] = $this->providerWithHireHop();
        $contactPosts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$contactPosts) {
            if (str_contains($request->url(), 'job_save_contact.php')) {
                $contactPosts++;
                if ($contactPosts === 1) {
                    return Http::response(['error' => 327], 200, [
                        'X-Request-Count' => '60',
                        'X-RateLimit-Available' => '0',
                    ]);
                }

                return Http::response(['id' => 88], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $created = HireHopService::forCompany($company->id)->createContact([
            'name' => 'Retry Contact',
            'email' => 'retry@example.com',
        ]);

        $this->assertSame('88', $created['client_id']);
        $this->assertSame(2, $contactPosts);
    }

    public function test_write_rate_limit_is_retried_without_duplicate_job(): void
    {
        [$company] = $this->providerWithHireHop();
        $jobPosts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$jobPosts) {
            if (str_contains($request->url(), 'job_save.php') && !str_contains($request->url(), 'job_save_contact')) {
                $jobPosts++;
                if ($jobPosts === 1) {
                    return Http::response('', 429, [
                        'X-Request-Count' => '60',
                        'X-RateLimit-Available' => '0',
                    ]);
                }

                return Http::response(['ID' => 501], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $created = HireHopService::forCompany($company->id)->createJob([
            'name' => 'Retry Job',
            'out' => '2026-12-10 09:00:00',
            'start' => '2026-12-10 10:00:00',
            'client_id' => 10,
        ]);

        $this->assertSame('501', $created['job_id']);
        $this->assertSame(2, $jobPosts);
    }

    public function test_note_and_stock_create_retry_after_rate_limit(): void
    {
        [$company] = $this->providerWithHireHop();
        $notePosts = 0;
        $stockPosts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$notePosts, &$stockPosts) {
            if (str_contains($request->url(), 'notes_save.php')) {
                $notePosts++;
                if ($notePosts === 1) {
                    return Http::response(['error' => 327], 200);
                }

                return Http::response(['rows' => [['id' => 33, 'cells' => ['job' => '7']]]], 200);
            }

            if (str_contains($request->url(), 'stock/save.php')) {
                $stockPosts++;
                if ($stockPosts === 1) {
                    return Http::response(['error' => 327], 200);
                }

                return Http::response(['rows' => [['id' => 909]]], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $api = HireHopService::forCompany($company->id);
        $note = $api->createJobNote('7', 'Private message body');
        $stock = $api->createHireStock([
            'TITLE' => 'Rate Limit Stock',
            'CATEGORY_ID' => 2,
        ]);

        $this->assertSame('33', $note['note_id']);
        $this->assertSame('909', $stock['stock_id']);
        $this->assertSame(2, $notePosts);
        $this->assertSame(2, $stockPosts);
    }

    public function test_sequential_requests_respect_local_per_second_ceiling(): void
    {
        config([
            'hirehop.max_requests_per_second' => 1,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.rate_wait_timeout_seconds' => 5,
        ]);
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::response([], 200),
        ]);

        $api = HireHopService::forCompany($company->id);
        $started = microtime(true);
        $api->searchContactsAutocomplete('one');
        $api->searchContactsAutocomplete('two');
        $elapsed = microtime(true) - $started;

        $this->assertGreaterThanOrEqual(0.9, $elapsed);
        Http::assertSentCount(2);
    }

    public function test_categories_list_is_cached_across_calls(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    ['ID' => 2, 'NAME' => 'Speakers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 1, 'RGT' => 2],
                ],
            ], 200),
        ]);

        $api = HireHopService::forCompany($company->id);
        $first = $api->listCategories();
        $second = $api->listCategories();

        $this->assertSame($first['categories'], $second['categories']);
        Http::assertSentCount(1);
    }

    public function test_rental_sync_retries_rate_limited_contact_create_without_duplicate(): void
    {
        [$rental, $supply, $provider] = $this->seedRental();
        $contactCreates = 0;
        $jobCreates = 0;

        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$contactCreates, &$jobCreates) {
            if (str_contains($request->url(), 'name_autocomplete.php')) {
                return Http::response([], 200);
            }
            if (str_contains($request->url(), 'job_save_contact.php')) {
                $contactCreates++;
                if ($contactCreates === 1) {
                    return Http::response(['error' => 327], 200, ['X-Request-Count' => '60']);
                }

                return Http::response(['id' => 77], 200);
            }
            if (str_contains($request->url(), 'job_save.php') && !str_contains($request->url(), 'job_save_contact')) {
                $jobCreates++;

                return Http::response(['ID' => 700], 200);
            }
            if (str_contains($request->url(), 'notes_save.php')) {
                return Http::response(['rows' => [['id' => 1, 'cells' => ['job' => '700']]]], 200);
            }
            if (str_contains($request->url(), 'save_job.php')) {
                return Http::response(['ok' => true], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        CreateHireHopJobFromRentalRequestJob::dispatchSync($rental->id, $supply->id);

        $supply->refresh();
        $this->assertSame('77', (string) $supply->hirehop_client_id);
        $this->assertSame('700', (string) $supply->hirehop_job_id);
        $this->assertSame(HireHopIntegrationService::SYNC_COMPLETED, $supply->hirehop_sync_status);
        $this->assertSame(2, $contactCreates);
        $this->assertSame(1, $jobCreates);

        // Resume must not create another contact/job.
        CreateHireHopJobFromRentalRequestJob::dispatchSync($rental->id, $supply->id);
        $this->assertSame(2, $contactCreates);
        $this->assertSame(1, $jobCreates);
    }

    public function test_rate_limit_logging_includes_headers_and_attempt(): void
    {
        [$company] = $this->providerWithHireHop();
        $logs = [];
        Log::listen(function (MessageLogged $message) use (&$logs) {
            $logs[] = $message;
        });

        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/contacts/name_autocomplete.php*' => Http::response(
                ['error' => 327],
                200,
                ['X-Request-Count' => '59', 'X-RateLimit-Available' => '2']
            ),
        ]);

        try {
            HireHopService::forCompany($company->id)->searchContactsAutocomplete('log-me');
        } catch (HireHopApiException $e) {
            $this->assertSame('HIREHOP_RATE_LIMIT', $e->errorCode());
        }

        $failed = collect($logs)->first(
            fn (MessageLogged $m) => str_contains($m->message, 'HireHop API request failed')
        );
        $this->assertNotNull($failed);
        $this->assertSame('/modules/contacts/name_autocomplete.php', $failed->context['endpoint'] ?? null);
        $this->assertSame(327, $failed->context['hirehop_error_code'] ?? null);
        $this->assertSame('59', $failed->context['x_request_count'] ?? null);
        $this->assertSame('2', $failed->context['x_rate_limit_available'] ?? null);
        $this->assertArrayHasKey('retry_attempt', $failed->context);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($failed->context));
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function providerWithHireHop(): array
    {
        $company = Company::create([
            'name' => 'Provider '.uniqid(),
            'account_type' => 'provider',
        ]);

        $attrs = [
            'account_type' => 'provider',
            'username' => 'provider_'.uniqid(),
            'email' => uniqid('p_', true).'@example.com',
            'password' => 'password',
            'company_id' => $company->id,
            'role' => 'user',
            'email_verified' => true,
        ];
        if (Schema::hasColumn('users', 'is_admin')) {
            $attrs['is_admin'] = 0;
        }
        if (Schema::hasColumn('users', 'email_verified_at')) {
            $attrs['email_verified_at'] = now();
        }
        $user = User::create($attrs);

        CompanyIntegration::create([
            'company_id' => $company->id,
            'integration_type' => 'hirehop',
            'api_key' => self::TOKEN,
            'api_base_url' => 'https://myhirehop.com',
        ]);

        return [$company, $user];
    }

    /**
     * @return array{0: RentalJob, 1: SupplyJob, 2: Company}
     */
    private function seedRental(): array
    {
        $software = RentalSoftware::query()->firstOrCreate(
            ['name' => 'HireHop Cloud'],
            ['description' => 'HireHop', 'version' => '1', 'price' => 0]
        );

        $provider = Company::create([
            'name' => 'HH Provider '.uniqid(),
            'account_type' => 'provider',
            'rental_software_id' => $software->id,
        ]);

        CompanyIntegration::create([
            'company_id' => $provider->id,
            'integration_type' => 'hirehop',
            'api_key' => self::TOKEN,
            'api_base_url' => 'https://myhirehop.com',
        ]);

        $requesterCompany = Company::create([
            'name' => 'Requester Co '.uniqid(),
            'account_type' => 'customer',
        ]);

        $makeUser = function (string $accountType, int $companyId, string $prefix): User {
            $attrs = [
                'account_type' => $accountType,
                'username' => $prefix.'_'.uniqid(),
                'email' => uniqid($prefix.'_', true).'@example.com',
                'password' => 'password',
                'company_id' => $companyId,
                'role' => 'user',
                'email_verified' => true,
            ];
            if (Schema::hasColumn('users', 'is_admin')) {
                $attrs['is_admin'] = 0;
            }
            if (Schema::hasColumn('users', 'email_verified_at')) {
                $attrs['email_verified_at'] = now();
            }

            return User::create($attrs);
        };

        $requester = $makeUser('customer', $requesterCompany->id, 'req');
        if (Schema::hasTable('user_profiles')) {
            UserProfile::query()->create([
                'user_id' => $requester->id,
                'first_name' => 'Retry',
                'last_name' => 'Customer',
                'email' => $requester->email,
                'mobile' => '07000000000',
            ]);
        }

        $brand = Brand::create(['name' => 'RateBrand '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Rate Model '.uniqid(),
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);

        $providerUser = $makeUser('provider', $provider->id, 'prov');

        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $provider->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'rental_price' => 10,
            'hirehop_stock_id' => '321',
        ]);

        $rental = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Rate limit rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '10 Delivery St',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);

        $supply = SupplyJob::create([
            'rental_job_id' => $rental->id,
            'provider_id' => $provider->id,
            'status' => 'pending',
        ]);

        SupplyJobProduct::create([
            'supply_job_id' => $supply->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        return [$rental, $supply, $provider];
    }

    private function ensureSchema(): void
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
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('hirehop_integration_logs')) {
            Schema::create('hirehop_integration_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rental_request_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('supply_job_id')->nullable();
                $table->string('action');
                $table->string('status');
                $table->string('request_url')->nullable();
                $table->json('request_payload')->nullable();
                $table->json('response_payload')->nullable();
                $table->text('error_message')->nullable();
                $table->string('hirehop_job_id')->nullable();
                $table->string('hirehop_stock_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('hirehop_job_sync_logs')) {
            Schema::create('hirehop_job_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rental_job_id');
                $table->unsignedBigInteger('supply_job_id')->nullable();
                $table->unsignedBigInteger('provider_company_id');
                $table->string('status')->nullable();
                $table->string('hirehop_client_id')->nullable();
                $table->string('hirehop_job_id')->nullable();
                $table->json('products_attached')->nullable();
                $table->json('products_missing')->nullable();
                $table->text('error_message')->nullable();
                $table->json('steps')->nullable();
                $table->timestamps();
            });
        }
    }
}
