<?php

namespace Tests\Feature;

use App\Jobs\CreateFlexQuoteFromRentalRequestJob;
use App\Jobs\CreateHireHopJobFromRentalRequestJob;
use App\Jobs\CreateHireTrackCsvFromRentalRequestJob;
use App\Jobs\CreateRentmanProjectRequestFromRentalRequestJob;
use App\Jobs\SendSupplierSmsJob;
use App\Jobs\SyncUserToHubSpot;
use App\Models\City;
use App\Models\Company;
use App\Models\Country;
use App\Models\EmailLog;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\Region;
use App\Models\RentalJob;
use App\Models\ScheduledTaskRun;
use App\Models\SchedulerHeartbeat;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\StateProvince;
use App\Models\SupplyJob;
use App\Models\SupplyJobCompletionReminder;
use App\Models\SupplyJobRatingReminder;
use App\Models\User;
use App\Models\UserProfile;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use JeroenNoten\LaravelAdminLte\AdminLte;
use ReflectionProperty;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/**
 * Automated coverage for registration, rental completion, reminder commands,
 * and monitoring. This runs on the testing database with the array mailer.
 * It is not a staging test.
 */
class PsmWorkflowAutomationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', (string) config('app.env'));
        $this->assertSame('psmadmin_testing', (string) config('database.connections.mysql.database'));
        $this->assertSame('array', (string) config('mail.default'));

        Setting::set('payment_enabled', false, 'boolean');
        $this->ensureRegistrationReferences();
        Bus::fake([
            SyncUserToHubSpot::class,
            SendSupplierSmsJob::class,
            CreateFlexQuoteFromRentalRequestJob::class,
            CreateRentmanProjectRequestFromRentalRequestJob::class,
            CreateHireTrackCsvFromRentalRequestJob::class,
            CreateHireHopJobFromRentalRequestJob::class,
        ]);
    }

    public function test_provider_and_renter_registration_link_companies_and_block_login_until_verified(): void
    {
        $place = $this->place();
        $products = $this->products(10);

        $providerEmail = 'psm.workflow.provider.'.uniqid().'@example.com';
        $provider = $this->register('provider', 'PSM Workflow Provider '.uniqid(), 'psm_provider_'.uniqid(), $providerEmail, $place, $products);
        $this->assertSame(201, $provider->status(), (string) $provider->getContent());
        $provider->assertJsonPath('status', 'success');

        $providerUser = User::query()->where('email', $providerEmail)->first();
        $this->assertNotNull($providerUser);
        $this->assertSame(0, (int) $providerUser->email_verified);
        $this->assertNotEmpty($providerUser->token);
        $this->assertNotNull($providerUser->company_id);
        $providerCompany = Company::query()->find($providerUser->company_id);
        $this->assertSame('provider', strtolower((string) $providerCompany->account_type));
        $this->assertSame($providerUser->id, (int) $providerCompany->default_contact_id);
        $this->assertSame($providerEmail, $providerUser->profile->email);
        $this->assertSame(10, Equipment::query()->where('company_id', $providerCompany->id)->count());
        $this->assertSame(
            $products->pluck('id')->sort()->values()->all(),
            Equipment::query()->where('company_id', $providerCompany->id)->pluck('product_id')->sort()->values()->all()
        );

        $this->assertEmailTemplateSent($providerEmail, 'verificationEmail');

        $this->postJson('/api/login', [
            'username' => $providerUser->username,
            'password' => 'Password1',
        ])->assertForbidden()->assertJsonPath('message', 'Please verify your email before logging in.');

        $this->postJson('/api/auth/verify-account', ['token' => $providerUser->token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $providerUser->refresh();
        $this->assertSame(1, (int) $providerUser->email_verified);
        $this->assertNull($providerUser->token);
        Bus::assertDispatched(SyncUserToHubSpot::class);

        $renterEmail = 'psm.workflow.renter.'.uniqid().'@example.com';
        $renter = $this->register('user', 'PSM Workflow Renter '.uniqid(), 'psm_renter_'.uniqid(), $renterEmail, $place, null);
        $renter->assertCreated();
        $renterUser = User::query()->where('email', $renterEmail)->first();
        $this->assertNotSame($providerUser->company_id, $renterUser->company_id);
        $this->assertSame('user', strtolower((string) $renterUser->company->account_type));
        $this->assertSame(0, Equipment::query()->where('company_id', $renterUser->company_id)->count());
        $this->postJson('/api/auth/verify-account', ['token' => $renterUser->token])->assertOk();
    }

    public function test_rental_workflow_moves_statuses_and_sends_the_feedback_email_without_sms(): void
    {
        [$renterToken, $providerToken, $providerCompany, $product] = $this->verifiedPair();

        $search = $this->withToken($renterToken)->postJson('/api/companies/search', [
            'products' => [['product_id' => $product->id, 'quantity' => 1]],
            'city_id' => $providerCompany->city_id,
            'distance' => 50,
        ]);
        $search->assertOk();
        $match = collect($search->json('data'))->first(fn ($row) => (int) ($row['id'] ?? 0) === (int) $providerCompany->id);
        $this->assertNotNull($match);
        $foundProduct = collect($match['products'])->first(fn ($row) => (int) $row['product_id'] === (int) $product->id);
        $this->assertNotNull($foundProduct);
        $this->assertGreaterThanOrEqual(1, (int) $foundProduct['available_quantity']);

        $from = Carbon::today()->addDays(10)->toDateString();
        $to = Carbon::today()->addDays(12)->toDateString();
        $created = $this->withToken($renterToken)->postJson('/api/rental-requests', [
            'name' => 'PSM Workflow Rental '.uniqid(),
            'from_date' => $from,
            'to_date' => $to,
            'shipping_method' => 'pickup',
            'company_products' => [[
                'company_id' => $providerCompany->id,
                'products' => [[
                    'product_id' => $product->id,
                    'requested_quantity' => 1,
                ]],
            ]],
        ]);
        $created->assertCreated();
        $rentalId = (int) $created->json('data.rental_job_id');
        $rental = RentalJob::query()->find($rentalId);
        $supply = SupplyJob::query()->where('rental_job_id', $rentalId)->first();
        $this->assertSame('open', $rental->status);
        $this->assertSame('pending', $supply->status);
        $this->assertSame($providerCompany->id, (int) $supply->provider_id);
        $this->assertEmailTemplateSent($providerCompany->defaultContact->profile->email, 'quoteRequest');
        $this->assertSame(
            0,
            SmsLog::query()
                ->where('company_id', $providerCompany->id)
                ->whereIn('status', [SmsLog::STATUS_PENDING, SmsLog::STATUS_SENT, SmsLog::STATUS_DELIVERED])
                ->count()
        );
        Bus::assertDispatched(SendSupplierSmsJob::class, 0);

        $offerId = DB::table('job_offers')->where('supply_job_id', $supply->id)->value('id');
        $this->assertNotNull($offerId);
        $this->withToken($providerToken)->postJson('/api/offers/'.$offerId.'/handshake')->assertOk();

        $supply->refresh();
        $rental->refresh();
        $this->assertSame('accepted', $supply->status);
        $this->assertSame('completed', $rental->status);

        $this->withToken($providerToken)->putJson('/api/supply-jobs/'.$supply->id.'/milestones', [
            'unpacking_date' => Carbon::today()->toDateString(),
        ])->assertOk();
        $supply->refresh();
        $this->assertSame(Carbon::today()->toDateString(), $supply->unpacking_date->toDateString());

        $completed = $this->withToken($providerToken)->postJson('/api/supply-jobs/'.$supply->id.'/complete');
        $completed->assertOk();
        $supply->refresh();
        $rental->refresh();
        $this->assertSame('completed_pending_rating', $supply->status);
        $this->assertSame('completed_pending_rating', $rental->status);
        $this->assertNotNull($supply->completed_at);
        $renterEmail = $rental->user->profile->email;
        $this->assertEmailTemplateSent($renterEmail, 'jobRatingRequest');
    }

    public function test_reminders_skip_ineligible_jobs_succeed_with_zero_sends_and_do_not_repeat(): void
    {
        $due = $this->reminderJob('accepted', Carbon::today()->toDateString(), null, 'due.provider@example.com');
        $future = $this->reminderJob('accepted', Carbon::today()->addDays(3)->toDateString(), null, 'future.provider@example.com');
        $pending = $this->reminderJob('pending', Carbon::today()->subDays(10)->toDateString(), null, 'pending.provider@example.com');
        $asOf = Carbon::today()->addDays(2)->toDateString();
        $originalUnpack = $due->unpacking_date->toDateString();

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $future->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();
        $notDue = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$future->id.' --as-of='.$asOf);
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $notDue->status);
        $this->assertSame(1, $notDue->metrics['records_checked']);
        $this->assertSame(0, $notDue->metrics['sent']);
        $this->assertGreaterThan(0, $notDue->metrics['not_due']);
        $this->assertTrue($notDue->metrics['simulated_eligibility']);
        $this->assertStringContainsString('Simulated eligibility', (string) $notDue->summary);

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $pending->id,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertSuccessful();
        $ignored = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$pending->id.' --as-of='.Carbon::today()->toDateString());
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $ignored->status);
        $this->assertSame(0, $ignored->metrics['records_checked']);
        $this->assertSame(0, $ignored->metrics['sent']);

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $due->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();
        $sent = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$due->id.' --as-of='.$asOf);
        $this->assertSame(1, $sent->metrics['records_checked']);
        $this->assertSame(1, $sent->metrics['eligible']);
        $this->assertSame(1, $sent->metrics['sent']);
        $this->assertSame(0, $sent->metrics['failed']);
        $this->assertSame($asOf, $sent->metrics['evaluation_date']);
        $this->assertSame(Carbon::today()->toDateString(), $sent->metrics['system_date']);
        $this->assertEmailTemplateSent('due.provider@example.com', 'jobCompletionReminder');
        $emailLogs = EmailLog::query()->where('to_email', 'due.provider@example.com')->where('payload_snapshot->template', 'jobCompletionReminder')->count();
        $this->assertGreaterThanOrEqual(1, $emailLogs);
        $due->refresh();
        $this->assertSame($originalUnpack, $due->unpacking_date->toDateString());
        $this->assertSame(1, SupplyJobCompletionReminder::query()->where('supply_job_id', $due->id)->count());
        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $future->id)->count());
        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $pending->id)->count());

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $due->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();
        $repeat = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$due->id.' --as-of='.$asOf);
        $this->assertSame(0, $repeat->metrics['sent']);
        $this->assertGreaterThan(0, $repeat->metrics['already_sent']);
        $this->assertSame(1, SupplyJobCompletionReminder::query()->where('supply_job_id', $due->id)->count());
        $this->assertSame(
            $emailLogs,
            EmailLog::query()->where('to_email', 'due.provider@example.com')->where('payload_snapshot->template', 'jobCompletionReminder')->count()
        );
    }

    public function test_rating_reminder_waits_for_the_evaluation_date_and_a_partial_send_is_logged(): void
    {
        $completedAt = Carbon::today()->setTime(8, 0);
        $job = $this->reminderJob('completed_pending_rating', null, $completedAt, 'rating.renter@example.com', true);
        $asOf = Carbon::today()->addDays(7)->toDateString();

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
        ])->assertSuccessful();
        $waiting = $this->latestRun('supply-jobs:send-renter-rating-reminders --supply-job='.$job->id);
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $waiting->status);
        $this->assertSame(0, $waiting->metrics['sent']);
        $this->assertFalse($waiting->metrics['simulated_eligibility']);
        $this->assertSame(0, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();
        $job->refresh();
        $this->assertSame($completedAt->toDateTimeString(), $job->completed_at->toDateTimeString());
        $this->assertSame(1, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());
        $this->assertSame(7, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->value('days_after_completed'));
        $this->assertEmailTemplateSent('rating.renter@example.com', 'jobRatingReminder');

        $good = $this->reminderJob('accepted', Carbon::today()->subDays(2)->toDateString(), null, 'partial.good@example.com');
        $bad = $this->reminderJob('accepted', Carbon::today()->subDays(2)->toDateString(), null, 'partial.bad@example.com');
        $this->failTransportFor('partial.bad@example.com');

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $good->id,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertSuccessful();
        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $bad->id,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertSuccessful();

        $goodRun = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$good->id.' --as-of='.Carbon::today()->toDateString());
        $badRun = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$bad->id.' --as-of='.Carbon::today()->toDateString());
        $this->assertSame(1, $goodRun->metrics['sent']);
        $this->assertSame(ScheduledTaskRun::STATUS_SUCCESS, $goodRun->status);
        $this->assertSame(0, $badRun->metrics['sent']);
        $this->assertSame(1, $badRun->metrics['failed']);
        $this->assertSame(ScheduledTaskRun::STATUS_FAILED, $badRun->status);
        $this->assertNotSame('', (string) $badRun->error_message);
        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $bad->id)->count());
    }

    public function test_one_run_records_partial_success_when_a_later_reminder_fails(): void
    {
        $job = $this->reminderJob('accepted', Carbon::today()->subDays(7)->toDateString(), null, 'partial.same@example.com');
        $this->failOnSecondSend();

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertSuccessful();

        $run = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$job->id.' --as-of='.Carbon::today()->toDateString());
        $this->assertSame(ScheduledTaskRun::STATUS_PARTIAL, $run->status);
        $this->assertSame(1, $run->metrics['records_checked']);
        $this->assertSame(2, $run->metrics['eligible']);
        $this->assertSame(1, $run->metrics['sent']);
        $this->assertSame(1, $run->metrics['failed']);
        $this->assertStringContainsString('1 sent, 0 skipped, 1 failed', (string) $run->summary);
        $this->assertNotSame('', (string) $run->error_message);
        $this->assertSame(1, SupplyJobCompletionReminder::query()->where('supply_job_id', $job->id)->count());
        $this->assertSame(2, SupplyJobCompletionReminder::query()->where('supply_job_id', $job->id)->value('days_after_unpack'));
    }

    public function test_heartbeat_is_independent_of_a_manual_command_and_monitoring_is_restricted(): void
    {
        $schedule = app(Schedule::class);
        $property = new ReflectionProperty($schedule, 'events');
        $property->setAccessible(true);
        $property->setValue($schedule, []);

        $this->artisan('schedule:run')->assertSuccessful();
        $heartbeat = SchedulerHeartbeat::query()->first();
        $this->assertNotNull($heartbeat);
        $this->assertNotNull($heartbeat->last_started_at);
        $this->assertNotNull($heartbeat->last_finished_at);
        $this->assertNotSame('', (string) $heartbeat->host);
        $started = $heartbeat->last_started_at->toDateTimeString();

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => 999999999,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertSuccessful();
        $heartbeat->refresh();
        $this->assertSame($started, $heartbeat->last_started_at->toDateTimeString());

        $owner = User::query()->create([
            'account_type' => 'provider',
            'username' => 'kesavan_workflow_'.uniqid(),
            'email' => 'kesavan@cgvak.com',
            'password' => 'password',
            'is_admin' => 1,
            'role' => 'super_admin',
            'email_verified' => 1,
            'email_verified_at' => now(),
        ]);
        $other = User::query()->create([
            'account_type' => 'provider',
            'username' => 'other_admin_'.uniqid(),
            'email' => 'other.admin.'.uniqid().'@example.com',
            'password' => 'password',
            'is_admin' => 1,
            'role' => 'super_admin',
            'email_verified' => 1,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($other)->get(route('admin.monitoring.scheduler'))->assertForbidden();
        $this->actingAs($other)->get(route('admin.monitoring.tasks.index'))->assertForbidden();
        $this->app->forgetInstance(AdminLte::class);
        $this->actingAs($other);
        $hidden = collect(app(AdminLte::class)->menu('sidebar'))->pluck('text');
        $this->assertFalse($hidden->contains('Monitoring'));

        $this->actingAs($owner)->get(route('admin.monitoring.scheduler'))->assertOk();
        $this->actingAs($owner)->get(route('admin.monitoring.tasks.index'))->assertOk()->assertSee('Simulated eligibility');
        $this->app->forgetInstance(AdminLte::class);
        $this->actingAs($owner);
        $visible = collect(app(AdminLte::class)->menu('sidebar'));
        $monitoring = $visible->first(fn (array $item) => ($item['text'] ?? '') === 'Monitoring');
        $this->assertIsArray($monitoring);
        $this->assertTrue(collect($monitoring['submenu'])->pluck('text')->contains('Cron Job Logs'));
    }

    /**
     * @param  array<string, mixed>  $place
     * @param  \Illuminate\Support\Collection<int, Product>|null  $products
     */
    private function register(string $accountType, string $company, string $username, string $email, array $place, $products)
    {
        $payload = [
            'account_type' => $accountType,
            'company_name' => $company,
            'username' => $username,
            'first_name' => 'Workflow',
            'last_name' => ucfirst($accountType),
            'region' => $place['region_id'],
            'country_id' => $place['country_id'],
            'state_id' => $place['state_id'],
            'city' => $place['city_id'],
            'birthday' => '01-15',
            'email' => $email,
            'password' => 'Password1',
            'password_confirmation' => 'Password1',
            'mobile' => '5550100199',
            'terms_accepted' => true,
        ];
        if ($products !== null) {
            $payload['product_selections'] = $products->map(fn (Product $product) => [
                'product_id' => $product->id,
                'quantity' => 2,
                'rental_price' => 25,
            ])->all();
        }

        return $this->postJson('/api/register', $payload);
    }

    /**
     * @return array{0: string, 1: string, 2: Company, 3: Product}
     */
    private function verifiedPair(): array
    {
        $place = $this->place();
        $products = $this->products(10);
        $providerEmail = 'psm.flow.provider.'.uniqid().'@example.com';
        $renterEmail = 'psm.flow.renter.'.uniqid().'@example.com';
        $providerResponse = $this->register('provider', 'PSM Flow Provider '.uniqid(), 'flow_provider_'.uniqid(), $providerEmail, $place, $products);
        $this->assertSame(201, $providerResponse->status(), (string) $providerResponse->getContent());
        $renterResponse = $this->register('user', 'PSM Flow Renter '.uniqid(), 'flow_renter_'.uniqid(), $renterEmail, $place, null);
        $this->assertSame(201, $renterResponse->status(), (string) $renterResponse->getContent());

        $providerUser = User::query()->where('email', $providerEmail)->firstOrFail();
        $renterUser = User::query()->where('email', $renterEmail)->firstOrFail();
        $providerUser->company->forceFill(['hide_from_gear_finder' => 0])->save();
        $this->postJson('/api/auth/verify-account', ['token' => $providerUser->token])->assertOk();
        $this->postJson('/api/auth/verify-account', ['token' => $renterUser->token])->assertOk();

        $providerToken = $this->postJson('/api/login', [
            'username' => $providerUser->username,
            'password' => 'Password1',
        ])->assertOk()->json('token');
        $renterToken = $this->postJson('/api/login', [
            'username' => $renterUser->username,
            'password' => 'Password1',
        ])->assertOk()->json('token');

        return [$renterToken, $providerToken, $providerUser->company, $products->first()];
    }

    private function ensureRegistrationReferences(): void
    {
        if (Schema::hasTable('currencies') && ! DB::table('currencies')->where('id', 1)->exists()) {
            DB::table('currencies')->insert([
                'id' => 1,
                'code' => $this->unusedCurrencyCode(),
                'name' => 'Workflow currency',
                'symbol' => '$',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('date_formats') && ! DB::table('date_formats')->where('id', 1)->exists()) {
            DB::table('date_formats')->insert([
                'id' => 1,
                'format' => 'MM/DD/YYYY-'.uniqid(),
                'name' => 'Workflow date format',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('pricing_schemes') && ! DB::table('pricing_schemes')->where('id', 1)->exists()) {
            DB::table('pricing_schemes')->insert([
                'id' => 1,
                'code' => 'WF'.uniqid(),
                'name' => 'Workflow pricing',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function unusedCurrencyCode(): string
    {
        do {
            $code = strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        } while (DB::table('currencies')->where('code', $code)->exists());

        return $code;
    }

    private function unusedIsoCode(): string
    {
        do {
            $code = strtoupper(substr(bin2hex(random_bytes(2)), 0, 2));
        } while (Country::query()->where('iso_code', $code)->exists());

        return $code;
    }

    /**
     * @return array{region_id: int, country_id: int, state_id: int, city_id: int}
     */
    private function place(): array
    {
        $suffix = uniqid();
        $region = Region::query()->create(['name' => 'Workflow Region '.$suffix]);
        $country = Country::query()->create([
            'region_id' => $region->id,
            'name' => 'Workflow Country '.$suffix,
            'iso_code' => $this->unusedIsoCode(),
        ]);
        $state = StateProvince::query()->create([
            'country_id' => $country->id,
            'name' => 'Workflow State '.$suffix,
        ]);
        $city = City::query()->create([
            'state_id' => $state->id,
            'country_id' => $country->id,
            'name' => 'Workflow City '.$suffix,
            'latitude' => 39.95,
            'longitude' => -75.16,
        ]);

        return [
            'region_id' => $region->id,
            'country_id' => $country->id,
            'state_id' => $state->id,
            'city_id' => $city->id,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, Product>
     */
    private function products(int $count)
    {
        return collect(range(1, $count))->map(function (int $index) {
            return Product::query()->create([
                'model' => 'Workflow Product '.$index.' '.uniqid(),
                'psm_code' => 'PSM-FLOW-'.uniqid(),
                'is_verified' => 1,
            ]);
        });
    }

    private function reminderJob(string $status, ?string $unpackDate, ?Carbon $completedAt, string $email, bool $emailIsRenter = false): SupplyJob
    {
        $provider = Company::query()->create([
            'name' => 'Reminder Provider '.uniqid(),
            'account_type' => 'provider',
        ]);
        $providerUser = User::query()->create([
            'account_type' => 'provider',
            'username' => 'rem_provider_'.uniqid(),
            'email' => $emailIsRenter ? 'provider.'.uniqid().'@example.com' : $email,
            'password' => 'password',
            'company_id' => $provider->id,
            'role' => 'user',
            'email_verified' => 1,
            'is_company_default_contact' => 1,
        ]);
        UserProfile::query()->create([
            'user_id' => $providerUser->id,
            'first_name' => 'Reminder',
            'last_name' => 'Provider',
            'full_name' => 'Reminder Provider',
            'email' => $providerUser->email,
        ]);
        $provider->default_contact_id = $providerUser->id;
        $provider->save();

        $renter = User::query()->create([
            'account_type' => 'user',
            'username' => 'rem_renter_'.uniqid(),
            'email' => $emailIsRenter ? $email : 'renter.'.uniqid().'@example.com',
            'password' => 'password',
            'role' => 'user',
            'email_verified' => 1,
        ]);
        UserProfile::query()->create([
            'user_id' => $renter->id,
            'first_name' => 'Reminder',
            'last_name' => 'Renter',
            'full_name' => 'Reminder Renter',
            'email' => $renter->email,
        ]);
        $rental = RentalJob::query()->create([
            'user_id' => $renter->id,
            'name' => 'Reminder Rental '.uniqid(),
            'from_date' => Carbon::today()->addDays(20)->toDateString(),
            'to_date' => Carbon::today()->addDays(22)->toDateString(),
            'status' => 'accepted',
        ]);

        return SupplyJob::query()->create([
            'rental_job_id' => $rental->id,
            'provider_id' => $provider->id,
            'status' => $status,
            'unpacking_date' => $unpackDate,
            'completed_at' => $completedAt,
        ]);
    }

    private function assertEmailTemplateSent(string $email, string $template): void
    {
        $log = EmailLog::query()
            ->where('to_email', $email)
            ->where('payload_snapshot->template', $template)
            ->latest('id')
            ->first();
        $this->assertNotNull($log, 'Expected '.$template.' email log for '.$email);
        $this->assertContains($log->status, [EmailLog::STATUS_SENT, EmailLog::STATUS_PENDING]);
    }

    private function latestRun(string $command): ScheduledTaskRun
    {
        $run = ScheduledTaskRun::query()->where('command', $command)->orderByDesc('id')->first();
        $this->assertNotNull($run, 'Expected a scheduled task run for '.$command);

        return $run;
    }

    private function failOnSecondSend(): void
    {
        $inner = Mail::mailer()->getSymfonyTransport();
        Mail::mailer()->setSymfonyTransport(new class($inner) implements TransportInterface
        {
            private int $calls = 0;

            public function __construct(private TransportInterface $inner) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->calls++;
                if ($this->calls >= 2) {
                    throw new TransportException('SMTP rejected the follow-up reminder');
                }

                return $this->inner->send($message, $envelope);
            }

            public function __toString(): string
            {
                return 'fail-second';
            }
        });
    }

    private function failTransportFor(string $address): void
    {
        $inner = Mail::mailer()->getSymfonyTransport();
        Mail::mailer()->setSymfonyTransport(new class($inner, $address) implements TransportInterface
        {
            public function __construct(private TransportInterface $inner, private string $address) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $envelope ??= Envelope::create($message);
                foreach ($envelope->getRecipients() as $recipient) {
                    if (strcasecmp($recipient->getAddress(), $this->address) === 0) {
                        throw new TransportException('SMTP rejected '.$this->address);
                    }
                }

                return $this->inner->send($message, $envelope);
            }

            public function __toString(): string
            {
                return 'selective-fail';
            }
        });
    }

}
