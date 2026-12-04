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
            'hirehop.notes_save_path' => '/php_functions/notes_save.php',
            'hirehop.notes_job_type' => 1,
            'hirehop.retry_delay_ms' => 0,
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
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
        HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
    }

    public function test_create_hire_stock_malformed_response(): void
    {
        [$company] = $this->providerWithHireHop();
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response('not-json', 200),
        ]);

        $this->expectException(HireHopApiException::class);
        HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
            HireHopService::forCompany($company->id)->createHireStock(['TITLE' => 'X']);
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
                && str_contains($raw, '"main_id":6')
                && str_contains($raw, '"type":1')
                && str_contains($raw, '"id":0')
                && str_contains($raw, '"note":')
                && (int) ($data['main_id'] ?? 0) === 6
                && (int) ($data['type'] ?? 0) === 1
                && (int) ($data['id'] ?? -1) === 0
                && ($data['note'] ?? null) === "Hello\nWorld"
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
        $api->createHireStock(['TITLE' => 'Zero ID check']);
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

            return str_contains($raw, '"id":0')
                && ($request->data()['note'] ?? '') !== ''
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
        Http::fake([
            'https://myhirehop.com/modules/stock/save.php' => Http::response([
                'rows' => [['data' => ['ID' => 9090]]],
            ], 200),
        ]);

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
}
