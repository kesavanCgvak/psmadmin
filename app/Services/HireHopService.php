<?php

namespace App\Services;

use App\Exceptions\HireHopApiException;
use App\Models\CompanyIntegration;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HireHop API client for one company.
 *
 * Stock catalogue: GET /modules/stock/asset_assign_list.php (filter=rental).
 * The deprecated /modules/stock/list.php endpoint is not called. The documented
 * row id is MAIN_ID. Live responses identify the same row with ID, and MAIN_ID
 * wins when both are present.
 *
 * Rental-job sync uses only confirmed HireHop API Documentation endpoints:
 * contacts list/save, job_save, and save_job (items).
 */
class HireHopService
{
    private const DEFAULT_MAX_REQUESTS_PER_MINUTE = 60;

    private const DEFAULT_MAX_REQUESTS_PER_SECOND = 3;

    /**
     * Messages from https://myhirehop.com/lang/en-US.js. Unknown codes stay numeric.
     * 327 is the documented rate-limit code and is handled separately.
     *
     * @var array<int, string>
     */
    private const ERROR_MESSAGES = [
        0 => 'Database error, please contact the HireHop team to report this.',
        1 => 'Connection error, please try again.',
        2 => 'User not authorized to perform task.',
        3 => 'Missing parameters',
        9 => 'You are not logged in. Please login again.',
        321 => 'Note field empty',
    ];

    private string $token;

    private string $baseUrl;

    private string $listPath;

    private string $stockSavePath;

    private string $categoriesListPath;

    private string $categoriesSavePath;

    private int $categoriesHireDocType;

    private string $integrationCategoriesPath;

    /**
     * Optional HireHop Company Settings Integration Key (NOT the API token).
     * Used only for /api/integration/* endpoints. Never logged.
     */
    private string $integrationKey;

    /** @var array<string, mixed> */
    private array $settings;

    private string $contactsListPath;

    private string $contactsSavePath;

    private string $contactsAutocompletePath;

    private string $jobSaveContactPath;

    private string $jobSavePath;

    private string $notesSavePath;

    private string $notesListPath;

    private int $notesJobType;

    private string $jobDataPath;

    private string $saveJobPath;

    private int $timeout;

    public function __construct(private readonly int $companyId)
    {
        $integration = CompanyIntegration::query()
            ->where('company_id', $companyId)
            ->where('integration_type', 'hirehop')
            ->first();

        if (!$integration || !$integration->isConnected()) {
            throw new HireHopApiException(
                'HireHop integration is not configured for this company.',
                422,
                'NOT_CONFIGURED'
            );
        }

        $token = (string) $integration->api_key;
        if ($token === '' || preg_match('/[\r\n\0]/', $token) === 1) {
            throw new HireHopApiException(
                'The HireHop API token is invalid or no longer valid.',
                422,
                'INVALID_API_TOKEN'
            );
        }

        $baseUrl = rtrim((string) config('hirehop.base_url', ''), '/');
        if ($baseUrl === '') {
            throw new HireHopApiException('HireHop base URL is not configured.', 500, 'MISSING_BASE_URL');
        }

        $this->token = $token;
        $this->baseUrl = $baseUrl;
        $rawSettings = $integration->settings;
        if (is_string($rawSettings)) {
            $decoded = json_decode($rawSettings, true);
            $rawSettings = is_array($decoded) ? $decoded : [];
        }
        $this->settings = is_array($rawSettings) ? $rawSettings : [];
        $hirehopSettings = is_array($this->settings['hirehop'] ?? null)
            ? $this->settings['hirehop']
            : $this->settings;
        // Separate Company Settings Integration Key — never reuse api_key/token.
        // Prefer an encrypted column when storing this long-term; settings JSON is not encrypted.
        $this->integrationKey = trim((string) ($hirehopSettings['integration_key'] ?? ''));
        $this->listPath = $this->normalizePath(
            (string) config('hirehop.stock_list_path', '/modules/stock/asset_assign_list.php')
        );
        $this->stockSavePath = $this->normalizePath(
            (string) config('hirehop.stock_save_path', '/modules/stock/save.php')
        );
        $this->categoriesListPath = $this->normalizePath(
            (string) config('hirehop.categories_list_path', '/php_functions/categories_list.php')
        );
        $this->categoriesSavePath = $this->normalizePath(
            (string) config('hirehop.categories_save_path', '/php_functions/categories_save.php')
        );
        $this->categoriesHireDocType = max(0, (int) config('hirehop.categories_hire_doc_type', 2));
        $this->integrationCategoriesPath = $this->normalizePath(
            (string) config('hirehop.integration_categories_path', '/api/integration/get_categories.php')
        );
        $this->contactsListPath = $this->normalizePath(
            (string) config('hirehop.contacts_list_path', '/modules/contacts/list.php')
        );
        $this->contactsSavePath = $this->normalizePath(
            (string) config('hirehop.contacts_save_path', '/modules/contacts/save.php')
        );
        $this->contactsAutocompletePath = $this->normalizePath(
            (string) config('hirehop.contacts_autocomplete_path', '/modules/contacts/name_autocomplete.php')
        );
        $this->jobSaveContactPath = $this->normalizePath(
            (string) config('hirehop.job_save_contact_path', '/php_functions/job_save_contact.php')
        );
        $this->jobSavePath = $this->normalizePath(
            (string) config('hirehop.job_save_path', '/php_functions/job_save.php')
        );
        $this->notesSavePath = $this->normalizePath(
            (string) config('hirehop.notes_save_path', '/php_functions/notes_save.php')
        );
        $this->notesListPath = $this->normalizePath(
            (string) config('hirehop.notes_list_path', '/php_functions/notes_list.php')
        );
        $this->notesJobType = max(1, (int) config('hirehop.notes_job_type', 1));
        $this->jobDataPath = $this->normalizePath(
            (string) config('hirehop.job_data_path', '/api/job_data.php')
        );
        $this->saveJobPath = $this->normalizePath(
            (string) config('hirehop.save_job_path', '/api/save_job.php')
        );
        $timeout = (int) config('hirehop.timeout', 15);
        $this->timeout = $timeout > 0 ? $timeout : 15;
    }

    public static function forCompany(int $companyId): self
    {
        return new self($companyId);
    }

    public function companyId(): int
    {
        return $this->companyId;
    }

    public function baseUrlForLogging(): string
    {
        return $this->baseUrl;
    }

    /**
     * One page of rental products. Keyword search uses the documented pq_filter
     * shape with dataIndx TITLE, a field this endpoint returns.
     *
     * @return array{products: list<array<string, mixed>>, page: ?int, total_pages: ?int, total_records: ?int, rows: int}
     */
    public function listRentalProducts(int $page, int $rows, ?string $keyword): array
    {
        $page = max(1, $page);
        $min = max(1, (int) config('hirehop.list_rows_min', 20));
        $max = max($min, (int) config('hirehop.list_rows_max', 200));
        $rows = min($max, max($min, $rows));
        $keyword = trim((string) $keyword);
        $keyword = $keyword === '' ? null : $keyword;

        $cacheKey = $this->cacheKey('list', [$page, $rows, $keyword]);
        $cached = $this->cached($cacheKey);
        if (is_array($cached) && isset($cached['products']) && is_array($cached['products'])) {
            return $cached;
        }

        $query = [
            'filter' => 'rental',
            'del' => '0',
            'page' => $page,
            'rows' => $rows,
        ];
        if ($keyword !== null) {
            $query['pq_filter'] = $this->pqFilter('TITLE', $keyword);
        }

        $payload = $this->getStockList($query);
        $products = $this->productsFromPayload($payload);
        foreach ($products as $product) {
            $this->storeCache($this->cacheKey('item', [$product['hirehop_stock_id']]), $product);
        }

        $result = [
            'products' => $products,
            'page' => $this->optionalInt($payload['page'] ?? null),
            'total_pages' => $this->optionalInt($payload['total'] ?? null),
            'total_records' => $this->optionalInt($payload['totalRecords'] ?? null),
            'rows' => $rows,
        ];
        $this->storeCache($cacheKey, $result);

        return $result;
    }

    /**
     * One rental product by its stock id. Returns null when that id is not in
     * the filtered page. Does not walk the catalogue.
     *
     * asset_assign_list documents MAIN_ID and does not list the pq_filter
     * indexes it accepts. The documented filter is tried first. Live rows use
     * ID and a strict MAIN_ID filter excludes them, so ID is tried only when
     * the first page has no match.
     *
     * @return array<string, mixed>|null
     */
    public function findRentalProduct(string $stockId): ?array
    {
        $stockId = self::canonicalStockId($stockId);
        if ($stockId === null) {
            return null;
        }

        $cacheKey = $this->cacheKey('item', [$stockId]);
        $cached = $this->cached($cacheKey);
        if (is_array($cached) && ($cached['hirehop_stock_id'] ?? null) === $stockId) {
            return $cached;
        }

        $rows = max(
            (int) config('hirehop.list_rows_min', 20),
            (int) config('hirehop.list_rows_default', 20)
        );
        $query = [
            'filter' => 'rental',
            'del' => '0',
            'page' => 1,
            'rows' => $rows,
        ];

        $match = $this->matchStockOnPage($this->getStockList($query + [
            'pq_filter' => $this->pqFilter('MAIN_ID', $this->filterValue($stockId)),
        ]), $stockId);
        if ($match !== null) {
            return $match;
        }

        return $this->matchStockOnPage($this->getStockList($query + [
            'pq_filter' => $this->pqFilter('ID', $this->filterValue($stockId)),
        ]), $stockId);
    }

    /**
     * Search contacts via verified GET /modules/contacts/name_autocomplete.php?term=
     *
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address: ?string}>
     */
    public function searchContactsAutocomplete(string $term): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }

        $payload = $this->request('GET', $this->contactsAutocompletePath, ['term' => $term], null, true);

        return $this->contactsFromAutocompletePayload($payload);
    }

    /**
     * Legacy contacts list (LISTS=1). Prefer searchContactsAutocomplete() for matching.
     *
     * @param  array{email?: ?string, company?: ?string, name?: ?string, telephone?: ?string}  $filters
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string}>
     */
    public function searchContacts(array $filters): array
    {
        $rows = max(1, (int) config('hirehop.contacts_list_rows', 25));
        $query = [
            'page' => 1,
            'rows' => min(500, $rows),
            'LISTS' => 1,
            'del' => 0,
        ];

        foreach (['email' => 'EMAIL', 'company' => 'COMPANY', 'name' => 'NAME', 'telephone' => 'TELEPHONE'] as $key => $param) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }

        $payload = $this->request('GET', $this->contactsListPath, $query, null, true);

        return $this->contactsFromPayload($payload);
    }

    /**
     * Create a client contact via verified POST /php_functions/job_save_contact.php.
     * Response uses lowercase id (verified); that id is used as HireHop client_id for jobs.
     *
     * @param  array<string, mixed>  $fields
     * @return array{person_id: string, client_id: string}
     */
    public function createContact(array $fields): array
    {
        $name = trim((string) ($fields['name'] ?? ''));
        if ($name === '') {
            throw new HireHopApiException('HireHop contact name is required.', 422, 'MISSING_CONTACT_NAME');
        }

        $body = [
            'NAME' => $name,
        ];

        foreach ([
            'company' => 'COMPANY',
            'address' => 'ADDRESS',
            'telephone' => 'TELEPHONE',
            'email' => 'EMAIL',
        ] as $key => $param) {
            $value = trim((string) ($fields[$key] ?? ''));
            if ($value !== '') {
                $body[$param] = $value;
            }
        }

        // Mobile maps to TELEPHONE when telephone was not provided (verified payload has TELEPHONE).
        if (!isset($body['TELEPHONE'])) {
            $mobile = trim((string) ($fields['mobile'] ?? ''));
            if ($mobile !== '') {
                $body['TELEPHONE'] = $mobile;
            }
        }

        $payload = $this->request('POST', $this->jobSaveContactPath, [], $body, false);

        // Verified response: {"id": 5}. Also accept ID / cID / CLIENT_ID for resilience.
        $clientId = $this->scalarId(
            $payload['id']
            ?? ($payload['ID'] ?? ($payload['cID'] ?? ($payload['CLIENT_ID'] ?? ($payload['client_id'] ?? null))))
        );
        if ($clientId === null) {
            throw new HireHopApiException(
                'HireHop contact was created but no client ID was returned.',
                502,
                'INVALID_RESPONSE'
            );
        }

        $personId = $this->scalarId($payload['ID'] ?? ($payload['id'] ?? null)) ?? $clientId;

        return [
            'person_id' => $personId,
            'client_id' => $clientId,
        ];
    }

    /**
     * Create a hire-stock catalogue item via POST /modules/stock/save.php (ID=0).
     *
     * Documented HireHop fields only (never PSM product_id / company_inventory_id).
     * Uses JSON body — same transport as working job_save / save_job calls.
     * Live form-urlencoded posts still returned HireHop error 3 ("Missing parameters")
     * even when TITLE/ID were present in the client body, indicating these module
     * endpoints consume JSON (php://input) rather than PHP $_POST form fields.
     *
     * @param  array<string, mixed>  $fields
     * @return array{stock_id: string, payload: array<string, mixed>}
     */
    public function createHireStock(array $fields): array
    {
        // Reject accidental PSM internal keys so they never reach HireHop.
        unset(
            $fields['product_id'],
            $fields['company_inventory_id'],
            $fields['company_id'],
            $fields['inventory_id'],
            $fields['PRICES'],
            $fields['HS_CODE'],
            $fields['PRICING_DATA'],
            $fields['IMAGE'],
        );

        $title = trim((string) ($fields['TITLE'] ?? ($fields['title'] ?? '')));
        if ($title === '') {
            throw new HireHopApiException('HireHop stock TITLE is required.', 422, 'MISSING_STOCK_TITLE');
        }

        $body = [
            'ID' => 0,
            'TITLE' => mb_substr($title, 0, 85),
            // Documented: 0=Active, 1=Hidden in picklist, 2=Deleted
            'STATUS' => array_key_exists('STATUS', $fields) ? (int) $fields['STATUS'] : 0,
        ];

        foreach ([
            'ALT_TITLE' => 85,
            'DESCRIPTION' => null,
            'PART_NUMBER' => 25,
            'BARCODE' => 45,
            'MEMO' => null,
            'COUNTRY_ORIGIN' => 45,
            'LOCATION' => 45,
        ] as $key => $maxLen) {
            if (!array_key_exists($key, $fields) || $fields[$key] === null) {
                continue;
            }
            $text = trim((string) $fields[$key]);
            if ($text === '') {
                continue;
            }
            $body[$key] = $maxLen === null ? $text : mb_substr($text, 0, $maxLen);
        }

        foreach ([
            'PRICE1',
            'PRICE2',
            'PRICE3',
            'REPLACE_COST',
            'COST_PRICE',
            'WEIGHT',
            'WIDTH',
            'LENGTH',
            'HEIGHT',
            'VOLUME',
            'MAX_DISCOUNT',
        ] as $key) {
            if (!array_key_exists($key, $fields) || $fields[$key] === null || $fields[$key] === '') {
                continue;
            }
            if (!is_numeric($fields[$key])) {
                continue;
            }
            $body[$key] = (float) $fields[$key];
        }

        // PRICE_TYPE* only when explicitly provided with verified HireHop semantics.
        // CATEGORY_ID only when a verified HireHop category is supplied (never a raw
        // PSM category id). Live stock/save returns error 3 without a valid category.
        foreach ([
            'PRICE_TYPE1',
            'PRICE_TYPE2',
            'PRICE_TYPE3',
            'PRICE_TYPE',
            'CATEGORY_ID',
            'VAT_RATE',
            'NO_SHORTFALL',
            'MARKETING_ID',
            'MARKETING_PRICE',
            'EXCLUDE_FROM_WEBSHOP',
            'IMAGE_ID',
        ] as $key) {
            if (!array_key_exists($key, $fields) || $fields[$key] === null || $fields[$key] === '') {
                continue;
            }
            $body[$key] = (int) $fields[$key];
        }

        // Live stock/save returns error 3 without a valid HireHop CATEGORY_ID.
        if (!array_key_exists('CATEGORY_ID', $body) || (int) $body['CATEGORY_ID'] < 1) {
            throw new HireHopApiException(
                'HireHop stock CATEGORY_ID is required and must be a verified hire-stock category.',
                422,
                'MISSING_CATEGORY_ID'
            );
        }

        $this->logOutgoingStockCreateDiagnostics($body);
        // JSON transport (asForm=false) — matches working HireHop write endpoints.
        $payload = $this->request('POST', $this->stockSavePath, [], $body, false, false);
        $stockId = $this->stockIdFromSavePayload($payload);
        if ($stockId === null || $stockId === '0') {
            throw new HireHopApiException(
                'HireHop stock was created but no stock ID was returned.',
                502,
                'INVALID_RESPONSE'
            );
        }

        return [
            'stock_id' => $stockId,
            'payload' => $payload,
        ];
    }

    /**
     * Create a HireHop job note via POST /php_functions/notes_save.php.
     *
     * Live HireHop accepts uppercase keys (MAIN_ID, TYPE, ID, NOTE). Lowercase
     * `note` returns error 321 ("Note field empty") even when the body is present;
     * lowercase main_id/type are ignored (MAIN_ID/TYPE stay 0). TYPE=1 is Job
     * (HireHop lang "types"[1] and notes docs). JSON transport matches working writes.
     *
     * @return array{note_id: string, payload: array<string, mixed>}
     */
    public function createJobNote(string $jobId, string $note): array
    {
        $canonicalJobId = self::canonicalStockId($jobId);
        if ($canonicalJobId === null || $canonicalJobId === '0') {
            throw new HireHopApiException('Invalid HireHop job ID for note.', 422, 'INVALID_JOB_ID');
        }

        // Preserve original message text (including internal whitespace / line breaks).
        // Only reject when the entire value is empty/whitespace.
        if (trim($note) === '') {
            throw new HireHopApiException('HireHop note text cannot be empty.', 422, 'MISSING_NOTE');
        }

        $body = [
            'MAIN_ID' => (int) $canonicalJobId,
            'TYPE' => $this->notesJobType,
            'ID' => 0,
            'NOTE' => $note,
        ];

        $this->logOutgoingNoteCreateDiagnostics($body);
        // JSON transport (asForm=false) — matches working HireHop write endpoints.
        $payload = $this->request('POST', $this->notesSavePath, [], $body, false, false);
        $noteId = $this->noteIdFromSavePayload($payload);
        if ($noteId === null || $noteId === '0') {
            throw new HireHopApiException(
                'HireHop note was saved but no note ID was returned.',
                502,
                'INVALID_RESPONSE'
            );
        }

        $associatedJobId = $this->noteJobIdFromSavePayload($payload);
        if ($associatedJobId !== null && $associatedJobId !== $canonicalJobId) {
            throw new HireHopApiException(
                'HireHop note was saved against an unexpected job ID.',
                502,
                'INVALID_RESPONSE'
            );
        }

        return [
            'note_id' => $noteId,
            'payload' => $payload,
        ];
    }

    /**
     * List notes for a HireHop record (documented GET /php_functions/notes_list.php).
     * type=1 is Job (HireHop lang types[1] and notes docs).
     *
     * @return array{notes: list<array{id: string, note: ?string, job: ?string}>, payload: array<string, mixed>}
     */
    public function listNotes(string $mainId, ?int $type = null, int $page = 1, int $rows = 50): array
    {
        $canonicalMainId = self::canonicalStockId($mainId);
        if ($canonicalMainId === null || $canonicalMainId === '0') {
            throw new HireHopApiException('Invalid HireHop main_id for notes list.', 422, 'INVALID_JOB_ID');
        }

        $payload = $this->request('GET', $this->notesListPath, [
            'main_id' => (int) $canonicalMainId,
            'type' => $type ?? $this->notesJobType,
            'page' => max(1, $page),
            'rows' => max(25, min(500, $rows)),
            'sord' => 'desc',
            'sidx' => 'CREATE_DATE',
        ], null, true);

        $notes = [];
        // Documented shape uses rows[]; live account also returns data[].
        $rowsPayload = $payload['rows'] ?? ($payload['data'] ?? null);
        if (is_array($rowsPayload)) {
            $list = array_is_list($rowsPayload) ? $rowsPayload : [$rowsPayload];
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $cells = is_array($row['cells'] ?? null) ? $row['cells'] : $row;
                $id = $this->scalarId(
                    $row['id']
                        ?? ($row['ID'] ?? null)
                        ?? ($cells['id'] ?? null)
                        ?? ($cells['ID'] ?? null)
                );
                if ($id === null) {
                    continue;
                }
                $notes[] = [
                    'id' => $id,
                    'note' => $this->text($cells['note'] ?? ($cells['NOTE'] ?? null)),
                    'job' => $this->scalarId(
                        $cells['job']
                            ?? ($cells['JOB'] ?? null)
                            ?? ($cells['MAIN_ID'] ?? null)
                            ?? ($row['MAIN_ID'] ?? null)
                    ),
                ];
            }
        }

        return [
            'notes' => $notes,
            'payload' => $payload,
        ];
    }

    /**
     * Provider HireHop settings from company_integrations.settings (non-secret).
     *
     * @return array<string, mixed>
     */
    public function hirehopSettings(): array
    {
        return is_array($this->settings['hirehop'] ?? null)
            ? $this->settings['hirehop']
            : $this->settings;
    }

    public function hasIntegrationKey(): bool
    {
        return $this->integrationKey !== '';
    }

    /**
     * List HireHop categories via GET /php_functions/categories_list.php (X-TOKEN).
     * These IDs are suitable for stock/save CATEGORY_ID when IS_STOCK=1.
     *
     * @return array{categories: list<array{id: string, name: string, parent_id: ?string, lft: ?int, rgt: ?int, is_leaf: bool, is_stock: bool, is_labour: bool, is_consumable: bool}>, payload: array<string, mixed>}
     */
    public function listCategories(?int $docType = null): array
    {
        $query = [];
        $resolvedDocType = $docType ?? $this->categoriesHireDocType;
        if ($resolvedDocType > 0) {
            $query['doc_type'] = $resolvedDocType;
        }

        $cacheSeconds = max(0, (int) config('hirehop.categories_cache_seconds', 120));
        $cacheKey = $this->cacheKey('categories', [$resolvedDocType]);
        if ($cacheSeconds > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['categories'], $cached['payload'])
                && is_array($cached['categories']) && is_array($cached['payload'])
            ) {
                return $cached;
            }
        }

        $payload = $this->request('GET', $this->categoriesListPath, $query, null, true);
        $result = [
            'categories' => $this->categoriesFromListPayload($payload),
            'payload' => $payload,
        ];

        if ($cacheSeconds > 0) {
            Cache::put($cacheKey, $result, $cacheSeconds);
        }

        return $result;
    }

    /**
     * Case- and whitespace-insensitive match for the shared import category name.
     * Internal whitespace is collapsed. This is not used for other category names.
     */
    public static function isPsmImportCategoryName(string $name): bool
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($name));

        return is_string($normalized) && strcasecmp($normalized, 'PSM Import') === 0;
    }

    /**
     * Create the provider's rental-stock "PSM Import" category.
     *
     * POST /php_functions/categories_save.php. The new id is taken only from
     * the documented `changed` category. An error, a malformed body, or a
     * missing id throws and must not be replaced with a guessed id.
     */
    public function createPsmImportCategory(): string
    {
        $payload = $this->request('POST', $this->categoriesSavePath, [], [
            'ID' => 0,
            'NAME' => 'PSM Import',
            'NOTE' => 'Created automatically by PSM for imported equipment',
            'ICON' => 0,
            'IS_CONSUMABLE' => 0,
            'IS_STOCK' => 1,
            'IS_LABOUR' => 0,
        ], false, false);

        $categoryId = $this->categoryIdFromChanged($payload);
        if ($categoryId === null || $categoryId === '0') {
            throw new HireHopApiException(
                'HireHop category was saved but no category ID was returned.',
                502,
                'INVALID_RESPONSE'
            );
        }

        $this->rememberHireStockCategory($categoryId);

        return $categoryId;
    }

    /**
     * List categories via GET /api/integration/get_categories.php.
     * Requires the separate Company Settings Integration Key (never the API token).
     * Documented for testing machines — not used for automatic hire-stock create.
     *
     * @return array{categories: list<array{id: string, name: string, parent_id: ?string, lft: ?int, rgt: ?int, is_leaf: bool, is_stock: bool, is_labour: bool, is_consumable: bool}>, payload: array<string, mixed>}
     */
    public function listIntegrationCategories(): array
    {
        if ($this->integrationKey === '') {
            throw new HireHopApiException(
                'HireHop Integration Key is not configured. This is separate from the API token.',
                422,
                'MISSING_INTEGRATION_KEY'
            );
        }

        $payload = $this->requestWithIntegrationKey('GET', $this->integrationCategoriesPath, [
            'key' => $this->integrationKey,
        ]);

        return [
            'categories' => $this->categoriesFromIntegrationPayload($payload),
            'payload' => $payload,
        ];
    }

    /**
     * Read a HireHop job via documented GET /api/job_data.php.
     *
     * @return array<string, mixed>
     */
    public function getJobData(string $jobId): array
    {
        $canonicalJobId = self::canonicalStockId($jobId);
        if ($canonicalJobId === null || $canonicalJobId === '0') {
            throw new HireHopApiException('Invalid HireHop job ID.', 422, 'INVALID_JOB_ID');
        }

        return $this->request('GET', $this->jobDataPath, [
            'job' => (int) $canonicalJobId,
        ], null, true);
    }

    /**
     * Create a HireHop job via POST /php_functions/job_save.php (job=0).
     * Does not attach products — call addHireItems() after persisting the job ID.
     *
     * @param  array<string, mixed>  $fields
     * @return array{job_id: string, payload: array<string, mixed>}
     */
    public function createJob(array $fields): array
    {
        $name = trim((string) ($fields['name'] ?? ''));
        if ($name === '') {
            throw new HireHopApiException('HireHop job customer name is required.', 422, 'MISSING_JOB_NAME');
        }

        $out = trim((string) ($fields['out'] ?? ''));
        $start = trim((string) ($fields['start'] ?? ''));
        if ($out === '' || $start === '') {
            throw new HireHopApiException(
                'HireHop job requires out and start dates.',
                422,
                'MISSING_JOB_DATES'
            );
        }

        $body = [
            'job' => 0,
            'name' => $name,
            'out' => $out,
            'start' => $start,
        ];

        foreach ([
            'company',
            'address',
            'telephone',
            'email',
            'mobile',
            'type',
            'venue',
            'venue_address',
            'venue_telephone',
            'job_name',
            'client_ref',
            'details',
            'inv_address',
            'end',
            'to',
            'collection_from',
            'collection_address',
            'collection_telephone',
            'use_at',
            'use_at_address',
            'use_at_telephone',
        ] as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $value = $fields[$key];
            if ($value === null) {
                continue;
            }
            $text = is_scalar($value) ? trim((string) $value) : '';
            if ($text !== '') {
                $body[$key] = $text;
            }
        }

        foreach (['client_id', 'deliver', 'collect', 'venue_id'] as $key) {
            if (!array_key_exists($key, $fields) || $fields[$key] === null || $fields[$key] === '') {
                continue;
            }
            $body[$key] = (int) $fields[$key];
        }

        $payload = $this->request('POST', $this->jobSavePath, [], $body, false);
        $jobId = $this->scalarId($payload['ID'] ?? ($payload['id'] ?? null));
        if ($jobId === null) {
            throw new HireHopApiException(
                'HireHop job was created but no job ID was returned.',
                502,
                'INVALID_RESPONSE'
            );
        }

        return [
            'job_id' => $jobId,
            'payload' => $payload,
        ];
    }

    /**
     * Add hire-stock lines to an existing job via POST /api/save_job.php.
     * Documented items keys: prefix a=sales, b=hire, c=labour + stock id.
     *
     * @param  array<string, int|float>  $hireItems  hirehop_stock_id => quantity
     * @return array<string, mixed>
     */
    public function addHireItems(string $jobId, array $hireItems): array
    {
        $canonicalJobId = self::canonicalStockId($jobId);
        if ($canonicalJobId === null) {
            throw new HireHopApiException('Invalid HireHop job ID.', 422, 'INVALID_JOB_ID');
        }

        $items = [];
        foreach ($hireItems as $stockId => $qty) {
            $id = self::canonicalStockId($stockId);
            if ($id === null) {
                continue;
            }
            $quantity = is_numeric($qty) ? (float) $qty : 0;
            if ($quantity <= 0) {
                continue;
            }
            $items['b'.$id] = $quantity;
        }

        if ($items === []) {
            throw new HireHopApiException('No HireHop hire items to add.', 422, 'MISSING_ITEMS');
        }

        $body = [
            'job' => (int) $canonicalJobId,
            'items' => $items,
        ];

        return $this->request('POST', $this->saveJobPath, [], $body, false);
    }

    public static function canonicalStockId(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value >= 0 ? (string) $value : null;
        }

        if (is_float($value)) {
            if ($value < 0 || floor($value) !== $value) {
                return null;
            }
            $value = sprintf('%.0f', $value);
        }

        if (!is_string($value) || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        $value = ltrim($value, '0');

        return $value === '' ? '0' : $value;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function getStockList(array $query): array
    {
        return $this->request('GET', $this->listPath, $query, null, true);
    }

    /**
     * Central HireHop HTTP entry point with rate-limit awareness and controlled retries.
     *
     * Rate-limit responses (HTTP 429 / HireHop error 327) are retried for GET and POST —
     * HireHop rejected the call, so create endpoints will not have written a record.
     * Network/timeouts retry for GET only (idempotent). Auth and validation errors never retry.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        bool $allowRetry = false,
        bool $asForm = false,
    ): array {
        $method = strtoupper($method);
        $url = $this->baseUrl.$path;
        $maxAttempts = max(1, (int) config('hirehop.max_retries', 3));
        $attempt = 0;
        $lastException = null;

        while ($attempt < $maxAttempts) {
            $attempt++;
            $this->acquireSlot();

            Log::debug('HireHop API request', [
                'company_id' => $this->companyId,
                'method' => $method,
                'endpoint' => $path,
                'url' => $url,
                'query' => $query,
                'has_body' => $body !== null,
                'body_encoding' => $asForm ? 'form' : 'json',
                'content_type' => $asForm ? 'application/x-www-form-urlencoded' : 'application/json',
                'body_keys' => is_array($body) ? array_keys($body) : [],
                'body_value_kinds' => is_array($body) ? $this->bodyValueKinds($body) : [],
                'retry_attempt' => $attempt,
                'max_attempts' => $maxAttempts,
            ]);

            try {
                $pending = Http::timeout($this->timeout)
                    ->withHeaders([
                        'X-TOKEN' => $this->token,
                        'Accept' => 'application/json',
                    ]);

                if ($method === 'POST') {
                    $pending = $asForm ? $pending->asForm() : $pending->asJson();
                    $response = $pending->post($this->urlWithQuery($url, $query), $body ?? []);
                } else {
                    $response = $pending->get($url, $query);
                }
            } catch (ConnectionException $e) {
                $networkException = new HireHopApiException(
                    'HireHop request failed due to a network or timeout issue.',
                    422,
                    'NETWORK_TIMEOUT',
                    $method === 'GET' && $allowRetry,
                    [
                        'endpoint' => $path,
                        'retry_attempt' => $attempt,
                    ]
                );
                $this->logApiOutcome(
                    $path,
                    null,
                    null,
                    null,
                    null,
                    $attempt,
                    null,
                    'network',
                    'failed',
                    $this->redact($e->getMessage()),
                );

                if ($this->shouldRetry($networkException, $method, $allowRetry, $attempt, $maxAttempts)) {
                    $delayMs = $this->computeRetryDelayMs($attempt, null);
                    $this->logRetry($path, $attempt, $delayMs, 'network');
                    $this->sleepMs($delayMs);
                    $lastException = $networkException;

                    continue;
                }

                throw $networkException;
            }

            $xRequestCount = $this->headerValue($response, 'X-Request-Count');
            $xRateLimitAvailable = $this->headerValue($response, 'X-RateLimit-Available');

            Log::debug('HireHop API response', [
                'company_id' => $this->companyId,
                'method' => $method,
                'endpoint' => $path,
                'url' => $url,
                'query' => $query,
                'http_status' => $response->status(),
                'x_request_count' => $xRequestCount,
                'x_rate_limit_available' => $xRateLimitAvailable,
                'retry_attempt' => $attempt,
                'body' => $this->redact($response->body()),
            ]);

            try {
                $payload = $this->interpret($response, $path, $xRequestCount, $xRateLimitAvailable, $attempt);
                $this->logApiOutcome(
                    $path,
                    $response->status(),
                    null,
                    $xRequestCount,
                    $xRateLimitAvailable,
                    $attempt,
                    null,
                    null,
                    'success',
                );

                return $payload;
            } catch (HireHopApiException $e) {
                $lastException = $e->withContext([
                    'endpoint' => $path,
                    'retry_attempt' => $attempt,
                    'x_request_count' => $xRequestCount,
                    'x_rate_limit_available' => $xRateLimitAvailable,
                ]);

                if (!$this->shouldRetry($lastException, $method, $allowRetry, $attempt, $maxAttempts)) {
                    throw $lastException;
                }

                $delayMs = $this->computeRetryDelayMs($attempt, $xRateLimitAvailable);
                $this->logRetry($path, $attempt, $delayMs, (string) ($lastException->errorCode() ?? 'retryable'));
                $this->sleepMs($delayMs);
            }
        }

        throw $lastException ?? new HireHopApiException(
            'HireHop request failed after retries.',
            429,
            'HIREHOP_RATE_LIMIT',
            false,
            ['endpoint' => $path, 'retry_attempt' => $maxAttempts]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function interpret(
        Response $response,
        string $path,
        ?string $xRequestCount = null,
        ?string $xRateLimitAvailable = null,
        int $attempt = 1,
    ): array {
        $rateContext = [
            'endpoint' => $path,
            'x_request_count' => $xRequestCount,
            'x_rate_limit_available' => $xRateLimitAvailable,
            'retry_attempt' => $attempt,
        ];

        $status = $response->status();
        if ($status === 429) {
            $this->logApiOutcome(
                $path,
                $status,
                327,
                $xRequestCount,
                $xRateLimitAvailable,
                $attempt,
                null,
                'rate_limit',
                'failed',
            );

            throw new HireHopApiException(
                'HireHop rate limit reached. Try again shortly.',
                429,
                'HIREHOP_RATE_LIMIT',
                true,
                $rateContext + ['hirehop_error_code' => 327]
            );
        }

        $payload = $this->decode($response);
        $error = is_array($payload) ? $this->errorValue($payload) : null;
        if ($error !== null) {
            throw $this->exceptionForError($error, $status, $path, $rateContext);
        }

        if ($status === 401 || $status === 403) {
            $this->logApiOutcome(
                $path,
                $status,
                null,
                $xRequestCount,
                $xRateLimitAvailable,
                $attempt,
                null,
                'unauthorized',
                'failed',
            );
            throw new HireHopApiException(
                'The HireHop API token is invalid or no longer valid.',
                422,
                'INVALID_API_TOKEN',
                false,
                $rateContext
            );
        }

        if ($status >= 500) {
            $this->logApiOutcome(
                $path,
                $status,
                null,
                $xRequestCount,
                $xRateLimitAvailable,
                $attempt,
                null,
                'unavailable',
                'failed',
            );
            throw new HireHopApiException(
                'HireHop is unavailable.',
                503,
                'HIREHOP_UNAVAILABLE',
                $status >= 500,
                $rateContext
            );
        }

        if ($status < 200 || $status >= 300) {
            $this->logApiOutcome(
                $path,
                $status,
                null,
                $xRequestCount,
                $xRateLimitAvailable,
                $attempt,
                null,
                'http',
                'failed',
            );
            throw new HireHopApiException(
                'HireHop returned an error.',
                502,
                'HIREHOP_ERROR',
                false,
                $rateContext
            );
        }

        if (!is_array($payload)) {
            $this->logApiOutcome(
                $path,
                $status,
                null,
                $xRequestCount,
                $xRateLimitAvailable,
                $attempt,
                null,
                'invalid_json',
                'failed',
            );
            throw new HireHopApiException(
                'HireHop returned an unexpected response.',
                502,
                'INVALID_RESPONSE',
                false,
                $rateContext
            );
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $rateContext
     */
    private function exceptionForError(
        mixed $error,
        int $status,
        string $path,
        array $rateContext = [],
    ): HireHopApiException {
        if (is_int($error) || (is_string($error) && preg_match('/^-?\d+$/', $error) === 1)) {
            $code = (int) $error;
            if ($code === 327) {
                $this->logApiOutcome(
                    $path,
                    $status,
                    327,
                    $rateContext['x_request_count'] ?? null,
                    $rateContext['x_rate_limit_available'] ?? null,
                    (int) ($rateContext['retry_attempt'] ?? 1),
                    null,
                    'rate_limit',
                    'failed',
                );

                return new HireHopApiException(
                    'HireHop rate limit reached. Try again shortly.',
                    429,
                    'HIREHOP_RATE_LIMIT',
                    true,
                    $rateContext + ['hirehop_error_code' => 327]
                );
            }

            if ($code === 9 || $status === 401 || $status === 403) {
                $this->logApiOutcome(
                    $path,
                    $status,
                    $code,
                    $rateContext['x_request_count'] ?? null,
                    $rateContext['x_rate_limit_available'] ?? null,
                    (int) ($rateContext['retry_attempt'] ?? 1),
                    null,
                    'unauthorized',
                    'failed',
                );

                return new HireHopApiException(
                    'The HireHop API token is invalid or no longer valid.',
                    422,
                    'INVALID_API_TOKEN',
                    false,
                    $rateContext + ['hirehop_error_code' => $code]
                );
            }

            $known = self::ERROR_MESSAGES[$code] ?? null;
            $message = $known === null
                ? "HireHop returned an error ({$code})."
                : "HireHop returned an error ({$code}: {$known}).";
            $this->logApiOutcome(
                $path,
                $status,
                $code,
                $rateContext['x_request_count'] ?? null,
                $rateContext['x_rate_limit_available'] ?? null,
                (int) ($rateContext['retry_attempt'] ?? 1),
                null,
                'hirehop_'.$code,
                'failed',
            );

            return new HireHopApiException(
                $message,
                422,
                'HIREHOP_ERROR',
                false,
                $rateContext + ['hirehop_error_code' => $code]
            );
        }

        if (is_string($error)) {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags($error)) ?? '');
            $text = $this->redact($text);
            if (strlen($text) > 300) {
                $text = substr($text, 0, 300);
            }
            $this->logApiOutcome(
                $path,
                $status,
                null,
                $rateContext['x_request_count'] ?? null,
                $rateContext['x_rate_limit_available'] ?? null,
                (int) ($rateContext['retry_attempt'] ?? 1),
                null,
                'hirehop_text',
                'failed',
            );
            $lower = strtolower($text);
            if ($text !== '' && str_contains($lower, 'token') && (str_contains($lower, 'expir') || str_contains($lower, 'invalid'))) {
                return new HireHopApiException(
                    'The HireHop API token is invalid or no longer valid.',
                    422,
                    'INVALID_API_TOKEN',
                    false,
                    $rateContext
                );
            }

            return new HireHopApiException(
                $text === '' ? 'HireHop returned an error.' : 'HireHop returned an error: '.$text,
                422,
                'HIREHOP_ERROR',
                false,
                $rateContext
            );
        }

        $this->logApiOutcome(
            $path,
            $status,
            null,
            $rateContext['x_request_count'] ?? null,
            $rateContext['x_rate_limit_available'] ?? null,
            (int) ($rateContext['retry_attempt'] ?? 1),
            null,
            'hirehop_error',
            'failed',
        );

        return new HireHopApiException(
            'HireHop returned an error.',
            422,
            'HIREHOP_ERROR',
            false,
            $rateContext
        );
    }

    private function shouldRetry(
        HireHopApiException $exception,
        string $method,
        bool $allowIdempotentRetry,
        int $attempt,
        int $maxAttempts,
    ): bool {
        if ($attempt >= $maxAttempts) {
            return false;
        }

        if (!$exception->retryable()) {
            return false;
        }

        $code = $exception->errorCode();

        // Rate limits: safe to retry GET and POST (HireHop rejected the write).
        if ($code === 'HIREHOP_RATE_LIMIT') {
            return true;
        }

        // Transient upstream / network: GET only (writes risk duplicates on timeout).
        if ($code === 'NETWORK_TIMEOUT' || $code === 'HIREHOP_UNAVAILABLE') {
            return $method === 'GET' && $allowIdempotentRetry;
        }

        return false;
    }

    private function computeRetryDelayMs(int $attempt, ?string $xRateLimitAvailable): int
    {
        $base = max(0, (int) config('hirehop.retry_delay_ms', 5000));
        $maxDelay = max($base, (int) config('hirehop.retry_max_delay_ms', 60000));
        $exponential = $base <= 0 ? 0 : min($maxDelay, $base * (2 ** max(0, $attempt - 1)));

        $headerDelay = $this->delayMsUntilRateLimitAvailable($xRateLimitAvailable);

        return max($exponential, $headerDelay);
    }

    private function delayMsUntilRateLimitAvailable(?string $header): int
    {
        if ($header === null) {
            return 0;
        }

        $header = trim($header);
        if ($header === '') {
            return 0;
        }

        $now = microtime(true);

        // Relative seconds (e.g. "5" or "5.5").
        if (preg_match('/^\d+(\.\d+)?$/', $header) === 1) {
            $value = (float) $header;
            // Values that look like unix timestamps (>= ~year 2001).
            if ($value > 1_000_000_000) {
                return max(0, (int) round(($value - $now) * 1000));
            }

            return max(0, (int) round($value * 1000));
        }

        $parsed = strtotime($header);
        if ($parsed !== false) {
            return max(0, (int) round(($parsed - $now) * 1000));
        }

        return 0;
    }

    private function headerValue(Response $response, string $name): ?string
    {
        $value = $response->header($name);
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function logRetry(string $path, int $attempt, int $delayMs, string $reason): void
    {
        Log::warning('HireHop API retry scheduled', [
            'company_id' => $this->companyId,
            'endpoint' => $path,
            'retry_attempt' => $attempt,
            'delay_ms' => $delayMs,
            'reason' => $reason,
        ]);
    }

    private function logApiOutcome(
        string $path,
        ?int $httpStatus,
        int|string|null $hirehopErrorCode,
        ?string $xRequestCount,
        ?string $xRateLimitAvailable,
        int $retryAttempt,
        ?int $delayMs,
        ?string $reason,
        string $syncStatus,
        ?string $detail = null,
    ): void {
        $context = array_filter([
            'company_id' => $this->companyId,
            'endpoint' => $path,
            'http_status' => $httpStatus,
            'hirehop_error_code' => $hirehopErrorCode,
            'x_request_count' => $xRequestCount,
            'x_rate_limit_available' => $xRateLimitAvailable,
            'retry_attempt' => $retryAttempt,
            'delay_ms' => $delayMs,
            'reason' => $reason,
            'sync_status' => $syncStatus,
            'detail' => $detail,
        ], static fn ($v) => $v !== null && $v !== '');

        if ($syncStatus === 'success') {
            Log::info('HireHop API request completed', $context);
        } else {
            Log::warning('HireHop API request failed', $context);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(Response $response): ?array
    {
        $body = trim($response->body());
        if ($body === '') {
            return null;
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function errorValue(array $payload): mixed
    {
        if (!array_key_exists('error', $payload) || $payload['error'] === null || $payload['error'] === '' || $payload['error'] === false) {
            return null;
        }

        return $payload['error'];
    }

    /**
     * Documented categories_save response: `changed` is a list of category objects
     * (or one object) with ID. `positions` is only a tree index and is not an id source.
     */
    private function categoryIdFromChanged(array $payload): ?string
    {
        if (!array_key_exists('changed', $payload) || !is_array($payload['changed'])) {
            return null;
        }

        $changed = $payload['changed'];
        $rows = array_is_list($changed) ? $changed : [$changed];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = $this->text($row['NAME'] ?? ($row['name'] ?? null));
            if ($name !== null && $name !== '' && !self::isPsmImportCategoryName($name)) {
                continue;
            }

            $id = $this->scalarId($row['ID'] ?? ($row['id'] ?? null));
            if ($id !== null && $id !== '0') {
                return $id;
            }
        }

        return null;
    }

    /**
     * Keep the new rental category on this company's categories_list cache so the
     * next stock item reuses it. The cache key already includes company id.
     */
    private function rememberHireStockCategory(string $categoryId): void
    {
        $cacheSeconds = max(0, (int) config('hirehop.categories_cache_seconds', 120));
        $cacheKey = $this->cacheKey('categories', [$this->categoriesHireDocType]);
        if ($cacheSeconds < 1) {
            Cache::forget($cacheKey);

            return;
        }

        $cached = Cache::get($cacheKey);
        if (!is_array($cached) || !is_array($cached['categories'] ?? null)) {
            return;
        }

        foreach ($cached['categories'] as $category) {
            if (is_array($category) && (string) ($category['id'] ?? '') === $categoryId) {
                return;
            }
        }

        $cached['categories'][] = [
            'id' => $categoryId,
            'name' => 'PSM Import',
            'parent_id' => null,
            'lft' => null,
            'rgt' => null,
            'is_leaf' => true,
            'is_stock' => true,
            'is_labour' => false,
            'is_consumable' => false,
        ];
        Cache::put($cacheKey, $cached, $cacheSeconds);
    }

    /**
     * @return list<array{id: string, name: string, parent_id: ?string, lft: ?int, rgt: ?int, is_leaf: bool, is_stock: bool, is_labour: bool, is_consumable: bool}>
     */
    private function categoriesFromListPayload(array $payload): array
    {
        $rows = $payload['data'] ?? ($payload['rows'] ?? null);
        if (!is_array($rows)) {
            return [];
        }

        $categories = [];
        $list = array_is_list($rows) ? $rows : [$rows];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $parsed = $this->parseCategoryRow(
                $row,
                nameKeys: ['NAME', 'name'],
                parentKeys: ['parentId', 'PARENT_ID', 'parent_id'],
                isStock: (int) ($row['IS_STOCK'] ?? 0) === 1,
                isLabour: (int) ($row['IS_LABOUR'] ?? 0) === 1,
                isConsumable: (int) ($row['IS_CONSUMABLE'] ?? 0) === 1,
            );
            if ($parsed !== null) {
                $categories[] = $parsed;
            }
        }

        return $categories;
    }

    /**
     * Integration get_categories rows use HEADING and omit IS_STOCK flags.
     *
     * @return list<array{id: string, name: string, parent_id: ?string, lft: ?int, rgt: ?int, is_leaf: bool, is_stock: bool, is_labour: bool, is_consumable: bool}>
     */
    private function categoriesFromIntegrationPayload(array $payload): array
    {
        $rows = $payload['data'] ?? ($payload['rows'] ?? null);
        if (!is_array($rows)) {
            return [];
        }

        $categories = [];
        $list = array_is_list($rows) ? $rows : [$rows];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $parsed = $this->parseCategoryRow(
                $row,
                nameKeys: ['HEADING', 'NAME', 'name'],
                parentKeys: ['PARENT_ID', 'parentId', 'parent_id'],
                // Unknown suitability for hire-stock — callers must not assume IS_STOCK.
                isStock: false,
                isLabour: false,
                isConsumable: false,
            );
            if ($parsed !== null) {
                $categories[] = $parsed;
            }
        }

        return $categories;
    }

    /**
     * @param  list<string>  $nameKeys
     * @param  list<string>  $parentKeys
     * @return array{id: string, name: string, parent_id: ?string, lft: ?int, rgt: ?int, is_leaf: bool, is_stock: bool, is_labour: bool, is_consumable: bool}|null
     */
    private function parseCategoryRow(
        array $row,
        array $nameKeys,
        array $parentKeys,
        bool $isStock,
        bool $isLabour,
        bool $isConsumable,
    ): ?array {
        $id = $this->scalarId($row['ID'] ?? ($row['id'] ?? null));
        if ($id === null || $id === '0') {
            return null;
        }

        $name = '';
        foreach ($nameKeys as $key) {
            $text = $this->text($row[$key] ?? null);
            if ($text !== null && $text !== '') {
                $name = $text;
                break;
            }
        }

        $parentId = null;
        foreach ($parentKeys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
                continue;
            }
            $parentId = $this->scalarId($row[$key]);
            break;
        }

        $lft = isset($row['LFT']) && is_numeric($row['LFT']) ? (int) $row['LFT'] : null;
        $rgt = isset($row['RGT']) && is_numeric($row['RGT']) ? (int) $row['RGT'] : null;
        $isLeaf = $lft !== null && $rgt !== null && ($rgt - $lft) === 1;

        return [
            'id' => $id,
            'name' => $name,
            'parent_id' => $parentId,
            'lft' => $lft,
            'rgt' => $rgt,
            'is_leaf' => $isLeaf,
            'is_stock' => $isStock,
            'is_labour' => $isLabour,
            'is_consumable' => $isConsumable,
        ];
    }

    /**
     * Integration API calls authenticate with `key` query/body — not X-TOKEN.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function requestWithIntegrationKey(string $method, string $path, array $query = []): array
    {
        $this->acquireSlot();

        $method = strtoupper($method);
        $url = $this->baseUrl.$path;
        Log::debug('HireHop Integration API request', [
            'company_id' => $this->companyId,
            'method' => $method,
            'url' => $url,
            'query_keys' => array_keys($query),
            'has_integration_key' => $this->integrationKey !== '',
        ]);

        try {
            $pending = Http::timeout($this->timeout)
                ->acceptJson()
                ->withHeaders(['Accept' => 'application/json']);

            $response = match ($method) {
                'GET' => $pending->get($url, $query),
                'POST' => $pending->asJson()->post($url, $query),
                default => throw new HireHopApiException('Unsupported HireHop method.', 500, 'INVALID_METHOD'),
            };
        } catch (ConnectionException $e) {
            throw new HireHopApiException(
                'HireHop connection failed.',
                504,
                'NETWORK_TIMEOUT',
                true
            );
        }

        $decoded = $this->decode($response);
        if ($decoded === null) {
            throw new HireHopApiException('HireHop returned an unexpected response.', 502, 'INVALID_RESPONSE');
        }

        if (array_key_exists('error', $decoded) && $decoded['error'] !== null && $decoded['error'] !== '' && $decoded['error'] !== false) {
            throw $this->exceptionForError($decoded['error'], $response->status(), $path);
        }

        if ($response->status() === 403) {
            throw new HireHopApiException(
                'HireHop Integration Key was rejected.',
                422,
                'INVALID_INTEGRATION_KEY'
            );
        }

        if (!$response->successful()) {
            throw new HireHopApiException('HireHop request failed.', 502, 'HTTP_ERROR');
        }

        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productsFromPayload(array $payload): array
    {
        $rows = $payload['data'] ?? [];
        if ($rows === null) {
            return [];
        }
        if (!is_array($rows)) {
            throw new HireHopApiException('HireHop returned an unexpected response.', 502, 'INVALID_RESPONSE');
        }

        $products = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = self::canonicalStockId($row['MAIN_ID'] ?? $row['ID'] ?? null);
            if ($id === null) {
                continue;
            }

            if (array_key_exists('TYPE', $row) && $row['TYPE'] !== null && $row['TYPE'] !== '' && (int) $row['TYPE'] !== 2) {
                continue;
            }

            $products[] = [
                'hirehop_stock_id' => $id,
                'name' => $this->text($row['TITLE'] ?? null) ?? '',
                'part_number' => $this->text($row['PART_NUMBER'] ?? null),
                'barcode' => $this->text($row['BARCODE'] ?? null),
                'status' => array_key_exists('STATUS', $row) && is_scalar($row['STATUS']) ? $row['STATUS'] : null,
                'type' => array_key_exists('TYPE', $row) && $row['TYPE'] !== null && $row['TYPE'] !== '' && is_scalar($row['TYPE'])
                    ? (int) $row['TYPE']
                    : null,
            ];
        }

        return $products;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function matchStockOnPage(array $payload, string $stockId): ?array
    {
        $match = null;
        foreach ($this->productsFromPayload($payload) as $product) {
            $this->storeCache($this->cacheKey('item', [$product['hirehop_stock_id']]), $product);
            if ($product['hirehop_stock_id'] === $stockId) {
                $match = $product;
            }
        }

        return $match;
    }

    private function text(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function pqFilter(string $dataIndx, int|string $value): string
    {
        return json_encode([
            'data' => [
                ['dataIndx' => $dataIndx, 'value' => $value],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function filterValue(string $stockId): int|string
    {
        if (strlen($stockId) <= strlen((string) PHP_INT_MAX) && $stockId <= (string) PHP_INT_MAX) {
            return (int) $stockId;
        }

        return $stockId;
    }

    /**
     * Reserve a client-side rate-limit slot, waiting when at the 3/sec or 60/min ceiling.
     * Slots are reserved before the HTTP call so failed responses count toward local limits
     * (mirroring HireHop's X-Request-Count behaviour).
     */
    private function acquireSlot(): void
    {
        $deadline = microtime(true) + max(1, (int) config('hirehop.rate_wait_timeout_seconds', 90));

        while (true) {
            $waitMs = $this->tryReserveSlot();
            if ($waitMs === 0) {
                return;
            }

            if (microtime(true) >= $deadline) {
                Log::warning('HireHop local rate-limit wait timed out', [
                    'company_id' => $this->companyId,
                    'sync_status' => 'failed',
                    'reason' => 'local_rate_wait_timeout',
                ]);
                throw new HireHopApiException(
                    'HireHop rate limit reached. Try again shortly.',
                    429,
                    'HIREHOP_RATE_LIMIT',
                    true,
                );
            }

            $remainingMs = (int) max(1, round(($deadline - microtime(true)) * 1000));
            $sleepMs = min($waitMs, $remainingMs);
            Log::debug('HireHop local rate-limit delay', [
                'company_id' => $this->companyId,
                'delay_ms' => $sleepMs,
                'reason' => 'local_throttle',
            ]);
            $this->sleepMs($sleepMs);
        }
    }

    /**
     * @return int Milliseconds to wait before retrying reservation; 0 when a slot was reserved.
     */
    private function tryReserveSlot(): int
    {
        $lock = null;
        try {
            $lock = Cache::lock('hirehop:rate-lock:'.$this->companyId, 5);
            $lock->block(2);
        } catch (LockTimeoutException $e) {
            return 250;
        } catch (\Throwable $e) {
            $lock = null;
        }

        try {
            return $this->reserveSlotUnderLock();
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (\Throwable $e) {
                    // Lock may have expired; ignore.
                }
            }
        }
    }

    /**
     * @return int Milliseconds to wait before retrying reservation; 0 when a slot was reserved.
     */
    private function reserveSlotUnderLock(): int
    {
        $key = 'hirehop:rate:'.$this->companyId;
        $now = microtime(true);
        $stamps = Cache::get($key, []);
        if (!is_array($stamps)) {
            $stamps = [];
        }

        $kept = [];
        $inLastSecond = 0;
        $oldestKept = null;
        $oldestInLastSecond = null;
        foreach ($stamps as $stamp) {
            if (!is_numeric($stamp)) {
                continue;
            }
            $ts = (float) $stamp;
            $age = $now - $ts;
            if ($age >= 60) {
                continue;
            }
            $kept[] = $ts;
            if ($oldestKept === null || $ts < $oldestKept) {
                $oldestKept = $ts;
            }
            if ($age < 1) {
                $inLastSecond++;
                if ($oldestInLastSecond === null || $ts < $oldestInLastSecond) {
                    $oldestInLastSecond = $ts;
                }
            }
        }

        $maxPerMinute = max(1, (int) config('hirehop.max_requests_per_minute', self::DEFAULT_MAX_REQUESTS_PER_MINUTE));
        $maxPerSecond = max(1, (int) config('hirehop.max_requests_per_second', self::DEFAULT_MAX_REQUESTS_PER_SECOND));

        if ($inLastSecond >= $maxPerSecond && $oldestInLastSecond !== null) {
            return max(1, (int) ceil((1 - ($now - $oldestInLastSecond)) * 1000));
        }

        if (count($kept) >= $maxPerMinute && $oldestKept !== null) {
            return max(1, (int) ceil((60 - ($now - $oldestKept)) * 1000));
        }

        $kept[] = $now;
        Cache::put($key, $kept, 70);

        return 0;
    }

    private function sleepMs(int $delayMs): void
    {
        if ($delayMs <= 0) {
            return;
        }

        // Cap a single sleep to avoid multi-minute usleep blocks when headers are far ahead.
        $delayMs = min($delayMs, 120_000);
        usleep($delayMs * 1000);
    }

    private function cacheKey(string $kind, array $parts): string
    {
        return 'hirehop:'.$kind.':'.$this->companyId.':'.md5((string) json_encode($parts));
    }

    private function cached(string $key): mixed
    {
        if ($this->cacheTtl() < 1) {
            return null;
        }

        return Cache::get($key);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function storeCache(string $key, array $value): void
    {
        $ttl = $this->cacheTtl();
        if ($ttl < 1) {
            return;
        }

        Cache::put($key, $value, $ttl);
    }

    private function cacheTtl(): int
    {
        return max(0, (int) config('hirehop.list_cache_seconds', 60));
    }

    private function redact(string $message): string
    {
        if ($this->token === '') {
            return $message;
        }

        return str_replace($this->token, '[redacted]', $message);
    }

    /**
     * Safe pre-send diagnostics for hire-stock create (no token, no binary payloads).
     *
     * @param  array<string, mixed>  $body
     */
    private function logOutgoingStockCreateDiagnostics(array $body): void
    {
        $title = (string) ($body['TITLE'] ?? '');
        Log::info('HireHop stock create outgoing request diagnostics', [
            'company_id' => $this->companyId,
            'endpoint' => $this->stockSavePath,
            'content_type' => 'application/json',
            'id_value' => $body['ID'] ?? null,
            'id_is_zero' => ((string) ($body['ID'] ?? '')) === '0',
            'title_empty' => trim($title) === '',
            'title_length' => strlen($title),
            'status_value' => $body['STATUS'] ?? null,
            'parameter_names' => array_keys($body),
            'parameter_value_kinds' => $this->bodyValueKinds($body),
        ]);
    }

    /**
     * Safe pre-send diagnostics for job notes (never logs note content).
     *
     * @param  array<string, mixed>  $body
     */
    private function logOutgoingNoteCreateDiagnostics(array $body): void
    {
        $note = (string) ($body['NOTE'] ?? ($body['note'] ?? ''));
        Log::info('HireHop note create outgoing request diagnostics', [
            'company_id' => $this->companyId,
            'endpoint' => $this->notesSavePath,
            'content_type' => 'application/json',
            'main_id' => $body['MAIN_ID'] ?? ($body['main_id'] ?? null),
            'type' => $body['TYPE'] ?? ($body['type'] ?? null),
            'id' => $body['ID'] ?? ($body['id'] ?? null),
            'note_empty' => trim($note) === '',
            'note_length' => strlen($note),
            'has_note_key' => array_key_exists('NOTE', $body) || array_key_exists('note', $body),
            'parameter_names' => array_keys($body),
            'parameter_value_kinds' => $this->bodyValueKinds($body),
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, string>
     */
    private function bodyValueKinds(array $body): array
    {
        $kinds = [];
        foreach ($body as $key => $value) {
            if ($value === null) {
                $kinds[$key] = 'null';
            } elseif (is_bool($value)) {
                $kinds[$key] = 'bool:'.($value ? 'true' : 'false');
            } elseif (is_int($value)) {
                $kinds[$key] = 'int';
            } elseif (is_float($value)) {
                $kinds[$key] = 'float';
            } elseif (is_string($value)) {
                $kinds[$key] = 'string:len='.strlen($value);
            } elseif (is_array($value)) {
                $kinds[$key] = 'array:count='.count($value);
            } else {
                $kinds[$key] = get_debug_type($value);
            }
        }

        return $kinds;
    }

    /**
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string, address: ?string}>
     */
    private function contactsFromAutocompletePayload(array $payload): array
    {
        $rows = array_is_list($payload)
            ? $payload
            : ($payload['data'] ?? ($payload['rows'] ?? null));

        if (!is_array($rows)) {
            return [];
        }

        $contacts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $clientId = $this->scalarId($row['CLIENT_ID'] ?? ($row['client_id'] ?? ($row['cID'] ?? null)));
            $personId = $this->scalarId($row['ID'] ?? ($row['id'] ?? null));
            if ($clientId === null) {
                // Verified autocomplete samples use CLIENT_ID; fall back to ID only when CLIENT_ID absent.
                $clientId = $personId;
            }
            if ($clientId === null) {
                continue;
            }

            $contacts[] = [
                'person_id' => $personId ?? $clientId,
                'client_id' => $clientId,
                'company' => $this->text($row['COMPANY'] ?? ($row['company'] ?? null)),
                'name' => $this->text($row['NAME'] ?? ($row['name'] ?? null)),
                'email' => $this->text($row['EMAIL'] ?? ($row['email'] ?? null)),
                'telephone' => $this->text($row['TELEPHONE'] ?? ($row['telephone'] ?? ($row['CELL'] ?? null))),
                'address' => $this->text($row['ADDRESS'] ?? ($row['address'] ?? null)),
            ];
        }

        return $contacts;
    }

    /**
     * @return list<array{person_id: string, client_id: string, company: ?string, name: ?string, email: ?string, telephone: ?string}>
     */
    private function contactsFromPayload(array $payload): array
    {
        $rows = $payload['rows'] ?? null;
        if (!is_array($rows)) {
            return [];
        }

        $contacts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $data = is_array($row['data'] ?? null) ? $row['data'] : $row;
            $personId = $this->scalarId($data['ID'] ?? ($data['id'] ?? ($row['id'] ?? null)));
            // job client_id must be the address-book company id (cID), not the person id.
            $clientId = $this->scalarId($data['cID'] ?? ($data['CLIENT_ID'] ?? null));
            if ($clientId === null) {
                continue;
            }

            $contacts[] = [
                'person_id' => $personId ?? $clientId,
                'client_id' => $clientId,
                'company' => $this->text($data['COMPANY'] ?? null),
                'name' => $this->text($data['NAME'] ?? null),
                'email' => $this->text($data['EMAIL'] ?? null),
                'telephone' => $this->text($data['TELEPHONE'] ?? ($data['DD'] ?? ($data['CELL'] ?? null))),
            ];
        }

        return $contacts;
    }

    /**
     * First row object from notes_save / notes_list style payloads.
     *
     * @return array<string, mixed>|null
     */
    private function firstNoteRow(array $payload): ?array
    {
        $rows = $payload['rows'] ?? null;
        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $first = array_is_list($rows) ? ($rows[0] ?? null) : $rows;

        return is_array($first) ? $first : null;
    }

    /**
     * Extract a note ID from /php_functions/notes_save.php response shapes.
     *
     * Documented: rows[0].id / rows[0].cells.id (list or object rows).
     */
    private function noteIdFromSavePayload(array $payload): ?string
    {
        $first = $this->firstNoteRow($payload);
        if ($first !== null) {
            $cells = is_array($first['cells'] ?? null) ? $first['cells'] : null;
            $fromRow = $this->scalarId(
                $first['id']
                    ?? ($first['ID'] ?? null)
                    ?? ($cells['id'] ?? null)
                    ?? ($cells['ID'] ?? null)
            );
            if ($fromRow !== null) {
                return $fromRow;
            }
        }

        return $this->scalarId($payload['id'] ?? ($payload['ID'] ?? null));
    }

    /**
     * Extract associated job ID from notes_save response when present.
     * Live flat responses expose MAIN_ID; documented list shape uses cells.job.
     */
    private function noteJobIdFromSavePayload(array $payload): ?string
    {
        $first = $this->firstNoteRow($payload);
        if ($first !== null) {
            $cells = is_array($first['cells'] ?? null) ? $first['cells'] : null;
            $fromRow = $this->scalarId(
                $cells['job']
                    ?? ($cells['JOB'] ?? null)
                    ?? ($cells['MAIN_ID'] ?? null)
                    ?? ($first['job'] ?? null)
                    ?? ($first['JOB'] ?? null)
                    ?? ($first['MAIN_ID'] ?? null)
            );
            if ($fromRow !== null && $fromRow !== '0') {
                return $fromRow;
            }
        }

        return $this->scalarId($payload['MAIN_ID'] ?? ($payload['main_id'] ?? ($payload['JOB'] ?? ($payload['job'] ?? null))));
    }

    /**
     * Extract a hire-stock ID from /modules/stock/save.php response shapes.
     *
     * Documented variants:
     * - rows[0].id
     * - rows[0].data.ID
     * - top-level ID / id
     * Also accept object-shaped rows (non-list).
     */
    private function stockIdFromSavePayload(array $payload): ?string
    {
        $rows = $payload['rows'] ?? null;
        if (is_array($rows) && $rows !== []) {
            $first = array_is_list($rows) ? ($rows[0] ?? null) : $rows;
            if (is_array($first)) {
                $data = is_array($first['data'] ?? null) ? $first['data'] : null;
                $fromRow = $this->scalarId(
                    $first['id']
                        ?? ($first['ID'] ?? null)
                        ?? ($data['ID'] ?? null)
                        ?? ($data['id'] ?? null)
                );
                if ($fromRow !== null) {
                    return $fromRow;
                }
            }
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : null;
        if (is_array($data)) {
            $fromData = $this->scalarId(
                $data['ID'] ?? ($data['id'] ?? (is_array($data[0] ?? null) ? ($data[0]['ID'] ?? ($data[0]['id'] ?? null)) : null))
            );
            if ($fromData !== null) {
                return $fromData;
            }
        }

        return $this->scalarId($payload['ID'] ?? ($payload['id'] ?? null));
    }

    private function scalarId(mixed $value): ?string
    {
        return self::canonicalStockId($value);
    }

    private function normalizePath(string $path): string
    {
        return '/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function urlWithQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }

        $qs = http_build_query($query);

        return $qs === '' ? $url : $url.(str_contains($url, '?') ? '&' : '?').$qs;
    }
}
