<?php

namespace Tests\Feature;

use App\Jobs\CreateRentmanProjectRequestFromRentalRequestJob;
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
use App\Services\RentmanIntegrationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RentmanProjectIdPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = 'https://rentman.test';

    private const EQUIPMENT_ID = 'eq-77';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.rentman.base_url' => self::BASE,
            'rentman.project_request_path' => '/projectrequests',
            'rentman.project_request_equipment_path_pattern' => '/projectrequests/%s/projectrequestequipment',
            'rentman.contact_list_path' => '/contacts',
            'rentman.equipment_path' => '/equipment',
            'rentman.contact_list_limit' => 100,
            'rentman.contact_list_max_pages' => 1,
            'rentman.push_unit_price' => true,
            'rentman.create_equipment_if_missing' => false,
        ]);

        Mail::fake();
        $this->ensureRentmanSchema();
    }

    public function test_successful_project_creation_saves_the_rentman_project_id(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();
        $this->fakeRentman($requesterCompany->name);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $rentalJob->refresh();
        $this->assertSame('55', $supplyJob->rentman_project_request_id);
        $this->assertSame('PR-55', $supplyJob->rentman_project_request_displayname);
        $this->assertSame('55', $rentalJob->rentman_project_request_id);
        $this->assertSame(1, $this->recordedProjectCreates());
    }

    public function test_rentman_project_id_is_saved_before_equipment_processing(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();

        $savedBeforeEquipment = null;
        $this->fakeRentman($requesterCompany->name, [
            'equipment' => function () use ($supplyJob, &$savedBeforeEquipment) {
                $savedBeforeEquipment = SupplyJob::query()->whereKey($supplyJob->id)->value('rentman_project_request_id');

                return Http::response(['data' => ['id' => 900]], 200);
            },
        ]);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame('55', $savedBeforeEquipment);
        $supplyJob->refresh();
        $this->assertSame('55', $supplyJob->rentman_project_request_id);
    }

    public function test_equipment_processing_failure_keeps_the_saved_rentman_project_id(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();

        $savedBeforeEquipment = null;
        $this->fakeRentman($requesterCompany->name, [
            'equipment' => function () use ($supplyJob, &$savedBeforeEquipment) {
                $savedBeforeEquipment = SupplyJob::query()->whereKey($supplyJob->id)->value('rentman_project_request_id');

                return Http::response(['error' => 'attach failed'], 500);
            },
        ]);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $this->assertSame('55', $savedBeforeEquipment);
        $supplyJob->refresh();
        $this->assertSame('55', $supplyJob->rentman_project_request_id);
        $this->assertSame('PR-55', $supplyJob->rentman_project_request_displayname);
        $this->assertSame(RentmanIntegrationService::SYNC_FAILED, $supplyJob->rentman_sync_status);
        $this->assertSame(1, $this->recordedProjectCreates());

        $this->fakeRentman($requesterCompany->name);
        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('55', $supplyJob->rentman_project_request_id);
        $this->assertSame('PR-55', $supplyJob->rentman_project_request_displayname);
        $this->assertSame(0, $this->recordedProjectCreates());
    }

    public function test_invalid_project_response_does_not_save_a_rentman_project_id(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();
        $this->fakeRentman($requesterCompany->name, [
            'project' => fn () => Http::response(['data' => ['displayname' => 'missing-id']], 200),
        ]);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->rentman_project_request_id);
        $this->assertNull($supplyJob->rentman_project_request_displayname);
        $this->assertSame(RentmanIntegrationService::SYNC_FAILED, $supplyJob->rentman_sync_status);
        $this->assertSame(1, $this->recordedProjectCreates());
        Http::assertNotSent(fn (Request $request) => $this->isEquipmentAttach($request));
    }

    public function test_project_creation_failure_does_not_save_a_rentman_project_id(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();
        $this->fakeRentman($requesterCompany->name, [
            'project' => fn () => Http::response(['error' => 'unavailable'], 500),
        ]);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertNull($supplyJob->rentman_project_request_id);
        $this->assertSame(RentmanIntegrationService::SYNC_FAILED, $supplyJob->rentman_sync_status);
        $this->assertSame(1, $this->recordedProjectCreates());
        Http::assertNotSent(fn (Request $request) => $this->isEquipmentAttach($request));
    }

    public function test_existing_rentman_project_id_is_not_overwritten_or_duplicated(): void
    {
        [$rentalJob, $supplyJob, $requesterCompany] = $this->seedRentmanRental();
        $supplyJob->update([
            'rentman_project_request_id' => 'pr-kept',
            'rentman_project_request_displayname' => 'PR-KEPT',
        ]);

        $this->fakeRentman($requesterCompany->name);

        CreateRentmanProjectRequestFromRentalRequestJob::dispatchSync($rentalJob->id);

        $supplyJob->refresh();
        $this->assertSame('pr-kept', $supplyJob->rentman_project_request_id);
        $this->assertSame('PR-KEPT', $supplyJob->rentman_project_request_displayname);
        $this->assertSame(0, $this->recordedProjectCreates());
        Http::assertNotSent(fn (Request $request) => $this->isEquipmentAttach($request));
    }

    /**
     * @return array{0: RentalJob, 1: SupplyJob, 2: Company}
     */
    private function seedRentmanRental(): array
    {
        [$requester, $requesterCompany] = $this->companyUser('Ada Lovelace');
        [$providerUser, $provider] = $this->companyUser('Rentman Provider');
        $provider->update(['rental_software_id' => $this->software('Rentman')->id]);
        CompanyIntegration::create([
            'company_id' => $provider->id,
            'integration_type' => 'rentman',
            'api_key' => 'rentman-test-token',
            'api_base_url' => self::BASE,
        ]);

        $rentalJob = RentalJob::create([
            'user_id' => $requester->id,
            'name' => 'Rentman rental',
            'from_date' => now()->addDays(3)->toDateString(),
            'to_date' => now()->addDays(6)->toDateString(),
            'delivery_address' => '400 Venue Road',
            'shipping_method' => 'deliver_to_me',
            'status' => 'open',
        ]);

        $supplyJob = SupplyJob::create([
            'rental_job_id' => $rentalJob->id,
            'provider_id' => $provider->id,
            'status' => 'pending',
        ]);

        $brand = Brand::firstOrCreate(['name' => 'Yamaha']);
        $product = Product::create([
            'brand_id' => $brand->id,
            'model' => 'QL5',
            'psm_code' => 'PSM'.strtoupper(bin2hex(random_bytes(3))),
            'is_verified' => 1,
        ]);
        Equipment::create([
            'user_id' => $providerUser->id,
            'company_id' => $provider->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'rental_price' => 25,
            'rentman_equipment_id' => self::EQUIPMENT_ID,
        ]);
        SupplyJobProduct::create([
            'supply_job_id' => $supplyJob->id,
            'product_id' => $product->id,
            'required_quantity' => 1,
            'offered_quantity' => 1,
        ]);

        return [$rentalJob, $supplyJob, $requesterCompany];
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

    private function fakeRentman(string $companyName, array $overrides = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($companyName, $overrides) {
            $method = strtoupper($request->method());
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($method === 'POST' && str_contains($path, '/projectrequestequipment')) {
                if (isset($overrides['equipment'])) {
                    return $overrides['equipment']($request);
                }

                return Http::response(['data' => ['id' => 900]], 200);
            }

            if ($method === 'POST' && preg_match('#/projectrequests/?$#', $path) === 1) {
                if (isset($overrides['project'])) {
                    return $overrides['project']($request);
                }

                return Http::response(['data' => ['id' => 55, 'displayname' => 'PR-55']], 200);
            }

            if ($method === 'GET' && str_contains($path, '/contacts')) {
                return Http::response(['data' => [[
                    'id' => 9,
                    'name' => $companyName,
                ]]], 200);
            }

            if ($method === 'GET' && str_contains($path, '/equipment/'.self::EQUIPMENT_ID)) {
                return Http::response(['data' => ['id' => self::EQUIPMENT_ID, 'name' => 'Yamaha QL5']], 200);
            }

            if ($method === 'GET' && str_contains($path, '/equipment')) {
                return Http::response(['data' => []], 200);
            }

            throw new \RuntimeException('Unexpected Rentman request '.$method.' '.$request->url());
        });
    }

    private function recordedProjectCreates(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => $this->isProjectCreate($pair[0]))
            ->count();
    }

    private function isProjectCreate(Request $request): bool
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return strtoupper($request->method()) === 'POST'
            && preg_match('#/projectrequests/?$#', $path) === 1;
    }

    private function isEquipmentAttach(Request $request): bool
    {
        return strtoupper($request->method()) === 'POST'
            && str_contains($request->url(), '/projectrequestequipment');
    }

    private function ensureRentmanSchema(): void
    {
        if (! Schema::hasColumn('supply_jobs', 'rentman_sync_status') || ! Schema::hasTable('rentman_project_request_sync_logs')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_08_05_100000_rentman_project_request_sync.php',
                '--force' => true,
            ]);
        }

        if (! Schema::hasTable('rentman_integration_logs') || ! Schema::hasColumn('rental_request_provider_quotes', 'rentman_project_request_id')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_08_05_100001_rentman_integration_logs_and_provider_quotes.php',
                '--force' => true,
            ]);
        }

        if (Schema::hasTable('company_inventory') && ! Schema::hasColumn('company_inventory', 'rentman_equipment_id')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_05_04_100001_add_rentman_equipment_id_to_company_inventory_table.php',
                '--force' => true,
            ]);
        }
    }
}
