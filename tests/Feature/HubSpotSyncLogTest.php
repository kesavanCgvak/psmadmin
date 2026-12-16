<?php

namespace Tests\Feature;

use App\Jobs\SyncUserToHubSpot;
use App\Models\Company;
use App\Models\HubSpotSyncLog;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\HubSpotService;
use App\Services\HubSpotSyncLogger;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class HubSpotSyncLogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hubspot_sync_logs')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_15_180000_create_monitoring_tables.php',
                '--force' => true,
            ]);
        }

        // The testing database may already have this migration recorded without the columns.
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'hubspot_contact_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('hubspot_contact_id')->nullable();
                $table->string('hubspot_sync_status', 32)->nullable();
                $table->timestamp('hubspot_synced_at')->nullable();
                $table->text('hubspot_sync_error')->nullable();
            });
        }

        config([
            'hubspot.access_token' => 'pat-test-secret-value',
            'hubspot.base_url' => 'https://api.hubapi.com',
            'hubspot.timeout' => 2,
            'hubspot.connect_timeout' => 1,
            'hubspot.properties.email' => 'email',
            'hubspot.properties.phone' => 'phone',
            'hubspot.properties.user_type' => 'contact_type',
            'hubspot.properties.firstname' => 'firstname',
            'hubspot.properties.lastname' => 'lastname',
            'hubspot.legal_basis.property' => 'hs_legal_basis',
            'hubspot.legal_basis.value' => 'Legitimate interest – existing customer',
        ]);
        Http::preventStrayRequests();
    }

    public function test_search_and_create_are_logged_for_a_new_contact(): void
    {
        $user = $this->makeVerifiedUser('created.contact@example.com');
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response(['total' => 0, 'results' => []], 200);
            }

            return Http::response(['id' => '441'], 201);
        });

        (new SyncUserToHubSpot($user->id, 'corr-create'))->handle(app(HubSpotService::class));

        $this->assertDatabaseHas('hubspot_sync_logs', [
            'correlation_id' => 'corr-create',
            'operation' => 'search',
            'status' => 'success',
            'user_id' => $user->id,
        ]);
        $created = HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-create')
            ->where('operation', 'create')
            ->where('status', 'success')
            ->first();
        $this->assertNotNull($created);
        $this->assertSame('441', $created->hubspot_contact_id);
        $this->assertSame(201, $created->http_status);
        $this->assertNotNull($created->duration_ms);
        $this->assertDatabaseHas('hubspot_sync_logs', [
            'correlation_id' => 'corr-create',
            'operation' => 'upsert',
            'status' => 'success',
            'hubspot_contact_id' => '441',
        ]);
        $this->assertStringNotContainsString('pat-test-secret-value', (string) $created->error_message);
    }

    public function test_search_hit_and_update_are_logged_when_the_contact_exists(): void
    {
        $user = $this->makeVerifiedUser('existing.contact@example.com');
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response(['total' => 1, 'results' => [['id' => '321']]], 200);
            }

            return Http::response(['id' => '321'], 200);
        });

        (new SyncUserToHubSpot($user->id, 'corr-update'))->handle(app(HubSpotService::class));

        $search = HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-update')
            ->where('operation', 'search')
            ->where('status', 'success')
            ->first();
        $this->assertNotNull($search);
        $this->assertSame('321', $search->hubspot_contact_id);
        $this->assertDatabaseHas('hubspot_sync_logs', [
            'correlation_id' => 'corr-update',
            'operation' => 'update',
            'status' => 'success',
            'http_status' => 200,
            'hubspot_contact_id' => '321',
        ]);
        $this->assertDatabaseMissing('hubspot_sync_logs', [
            'correlation_id' => 'corr-update',
            'operation' => 'create',
        ]);
    }

    public function test_api_failure_and_retry_are_logged_without_a_second_request_row(): void
    {
        $user = $this->makeVerifiedUser('retry.contact@example.com');
        app(HubSpotSyncLogger::class)->requested($user, 'corr-retry');
        app(HubSpotSyncLogger::class)->requested($user, 'corr-retry');

        Http::fake(fn () => Http::response(['message' => 'still down pat-test-secret-value'], 500));

        $first = new SyncUserToHubSpot($user->id, 'corr-retry');
        $first->withFakeQueueInteractions();
        $first->handle(app(HubSpotService::class));

        $second = new SyncUserToHubSpot($user->id, 'corr-retry');
        $second->withFakeQueueInteractions();
        $second->handle(app(HubSpotService::class));

        $this->assertSame(1, HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-retry')
            ->where('status', 'requested')
            ->count());
        $this->assertSame(1, HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-retry')
            ->where('status', 'started')
            ->where('retry_attempt', 1)
            ->count());
        $failedSearch = HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-retry')
            ->where('operation', 'search')
            ->where('status', 'failed')
            ->first();
        $this->assertNotNull($failedSearch);
        $this->assertSame(500, $failedSearch->http_status);
        $this->assertStringNotContainsString('pat-test-secret-value', (string) $failedSearch->error_message);
        $this->assertStringContainsString('[redacted]', (string) $failedSearch->error_message);
        $this->assertGreaterThanOrEqual(1, HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-retry')
            ->where('status', 'retrying')
            ->count());
        $this->assertSame('retrying', $user->fresh()->hubspot_sync_status);
    }

    public function test_final_failure_is_logged_once_when_the_queue_hook_runs_after_the_job(): void
    {
        $user = $this->makeVerifiedUser('final.fail@example.com');
        Http::fake(fn () => Http::response(['message' => 'still down'], 500));

        $job = new SyncUserToHubSpot($user->id, 'corr-final');
        $job->tries = 1;
        $job->withFakeQueueInteractions();
        $job->handle(app(HubSpotService::class));
        $job->failed(new RuntimeException('queue gave up'));

        $this->assertSame('failed', $user->fresh()->hubspot_sync_status);
        $this->assertSame(1, HubSpotSyncLog::query()
            ->where('correlation_id', 'corr-final')
            ->where('operation', 'upsert')
            ->where('status', 'failed')
            ->count());
        $this->assertDatabaseHas('hubspot_sync_logs', [
            'correlation_id' => 'corr-final',
            'operation' => 'search',
            'status' => 'failed',
            'http_status' => 500,
        ]);
    }

    public function test_logging_failures_do_not_stop_synchronization(): void
    {
        $user = $this->makeVerifiedUser('isolated.contact@example.com');
        $this->app->bind(HubSpotSyncLogger::class, function () {
            return new class extends HubSpotSyncLogger
            {
                public function record(array $attributes): void
                {
                    throw new RuntimeException('log store unavailable');
                }
            };
        });

        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response(['total' => 0, 'results' => []], 200);
            }

            return Http::response(['id' => '900'], 201);
        });

        (new SyncUserToHubSpot($user->id, 'corr-isolated'))->handle(app(HubSpotService::class));

        $user->refresh();
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertSame('900', $user->hubspot_contact_id);
    }

    private function makeVerifiedUser(string $email): User
    {
        $company = Company::query()->create([
            'name' => 'ILC '.uniqid(),
            'account_type' => 'Provider',
        ]);

        $user = User::query()->create([
            'account_type' => 'provider',
            'username' => 'hs_'.uniqid(),
            'email' => $email,
            'password' => 'password',
            'company_id' => $company->id,
            'email_verified' => 1,
        ]);

        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Samantha',
            'last_name' => 'Falbe',
            'full_name' => 'Samantha Falbe',
            'email' => $email,
            'mobile' => '5551112222',
        ]);

        return $user->fresh(['profile', 'company']);
    }
}
