<?php

return [
    /*
    |--------------------------------------------------------------------------
    | HireHop API
    |--------------------------------------------------------------------------
    | The base URL is the same for every company. Tokens are stored per company
    | in company_integrations.api_key and are not configured here.
    */
    'base_url' => rtrim((string) env('HIREHOP_API_BASE_URL', 'https://myhirehop.com'), '/'),

    'timeout' => (int) env('HIREHOP_HTTP_TIMEOUT', 15),

    'user_info_path' => '/php_functions/get_user_info.php',

    /*
    | Supported hire-stock list. /modules/stock/list.php is deprecated and is
    | not called. The documented row id is MAIN_ID. Live rows may send ID
    | instead, and MAIN_ID is preferred when both are present.
    */
    'stock_list_path' => '/modules/stock/asset_assign_list.php',

    /*
    | Create / update hire-stock catalogue items (documented hire-stock save).
    | ID=0 creates a new item; TITLE is required for create.
    | Live HireHop accounts also require a valid CATEGORY_ID (error 3 without it).
    */
    'stock_save_path' => '/modules/stock/save.php',

    /*
    | Hire-stock / sales / labour categories via the normal API token (X-TOKEN).
    | Prefer this over /api/integration/get_categories.php for stock create:
    | that Integration API needs a separate Company Settings Integration Key,
    | is documented for testing machines, and does not expose IS_STOCK flags.
    | doc_type: 0=All, 2=Hire, 5=Sales, 8=Labour.
    */
    'categories_list_path' => '/php_functions/categories_list.php',

    /*
    | Create a category. ID=0 inserts. The response category is `changed`
    | (a list of category objects, each with ID). Documented on
    | https://www.hirehop.com/api_documentation/ — Save a category.
    */
    'categories_save_path' => '/php_functions/categories_save.php',

    'categories_hire_doc_type' => 2,

    /*
    | Integration API categories (testing machines). Requires Integration Key
    | (not the API token). Not used for automatic hire-stock create.
    */
    'integration_categories_path' => '/api/integration/get_categories.php',

    /*
    | Confirmed HireHop API Documentation endpoints used by rental-job sync.
    | https://www.hirehop.com/api_documentation/
    */
    /*
    | Legacy contacts list (EMAIL/COMPANY filters). Prefer name_autocomplete for
    | matching; list remains available for compatibility.
    */
    'contacts_list_path' => '/modules/contacts/list.php',

    'contacts_save_path' => '/modules/contacts/save.php',

    /*
    | Verified contact autocomplete used for rental-job customer matching.
    | Response is a JSON array of {ID, NAME, COMPANY, CLIENT_ID, EMAIL, ADDRESS}.
    */
    'contacts_autocomplete_path' => '/modules/contacts/name_autocomplete.php',

    /*
    | Verified contact creation for rental-job sync. Response uses lowercase id.
    */
    'job_save_contact_path' => '/php_functions/job_save_contact.php',

    'job_save_path' => '/php_functions/job_save.php',

    /*
    | Create / edit notes via POST /php_functions/notes_save.php.
    | Live API requires uppercase JSON keys: MAIN_ID, TYPE, ID (0=create), NOTE.
    | Lowercase `note` yields error 321. TYPE=1 is Job (lang types[1]="Job").
    | https://www.hirehop.com/api_documentation/ — Save note(s)
    */
    'notes_save_path' => '/php_functions/notes_save.php',

    'notes_list_path' => '/php_functions/notes_list.php',

    'notes_job_type' => 1,

    'job_data_path' => '/api/job_data.php',

    /*
    | Creates/updates a job and can add hire/sales/labour items in one call.
    | Hire stock keys use prefix "b" + stock id (documented on save_job.php).
    | Rental-job sync keeps two-step create (job_save) + items (save_job) until
    | combined create+items retry/partial-failure behaviour is verified.
    */
    'save_job_path' => '/api/save_job.php',

    /*
    | Seconds after which a processing lock without a HireHop job ID is treated
    | as stale and may be reclaimed by a new attempt.
    */
    'processing_lock_seconds' => (int) env('HIREHOP_PROCESSING_LOCK_SECONDS', 300),

    'list_rows_default' => 20,

    'list_rows_min' => 20,

    'list_rows_max' => 200,

    'contacts_list_rows' => 25,

    'list_cache_seconds' => (int) env('HIREHOP_LIST_CACHE_SECONDS', 60),

    /*
    | Base delay before retrying after HTTP 429 / HireHop error 327 / transient
    | GET failures. Doubled on each attempt (exponential backoff), capped by
    | retry_max_delay_ms. When X-RateLimit-Available is present, the later of
    | that time and the backoff delay is used. 5000 matches HireHop loop guidance.
    */
    'retry_delay_ms' => (int) env('HIREHOP_RETRY_DELAY_MS', 5000),

    'retry_max_delay_ms' => (int) env('HIREHOP_RETRY_MAX_DELAY_MS', 60000),

    /*
    | Maximum attempts per API call (initial try + retries). Rate-limit responses
    | (429 / error 327) are retried for reads and writes — HireHop rejected the
    | request so creates are safe to repeat. Network timeouts retry for GET only.
    */
    'max_retries' => (int) env('HIREHOP_MAX_RETRIES', 3),

    /*
    | Maximum time spent waiting for a local rate-limit slot before failing.
    */
    'rate_wait_timeout_seconds' => (int) env('HIREHOP_RATE_WAIT_TIMEOUT_SECONDS', 90),

    'log_response_preview_max' => (int) env('HIREHOP_LOG_RESPONSE_PREVIEW_MAX', 8000),

    /*
    | Client-side guardrails matching HireHop's documented 60/min and 3/sec limits.
    | Tests may raise these to exercise multi-call flows without artificial 429s.
    | Failed requests are counted locally (slot reserved before the HTTP call) and
    | HireHop also counts failures toward X-Request-Count.
    */
    'max_requests_per_minute' => (int) env('HIREHOP_MAX_REQUESTS_PER_MINUTE', 60),

    'max_requests_per_second' => (int) env('HIREHOP_MAX_REQUESTS_PER_SECOND', 3),

    /*
    | Short TTL for categories_list responses. Stock creates in a multi-product
    | rental sync call listCategories() once per unmapped product; caching avoids
    | repeated live catalogue lookups within the same sync window.
    */
    'categories_cache_seconds' => (int) env('HIREHOP_CATEGORIES_CACHE_SECONDS', 120),
];
