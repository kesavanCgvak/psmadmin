<?php

namespace Tests\Feature;

use App\Exceptions\HireHopApiException;
use App\Models\Brand;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\User;
use App\Services\HireHopIntegrationService;
use App\Services\HireHopService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HireHopStockCreationTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'hirehop-stock-token-9f3c1a7e-DO-NOT-LEAK';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hirehop.base_url' => 'https://myhirehop.com',
            'hirehop.timeout' => 15,
            'hirehop.stock_save_path' => '/modules/stock/save.php',
            'hirehop.categories_list_path' => '/php_functions/categories_list.php',
            'hirehop.integration_categories_path' => '/api/integration/get_categories.php',
            'hirehop.notes_save_path' => '/php_functions/notes_save.php',
            'hirehop.notes_job_type' => 1,
            'hirehop.retry_delay_ms' => 0,
            'hirehop.retry_max_delay_ms' => 0,
            'hirehop.max_retries' => 3,
            'hirehop.categories_cache_seconds' => 0,
            'hirehop.rate_wait_timeout_seconds' => 1,
            'hirehop.list_cache_seconds' => 0,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.max_requests_per_second' => 1000,
        ]);
    }

    public function test_create_hire_stock_reads_rows_data_id(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['data' => ['ID' => 4242]]],
            ], 200),
        ]);

        $result = HireHopService::forCompany($company->id)->createHireStock([
            'TITLE' => 'LED Wash',
            'PART_NUMBER' => 'PSM123',
            'CATEGORY_ID' => 1,
        ]);

        $this->assertSame('4242', $result['stock_id']);
        Http::assertSent(function (Request $request) {
            $data = $request->data();
            $contentType = (string) ($request->header('Content-Type')[0] ?? '');
            $raw = $request->body();

            return $request->url() === 'https://myhirehop.com/modules/stock/save.php'
                && $request->method() === 'POST'
                && $request->hasHeader('X-TOKEN', self::TOKEN)
                && str_contains($contentType, 'application/json')
                && str_contains((string) ($request->header('Accept')[0] ?? ''), 'application/json')
                && str_contains($raw, '"ID":0')
                && str_contains($raw, '"TITLE":"LED Wash"')
                && (int) ($data['ID'] ?? -1) === 0
                && ($data['TITLE'] ?? null) === 'LED Wash'
                && (int) ($data['CATEGORY_ID'] ?? 0) === 1
                && ($data['PART_NUMBER'] ?? null) === 'PSM123'
                && !array_key_exists('product_id', $data)
                && !array_key_exists('company_inventory_id', $data)
                && !array_key_exists('PRICES', $data)
                && !array_key_exists('HS_CODE', $data)
                && !array_key_exists('IMAGE', $data);
        });
    }

    public function test_create_hire_stock_strips_psm_internal_ids_from_payload(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['id' => 77, 'data' => ['ID' => 77]]],
            ], 200),
        ]);

        HireHopService::forCompany($company->id)->createHireStock([
            'TITLE' => 'Camera',
            'CATEGORY_ID' => 1,
            'product_id' => 6399,
            'company_inventory_id' => 89,
            'HS_CODE' => '1234',
            'PRICES' => ['_0' => ['PRICE' => 10]],
        ]);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return (int) ($data['ID'] ?? -1) === 0
                && ($data['TITLE'] ?? null) === 'Camera'
                && !array_key_exists('product_id', $data)
                && !array_key_exists('company_inventory_id', $data)
                && !array_key_exists('HS_CODE', $data)
                && !array_key_exists('PRICES', $data);
        });
    }

    public function test_create_hire_stock_handles_error_3_missing_parameters(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response(['error' => 3], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertStringContainsString('3', $e->getMessage());
        }
    }

    public function test_create_hire_stock_reads_rows_id(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['id' => 5151]],
            ], 200),
        ]);

        $result = HireHopService::forCompany($company->id)->createHireStock([
            'TITLE' => 'Fog Machine',
            'CATEGORY_ID' => 1,
        ]);

        $this->assertSame('5151', $result['stock_id']);
    }

    public function test_create_hire_stock_api_error_response(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response(['error' => 'bad title'], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_create_hire_stock_http_failure(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response(['oops' => true], 503),
        ]);

        $this->expectException(HireHopApiException::class);
        HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
    }

    public function test_create_hire_stock_malformed_response(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response('not-json', 200),
        ]);

        $this->expectException(HireHopApiException::class);
        HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
    }

    public function test_create_hire_stock_missing_stock_id(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['data' => ['TITLE' => 'no id']]],
            ], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('INVALID_RESPONSE', $e->errorCode());
        }
    }

    public function test_create_hire_stock_rejects_zero_stock_id(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['data' => ['ID' => 0]]],
            ], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('INVALID_RESPONSE', $e->errorCode());
        }
    }

    public function test_create_hire_stock_network_timeout(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X', 'CATEGORY_ID' => 1]);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('NETWORK_TIMEOUT', $e->errorCode());
        }
    }

    public function test_create_job_note_sends_documented_json_fields_with_note_body(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/notes_save.php' => Http::response([
                'rows' => [[
                    'id' => 88,
                    'cells' => [
                        'id' => 88,
                        'note' => '<p>saved</p>',
                        'job' => 6,
                    ],
                ]],
            ], 200),
        ]);

        $result = HireHopService::forCompany($company->id)->createJobNote('6', "Hello\nWorld");

        $this->assertSame('88', $result['note_id']);
        Http::assertSent(function (Request $request) {
            $data = $request->data();
            $raw = $request->body();

            return $request->url() === 'https://myhirehop.com/php_functions/notes_save.php'
                && $request->method() === 'POST'
                && $request->hasHeader('X-TOKEN', self::TOKEN)
                && str_contains((string) ($request->header('Content-Type')[0] ?? ''), 'application/json')
                && str_contains($raw, '"MAIN_ID":6')
                && str_contains($raw, '"TYPE":1')
                && str_contains($raw, '"ID":0')
                && str_contains($raw, '"NOTE":')
                && (int) ($data['MAIN_ID'] ?? 0) === 6
                && (int) ($data['TYPE'] ?? 0) === 1
                && (int) ($data['ID'] ?? -1) === 0
                && ($data['NOTE'] ?? null) === "Hello\nWorld"
                && !array_key_exists('note_type', $data)
                && !array_key_exists('note_length', $data);
        });
    }

    public function test_json_transport_preserves_zero_id_values_for_stock_and_notes(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['data' => ['ID' => 1]]],
            ], 200),
            'https://myhirehop.com/php_functions/notes_save.php' => Http::response([
                'rows' => [['id' => 2, 'cells' => ['id' => 2, 'job' => 9]]],
            ], 200),
        ]);

        $api = HireHopService::forCompany($company->id);
        $api->createHireStock(['TITLE' => 'Zero ID check', 'CATEGORY_ID' => 1]);
        $api->createJobNote('9', 'Note body');

        Http::assertSent(function (Request $request) {
            if (!str_contains($request->url(), '/modules/stock/save.php')) {
                return false;
            }
            $raw = $request->body();

            return str_contains($raw, '"ID":0')
                && array_key_exists('ID', $request->data())
                && (int) $request->data()['ID'] === 0
                && ($request->data()['TITLE'] ?? '') !== '';
        });
        Http::assertSent(function (Request $request) {
            if (!str_contains($request->url(), '/php_functions/notes_save.php')) {
                return false;
            }
            $raw = $request->body();

            return str_contains($raw, '"ID":0')
                && ($request->data()['NOTE'] ?? '') !== ''
                && str_contains((string) ($request->header('Content-Type')[0] ?? ''), 'application/json');
        });
    }

    public function test_create_job_note_rejects_error_321_empty_note_response(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/notes_save.php' => Http::response(['error' => 321], 200),
        ]);

        try {
            HireHopService::forCompany($company->id)->createJobNote('6', 'Present text');
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertStringContainsString('321', $e->getMessage());
            $this->assertStringContainsString('Note field empty', $e->getMessage());
        }
    }

    public function test_create_job_note_rejects_mismatched_job_association(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/notes_save.php' => Http::response([
                'rows' => [['id' => 9, 'cells' => ['id' => 9, 'job' => 999]]],
            ], 200),
        ]);

        $this->expectException(HireHopApiException::class);
        HireHopService::forCompany($company->id)->createJobNote('6', 'Present text');
    }

    public function test_ensure_hirehop_stock_mapped_persists_provider_inventory(): void
    {
        [$company, $user] = $this->providerWithHireHop();
        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Model '.uniqid(),
            'psm_code' => 'PSMCODE01',
            'is_verified' => 1,
        ]);
        $inventory = Equipment::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'hirehop_stock_id' => null,
            'software_code' => 'SOFT-99',
            'rental_price' => 25.5,
            'description' => 'Stage LED',
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response([
                    'data' => [[
                        'ID' => 2,
                        'NAME' => 'Speakers',
                        'IS_STOCK' => 1,
                        'IS_LABOUR' => 0,
                        'IS_CONSUMABLE' => 0,
                        'LFT' => 1,
                        'RGT' => 2,
                    ]],
                ], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                return Http::response([
                    'rows' => [['data' => ['ID' => 9090]]],
                ], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $mapped = $service->ensureHireHopStockMapped($inventory, $product);

        $this->assertTrue($mapped['created']);
        $this->assertSame('9090', $mapped['stock_id']);
        $this->assertSame('9090', $inventory->fresh()->hirehop_stock_id);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_contains($request->url(), '/modules/stock/save.php')
                && (int) ($data['ID'] ?? -1) === 0
                && isset($data['TITLE']) && $data['TITLE'] !== ''
                && (int) ($data['CATEGORY_ID'] ?? 0) === 2
                && ($data['PART_NUMBER'] ?? null) === 'SOFT-99'
                && (float) ($data['PRICE1'] ?? 0) === 25.5
                && ($data['DESCRIPTION'] ?? null) === 'Stage LED'
                && !array_key_exists('product_id', $data)
                && !array_key_exists('company_inventory_id', $data)
                && str_contains((string) ($request->header('Content-Type')[0] ?? ''), 'application/json');
        });

        // Second call must reuse mapping and not hit stock/save again.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake();

        $again = $service->ensureHireHopStockMapped($inventory->fresh(), $product);
        $this->assertFalse($again['created']);
        $this->assertSame('9090', $again['stock_id']);
        Http::assertNothingSent();
    }

    public function test_create_hire_stock_requires_category_id(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake();

        try {
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'No Category']);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('MISSING_CATEGORY_ID', $e->errorCode());
        }

        Http::assertNothingSent();
    }

    public function test_list_categories_uses_x_token_and_parses_is_stock(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    ['ID' => 2, 'NAME' => 'Speakers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 1, 'RGT' => 2],
                    ['ID' => 4, 'NAME' => 'Crew', 'IS_STOCK' => 0, 'IS_LABOUR' => 1, 'IS_CONSUMABLE' => 0, 'LFT' => 3, 'RGT' => 4],
                ],
            ], 200),
        ]);

        $result = HireHopService::forCompany($company->id)->listCategories();
        $this->assertCount(2, $result['categories']);
        $this->assertTrue($result['categories'][0]['is_stock']);
        $this->assertFalse($result['categories'][1]['is_stock']);
        $this->assertTrue($result['categories'][0]['is_leaf']);

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), '/php_functions/categories_list.php')
                && $request->hasHeader('X-TOKEN', self::TOKEN)
                && (int) ($request['doc_type'] ?? 0) === 2;
        });
    }

    public function test_list_integration_categories_requires_separate_key(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake();

        try {
            HireHopService::forCompany($company->id)->listIntegrationCategories();
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('MISSING_INTEGRATION_KEY', $e->errorCode());
        }

        Http::assertNothingSent();
    }

    public function test_list_integration_categories_uses_key_not_api_token(): void
    {
        [$company] = $this->providerWithHireHop([
            'hirehop' => ['integration_key' => 'integration-key-NOT-token'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/api/integration/get_categories.php*' => Http::response([
                'data' => [
                    ['ID' => 9, 'HEADING' => 'Test Machines', 'PARENT_ID' => '', 'LFT' => 1, 'RGT' => 2],
                ],
            ], 200),
        ]);

        $result = HireHopService::forCompany($company->id)->listIntegrationCategories();
        $this->assertSame('9', $result['categories'][0]['id']);
        $this->assertSame('Test Machines', $result['categories'][0]['name']);
        $this->assertFalse($result['categories'][0]['is_stock']);

        Http::assertSent(function (Request $request) {
            $query = $request->data();

            return str_contains($request->url(), '/api/integration/get_categories.php')
                && !$request->hasHeader('X-TOKEN')
                && ($query['key'] ?? null) === 'integration-key-NOT-token'
                && ($query['key'] ?? null) !== self::TOKEN;
        });
    }

    public function test_resolve_category_uses_provider_default_id(): void
    {
        [$company] = $this->providerWithHireHop([
            'hirehop' => ['default_stock_category_id' => 2],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    ['ID' => 1, 'NAME' => 'Mixers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 1, 'RGT' => 2],
                    ['ID' => 2, 'NAME' => 'Speakers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 3, 'RGT' => 4],
                ],
            ], 200),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('2', $service->resolveHireStockCategoryId());
    }

    public function test_resolve_category_rejects_ambiguous_without_default(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    ['ID' => 1, 'NAME' => 'Mixers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 1, 'RGT' => 2],
                    ['ID' => 2, 'NAME' => 'Speakers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 3, 'RGT' => 4],
                ],
            ], 200),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);

        try {
            $service->resolveHireStockCategoryId();
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('AMBIGUOUS_HIRE_CATEGORY', $e->errorCode());
        }
    }

    public function test_resolve_category_rejects_missing_configured_name(): void
    {
        [$company] = $this->providerWithHireHop([
            'hirehop' => ['default_stock_category_name' => 'Does Not Exist'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    ['ID' => 2, 'NAME' => 'Speakers', 'IS_STOCK' => 1, 'IS_LABOUR' => 0, 'IS_CONSUMABLE' => 0, 'LFT' => 1, 'RGT' => 2],
                ],
            ], 200),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);

        try {
            $service->resolveHireStockCategoryId();
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('NO_MATCHING_CATEGORY', $e->errorCode());
        }
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return array{0: Company, 1: User}
     */
    private function providerWithHireHop(?array $settings = null): array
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

        $integrationAttrs = [
            'company_id' => $company->id,
            'integration_type' => 'hirehop',
            'api_key' => self::TOKEN,
            'api_base_url' => 'https://myhirehop.com',
        ];
        if ($settings !== null && Schema::hasColumn('company_integrations', 'settings')) {
            $integrationAttrs['settings'] = $settings;
        }

        CompanyIntegration::create($integrationAttrs);

        return [$company, $user];
    }
}
