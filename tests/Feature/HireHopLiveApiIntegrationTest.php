<?php

namespace Tests\Feature;

use App\Exceptions\HireHopApiException;
use App\Models\CompanyIntegration;
use App\Services\HireHopService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Opt-in live HireHop API verification.
 *
 * Skipped unless HIREHOP_LIVE_API=1. Do not enable that flag in CI.
 *
 * Example (PowerShell):
 *   $env:HIREHOP_LIVE_API='1'
 *   $env:HIREHOP_LIVE_DB_DATABASE='prosubrentalmarketplace'
 *   $env:HIREHOP_LIVE_COMPANY_ID='603'
 *   $env:HIREHOP_LIVE_JOB_ID='7'
 *   php artisan test --group=hirehop-live
 */
#[Group('hirehop-live')]
class HireHopLiveApiIntegrationTest extends TestCase
{
    private const STOCK_TITLE = 'PSM API Integration Test - Sound Bars';

    private const NOTE_PRIVATE = 'PSM API Integration Test: Private message note created successfully.';

    private const NOTE_OFFER = 'PSM API Integration Test: Offer requirements note created successfully.';

    private HireHopService $api;

    private int $jobId;

    private int $companyId;

    private array $report = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->liveApiEnabled()) {
            $this->markTestSkipped(
                'Live HireHop API test is opt-in. Set HIREHOP_LIVE_API=1 (and use --group=hirehop-live).'
            );
        }

        $appEnv = (string) config('app.env');
        if (in_array($appEnv, ['production', 'prod'], true)) {
            $this->markTestSkipped('Refusing to run live HireHop API tests against APP_ENV='.$appEnv);
        }

        // PHPUnit defaults to psmadmin_testing; live credentials live in the app DB.
        $liveDb = (string) (getenv('HIREHOP_LIVE_DB_DATABASE')
            ?: env('HIREHOP_LIVE_DB_DATABASE', 'prosubrentalmarketplace'));
        config([
            'database.connections.mysql.database' => $liveDb,
            'hirehop.list_cache_seconds' => 0,
            'hirehop.retry_delay_ms' => 0,
            'hirehop.retry_max_delay_ms' => 0,
            'hirehop.max_retries' => 3,
            'hirehop.max_requests_per_minute' => 1000,
            'hirehop.max_requests_per_second' => 1000,
            'hirehop.rate_wait_timeout_seconds' => 90,
            'hirehop.timeout' => 30,
        ]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        $this->companyId = (int) (getenv('HIREHOP_LIVE_COMPANY_ID')
            ?: env('HIREHOP_LIVE_COMPANY_ID', 603));
        $this->jobId = (int) (getenv('HIREHOP_LIVE_JOB_ID')
            ?: env('HIREHOP_LIVE_JOB_ID', 7));

        if ($this->companyId < 1 || $this->jobId < 1) {
            $this->markTestSkipped('HIREHOP_LIVE_COMPANY_ID and HIREHOP_LIVE_JOB_ID must be positive integers.');
        }

        if (!Schema::hasTable('company_integrations')) {
            $this->markTestSkipped('company_integrations table missing in live DB '.$liveDb);
        }

        $integration = CompanyIntegration::query()
            ->where('company_id', $this->companyId)
            ->where('integration_type', 'hirehop')
            ->first();

        if (!$integration || !$integration->isConnected()) {
            $this->markTestSkipped(
                'No connected HireHop integration for company_id='.$this->companyId.' in DB '.$liveDb
            );
        }

        try {
            $this->api = HireHopService::forCompany($this->companyId);
        } catch (HireHopApiException $e) {
            $this->markTestSkipped('Unable to build HireHop client: '.$e->getMessage());
        }

        $this->report = [
            'environment' => $appEnv,
            'database' => $liveDb,
            'psm_company_id' => $this->companyId,
            'hirehop_job_id' => $this->jobId,
            'hirehop_base_url' => $this->api->baseUrlForLogging(),
        ];
    }

    public function test_live_stock_create_attach_to_job_7_and_create_notes(): void
    {
        // 0) Identify account — refuse if get_user_info fails.
        $account = $this->fetchAccountIdentity();
        $this->report['hirehop_account'] = $account;
        $this->assertNotSame('', (string) ($account['name'] ?? ''));

        // 1) Create (or reuse) hire stock via JSON stock/save.php.
        [$stockId, $stockCreated] = $this->createOrReuseTestStock();
        $this->report['stock_id'] = $stockId;
        $this->report['stock_created'] = $stockCreated;
        $this->assertNotSame('0', $stockId);
        $this->assertMatchesRegularExpression('/^\d+$/', $stockId);

        // Read-back stock by ID when possible.
        $found = $this->api->findRentalProduct($stockId);
        $this->report['stock_readback'] = $found !== null
            ? [
                'hirehop_stock_id' => $found['hirehop_stock_id'] ?? null,
                'title' => $found['name'] ?? ($found['title'] ?? null),
                'part_number' => $found['part_number'] ?? null,
            ]
            : null;
        if ($found !== null) {
            $this->assertSame($stockId, (string) ($found['hirehop_stock_id'] ?? ''));
        }

        // 2) Attach only the new hire line to existing job 7.
        // Documented save_job "items" are "items to add" (append). Existing rental
        // sync already uses this path successfully. We send a single b{id} key only.
        $attach = $this->api->addHireItems((string) $this->jobId, [$stockId => 1]);
        $this->assertIsArray($attach);
        $this->assertArrayNotHasKey('error', $attach);
        $this->report['attach_response_keys'] = array_keys($attach);
        $this->report['attach_job_id'] = (string) ($attach['ID'] ?? ($attach['id'] ?? $this->jobId));

        // 3) Create two job notes (type=1 Job).
        $private = $this->api->createJobNote((string) $this->jobId, self::NOTE_PRIVATE);
        $offer = $this->api->createJobNote((string) $this->jobId, self::NOTE_OFFER);
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $private['note_id']);
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $offer['note_id']);
        $this->assertNotSame('0', (string) $private['note_id']);
        $this->assertNotSame('0', (string) $offer['note_id']);
        $this->report['private_note_id'] = (string) $private['note_id'];
        $this->report['offer_note_id'] = (string) $offer['note_id'];

        // 4) Read-back notes via notes_list.php.
        $notes = $this->api->listNotes((string) $this->jobId, 1, 1, 100);
        $noteIds = array_map(static fn (array $n) => (string) $n['id'], $notes['notes']);
        $noteBodies = array_map(static fn (array $n) => (string) ($n['note'] ?? ''), $notes['notes']);
        $this->report['notes_list_count'] = count($notes['notes']);
        $this->report['notes_list_contains_private_id'] = in_array((string) $private['note_id'], $noteIds, true);
        $this->report['notes_list_contains_offer_id'] = in_array((string) $offer['note_id'], $noteIds, true);

        $this->assertTrue(
            in_array((string) $private['note_id'], $noteIds, true)
            || $this->noteBodiesContain($noteBodies, 'Private message note created successfully'),
            'Private message note was not found in notes_list for job '.$this->jobId
        );
        $this->assertTrue(
            in_array((string) $offer['note_id'], $noteIds, true)
            || $this->noteBodiesContain($noteBodies, 'Offer requirements note created successfully'),
            'Offer requirements note was not found in notes_list for job '.$this->jobId
        );

        // 5) Optional job_data read-back (equipment confirmation may be limited).
        try {
            $jobData = $this->api->getJobData((string) $this->jobId);
            $this->assertArrayNotHasKey('error', $jobData);
            $this->report['job_data_id'] = (string) ($jobData['ID'] ?? ($jobData['id'] ?? ''));
            $this->report['job_data_notes_count'] = $jobData['NOTES'] ?? null;
            if ($this->report['job_data_id'] !== '') {
                $this->assertSame((string) $this->jobId, $this->report['job_data_id']);
            }
        } catch (HireHopApiException $e) {
            $this->report['job_data_error'] = $e->getMessage();
        }

        // Transport assertions against the last recorded Http requests are not
        // available for real calls; instead assert service invariants used above.
        $this->assertSame(
            (string) config('hirehop.base_url', 'https://myhirehop.com'),
            rtrim($this->api->baseUrlForLogging(), '/')
        );

        fwrite(STDERR, PHP_EOL.'[hirehop-live] '.json_encode($this->report, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT).PHP_EOL);
    }

    /**
     * @return array{0: string, 1: bool} [stockId, created]
     */
    private function createOrReuseTestStock(): array
    {
        // Prefer reusing an existing catalogue item with the same TITLE to avoid duplicates.
        // HireHopService maps stock TITLE -> product "name".
        $existing = $this->api->listRentalProducts(1, 50, self::STOCK_TITLE);
        foreach ($existing['products'] as $product) {
            $title = trim((string) ($product['name'] ?? ($product['title'] ?? '')));
            $id = HireHopService::canonicalStockId($product['hirehop_stock_id'] ?? null);
            if ($id !== null && $id !== '0' && strcasecmp($title, self::STOCK_TITLE) === 0) {
                $this->report['stock_part_number'] = $product['part_number'] ?? null;
                $this->report['stock_reused_title'] = $title;

                return [$id, false];
            }
        }

        // Live stock/save requires a real HireHop CATEGORY_ID (error 3 without it).
        $categoryId = $this->resolveVerifiedRentalCategoryId();
        $this->report['stock_category_id'] = $categoryId;

        $partNumber = 'PSMTEST'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $created = $this->api->createHireStock([
            'ID' => 0,
            'TITLE' => self::STOCK_TITLE,
            'ALT_TITLE' => 'PSM Test Bars',
            'IMAGE_ID' => 0,
            'PART_NUMBER' => $partNumber,
            'DESCRIPTION' => 'Test equipment created through the PSM HireHop API integration test.',
            'NO_SHORTFALL' => 0,
            'EXCLUDE_FROM_WEBSHOP' => 0,
            'MARKETING_ID' => 0,
            'MARKETING_PRICE' => 1,
            'VAT_RATE' => 0,
            'MAX_DISCOUNT' => 100,
            'REPLACE_COST' => 0,
            'COST_PRICE' => 0,
            'WEIGHT' => 15,
            'WIDTH' => 15,
            'LENGTH' => 12,
            'HEIGHT' => 15,
            'VOLUME' => 270,
            'COUNTRY_ORIGIN' => 'USA',
            'STATUS' => 0,
            'CATEGORY_ID' => (int) $categoryId,
        ]);

        $stockId = HireHopService::canonicalStockId($created['stock_id'] ?? null);
        if ($stockId === null || $stockId === '0') {
            $this->fail('HireHop stock create returned an invalid stock ID.');
        }

        $this->report['stock_part_number'] = $partNumber;
        $this->report['stock_create_payload_keys'] = array_keys($created['payload'] ?? []);

        return [$stockId, true];
    }

    /**
     * @return array{name: ?string, email: ?string, company_id: ?string, id: ?string}
     */
    private function fetchAccountIdentity(): array
    {
        $base = rtrim($this->api->baseUrlForLogging(), '/');
        $integration = CompanyIntegration::query()
            ->where('company_id', $this->companyId)
            ->where('integration_type', 'hirehop')
            ->firstOrFail();
        $token = (string) $integration->api_key;

        $response = Http::timeout(30)
            ->withHeaders([
                'X-TOKEN' => $token,
                'Accept' => 'application/json',
            ])
            ->get($base.'/php_functions/get_user_info.php');

        $this->assertSame(200, $response->status(), 'get_user_info HTTP status');
        $payload = $response->json();
        $this->assertIsArray($payload, 'get_user_info JSON');
        $this->assertArrayNotHasKey('error', $payload, 'get_user_info must not return error');

        return [
            'name' => isset($payload['NAME']) ? (string) $payload['NAME'] : (isset($payload['name']) ? (string) $payload['name'] : null),
            'email' => isset($payload['EMAIL']) ? (string) $payload['EMAIL'] : (isset($payload['email']) ? (string) $payload['email'] : null),
            'company_id' => isset($payload['COMPANY_ID']) ? (string) $payload['COMPANY_ID'] : null,
            'id' => isset($payload['ID']) ? (string) $payload['ID'] : null,
        ];
    }

    /**
     * Pick a verified HireHop rental (IS_STOCK) category for stock create.
     * Prefers "Speakers" for Sound Bars test equipment when present.
     */
    private function resolveVerifiedRentalCategoryId(): string
    {
        $listed = $this->api->listCategories();
        $rental = array_values(array_filter(
            $listed['categories'],
            static fn (array $c): bool => $c['is_stock'] === true
        ));
        $this->assertNotEmpty($rental, 'HireHop account has no IS_STOCK categories for stock create');

        foreach ($rental as $category) {
            if (strcasecmp((string) $category['name'], 'Speakers') === 0) {
                $this->report['stock_category_name'] = $category['name'];

                return (string) $category['id'];
            }
        }

        $this->report['stock_category_name'] = (string) ($rental[0]['name'] ?? '');

        return (string) $rental[0]['id'];
    }

    /**
     * @param  list<string>  $bodies
     */
    private function noteBodiesContain(array $bodies, string $needle): bool
    {
        foreach ($bodies as $body) {
            if (str_contains(html_entity_decode(strip_tags($body)), $needle)) {
                return true;
            }
        }

        return false;
    }

    private function liveApiEnabled(): bool
    {
        $flag = getenv('HIREHOP_LIVE_API');
        if ($flag === false || $flag === '') {
            $flag = (string) env('HIREHOP_LIVE_API', '');
        }

        return $flag === '1' || strcasecmp((string) $flag, 'true') === 0;
    }
}
