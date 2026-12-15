<?php

namespace Tests\Feature;

use App\Jobs\SyncUserToHubSpot;
use App\Models\Company;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\HubSpotService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HubSpotContactSyncTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logs[] = [
                'level' => $event->level,
                'message' => $event->message,
                'context' => $event->context,
            ];
        });
    }

    public function test_provider_verification_creates_a_hubspot_contact_and_stores_its_id(): void
    {
        $user = $this->makeUser('provider', 'samantha.provider@example.com');
        $this->fakeNewContact('441');

        $response = $this->postJson('/api/auth/verify-account', ['token' => $user->token]);

        $response->assertOk()->assertJson([
            'success' => true,
            'message' => 'Your email has been successfully verified. You can now login.',
        ]);

        $user->refresh();
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertNull($user->token);
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertSame('441', $user->hubspot_contact_id);
        $this->assertNotNull($user->hubspot_synced_at);
        $this->assertNull($user->hubspot_sync_error);

        $create = $this->createRequests();
        $this->assertCount(1, $create);
        $this->assertSame('Provider', $create[0]->data()['properties']['contact_type']);
        $this->assertSame('Samantha', $create[0]->data()['properties']['firstname']);
        $this->assertSame('Falbe', $create[0]->data()['properties']['lastname']);
        $this->assertSame('samantha.provider@example.com', $create[0]->data()['properties']['email']);
        $this->assertSame('5551112222', $create[0]->data()['properties']['phone']);
        $this->assertSame(
            'Legitimate interest – existing customer',
            $create[0]->data()['properties']['hs_legal_basis']
        );

        $this->assertLoggedMessage('HubSpot contact creation requested.');
        $this->assertLoggedMessage('HubSpot API request initiated.');
        $this->assertLoggedMessage('HubSpot API request completed.');
        $created = $this->logWhere('HubSpot contact successfully created.');
        $this->assertSame($user->id, $created['context']['user_id']);
        $this->assertSame($user->company_id, $created['context']['company_id']);
        $this->assertSame('samantha.provider@example.com', $created['context']['email']);
        $this->assertSame('441', $created['context']['hubspot_contact_id']);
        $this->assertNotEmpty($created['context']['correlation_id']);
        $this->assertArrayHasKey('duration_ms', $created['context']);
        $this->assertLogsDoNotContainSecrets();

        Http::fake(function (Request $request) {
            $this->assertSame('PATCH', $request->method());

            return Http::response(['id' => '441'], 200);
        });
        $this->logs = [];

        $again = new SyncUserToHubSpot($user->id, 'corr-repeat-provider');
        $again->handle(app(HubSpotService::class));

        $user->refresh();
        $this->assertSame('441', $user->hubspot_contact_id);
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertLoggedMessage('Existing contact found and updated/reused.');
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_user_verification_maps_the_user_account_type(): void
    {
        $user = $this->makeUser('user', 'samantha.user@example.com');
        $this->fakeNewContact('442');

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])->assertOk();

        $create = $this->createRequests();
        $this->assertCount(1, $create);
        $this->assertSame('User', $create[0]->data()['properties']['contact_type']);
        $this->assertSame('synced', $user->fresh()->hubspot_sync_status);
        $this->assertSame('442', $user->fresh()->hubspot_contact_id);
    }

    public function test_existing_hubspot_contact_is_updated_instead_of_created(): void
    {
        $user = $this->makeUser('provider', 'existing.contact@example.com');
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response([
                    'total' => 1,
                    'results' => [['id' => '321']],
                ], 200);
            }

            $this->assertSame('PATCH', $request->method());
            $this->assertStringContainsString('/contacts/321', $path);

            return Http::response(['id' => '321'], 200);
        });

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])->assertOk();

        $user->refresh();
        $this->assertSame('321', $user->hubspot_contact_id);
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertLoggedMessage('Existing contact found and updated/reused.');
        $this->assertFalse(collect($this->logs)->contains(
            fn (array $log): bool => $log['message'] === 'HubSpot contact successfully created.'
        ));
    }

    public function test_duplicate_create_conflict_reuses_the_existing_contact_id(): void
    {
        $user = $this->makeUser('provider', 'conflict.contact@example.com');
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response(['total' => 0, 'results' => []], 200);
            }
            if ($request->method() === 'POST') {
                return Http::response([
                    'message' => 'Contact already exists. Existing ID: 555',
                    'category' => 'CONFLICT',
                ], 409);
            }

            return Http::response(['id' => '555'], 200);
        });

        $user->forceFill(['email_verified' => 1, 'token' => null])->save();

        (new SyncUserToHubSpot($user->id, 'corr-conflict'))->handle(app(HubSpotService::class));

        $user->refresh();
        $this->assertSame('555', $user->hubspot_contact_id);
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertLoggedMessage('Existing contact found and updated/reused.');
    }

    public function test_invalid_access_token_is_recorded_and_does_not_block_verification(): void
    {
        $user = $this->makeUser('provider', 'invalid.token@example.com');
        Http::fake(function () {
            return Http::response([
                'message' => 'Authentication failed for pat-test-secret-value',
                'category' => 'INVALID_AUTHENTICATION',
            ], 401);
        });

        $response = $this->postJson('/api/auth/verify-account', ['token' => $user->token]);

        $response->assertOk()->assertJsonPath('success', true);
        $user->refresh();
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertSame('failed', $user->hubspot_sync_status);
        $this->assertNull($user->hubspot_contact_id);
        $this->assertStringNotContainsString('pat-test-secret-value', (string) $user->hubspot_sync_error);
        $this->assertStringContainsString('[redacted]', (string) $user->hubspot_sync_error);
        $this->assertLoggedMessage('HubSpot API request failed.');
        $failed = $this->logWhere('HubSpot API request failed.');
        $this->assertSame(401, $failed['context']['status']);
        $this->assertFalse(collect($this->logs)->contains(
            fn (array $log): bool => $log['message'] === 'HubSpot synchronization requires retry.'
        ));
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_timeout_requires_retry_and_verification_still_succeeds(): void
    {
        $user = $this->makeUser('provider', 'timeout.contact@example.com');
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $user->refresh();
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertSame('retrying', $user->hubspot_sync_status);
        $this->assertNull($user->hubspot_contact_id);
        $retry = $this->logWhere('HubSpot synchronization requires retry.');
        $this->assertSame(0, $retry['context']['status']);
        $this->assertSame(1, $retry['context']['retry_attempt']);
        $this->assertArrayHasKey('duration_ms', $retry['context']);
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_rate_limit_requires_retry_without_failing_verification(): void
    {
        $user = $this->makeUser('provider', 'ratelimit.contact@example.com');
        Http::fake(fn () => Http::response(['message' => 'rate limit'], 429));

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])->assertOk();

        $this->assertSame('retrying', $user->fresh()->hubspot_sync_status);
        $retry = $this->logWhere('HubSpot synchronization requires retry.');
        $this->assertSame(429, $retry['context']['status']);
        $this->assertSame($user->id, $retry['context']['user_id']);
        $this->assertSame($user->company_id, $retry['context']['company_id']);
        $this->assertSame('ratelimit.contact@example.com', $retry['context']['email']);
    }

    public function test_server_error_requires_retry_without_failing_verification(): void
    {
        $user = $this->makeUser('user', 'server.error@example.com');
        Http::fake(fn () => Http::response(['message' => 'upstream failed'], 503));

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])->assertOk();

        $user->refresh();
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertSame('retrying', $user->hubspot_sync_status);
        $this->assertSame(503, $this->logWhere('HubSpot synchronization requires retry.')['context']['status']);
    }

    public function test_repeated_verification_does_not_create_another_contact(): void
    {
        $user = $this->makeUser('provider', 'repeat.verify@example.com');
        $this->fakeNewContact('777');

        $this->postJson('/api/auth/verify-account', ['token' => 'repeat-token'])->assertOk();
        $this->postJson('/api/auth/verify-account', ['token' => 'repeat-token'])
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->assertCount(1, $this->createRequests());
        $this->assertSame('777', $user->fresh()->hubspot_contact_id);

        $alreadyVerified = $this->makeUser('provider', 'already.verified@example.com');
        $alreadyVerified->forceFill([
            'email_verified' => 1,
            'token' => 'still-present-token',
            'hubspot_contact_id' => '777',
            'hubspot_sync_status' => 'synced',
        ])->save();
        $this->logs = [];

        $this->postJson('/api/auth/verify-account', ['token' => 'still-present-token'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Email already verified.');

        $this->assertCount(1, $this->createRequests());
        $this->assertFalse(collect($this->logs)->contains(
            fn (array $log): bool => $log['message'] === 'HubSpot contact creation requested.'
        ));
    }

    public function test_retry_after_a_server_error_creates_one_contact(): void
    {
        $user = $this->makeUser('provider', 'retry.later@example.com');
        $user->forceFill(['email_verified' => 1, 'token' => null])->save();
        $searches = 0;

        Http::fake(function (Request $request) use (&$searches) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                $searches++;
                if ($searches === 1) {
                    return Http::response(['message' => 'upstream failed'], 500);
                }

                return Http::response(['total' => 0, 'results' => []], 200);
            }

            return Http::response(['id' => '888'], 201);
        });

        $first = new SyncUserToHubSpot($user->id, 'corr-retry');
        $first->withFakeQueueInteractions();
        $first->handle(app(HubSpotService::class));
        $first->assertReleased(30);

        $user->refresh();
        $this->assertSame('retrying', $user->hubspot_sync_status);
        $this->assertNull($user->hubspot_contact_id);
        $this->assertLoggedMessage('HubSpot synchronization requires retry.');

        $second = new SyncUserToHubSpot($user->id, 'corr-retry');
        $second->handle(app(HubSpotService::class));

        $user->refresh();
        $this->assertSame('synced', $user->hubspot_sync_status);
        $this->assertSame('888', $user->hubspot_contact_id);
        $this->assertCount(1, $this->createRequests());
    }

    public function test_final_retry_records_a_failure_without_releasing_again(): void
    {
        $user = $this->makeUser('provider', 'retries.exhausted@example.com');
        $user->forceFill(['email_verified' => 1, 'token' => null])->save();
        Http::fake(fn () => Http::response(['message' => 'still down'], 500));

        $job = new SyncUserToHubSpot($user->id, 'corr-exhausted');
        $job->tries = 1;
        $job->withFakeQueueInteractions();
        $job->handle(app(HubSpotService::class));

        $queueJob = (new \ReflectionProperty($job, 'job'))->getValue($job);
        $this->assertFalse($queueJob->isReleased());
        $user->refresh();
        $this->assertSame('failed', $user->hubspot_sync_status);
        $this->assertStringContainsString('still down', (string) $user->hubspot_sync_error);
        $this->assertLoggedMessage('HubSpot API request failed.');
    }

    public function test_verification_succeeds_when_hubspot_is_not_configured(): void
    {
        config(['hubspot.access_token' => null]);
        $user = $this->makeUser('provider', 'not.configured@example.com');

        $this->postJson('/api/auth/verify-account', ['token' => $user->token])->assertOk();

        Http::assertNothingSent();
        $user->refresh();
        $this->assertSame(1, (int) $user->email_verified);
        $this->assertSame('failed', $user->hubspot_sync_status);
        $this->assertLoggedMessage('HubSpot API request failed.');
    }

    public function test_sanitize_removes_access_tokens(): void
    {
        $sanitized = HubSpotService::sanitize('Authorization: Bearer pat-test-secret-value failed');

        $this->assertStringNotContainsString('pat-test-secret-value', $sanitized);
        $this->assertStringNotContainsString('Bearer pat-', $sanitized);
        $this->assertStringContainsString('[redacted]', $sanitized);
    }

    private function makeUser(string $accountType, string $email): User
    {
        $company = Company::create([
            'name' => 'ILC '.uniqid(),
            'account_type' => ucfirst($accountType),
        ]);

        $user = User::create([
            'account_type' => $accountType,
            'username' => 'hs_'.uniqid(),
            'email' => $email,
            'password' => 'password',
            'company_id' => $company->id,
            'email_verified' => 0,
            'token' => $accountType === 'provider' && str_contains($email, 'repeat.verify')
                ? 'repeat-token'
                : 'token-'.uniqid(),
            'role' => 'admin',
            'is_admin' => 1,
        ]);

        UserProfile::create([
            'user_id' => $user->id,
            'first_name' => 'Samantha',
            'last_name' => 'Falbe',
            'full_name' => 'Samantha Falbe',
            'email' => $email,
            'mobile' => '5551112222',
        ]);

        return $user->fresh(['profile', 'company']);
    }

    private function fakeNewContact(string $contactId): void
    {
        Http::fake(function (Request $request) use ($contactId) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (str_ends_with($path, '/search')) {
                return Http::response(['total' => 0, 'results' => []], 200);
            }

            return Http::response(['id' => $contactId], 201);
        });
    }

    /**
     * @return list<Request>
     */
    private function createRequests(): array
    {
        return Http::recorded(fn (Request $request): bool => $this->isCreateRequest($request))
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    private function isCreateRequest(Request $request): bool
    {
        $path = rtrim(parse_url($request->url(), PHP_URL_PATH) ?: '', '/');

        return $request->method() === 'POST' && str_ends_with($path, '/crm/v3/objects/contacts');
    }

    private function assertLoggedMessage(string $message): void
    {
        $this->assertNotNull($this->logWhere($message), 'Expected log ['.$message.']');
    }

    /**
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function logWhere(string $message): array
    {
        foreach ($this->logs as $log) {
            if ($log['message'] === $message) {
                return $log;
            }
        }

        $this->fail('Log ['.$message.'] was not written. Saw: '.implode(' | ', array_column($this->logs, 'message')));
    }

    private function assertLogsDoNotContainSecrets(): void
    {
        $encoded = json_encode($this->logs);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('pat-test-secret-value', $encoded);
        $this->assertStringNotContainsString('Bearer ', $encoded);
    }
}
