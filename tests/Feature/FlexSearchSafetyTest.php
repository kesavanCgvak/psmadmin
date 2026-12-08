<?php

namespace Tests\Feature;

use App\Jobs\CreateFlexQuoteFromRentalRequestJob;
use App\Models\Brand;
use App\Models\Company;
use App\Models\CompanyIntegration;
use App\Models\Equipment;
use App\Models\FlexIntegrationLog;
use App\Models\FlexSalesQuoteSyncLog;
use App\Models\Product;
use App\Models\RentalJob;
use App\Models\RentalJobComment;
use App\Models\RentalSoftware;
use App\Models\SupplyJob;
use App\Models\SupplyJobProduct;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\FlexIntegrationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlexSearchSafetyTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'flex-test-token-DO-NOT-LOG';

    private const BASE = 'https://flex.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'flex.auth_header' => 'x_auth',
            'flex.contact_search_path' => '/f5/api/contact/search',
            'flex.contact_create_path' => '/f5/api/contact',
            'flex.resource_type_path' => '/f5/api/resource-type/nodes',
            'flex.global_search_path' => '/f5/api/search',
            'flex.element_create_path' => '/f5/api/element',
            'flex.element_definition_identity_path' => '/f5/api/element-definition/identity',
            'flex.element_fields_path_pattern' => '/f5/api/element/%s/fields',
            'flex.referral_source_path' => '/f5/api/referral-source/identity',
            'flex.financial_line_item_path' => '/f5/api/financial-document-line-item',
            'flex.user_event_tracking_path' => '/f5/api/user-event-tracking',
            'flex.inventory_group_list_path' => '/f5/api/inventory-group/list',
            'flex.inventory_model_create_path' => '/f5/api/inventory-model',
            'flex.inventory_model_group_name' => 'Non-Serialized Model',
            'flex.element_notification_path' => '/f5/api/element-notification',
            'flex.financial_document_address_path_pattern' => '/f5/api/financial-document/%s/address-data',
            'flex.use_element_fields_api' => true,
            'flex.include_currency_in_quote' => false,
            'flex.custom_field_inventory_model_groups_path' => '/f5/api/custom-field-group/inventory-model/groups',
        ]);

        Cache::flush();
        Mail::fake();
        $this->ensureFlexSchema();
    }

    public function test_existing_contact_is_reused_and_no_new_contact_is_created(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 2],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77', 'firstName' => 'Ada']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $request) => $this->isContactCreate($request));
        Http::assertSent(fn (Request $request) => $this->isQuoteCreate($request)
            && ($request->data()['clientId'] ?? null) === 'client-77');

        $supplyJob = $rentalJob->supplyJobs()->first();
        $this->assertNotNull($supplyJob);
        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);
    }

    public function test_successful_empty_contact_search_creates_a_contact_with_the_existing_payload(): void
    {
        [$rentalJob, $supplyJob, , , $requester] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => []], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $created = null;
        Http::assertSent(function (Request $request) use (&$created) {
            if (! $this->isContactCreate($request)) {
                return false;
            }
            $created = $request->data();

            return true;
        });

        $this->assertSame($this->expectedContactPayload($requester), $created);
        Http::assertSent(fn (Request $request) => $this->isQuoteCreate($request)
            && ($request->data()['clientId'] ?? null) === 'contact-created-1');

        $supplyJob->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);
    }

    public function test_contact_search_http_500_does_not_create_a_contact_and_records_failure(): void
    {
        $this->assertContactSearchStatusDoesNotCreate(500);
    }

    public function test_contact_search_authentication_failure_is_not_treated_as_an_empty_search(): void
    {
        $this->assertContactSearchStatusDoesNotCreate(401);
        $this->assertContactSearchStatusDoesNotCreate(403);
    }

    public function test_contact_search_rate_limit_does_not_create_a_contact_or_retry(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['message' => 'slow down'], 429),
            fn () => Http::response(['content' => []], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame(1, $this->recorded('/f5/api/contact/search')->count());
        $this->assertContactCreationStopped($rentalJob);
    }

    public function test_contact_search_timeout_does_not_create_a_contact(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            function () {
                throw new ConnectionException('cURL error 28: Operation timed out after 45000 milliseconds');
            },
            fn () => Http::response(['content' => []], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertContactCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'timed out');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/f5/api/search'));
    }

    public function test_invalid_contact_response_does_not_create_a_contact(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);
        $this->fakeFlex(
            fn () => Http::response('not-json{', 200),
            fn () => Http::response(['content' => []], 200),
        );
        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);
        $this->assertContactCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'invalid JSON');

        [$otherJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL1', 'quantity' => 1],
        ]);
        $this->fakeFlex(
            fn () => Http::response(['unexpected' => true], 200),
            fn () => Http::response(['content' => []], 200),
        );
        CreateFlexQuoteFromRentalRequestJob::dispatchSync($otherJob->id);
        $this->assertContactCreationStopped($otherJob);
        $this->assertFailureLogContains($otherJob->id, 'unexpected response structure');
    }

    public function test_existing_equipment_is_reused_and_no_inventory_model_is_created(): void
    {
        [$rentalJob, $supplyJob, $products] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 2],
        ]);
        $displayName = FlexIntegrationService::productDisplayName($products[0]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => $displayName]], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/add-resource/flex-res-ql5'));

        $equipment = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $products[0]->id)
            ->first();
        $this->assertSame('flex-res-ql5', (string) $equipment?->flex_resource_id);

        $supplyJob->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);
    }

    public function test_successful_empty_equipment_search_creates_inventory_with_the_existing_payload(): void
    {
        [$rentalJob, $supplyJob, $products] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);
        $displayName = FlexIntegrationService::productDisplayName($products[0]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response(['content' => []], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertSent(function (Request $request) use ($displayName) {
            if (! $this->isInventoryCreate($request)) {
                return false;
            }

            $this->assertSame([
                'name' => $displayName,
                'groupId' => 'group-nonsn-1',
            ], $request->data());

            return true;
        });

        $equipment = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $products[0]->id)
            ->first();
        $this->assertSame('inv-new-1', (string) $equipment?->flex_resource_id);
        $supplyJob->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);
    }

    public function test_equipment_search_http_500_does_not_create_an_inventory_model(): void
    {
        $this->assertEquipmentSearchStatusDoesNotCreate(500);
    }

    public function test_equipment_search_authentication_failure_does_not_create_an_inventory_model(): void
    {
        $this->assertEquipmentSearchStatusDoesNotCreate(401);
        $this->assertEquipmentSearchStatusDoesNotCreate(403);
    }

    public function test_equipment_search_timeout_does_not_create_an_inventory_model(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            function () {
                throw new ConnectionException('cURL error 28: Operation timed out after 45000 milliseconds');
            },
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertInventoryCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'timed out');
    }

    public function test_equipment_search_rate_limit_does_not_create_an_inventory_model_or_retry(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response(['message' => 'slow down'], 429),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $counts = [];
        foreach ($this->recorded('/f5/api/search') as $pair) {
            $text = $this->searchText($pair[0]);
            $counts[$text] = ($counts[$text] ?? 0) + 1;
        }
        $this->assertNotEmpty($counts);
        foreach ($counts as $count) {
            $this->assertSame(1, $count);
        }
        $this->assertInventoryCreationStopped($rentalJob);
    }

    public function test_invalid_equipment_response_does_not_create_an_inventory_model(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);
        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response('not-json{', 200),
        );
        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);
        $this->assertInventoryCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'invalid JSON');

        [$otherJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL1', 'quantity' => 1],
        ]);
        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response(['unexpected' => true], 200),
        );
        CreateFlexQuoteFromRentalRequestJob::dispatchSync($otherJob->id);
        $this->assertInventoryCreationStopped($otherJob);
        $this->assertFailureLogContains($otherJob->id, 'unexpected response structure');
    }

    public function test_partial_strategy_failure_is_not_a_conclusive_empty_equipment_search(): void
    {
        [$rentalJob, , $products] = $this->seedFlexRental([
            ['brand' => 'Shure', 'model' => 'SM58 Microphone', 'quantity' => 1],
        ]);
        $displayName = FlexIntegrationService::productDisplayName($products[0]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            function (Request $request) use ($displayName) {
                if ($this->searchText($request) === $displayName) {
                    return Http::response(['error' => 'strategy down'], 500);
                }

                return Http::response([
                    ['id' => 'unrelated-1', 'name' => 'Completely Different Widget'],
                ], 200);
            },
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertInventoryCreationStopped($rentalJob);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/add-resource/'));
    }

    public function test_successful_fallback_search_reuses_the_existing_product(): void
    {
        [$rentalJob, $supplyJob, $products] = $this->seedFlexRental([
            ['brand' => 'Shure', 'model' => 'SM58 Microphone', 'quantity' => 1],
        ]);
        $displayName = FlexIntegrationService::productDisplayName($products[0]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            function (Request $request) use ($displayName) {
                if ($this->searchText($request) === $displayName) {
                    return Http::response(['error' => 'first strategy down'], 500);
                }

                return Http::response([
                    ['id' => 'res-sm58', 'name' => $displayName],
                ], 200);
            },
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/add-resource/res-sm58'));

        $equipment = Equipment::query()
            ->where('company_id', $supplyJob->provider_id)
            ->where('product_id', $products[0]->id)
            ->first();
        $this->assertSame('res-sm58', (string) $equipment?->flex_resource_id);
        $supplyJob->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);
    }

    public function test_equipment_search_at_the_result_limit_does_not_create_an_inventory_model(): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Shure', 'model' => 'SM58 Microphone', 'quantity' => 1],
        ]);

        $capped = [];
        for ($i = 1; $i <= 30; $i++) {
            $capped[] = ['id' => 'other-'.$i, 'name' => 'ZZZ Unrelated '.$i];
        }

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response($capped, 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertInventoryCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'could not be completed reliably');
    }

    public function test_existing_flex_happy_path_still_creates_a_quote_and_attaches_equipment(): void
    {
        [$rentalJob, $supplyJob, $products] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 4],
        ], withNotes: true);
        $displayName = FlexIntegrationService::productDisplayName($products[0]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => $displayName]], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertNotSent(fn (Request $request) => $this->isContactCreate($request));
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));
        Http::assertSent(function (Request $request) {
            if (! $this->isQuoteCreate($request)) {
                return false;
            }
            $data = $request->data();

            return ($data['clientId'] ?? null) === 'client-77'
                && ($data['referralSourceId'] ?? null) === 'ref-psm'
                && ($data['name'] ?? null) === 'Flex rental';
        });
        Http::assertSent(function (Request $request) {
            $url = urldecode($request->url());

            return str_contains($url, '/add-resource/flex-res-ql5')
                && str_contains($url, 'quantity=4');
        });
        Http::assertSent(function (Request $request) {
            $url = urldecode($request->url());

            return str_contains($url, '/address-data')
                && str_contains($url, 'addressLocation=right')
                && str_contains($url, 'addressFreeText=400 Venue Road');
        });
        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/element-notification')) {
                return false;
            }
            $notes = (string) ($request->data()['notes'] ?? '');

            return str_contains($notes, "Global Message:\nBring extra cables")
                && str_contains($notes, "Private Message:\nDock opens at 7");
        });

        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame('Q-100', $supplyJob->flex_sales_quote_number);
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $supplyJob->flex_sync_status);

        $syncLog = FlexSalesQuoteSyncLog::query()->where('supply_job_id', $supplyJob->id)->first();
        $this->assertSame(4, (int) ($syncLog->products_attached[0]['quantity'] ?? 0));
        $this->assertSame('flex-res-ql5', $syncLog->products_attached[0]['flex_resource_id'] ?? null);
        $this->assertSame([], $syncLog->products_missing ?? []);
    }

    public function test_one_failed_equipment_search_preserves_the_quote_and_the_successful_line(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Alpha', 'model' => 'Speaker', 'quantity' => 2],
            ['brand' => 'Beta', 'model' => 'Mixer', 'quantity' => 3],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            function (Request $request) {
                $text = $this->searchText($request);
                if (str_contains($text, 'Beta') || str_contains($text, 'Mixer')) {
                    return Http::response(['error' => 'search failed'], 500);
                }

                return Http::response([['id' => 'flex-alpha', 'name' => 'Alpha Speaker']], 200);
            },
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), '/add-resource/flex-alpha')
            && str_contains(urldecode($request->url()), 'quantity=2'));
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));
        Mail::assertNothingSent();

        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame(FlexIntegrationService::SYNC_PARTIAL, $supplyJob->flex_sync_status);

        $syncLog = FlexSalesQuoteSyncLog::query()->where('supply_job_id', $supplyJob->id)->latest('id')->first();
        $this->assertSame('Alpha Speaker', $syncLog->products_attached[0]['name'] ?? null);
        $this->assertSame(2, (int) ($syncLog->products_attached[0]['quantity'] ?? 0));
        $this->assertSame(['Beta Mixer (Flex search failed)'], $syncLog->products_missing);
        $this->assertFailureLogContains($rentalJob->id, 'could not be completed reliably');
        $this->assertStringNotContainsString(self::TOKEN, (string) $syncLog->error_message);
    }

    public function test_flex_search_failure_does_not_interrupt_other_providers(): void
    {
        $flexSoftware = $this->software('Flex');
        $otherSoftware = $this->software('Warehouse Desk');
        [$requester] = $this->companyUser('Ada Lovelace');
        [$providerUser, $flexProvider] = $this->companyUser('Flex Provider');
        [, $otherProvider] = $this->companyUser('Plain Provider');
        $flexProvider->update(['rental_software_id' => $flexSoftware->id]);
        $otherProvider->update(['rental_software_id' => $otherSoftware->id]);
        $this->connectFlex($flexProvider);

        $brand = Brand::firstOrCreate(['name' => 'Shared '.uniqid()]);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'Widget '.uniqid(),
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);
        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $flexProvider->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'rental_price' => 10,
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Flex rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '400 Venue Road',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);
        $flexSupply = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $flexProvider->id,
            'status' => 'pending',
        ]);
        $otherSupply = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $otherProvider->id,
            'status' => 'pending',
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $flexSupply->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        $this->fakeFlex(
            fn () => Http::response(['message' => 'down'], 500),
            fn () => Http::response(['content' => []], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $flexSupply->refresh();
        $otherSupply->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $flexSupply->flex_sync_status);
        $this->assertNull($flexSupply->flex_sales_quote_id);
        $this->assertNull($otherSupply->flex_sync_status);
        $this->assertNull($otherSupply->flex_sales_quote_id);

        $otherLog = FlexSalesQuoteSyncLog::query()->where('supply_job_id', $otherSupply->id)->first();
        $this->assertSame(FlexIntegrationService::SYNC_COMPLETED, $otherLog?->status);
        $this->assertTrue(collect($otherLog?->steps ?? [])->contains(
            fn ($step) => str_contains((string) $step, 'no Flex integration')
        ));

        $rentalJob->refresh();
        $this->assertSame('open', $rentalJob->status);
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $rentalJob->flex_sync_status);
        Http::assertNotSent(fn (Request $request) => $this->isContactCreate($request));
        $this->assertFailureLogContains($rentalJob->id, 'could not be completed reliably');
    }

    public function test_marketplace_flex_search_still_returns_results_for_user_selection(): void
    {
        [, $company] = $this->companyUser('Market Provider');
        $company->update(['rental_software_id' => $this->software('Flex')->id]);
        $this->connectFlex($company);

        $brand = Brand::firstOrCreate(['name' => 'Yamaha']);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'QL5',
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);
        $equipment = Equipment::create([
            'user_id' => $company->default_contact_id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'rental_price' => 10,
        ]);
        $equipment->load('product.brand');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/f5/api/search')) {
                return Http::response([
                    ['id' => 'flex-a', 'name' => 'Yamaha QL5'],
                    ['id' => 'flex-b', 'name' => 'Yamaha QL5 Console'],
                ], 200);
            }

            throw new \RuntimeException('Unexpected Flex request '.$request->url());
        });

        $service = FlexIntegrationService::forProviderCompany($company->id);
        $this->assertNotNull($service);
        $result = $service->searchFlexProductForMarketplace($equipment);

        $this->assertSame([
            'success' => true,
            'action' => 'multiple_matches',
            'products' => [
                ['resource_id' => 'flex-a', 'name' => 'Yamaha QL5'],
                ['resource_id' => 'flex-b', 'name' => 'Yamaha QL5 Console'],
            ],
            'message' => 'Multiple matching products found in FLEX. Please select one to synchronize.',
        ], $result);
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/f5/api/search')) {
                return Http::response(['error' => 'down'], 500);
            }

            throw new \RuntimeException('Unexpected Flex request '.$request->url());
        });

        $failed = $service->searchFlexProductForMarketplace($equipment->fresh(['product.brand']));
        $this->assertSame([
            'success' => true,
            'action' => 'no_match',
            'message' => 'No matching product found in FLEX.',
        ], $failed);
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));
    }

    public function test_successful_quote_creation_saves_the_flex_quote_id(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $rentalJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame('Q-100', $supplyJob->flex_sales_quote_number);
        $this->assertSame('quote-100', $rentalJob->flex_sales_quote_id);
        $this->assertSame(1, $this->recordedQuoteCreates());
    }

    public function test_flex_quote_id_is_saved_before_the_equipment_line_request(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $savedBeforeEquipment = null;
        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
            [
                'equipmentLine' => function () use ($supplyJob, &$savedBeforeEquipment) {
                    $savedBeforeEquipment = SupplyJob::query()->whereKey($supplyJob->id)->value('flex_sales_quote_id');

                    return Http::response(['id' => 'line-1'], 200);
                },
            ],
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame('quote-100', $savedBeforeEquipment);
        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
    }

    public function test_equipment_line_failure_keeps_the_saved_flex_quote_id(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $savedBeforeEquipment = null;
        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
            [
                'equipmentLine' => function () use ($supplyJob, &$savedBeforeEquipment) {
                    $savedBeforeEquipment = SupplyJob::query()->whereKey($supplyJob->id)->value('flex_sales_quote_id');

                    return Http::response(['error' => 'line failed'], 500);
                },
            ],
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame('quote-100', $savedBeforeEquipment);
        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame('Q-100', $supplyJob->flex_sales_quote_number);
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $supplyJob->flex_sync_status);
        $this->assertSame(1, $this->recordedQuoteCreates());

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
        );
        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame(0, $this->recordedQuoteCreates());
    }

    public function test_notes_failure_keeps_the_saved_flex_quote_id(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ], true);

        $savedBeforeNote = null;
        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
            [
                'note' => function () use ($supplyJob, &$savedBeforeNote) {
                    $savedBeforeNote = SupplyJob::query()->whereKey($supplyJob->id)->value('flex_sales_quote_id');

                    return Http::response(['error' => 'note failed'], 500);
                },
            ],
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame('quote-100', $savedBeforeNote);
        $supplyJob->refresh();
        $this->assertSame('quote-100', $supplyJob->flex_sales_quote_id);
        $this->assertSame('Q-100', $supplyJob->flex_sales_quote_number);
        $this->assertSame(1, $this->recordedQuoteCreates());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/element-notification'));
    }

    public function test_invalid_quote_response_does_not_save_a_flex_quote_id(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
            [
                'quote' => fn () => Http::response(['elementNumber' => 'Q-NOPE'], 200),
            ],
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->flex_sales_quote_id);
        $this->assertNull($supplyJob->flex_sales_quote_number);
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $supplyJob->flex_sync_status);
        $this->assertSame(1, $this->recordedQuoteCreates());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/add-resource/'));
    }

    public function test_quote_creation_failure_does_not_save_a_flex_quote_id(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
            [
                'quote' => fn () => Http::response(['error' => 'unavailable'], 500),
            ],
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->flex_sales_quote_id);
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $supplyJob->flex_sync_status);
        $this->assertSame(1, $this->recordedQuoteCreates());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/add-resource/'));
    }

    public function test_existing_flex_quote_id_is_not_overwritten_or_duplicated(): void
    {
        [$rentalJob, $supplyJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);
        $supplyJob->update([
            'flex_sales_quote_id' => 'quote-kept',
            'flex_sales_quote_number' => 'Q-KEPT',
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response([['id' => 'flex-res-ql5', 'name' => 'Yamaha QL5']], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('quote-kept', $supplyJob->flex_sales_quote_id);
        $this->assertSame('Q-KEPT', $supplyJob->flex_sales_quote_number);
        $this->assertSame(0, $this->recordedQuoteCreates());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/add-resource/'));
    }

    private function assertContactSearchStatusDoesNotCreate(int $status): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['message' => 'unavailable'], $status),
            fn () => Http::response(['content' => []], 200),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame(1, $this->recorded('/f5/api/contact/search')->count());
        $this->assertContactCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'HTTP '.$status);
        Mail::assertNothingSent();
    }

    private function assertEquipmentSearchStatusDoesNotCreate(int $status): void
    {
        [$rentalJob] = $this->seedFlexRental([
            ['brand' => 'Yamaha', 'model' => 'QL5', 'quantity' => 1],
        ]);

        $this->fakeFlex(
            fn () => Http::response(['content' => [['id' => 'client-77']]], 200),
            fn () => Http::response(['message' => 'unavailable'], $status),
        );

        CreateFlexQuoteFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertInventoryCreationStopped($rentalJob);
        $this->assertFailureLogContains($rentalJob->id, 'HTTP '.$status);
        Mail::assertNothingSent();
    }

    private function assertContactCreationStopped(RentalJob $rentalJob): void
    {
        Http::assertNotSent(fn (Request $request) => $this->isContactCreate($request));
        Http::assertNotSent(fn (Request $request) => $this->isQuoteCreate($request));
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));

        $supplyJob = $rentalJob->supplyJobs()->first();
        $supplyJob?->refresh();
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $supplyJob?->flex_sync_status);
        $this->assertNull($supplyJob?->flex_sales_quote_id);

        $syncLog = FlexSalesQuoteSyncLog::query()->where('rental_job_id', $rentalJob->id)->latest('id')->first();
        $this->assertSame(FlexIntegrationService::SYNC_FAILED, $syncLog?->status);
        $this->assertStringContainsString('could not be completed reliably', (string) $syncLog?->error_message);
        $this->assertStringNotContainsString(self::TOKEN, (string) $syncLog?->error_message);
        $this->assertLoggedFailureOmitsToken($rentalJob->id);
    }

    private function assertInventoryCreationStopped(RentalJob $rentalJob): void
    {
        Http::assertNotSent(fn (Request $request) => $this->isInventoryCreate($request));

        $supplyJob = $rentalJob->supplyJobs()->first();
        $supplyJob?->refresh();
        $this->assertNotNull($supplyJob?->flex_sales_quote_id);
        $this->assertContains($supplyJob?->flex_sync_status, [
            FlexIntegrationService::SYNC_FAILED,
            FlexIntegrationService::SYNC_PARTIAL,
        ]);

        $syncLog = FlexSalesQuoteSyncLog::query()->where('supply_job_id', $supplyJob?->id)->latest('id')->first();
        $missing = $syncLog->products_missing ?? [];
        $this->assertNotEmpty($missing);
        $this->assertTrue(collect($missing)->contains(
            fn ($line) => str_contains((string) $line, 'Flex search failed')
        ));
        $this->assertLoggedFailureOmitsToken($rentalJob->id);
        Mail::assertNothingSent();
    }

    private function assertFailureLogContains(int $rentalJobId, string $fragment): void
    {
        $matched = FlexIntegrationLog::query()
            ->where('rental_request_id', $rentalJobId)
            ->where('status', FlexIntegrationLog::STATUS_FAILED)
            ->get()
            ->contains(fn (FlexIntegrationLog $log) => str_contains((string) $log->error_message, $fragment));

        $this->assertTrue($matched, 'Expected a failed Flex log containing: '.$fragment);
    }

    private function assertLoggedFailureOmitsToken(int $rentalJobId): void
    {
        $blob = FlexIntegrationLog::query()
            ->where('rental_request_id', $rentalJobId)
            ->get()
            ->map(fn (FlexIntegrationLog $log) => json_encode([
                $log->request_url,
                $log->request_payload,
                $log->response_payload,
                $log->error_message,
            ]))
            ->implode("\n");

        $this->assertStringNotContainsString(self::TOKEN, $blob);
    }

    /**
     * @param  list<array{brand: string, model: string, quantity: int}>  $lines
     * @return array{0: RentalJob, 1: SupplyJob, 2: list<Product>, 3: Company, 4: User}
     */
    private function seedFlexRental(array $lines, bool $withNotes = false): array
    {
        [$requester] = $this->companyUser('Ada Lovelace');
        [$providerUser, $provider] = $this->companyUser('Flex Provider');
        $provider->update(['rental_software_id' => $this->software('Flex')->id]);
        $this->connectFlex($provider);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Flex rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '400 Venue Road',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
            'global_message' => $withNotes ? 'Bring extra cables' : null,
        ]);

        $supplyJob = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $provider->id,
            'status' => 'pending',
        ]);

        if ($withNotes) {
            RentalJobComment::create([
                'rental_job_id' => $rentalJob->id,
                'supply_job_id' => $supplyJob->id,
                'sender_id' => $requester->id,
                'recipient_id' => $providerUser->id,
                'message' => 'Dock opens at 7',
                'is_private' => true,
            ]);
        }

        $products = [];
        foreach ($lines as $line) {
            $brand = Brand::firstOrCreate(['name' => $line['brand']]);
            $product = Product::create([
                'brand_id' => $brand->id,
                'model' => $line['model'],
                'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
                'is_verified' => 1,
            ]);
            Equipment::create([
                'user_id' => $providerUser->id,
                'company_id' => $provider->id,
                'product_id' => $product->id,
                'quantity' => $line['quantity'],
                'rental_price' => 25,
            ]);
            SupplyJobProduct::create([
                'supply_job_id' => $supplyJob->id,
                'product_id' => $product->id,
                'required_quantity' => $line['quantity'],
                'offered_quantity' => $line['quantity'],
            ]);
            $products[] = $product;
        }

        return [$rentalJob, $supplyJob, $products, $provider, $requester];
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function companyUser(string $personName): array
    {
        $company = Company::create([
            'name' => $personName.' Co '.uniqid(),
            'account_type' => 'provider',
            'address_line_1' => '100 Main St',
        ]);

        $userAttrs = [
            'account_type' => 'provider',
            'username' => 'user_'.uniqid(),
            'email' => uniqid('ada_', true).'@example.com',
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

        $parts = explode(' ', $personName, 2);
        UserProfile::create([
            'user_id' => $user->id,
            'full_name' => $personName,
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? '—',
            'email' => $user->email,
            'mobile' => '5550100',
        ]);

        $company->default_contact_id = $user->id;
        $company->save();

        return [$user, $company];
    }

    private function software(string $name): RentalSoftware
    {
        return RentalSoftware::create([
            'name' => $name.' '.uniqid(),
            'description' => $name,
        ]);
    }

    private function connectFlex(Company $company): void
    {
        CompanyIntegration::create([
            'company_id' => $company->id,
            'integration_type' => 'flex',
            'api_key' => self::TOKEN,
            'api_base_url' => self::BASE,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedContactPayload(User $requester): array
    {
        $requester->loadMissing(['profile', 'company']);
        $email = (string) ($requester->profile?->email ?? '');

        return [
            'salutation' => 'None',
            'firstName' => 'Ada',
            'middleName' => '',
            'lastName' => 'Lovelace',
            'employerId' => null,
            'birthday' => null,
            'defaultTermsInherited' => true,
            'organization' => false,
            'jobTitle' => null,
            'assignedNumber' => null,
            'tagIds' => null,
            'defaultBillToContact' => true,
            'resourceTypes' => [
                ['id' => 'rt-client', 'name' => 'Client'],
            ],
            'phoneNumbers' => [[
                'dialNumber' => '5550100',
                'isoCode' => '',
                'countryCode' => '',
                'name' => 'Mobile Phone',
            ]],
            'mobilePhone' => [
                'dialNumber' => '5550100',
                'isoCode' => '',
                'countryCode' => '',
                'name' => 'Mobile Phone',
            ],
            'officePhone' => null,
            'internetAddresses' => [
                ['url' => $email, 'name' => 'Email'],
            ],
            'email' => $email,
            'contactTypes' => [],
            'addresses' => [[
                'name' => 'Work',
                'line1' => (string) ($requester->company?->address_line_1 ?? ''),
                'line2' => '',
                'city' => '',
                'stateOrProvince' => '',
                'postalCode' => '',
                'country' => '',
            ]],
        ];
    }

    private function fakeFlex(callable $contactSearch, callable $productSearch, array $overrides = []): void
    {
        // Http::fake() appends stubs, so a second scenario in the same test must start clean.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($contactSearch, $productSearch, $overrides) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if (str_contains($url, '/f5/api/contact/search')) {
                return $contactSearch($request);
            }
            if ($method === 'POST' && str_contains($url, '/f5/api/contact')) {
                return Http::response(['id' => 'contact-created-1'], 200);
            }
            if (str_contains($url, '/element-definition/identity')) {
                return Http::response([['id' => 'def-quote', 'name' => 'Quote']], 200);
            }
            if (str_contains($url, '/fields')) {
                return Http::response(['fields' => []], 200);
            }
            if (str_contains($url, '/referral-source/identity')) {
                return Http::response([['id' => 'ref-psm', 'name' => 'Pro Subrental Marketplace']], 200);
            }
            if (str_contains($url, '/resource-type/nodes')) {
                return Http::response([['id' => 'rt-client', 'name' => 'Client']], 200);
            }
            if (str_contains($url, '/element-notification')) {
                if (isset($overrides['note'])) {
                    return $overrides['note']($request);
                }

                return Http::response(['id' => 'note-1'], 200);
            }
            if (str_contains($url, '/address-data')) {
                return Http::response(['ok' => true], 200);
            }
            if (str_contains($url, '/add-resource/')) {
                if (isset($overrides['equipmentLine'])) {
                    return $overrides['equipmentLine']($request);
                }

                return Http::response(['id' => 'line-1'], 200);
            }
            if (str_contains($url, '/user-event-tracking')) {
                return Http::response(['ok' => true], 200);
            }
            if (str_contains($url, '/inventory-group/list')) {
                return Http::response([['id' => 'group-nonsn-1', 'name' => 'Non-Serialized Model']], 200);
            }
            if ($method === 'POST' && preg_match('#/f5/api/inventory-model/?(\?|$)#', $url) === 1) {
                return Http::response(['id' => 'inv-new-1'], 200);
            }
            if (str_contains($url, '/custom-field')) {
                return Http::response([], 200);
            }
            if (str_contains($url, '/f5/api/search')) {
                return $productSearch($request);
            }
            if ($method === 'POST' && preg_match('#/f5/api/element/?(\?|$)#', $url) === 1) {
                if (isset($overrides['quote'])) {
                    return $overrides['quote']($request);
                }

                return Http::response(['id' => 'quote-100', 'elementNumber' => 'Q-100'], 200);
            }

            throw new \RuntimeException('Unexpected Flex request '.$method.' '.$url);
        });
    }

    private function searchText(Request $request): string
    {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return (string) ($query['searchText'] ?? '');
    }

    private function isContactCreate(Request $request): bool
    {
        return strtoupper($request->method()) === 'POST'
            && str_contains($request->url(), '/f5/api/contact')
            && ! str_contains($request->url(), '/contact/search');
    }

    private function isInventoryCreate(Request $request): bool
    {
        return strtoupper($request->method()) === 'POST'
            && preg_match('#/f5/api/inventory-model/?(\?|$)#', $request->url()) === 1;
    }

    private function recordedQuoteCreates(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => $this->isQuoteCreate($pair[0]))
            ->count();
    }

    private function isQuoteCreate(Request $request): bool
    {
        return strtoupper($request->method()) === 'POST'
            && preg_match('#/f5/api/element/?(\?|$)#', $request->url()) === 1;
    }

    /**
     * @return Collection<int, array{0: Request, 1: mixed}>
     */
    private function recorded(string $fragment)
    {
        return Http::recorded()->filter(
            fn ($pair) => str_contains($pair[0]->url(), $fragment)
        )->values();
    }

    private function ensureFlexSchema(): void
    {
        if (! Schema::hasColumn('supply_jobs', 'flex_sync_status') || ! Schema::hasTable('flex_sales_quote_sync_logs')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_03_24_100000_flex_sales_quote_sync.php',
                '--force' => true,
            ]);
        }

        if (! Schema::hasTable('flex_integration_logs')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_03_24_120000_flex_integration_logs_and_provider_quotes.php',
                '--force' => true,
            ]);
        }

        if (Schema::hasTable('company_inventory') && ! Schema::hasColumn('company_inventory', 'flex_resource_id')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_03_11_100000_add_flex_import_columns.php',
                '--force' => true,
            ]);
        }
    }
}
