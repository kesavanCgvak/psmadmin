<?php

namespace Tests\Feature;

use App\Exceptions\HireHopApiException;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\User;
use App\Services\HireHopIntegrationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HireHopPsmImportCategoryTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'hirehop-psm-import-token-DO-NOT-LEAK';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hirehop.base_url' => 'https://myhirehop.com',
            'hirehop.timeout' => 15,
            'hirehop.stock_save_path' => '/modules/stock/save.php',
            'hirehop.categories_list_path' => '/php_functions/categories_list.php',
            'hirehop.categories_save_path' => '/php_functions/categories_save.php',
            'hirehop.categories_hire_doc_type' => 2,
            'hirehop.retry_delay_ms' => 0,
            'hirehop.retry_max_delay_ms' => 0,
            'hirehop.max_retries' => 1,
            'hirehop.categories_cache_seconds' => 0,
            'hirehop.rate_wait_timeout_seconds' => 1,
            'hirehop.list_cache_seconds' => 0,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.max_requests_per_second' => 1000,
        ]);
        Cache::flush();
    }

    public function test_existing_suitable_category_is_used(): void
    {
        [$company] = $this->providerWithHireHop();
        $product = $this->productInCategory('Speakers');
        $product->load('category');
        $this->fakeCategories([
            $this->categoryRow(1, 'Mixers'),
            $this->categoryRow(2, (string) $product->category->name),
            $this->categoryRow(9, 'PSM Import'),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('2', $service->resolveHireStockCategoryId($product));
        $this->assertSame(0, $this->sentCount('categories_save.php'));
    }

    public function test_existing_psm_import_stock_category_is_reused(): void
    {
        [$company] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $this->fakeCategories([
            $this->categoryRow(1, 'Mixers'),
            $this->categoryRow(2, 'Speakers'),
            $this->categoryRow(44, 'PSM Import'),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('44', $service->resolveHireStockCategoryId($product));
        $this->assertSame(0, $this->sentCount('categories_save.php'));
    }

    public function test_psm_import_is_created_when_no_suitable_category_exists(): void
    {
        [$company, $user] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $inventory = $this->inventory($company, $user, $product);
        $this->fakeCategoryFlow(
            [$this->categoryRow(1, 'Mixers'), $this->categoryRow(2, 'Speakers')],
            55
        );

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $mapped = $service->ensureHireHopStockMapped($inventory, $product);

        $this->assertSame('9090', $mapped['stock_id']);
        Http::assertSent(function (Request $request) {
            if (!str_contains($request->url(), '/php_functions/categories_save.php')) {
                return false;
            }
            $data = $request->data();

            return $request->hasHeader('X-TOKEN', self::TOKEN)
                && (int) ($data['ID'] ?? -1) === 0
                && ($data['NAME'] ?? null) === 'PSM Import'
                && ($data['NOTE'] ?? null) === 'Created automatically by PSM for imported equipment'
                && (int) ($data['ICON'] ?? -1) === 0
                && (int) ($data['IS_CONSUMABLE'] ?? -1) === 0
                && (int) ($data['IS_STOCK'] ?? -1) === 1
                && (int) ($data['IS_LABOUR'] ?? -1) === 0
                && str_contains((string) ($request->header('Content-Type')[0] ?? ''), 'application/json');
        });
        Http::assertSent(function (Request $request) {
            if (!str_contains($request->url(), '/modules/stock/save.php')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['ID'] ?? -1) === 0
                && (int) ($data['CATEGORY_ID'] ?? 0) === 55
                && isset($data['TITLE'])
                && (int) ($data['STATUS'] ?? -1) === 0
                && !array_key_exists('product_id', $data);
        });
    }

    public function test_second_product_for_the_same_provider_reuses_the_category(): void
    {
        config(['hirehop.categories_cache_seconds' => 120]);
        [$company] = $this->providerWithHireHop();
        $first = $this->productInCategory('Lighting');
        $second = $this->productInCategory('Video');
        $this->fakeCategoryFlow(
            [$this->categoryRow(1, 'Mixers'), $this->categoryRow(2, 'Speakers')],
            55
        );

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('55', $service->resolveHireStockCategoryId($first));
        $this->assertSame('55', $service->resolveHireStockCategoryId($second));
        $this->assertSame(1, $this->sentCount('categories_list.php'));
        $this->assertSame(1, $this->sentCount('categories_save.php'));
    }

    public function test_two_providers_use_their_own_category_ids(): void
    {
        config(['hirehop.categories_cache_seconds' => 120]);
        [$companyA] = $this->providerWithHireHop(null, self::TOKEN);
        [$companyB] = $this->providerWithHireHop(null, self::TOKEN.'-b');
        $productA = $this->productInCategory('Lighting');
        $productB = $this->productInCategory('Video');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $token = $request->header('X-TOKEN')[0] ?? '';
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response([
                    'data' => [
                        $this->categoryRow(1, 'Mixers'),
                        $this->categoryRow(2, 'Speakers'),
                    ],
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/categories_save.php')) {
                $id = $token === self::TOKEN ? 41 : 82;

                return Http::response([
                    'changed' => [[
                        'ID' => $id,
                        'NAME' => 'PSM Import',
                    ]],
                ], 200);
            }

            return Http::response(['error' => 'unexpected '.$request->url()], 500);
        });

        $serviceA = HireHopIntegrationService::forProviderCompany($companyA->id);
        $serviceB = HireHopIntegrationService::forProviderCompany($companyB->id);
        $this->assertNotNull($serviceA);
        $this->assertNotNull($serviceB);

        $this->assertSame('41', $serviceA->resolveHireStockCategoryId($productA));
        $this->assertSame('41', $serviceA->resolveHireStockCategoryId($productA));
        $this->assertSame('82', $serviceB->resolveHireStockCategoryId($productB));
        $this->assertSame(2, $this->sentCount('categories_save.php'));
    }

    public function test_psm_import_match_ignores_case_and_whitespace(): void
    {
        [$company] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $this->fakeCategories([
            $this->categoryRow(1, 'Mixers'),
            $this->categoryRow(2, 'Speakers'),
            $this->categoryRow(44, '  pSm   ImPoRt '),
        ]);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('44', $service->resolveHireStockCategoryId($product));
        $this->assertSame(0, $this->sentCount('categories_save.php'));
    }

    public function test_non_stock_psm_import_category_is_not_used(): void
    {
        [$company] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $this->fakeCategoryFlow([
            $this->categoryRow(1, 'Mixers'),
            $this->categoryRow(2, 'Speakers'),
            $this->categoryRow(99, 'PSM Import', 0),
        ], 70);

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('70', $service->resolveHireStockCategoryId($product));
        $this->assertSame(1, $this->sentCount('categories_save.php'));
    }

    public function test_category_creation_error_does_not_create_stock(): void
    {
        [$company, $user] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $inventory = $this->inventory($company, $user, $product);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response([
                    'data' => [
                        $this->categoryRow(1, 'Mixers'),
                        $this->categoryRow(2, 'Speakers'),
                    ],
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/categories_save.php')) {
                return Http::response(['error' => 3], 200);
            }
            if (str_contains($request->url(), '/modules/stock/save.php')) {
                return Http::response(['rows' => [['data' => ['ID' => 1]]]], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);

        try {
            $service->ensureHireHopStockMapped($inventory, $product);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('HIREHOP_ERROR', $e->errorCode());
        }

        $this->assertNull($inventory->fresh()->hirehop_stock_id);
        $this->assertSame(0, $this->sentCount('stock/save.php'));
    }

    public function test_malformed_category_response_does_not_create_stock(): void
    {
        [$company, $user] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');
        $inventory = $this->inventory($company, $user, $product);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response([
                    'data' => [
                        $this->categoryRow(1, 'Mixers'),
                        $this->categoryRow(2, 'Speakers'),
                    ],
                ], 200);
            }
            if (str_contains($request->url(), '/php_functions/categories_save.php')) {
                return Http::response([
                    'positions' => ['15' => ['LFT' => 1, 'RGT' => 2]],
                    'changed' => [['NAME' => 'PSM Import']],
                ], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);

        try {
            $service->ensureHireHopStockMapped($inventory, $product);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('INVALID_RESPONSE', $e->errorCode());
        }

        $this->assertNull($inventory->fresh()->hirehop_stock_id);
        $this->assertSame(0, $this->sentCount('stock/save.php'));
    }

    public function test_existing_category_resolution_behaviour_is_unchanged(): void
    {
        [$company] = $this->providerWithHireHop();
        $product = $this->productInCategory('Lighting');

        $this->fakeCategories([$this->categoryRow(7, 'Speakers')]);
        $service = HireHopIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $this->assertSame('7', $service->resolveHireStockCategoryId($product));
        $this->assertSame(0, $this->sentCount('categories_save.php'));

        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => [
                    $this->categoryRow(1, 'Mixers'),
                    $this->categoryRow(2, 'Speakers'),
                ],
            ], 200),
        ]);
        try {
            $service->resolveHireStockCategoryId();
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('AMBIGUOUS_HIRE_CATEGORY', $e->errorCode());
        }

        [$configured] = $this->providerWithHireHop([
            'hirehop' => ['default_stock_category_name' => 'Does Not Exist'],
        ]);
        $configuredService = HireHopIntegrationService::forProviderCompany($configured->id);
        $this->assertNotNull($configuredService);
        try {
            $configuredService->resolveHireStockCategoryId($product);
            $this->fail('Expected HireHopApiException');
        } catch (HireHopApiException $e) {
            $this->assertSame('NO_MATCHING_CATEGORY', $e->errorCode());
        }
        $this->assertSame(0, $this->sentCount('categories_save.php'));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function fakeCategories(array $rows): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://myhirehop.com/php_functions/categories_list.php*' => Http::response([
                'data' => $rows,
            ], 200),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function fakeCategoryFlow(array $rows, int $createdId): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($rows, $createdId) {
            if (str_contains($request->url(), '/php_functions/categories_list.php')) {
                return Http::response(['data' => $rows], 200);
            }
            if (str_contains($request->url(), '/php_functions/categories_save.php')) {
                return Http::response([
                    'changed' => [[
                        'ID' => $createdId,
                        'NAME' => 'PSM Import',
                        'NOTE' => 'Created automatically by PSM for imported equipment',
                        'ICON' => 0,
                        'LFT' => 5,
                        'RGT' => 6,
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
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryRow(int $id, string $name, int $isStock = 1): array
    {
        return [
            'ID' => $id,
            'NAME' => $name,
            'IS_STOCK' => $isStock,
            'IS_LABOUR' => 0,
            'IS_CONSUMABLE' => 0,
            'LFT' => 1,
            'RGT' => 2,
        ];
    }

    private function productInCategory(string $categoryName): Product
    {
        $brand = Brand::create(['name' => 'Brand '.uniqid()]);
        $category = Category::create(['name' => $categoryName.' '.uniqid()]);

        return Product::create([
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'model' => 'Model '.uniqid(),
            'psm_code' => 'PSM'.substr(uniqid(), -8),
            'is_verified' => 1,
        ]);
    }

    private function inventory(Company $company, User $user, Product $product): Equipment
    {
        return Equipment::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'hirehop_stock_id' => null,
        ]);
    }

    private function sentCount(string $pathPart): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), $pathPart))
            ->count();
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return array{0: Company, 1: User}
     */
    private function providerWithHireHop(?array $settings = null, string $token = self::TOKEN): array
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
            'api_key' => $token,
            'api_base_url' => 'https://myhirehop.com',
        ];
        if ($settings !== null && Schema::hasColumn('company_integrations', 'settings')) {
            $integrationAttrs['settings'] = $settings;
        }

        CompanyIntegration::create($integrationAttrs);

        return [$company, $user];
    }
}
