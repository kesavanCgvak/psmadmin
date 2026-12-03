<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\InventoryMasterImage;
use App\Models\Product;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Brand;
use App\Models\LinearUnit;
use App\Models\WeightUnit;
use App\Services\BulkDeletionService;
use App\Services\InventoryAi\AiProviderFactory;
use App\Services\InventoryAi\InventorySpecificationEnrichmentService;
use App\Support\AdminListLength;
use App\Support\InventoryImageManagementService;
use App\Support\InventoryImageSyncService;
use App\Support\InventoryProductSearch;
use App\Support\ProductNameNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductController extends Controller
{
    /**
     * Largest page the products DataTable may load in one response.
     * "All" is browsed in batches of this size when the filtered total is larger.
     */
    public const PRODUCT_LIST_MAX_PAGE_SIZE = AdminListLength::MAX_PAGE_SIZE;
    /**
     * Display a listing of the products.
     */
    public function index(Request $request)
    {
        $query = Product::select(['id', 'category_id', 'brand_id', 'sub_category_id', 'model', 'psm_code', 'is_verified', 'created_at'])
            ->with([
                'category:id,name',
                'subCategory:id,name',
                'brand:id,name'
            ]);

        // Handle sorting
        $sortBy = $request->get('sort', 'created_at');
        $sortOrder = $request->get('order', 'desc');

        // Validate sort column to prevent SQL injection
        $allowedSorts = ['id', 'model', 'psm_code', 'created_at'];
        if (!in_array($sortBy, $allowedSorts)) {
            $sortBy = 'created_at';
        }

        // Validate sort order
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        $products = $query->orderBy($sortBy, $sortOrder)->paginate(25);

        $bulkEditCategories = Cache::remember('categories_list', 3600, function () {
            return Category::select(['id', 'name'])->orderBy('name')->get();
        });

        $bulkEditBrands = Cache::remember('brands_list', 3600, function () {
            return Brand::select(['id', 'name'])->orderBy('name')->get();
        });

        $bulkEditSubCategories = SubCategory::query()
            ->select(['id', 'name', 'category_id'])
            ->with('category:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (SubCategory $subCategory) {
                return [
                    'id' => $subCategory->id,
                    'name' => $subCategory->name,
                    'category_id' => $subCategory->category_id,
                    'category_name' => $subCategory->category->name ?? '',
                ];
            })
            ->values();

        return view('admin.products.products.index', compact(
            'products',
            'bulkEditCategories',
            'bulkEditBrands',
            'bulkEditSubCategories'
        ));
    }

    /**
     * Get products data for DataTables (server-side processing)
     */
    public function getProductsData(Request $request)
    {
        try {
            $query = Product::select([
                'id', 'category_id', 'brand_id', 'sub_category_id', 'model', 'psm_code', 'is_verified', 'created_at',
                'height', 'width', 'length', 'weight', 'linear_unit_id', 'weight_unit_id', 'replacement_price'
            ])
                ->with([
                    'category:id,name',
                    'subCategory:id,name',
                    'brand:id,name',
                    'linearUnit:id,code',
                    'weightUnit:id,code'
                ]);

            // Handle DataTables parameters
            $draw = $request->get('draw');
            $start = max(0, (int) $request->input('start', 0));
            $length = AdminListLength::resolve($request);
            if ($length instanceof JsonResponse) {
                return $length;
            }
            $search = $request->get('search', []);
            $searchValue = is_array($search) && isset($search['value']) ? trim((string) $search['value']) : '';
            $order = $request->get('order', []);
            $orderColumn = (is_array($order) && isset($order[0]['column'])) ? $order[0]['column'] : 0;
            $orderDir = (is_array($order) && isset($order[0]['dir'])) ? $order[0]['dir'] : 'desc';

            // Column mapping for ordering (DataTables column index => database column)
            // Columns: 0=checkbox, 1=id, 2=brand, 3=model, 4=category, 5=sub_category, 6=psm_code, 7=replacement_price, 8=dimensions, 9=is_verified, 10=created_at, 11=actions
            $sortColumnMap = [
                0 => null, 1 => 'id', 2 => 'brand_id', 3 => 'model', 4 => 'category_id', 5 => 'sub_category_id',
                6 => 'psm_code', 7 => 'replacement_price', 8 => null, 9 => 'is_verified', 10 => 'created_at', 11 => null,
            ];
            $orderColumnName = $sortColumnMap[$orderColumn] ?? 'created_at';
            if ($orderColumnName === null) {
                $orderColumnName = 'created_at';
            }

            // Apply unverified filter if requested
            if ($request->has('unverified_only') && $request->get('unverified_only') == '1') {
                $query->where('is_verified', 0);
            }

            // Brand, category, and sub-category filters combine with AND, search, and pagination.
            // "none" matches a missing relation: null, unassigned, or an id the list renders as a dash.
            foreach ([
                'brand_id' => 'brand',
                'category_id' => 'category',
                'sub_category_id' => 'subCategory',
            ] as $filterColumn => $relation) {
                $this->applyProductCatalogFilter($query, $request->input($filterColumn), $filterColumn, $relation);
            }

            // Apply search filter (AND across whitespace-separated keywords; OR across fields)
            if ($searchValue !== '') {
                InventoryProductSearch::applyToProductQuery($query, $searchValue, true);
            }

            // Get total count before filtering
            $totalRecords = Product::count();

            // Get filtered count
            $filteredRecords = $query->count();

            $this->applyProductsTableOrder($query, $orderColumnName, $orderDir);

            $products = $query->skip($start)
                ->take($length)
                ->get();

            // Prepare data for DataTables
            $data = [];
            foreach ($products as $product) {
                $specs = $this->productListSpecPayload($product);

                $data[] = [
                    'checkbox' => '', // Placeholder for checkbox column (rendered client-side)
                    'id' => $product->id,
                    'brand' => $product->brand ? $product->brand->name : '—',
                    'model' => $product->model,
                    'category' => $product->category ? $product->category->name : '—',
                    'sub_category' => $product->subCategory ? $product->subCategory->name : '—',
                    'psm_code' => $product->psm_code ?? '—',
                    'replacement_price' => $product->replacement_price !== null ? number_format($product->replacement_price, 2) : '—',
                    'dimensions' => $specs['dimensions'],
                    'weight' => $specs['weight'],
                    'is_verified' => $product->is_verified ?? 0,
                    'created_at' => $product->created_at ? $product->created_at->format('M d, Y') : '—',
                    'actions' => $this->getActionButtons($product)
                ];
            }

            return response()->json([
                'draw' => intval($draw),
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);
        } catch (\Exception $e) {
            \Log::error('DataTables Products Error: ' . $e->getMessage());
            return response()->json([
                'draw' => intval($request->get('draw', 1)),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Error loading products data: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Optional catalog filter. A positive id matches that record. "none" matches products
     * whose relation is missing, which is what the products list renders as a dash.
     */
    private function applyProductCatalogFilter($query, mixed $value, string $column, string $relation): void
    {
        if (! is_string($value) && ! is_int($value)) {
            return;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return;
        }

        if ($value === 'none') {
            $query->whereDoesntHave($relation);

            return;
        }

        $filterId = filter_var($value, FILTER_VALIDATE_INT);
        if ($filterId !== false && $filterId > 0) {
            $query->where('inventory_master.'.$column, $filterId);
        }
    }

    /**
     * Apply DataTables column sort to the products query (works with or without an active search).
     */
    private function applyProductsTableOrder($query, string $orderColumnName, string $orderDir): void
    {
        $orderDir = in_array($orderDir, ['asc', 'desc'], true) ? $orderDir : 'desc';

        switch ($orderColumnName) {
            case 'brand_id':
                $query->orderBy(
                    Brand::query()->select('name')->whereColumn('brands.id', 'inventory_master.brand_id')->limit(1),
                    $orderDir
                );
                break;
            case 'category_id':
                $query->orderBy(
                    Category::query()->select('name')->whereColumn('categories.id', 'inventory_master.category_id')->limit(1),
                    $orderDir
                );
                break;
            case 'sub_category_id':
                $query->orderBy(
                    SubCategory::query()->select('name')->whereColumn('sub_categories.id', 'inventory_master.sub_category_id')->limit(1),
                    $orderDir
                );
                break;
            default:
                $query->orderBy('inventory_master.' . $orderColumnName, $orderDir);
                break;
        }

        $query->orderBy('inventory_master.id', 'asc');
    }

    /**
     * Generate action buttons HTML for DataTables
     */
    private function getActionButtons($product)
    {
        $viewUrl = route('admin.products.show', $product);
        $editUrl = route('admin.products.edit', $product);
        $cloneUrl = route('admin.products.clone', $product);
        $deleteUrl = route('admin.products.destroy', $product);

        $productName = htmlspecialchars((string) ($product->model ?? ''), ENT_QUOTES, 'UTF-8');

        $actions = '
            <div class="btn-group">
                <a href="' . $viewUrl . '" class="btn btn-info btn-sm" title="View">
                    <i class="fas fa-eye"></i>
                </a>
                <a href="' . $editUrl . '" class="btn btn-warning btn-sm" title="Edit">
                    <i class="fas fa-edit"></i>
                </a>';

        $actions .= '
            <button type="button" class="btn btn-primary btn-sm enrich-product-btn" title="AI Enrichment" data-product-id="' . $product->id . '" data-product-name="' . $productName . '">
                <i class="fas fa-robot"></i>
            </button>';

        $actions .= '
                <a href="' . $cloneUrl . '" class="btn btn-success btn-sm" title="Clone" onclick="return confirm(\'Are you sure you want to clone this product? A new product will be created with \' (clone)\' appended to the model name.\');">
                    <i class="fas fa-copy"></i>
                </a>
                <button type="button" class="btn btn-secondary btn-sm merge-product-btn" title="Merge/Replace" data-product-id="' . $product->id . '" data-product-name="' . htmlspecialchars($product->model) . '" data-psm-code="' . htmlspecialchars($product->psm_code ?? '') . '">
                    <i class="fas fa-code-branch"></i>
                </button>
                <form action="' . $deleteUrl . '" method="POST" class="d-inline" onsubmit="return confirm(\'Are you sure you want to delete this product?\');">
                    ' . csrf_field() . '
                    <input type="hidden" name="_method" value="DELETE">
                    <button type="submit" class="btn btn-danger btn-sm" title="Delete">
                        <i class="fas fa-trash"></i>
                    </button>
                </form>
            </div>
        ';

        return $actions;
    }

    /**
     * Clone an existing product
     * Creates a new product with all fields copied except PSM Code (generated new)
     * Model name is appended with " (clone)" for easy identification
     */
    public function clone(Product $product)
    {
        try {
            // Create a new product with all fields copied except PSM Code
            $clonedProduct = $product->replicate();

            // Generate new PSM Code (using existing logic)
            $clonedProduct->psm_code = $this->generateNextPsmCode();

            // Append " (clone)" to the model name
            $clonedProduct->model = $product->model . ' (clone)';

            // Set is_verified to 0 for cloned products (they need verification)
            $clonedProduct->is_verified = 0;

            // Clear the ID and timestamps so it creates a new record
            $clonedProduct->id = null;
            $clonedProduct->created_at = null;
            $clonedProduct->updated_at = null;

            // Clear normalized fields - they will be regenerated automatically via model boot
            $clonedProduct->normalized_model = null;
            $clonedProduct->normalized_full_name = null;

            // Save the cloned product (normalization will happen automatically via model boot)
            $clonedProduct->save();

            // Clear related caches when a product is cloned
            Cache::forget('categories_list');
            Cache::forget('subcategories_list');
            Cache::forget('brands_list');

            return redirect()->route('admin.products.edit', $clonedProduct)
                ->with('success', 'Product cloned successfully. You can now edit the cloned product.');

        } catch (\Exception $e) {
            return redirect()->route('admin.products.index')
                ->with('error', 'Failed to clone product: ' . $e->getMessage());
        }
    }

    /**
     * Show the form for creating a new product.
     */
    public function create()
    {
        $categories = Cache::remember('categories_list', 3600, function () {
            return Category::select(['id', 'name'])->orderBy('name')->get();
        });

        // Only load sub-categories for the selected category (if one exists from old input)
        // This prevents showing all sub-categories when a category is already selected
        $selectedCategoryId = old('category_id');
        if ($selectedCategoryId) {
            $subCategories = SubCategory::select(['id', 'name', 'category_id'])
                ->where('category_id', $selectedCategoryId)
                ->orderBy('name')
                ->get();
        } else {
            // If no category selected, pass empty collection
            $subCategories = collect([]);
        }

        $brands = Cache::remember('brands_list', 3600, function () {
            return Brand::select(['id', 'name'])->orderBy('name')->get();
        });

        $linearUnits = LinearUnit::where('is_active', true)->orderBy('code')->get(['id', 'name', 'code']);
        $weightUnits = WeightUnit::where('is_active', true)->orderBy('code')->get(['id', 'name', 'code']);

        // Generate the next PSM code for the form
        $nextPsmCode = $this->generateNextPsmCode();

        return view('admin.products.products.create', compact('categories', 'subCategories', 'brands', 'linearUnits', 'weightUnits', 'nextPsmCode'));
    }

    /**
     * Store a newly created product in storage.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'category_id' => 'nullable|exists:categories,id',
            'sub_category_id' => 'nullable|exists:sub_categories,id',
            'brand_id' => 'nullable|exists:brands,id',
            'model' => 'required|string|max:255',
            'webpage_url' => 'nullable|url|max:2048',
            'height' => 'nullable|numeric',
            'width' => 'nullable|numeric',
            'length' => 'nullable|numeric',
            'weight' => 'nullable|numeric',
            'linear_unit_id' => 'nullable|exists:linear_units,id',
            'weight_unit_id' => 'nullable|exists:weight_units,id',
            'replacement_price' => 'nullable|numeric',
            'country_of_origin' => 'nullable|string|max:100',
            'iso_code_2' => 'nullable|string|max:2',
            'iso_code_3' => 'nullable|string|max:3',
            'hsn_code' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        // Check for duplicate products using normalized name comparison
        $productName = trim($request->input('model'));
        $normalizedName = $this->normalizeProductName($productName);
        $brandId = $request->input('brand_id');

        $existingProduct = $this->findSimilarProduct($normalizedName, $brandId);

        if ($existingProduct) {
            return redirect()->back()
                ->withErrors(['model' => 'A product with a similar name already exists: "' . $existingProduct->model . '" (ID: ' . $existingProduct->id . ')'])
                ->withInput()
                ->with('duplicate_product', [
                    'id' => $existingProduct->id,
                    'model' => $existingProduct->model,
                    'psm_code' => $existingProduct->psm_code,
                    'brand' => $existingProduct->brand->name ?? 'N/A',
                    'category' => $existingProduct->category->name ?? 'N/A',
                ]);
        }

        // Generate automatic PSM Code
        $psmCode = $this->generateNextPsmCode();

        $productData = $this->prepareProductData($request->all());
        $productData['is_verified'] = 1; // Automatically verify new products created via admin panel
        $productData['psm_code'] = $psmCode;

        Product::create($productData);

        // Clear related caches when a new product is created
        Cache::forget('categories_list');
        Cache::forget('subcategories_list');
        Cache::forget('brands_list');

        return redirect()->route('admin.products.index')
            ->with('success', 'Product created successfully.');
    }

    /**
     * Display the specified product.
     */
    public function show(Product $product)
    {
        $product->load([
            'category',
            'subCategory',
            'brand',
            'equipments.company:id,name',
            'linearUnit',
            'weightUnit',
            'masterImages' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
        ]);

        // Soft-deleted company_inventory rows are excluded by Equipment SoftDeletes.
        // Marketplace visibility flags are intentionally not applied for admin.
        $owningCompanies = $product->equipments
            ->filter(fn ($equipment) => $equipment->company_id !== null)
            ->groupBy('company_id')
            ->map(function ($rows) {
                $first = $rows->first();

                return (object) [
                    'company_id' => $first->company_id,
                    'name' => $first->company?->name ?? 'Unknown Company',
                    'quantity' => (int) $rows->sum('quantity'),
                ];
            })
            ->sortBy(fn ($company) => mb_strtolower($company->name))
            ->values();

        $totalCompanies = $owningCompanies->count();
        $totalEquipmentQuantity = (int) $owningCompanies->sum('quantity');

        return view('admin.products.products.show', compact(
            'product',
            'owningCompanies',
            'totalCompanies',
            'totalEquipmentQuantity'
        ));
    }

    /**
     * Show the form for editing the specified product.
     */
    public function edit(Product $product)
    {
        $categories = Cache::remember('categories_list', 3600, function () {
            return Category::select(['id', 'name'])->orderBy('name')->get();
        });

        // Use old category_id if available (from validation errors), otherwise use product's category_id
        $categoryId = old('category_id', $product->category_id);

        $subCategories = SubCategory::select(['id', 'name', 'category_id'])
            ->where('category_id', $categoryId)
            ->orderBy('name')
            ->get();

        $brands = Cache::remember('brands_list', 3600, function () {
            return Brand::select(['id', 'name'])->orderBy('name')->get();
        });

        $linearUnits = LinearUnit::where('is_active', true)->orderBy('code')->get(['id', 'name', 'code']);
        $weightUnits = WeightUnit::where('is_active', true)->orderBy('code')->get(['id', 'name', 'code']);

        $product->load(['masterImages' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')]);

        return view('admin.products.products.edit', compact('product', 'categories', 'subCategories', 'brands', 'linearUnits', 'weightUnits'));
    }

    /**
     * Update the specified product in storage.
     */
    public function update(Request $request, Product $product)
    {
        $validator = Validator::make($request->all(), [
            'category_id' => 'nullable|exists:categories,id',
            'sub_category_id' => 'nullable|exists:sub_categories,id',
            'brand_id' => 'nullable|exists:brands,id',
            'model' => 'required|string|max:255',
            'psm_code' => 'nullable|string|max:255|unique:inventory_master,psm_code,' . $product->id,
            'webpage_url' => 'nullable|url|max:2048',
            'height' => 'nullable|numeric',
            'width' => 'nullable|numeric',
            'length' => 'nullable|numeric',
            'weight' => 'nullable|numeric',
            'linear_unit_id' => 'nullable|exists:linear_units,id',
            'weight_unit_id' => 'nullable|exists:weight_units,id',
            'replacement_price' => 'nullable|numeric',
            'country_of_origin' => 'nullable|string|max:100',
            'iso_code_2' => 'nullable|string|max:2',
            'iso_code_3' => 'nullable|string|max:3',
            'hsn_code' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $product->update($this->prepareProductData($request->all()));

        // Clear related caches when a product is updated
        Cache::forget('categories_list');
        Cache::forget('subcategories_list');
        Cache::forget('brands_list');

        return redirect()->route('admin.products.index')
            ->with('success', 'Product updated successfully.');
    }

    /**
     * Remove the specified product from storage.
     */
    public function destroy(Product $product)
    {
        // Relation checks before deletion
        if ($product->equipments()->exists()) {
            return redirect()->route('admin.products.index')
                ->with('error', 'Cannot delete — this product is linked to Company Inventory.');
        }
        if ($product->rentalJobProducts()->exists()) {
            return redirect()->route('admin.products.index')
                ->with('error', 'Cannot delete — this product is used in rental jobs.');
        }
        if ($product->supplyJobProducts()->exists()) {
            return redirect()->route('admin.products.index')
                ->with('error', 'Cannot delete — this product is used in supply jobs.');
        }

        try {
            $product->delete();

            // Clear related caches when a product is deleted
            Cache::forget('categories_list');
            Cache::forget('subcategories_list');
            Cache::forget('brands_list');

            return redirect()->route('admin.products.index')
                ->with('success', 'Product deleted successfully.');
        } catch (\Exception $e) {
            return redirect()->route('admin.products.index')
                ->with('error', 'Cannot delete product. ' . $e->getMessage());
        }
    }

    /**
     * Generate the next PSM Code automatically (always PSM format)
     */
    // private function generateNextPsmCode()
    // {
    //     // Get the latest PSM code from the database (handle both PSM-XXX and PSMXXX formats)
    //     $latestProduct = Product::whereNotNull('psm_code')
    //         ->where(function ($query) {
    //             $query->where('psm_code', 'like', 'PSM-%')
    //                 ->orWhere('psm_code', 'like', 'PSM%');
    //         })
    //         ->orderByRaw('CAST(SUBSTRING(psm_code, 5) AS UNSIGNED) DESC')
    //         ->first();

    //     if ($latestProduct && $latestProduct->psm_code) {
    //         // Extract the number from the latest PSM code (handle both formats)
    //         $latestCode = $latestProduct->psm_code;
    //         if (preg_match('/PSM[_](\d+)/', $latestCode, $matches)) {
    //             $nextNumber = intval($matches[1]) + 1;
    //             return 'PSM_' . str_pad($nextNumber, 5, '0', STR_PAD_LEFT);
    //         }
    //     }

    //     // If no existing PSM codes or format doesn't match, start with PSM_00001
    //     return 'PSM_00001';
    // }
    private function generateNextPsmCode(): string
    {
        // Get the highest numeric part from existing PSM codes (legacy + new)
        $latestNumber = Product::whereNotNull('psm_code')
            ->selectRaw("
            MAX(
                CAST(
                    REGEXP_REPLACE(psm_code, '[^0-9]', '')
                AS UNSIGNED)
            ) AS max_number
        ")
            ->value('max_number');

        $nextNumber = ($latestNumber ?? 0) + 1;

        // ✅ NEW FORMAT ONLY (NO UNDERSCORE)
        return 'PSM' . str_pad($nextNumber, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Prepare product data for create/update - convert empty strings to null for optional fields.
     */
    protected function prepareProductData(array $data): array
    {
        $optionalFields = [
            'height', 'width', 'length', 'weight',
            'linear_unit_id', 'weight_unit_id',
            'replacement_price',
            'country_of_origin', 'iso_code_2', 'iso_code_3', 'hsn_code',
        ];

        foreach ($optionalFields as $field) {
            if (isset($data[$field]) && $data[$field] === '') {
                $data[$field] = null;
            }
        }

        return $data;
    }

    /**
     * Normalize product name for comparison
     * Handles case-insensitive, word-order independent comparison
     */
    protected function normalizeProductName(string $productName): string
    {
        return ProductNameNormalizer::normalize($productName);
    }

    /**
     * Find similar products based on normalized name and brand
     */
    protected function findSimilarProduct(string $normalizedName, ?int $brandId): ?Product
    {
        // Get all products with their relationships
        $query = Product::with(['brand', 'category', 'subCategory']);

        // If brand is specified, prioritize products from the same brand
        if ($brandId) {
            $query->where('brand_id', $brandId);
        }

        $products = $query->get();

        foreach ($products as $product) {
            $existingNormalized = $this->normalizeProductName($product->model);

            // Check for exact match after normalization
            if ($existingNormalized === $normalizedName) {
                return $product;
            }

            // Check for high similarity (fuzzy matching)
            $similarity = $this->calculateSimilarity($normalizedName, $existingNormalized);
            if ($similarity >= 0.85) { // 85% similarity threshold
                return $product;
            }
        }

        return null;
    }

    /**
     * Calculate similarity between two normalized product names
     */
    protected function calculateSimilarity(string $name1, string $name2): float
    {
        // Convert to arrays of words
        $words1 = explode(' ', $name1);
        $words2 = explode(' ', $name2);

        // Calculate Jaccard similarity
        $intersection = array_intersect($words1, $words2);
        $union = array_unique(array_merge($words1, $words2));

        if (empty($union)) {
            return 0;
        }

        return count($intersection) / count($union);
    }

    /**
     * Bulk delete multiple products.
     */
    public function bulkDelete(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array',
            'product_ids.*' => 'exists:inventory_master,id'
        ]);

        $products = Product::whereIn('id', $request->product_ids)->get();
        $service = new BulkDeletionService();

        $result = $service->deleteWithChecks($products->all(), [
            function (Product $product) {
                if ($product->equipments()->exists()) {
                    return 'Cannot delete — this product is linked to Company Inventory.';
                }
                if ($product->rentalJobProducts()->exists()) {
                    return 'Cannot delete — this product is used in rental jobs.';
                }
                if ($product->supplyJobProducts()->exists()) {
                    return 'Cannot delete — this product is used in supply jobs.';
                }
                return null;
            },
        ]);

        $deletedCount = $result['deleted_count'];
        $errors = $result['errors'];
        $blocked = $result['blocked'];

        $messageParts = [];
        if ($deletedCount > 0) {
            $messageParts[] = "Successfully deleted {$deletedCount} product/products.";
        }
        if (!empty($blocked)) {
            $blockedList = array_map(function ($b) {
                return $b['label'] . ' — ' . $b['reason'];
            }, $blocked);
            $messageParts[] = 'Skipped: ' . implode('; ', $blockedList);
        }
        if (!empty($errors)) {
            $messageParts[] = 'Errors: ' . implode('; ', $errors);
        }

        $message = implode(' ', $messageParts) ?: 'No products were deleted.';
        $success = $deletedCount > 0;

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => $success,
                'message' => $message,
                'deleted_count' => $deletedCount,
                'blocked' => $blocked,
                'errors' => $errors
            ]);
        }

        return redirect()->route('admin.products.index')
            ->with($success ? 'success' : 'error', $message);
    }

    /**
     * Get subcategories by category (AJAX endpoint)
     */
    public function getSubCategoriesByCategory($categoryId)
    {
        $subCategories = SubCategory::where('category_id', $categoryId)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($subCategories);
    }

    /**
     * Search products for merge modal (AJAX endpoint)
     */
    public function searchProducts(Request $request)
    {
        $search = $request->get('search', '');
        $excludeId = $request->get('exclude_id');

        $query = Product::select(['id', 'model', 'psm_code', 'brand_id', 'category_id'])
            ->with(['brand:id,name', 'category:id,name']);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        $searchTrim = trim((string) $search);
        if ($searchTrim !== '') {
            InventoryProductSearch::applyToProductQuery($query, $searchTrim, true);
            InventoryProductSearch::applyRelevanceOrderToProductQuery($query, $searchTrim);
        } else {
            $query->orderBy('model');
        }

        $products = $query->limit(20)->get();

        $results = [];
        foreach ($products as $product) {
            $results[] = [
                'id' => $product->id,
                'model' => $product->model,
                'psm_code' => $product->psm_code ?? '—',
                'brand' => $product->brand ? $product->brand->name : '—',
                'category' => $product->category ? $product->category->name : '—',
            ];
        }

        return response()->json($results);
    }

    /**
     * Merge/Replace product - merge wrong product into correct product
     *
     * Enhanced logic:
     * 1. Check all companies that have inventory records for both Product A and Product B
     * 2. For each company:
     *    - If company has both: Add quantity of Product A to Product B, then delete Product A record
     *    - If company only has Product A: Update product_id to Product B
     * 3. After updating quantities: Delete remaining Product A inventory records
     * 4. Finally: Delete Product A from products table
     */
    public function merge(Request $request, Product $product)
    {
        $validator = Validator::make($request->all(), [
            'correct_product_id' => 'required|exists:inventory_master,id|different:id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid product selected.',
                'errors' => $validator->errors()
            ], 422);
        }

        $wrongProductId = $product->id; // Product A (duplicate)
        $correctProductId = $request->input('correct_product_id'); // Product B (correct)

        if ($wrongProductId == $correctProductId) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot merge a product with itself.'
            ], 422);
        }

        $correctProduct = Product::findOrFail($correctProductId);

        try {
            DB::beginTransaction();

            // Step 1: Handle equipments (inventory) table with quantity merging logic
            $this->mergeEquipmentInventory($wrongProductId, $correctProductId);

            // Step 2: Update other tables that reference product_id (no quantity merging needed)
            // Update supply_job_products table
            DB::table('supply_job_products')
                ->where('product_id', $wrongProductId)
                ->update(['product_id' => $correctProductId]);

            // Update rental_job_products table
            DB::table('rental_job_products')
                ->where('product_id', $wrongProductId)
                ->update(['product_id' => $correctProductId]);

            // Check if there are any other tables with product_id references
            // Update job_items table if it exists
            if (Schema::hasTable('job_items')) {
                DB::table('job_items')
                    ->where('product_id', $wrongProductId)
                    ->update(['product_id' => $correctProductId]);
            }

            // Step 3: Delete the wrong product from products table
            $product->delete();

            DB::commit();

            // Clear related caches
            Cache::forget('categories_list');
            Cache::forget('subcategories_list');
            Cache::forget('brands_list');

            return response()->json([
                'success' => true,
                'message' => 'Product merged successfully. All references have been updated.'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Product merge error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error merging products: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Merge equipment inventory records by company
     *
     * Logic:
     * - For companies with both Product A and Product B:
     *   * Sum all Product A quantities for that company
     *   * Add to the first Product B record for that company
     *   * Delete all Product A records
     * - For companies with only Product A: Update product_id to Product B
     * - Delete any remaining Product A records (safety check)
     */
    private function mergeEquipmentInventory(int $wrongProductId, int $correctProductId)
    {
        // Eloquent queries exclude soft-deleted rows and record an audit entry per change.
        $wrongProductEquipments = Equipment::query()
            ->where('product_id', $wrongProductId)
            ->get()
            ->groupBy('company_id');

        $companiesWithCorrectProduct = Equipment::query()
            ->where('product_id', $correctProductId)
            ->pluck('company_id')
            ->unique()
            ->all();

        foreach ($wrongProductEquipments as $companyId => $equipmentRecords) {
            if (in_array($companyId, $companiesWithCorrectProduct)) {
                $totalQuantityToMerge = $equipmentRecords->sum(function ($record) {
                    return $record->quantity ?? 0;
                });

                if ($totalQuantityToMerge > 0) {
                    $firstCorrectEquipment = Equipment::query()
                        ->where('product_id', $correctProductId)
                        ->where('company_id', $companyId)
                        ->orderBy('id')
                        ->first();

                    if ($firstCorrectEquipment) {
                        $firstCorrectEquipment->increment('quantity', $totalQuantityToMerge);
                    }
                }

                foreach ($equipmentRecords as $equipment) {
                    $equipment->delete();
                }
            } else {
                foreach ($equipmentRecords as $equipment) {
                    $equipment->update(['product_id' => $correctProductId]);
                }
            }
        }

        Equipment::query()
            ->where('product_id', $wrongProductId)
            ->get()
            ->each(function (Equipment $equipment) {
                $equipment->delete();
            });
    }

    /**
     * Bulk verify products
     */
    public function bulkVerify(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_ids' => 'required|array',
            'product_ids.*' => 'exists:inventory_master,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid product IDs provided.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $productIds = $request->input('product_ids');
            $updated = Product::whereIn('id', $productIds)
                ->update(['is_verified' => 1]);

            // Clear related caches
            Cache::forget('categories_list');
            Cache::forget('subcategories_list');
            Cache::forget('brands_list');

            return response()->json([
                'success' => true,
                'message' => "Successfully verified {$updated} product/products.",
                'updated_count' => $updated
            ]);
        } catch (\Exception $e) {
            \Log::error('Bulk verify error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error verifying products: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Bulk update category, sub-category, and/or brand for selected products.
     * Only fields present in the request are changed.
     */
    public function bulkUpdate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|min:1',
            'category_id' => 'sometimes|required|integer|exists:categories,id',
            'sub_category_id' => 'sometimes|required|integer|exists:sub_categories,id',
            'brand_id' => 'sometimes|required|integer|exists:brands,id',
        ], [
            'product_ids.required' => 'Select at least one product.',
            'product_ids.array' => 'Select at least one product.',
            'product_ids.min' => 'Select at least one product.',
            'product_ids.*.integer' => 'One or more selected products are invalid.',
            'category_id.required' => 'Select a category to update.',
            'category_id.exists' => 'The selected category does not exist.',
            'sub_category_id.required' => 'Select a sub-category to update.',
            'sub_category_id.exists' => 'The selected sub-category does not exist.',
            'brand_id.required' => 'Select a brand to update.',
            'brand_id.exists' => 'The selected brand does not exist.',
        ]);

        $validator->after(function ($validator) use ($request) {
            if (! $request->exists('category_id') && ! $request->exists('sub_category_id') && ! $request->exists('brand_id')) {
                $validator->errors()->add('fields', 'Select at least one field to update.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $productIds = array_values(array_unique(array_map('intval', $request->input('product_ids'))));
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'category_id', 'sub_category_id', 'brand_id']);

        if ($products->count() !== count($productIds)) {
            return response()->json([
                'success' => false,
                'message' => 'One or more selected products could not be found.',
            ], 422);
        }

        $relationshipError = $this->validateBulkCategoryRelationship($products, $request);
        if ($relationshipError !== null) {
            return response()->json([
                'success' => false,
                'message' => $relationshipError,
            ], 422);
        }

        $updates = [];
        if ($request->exists('category_id')) {
            $updates['category_id'] = (int) $request->input('category_id');
        }
        if ($request->exists('sub_category_id')) {
            $updates['sub_category_id'] = (int) $request->input('sub_category_id');
        }
        if ($request->exists('brand_id')) {
            $updates['brand_id'] = (int) $request->input('brand_id');
        }

        try {
            $updated = DB::transaction(function () use ($productIds, $updates) {
                if (array_key_exists('brand_id', $updates)) {
                    $brand = Brand::query()->findOrFail($updates['brand_id']);
                    $updatedCount = 0;

                    Product::query()
                        ->whereIn('id', $productIds)
                        ->chunkById(200, function ($chunk) use ($updates, $brand, &$updatedCount) {
                            foreach ($chunk as $product) {
                                $product->fill($updates);
                                $product->setRelation('brand', $brand);
                                $product->save();
                                $updatedCount++;
                            }
                        });

                    if ($updatedCount !== count($productIds)) {
                        throw new \RuntimeException('One or more selected products could not be updated.');
                    }

                    return $updatedCount;
                }

                $updates['updated_at'] = now();
                $updatedCount = Product::query()->whereIn('id', $productIds)->update($updates);

                if ($updatedCount !== count($productIds)) {
                    throw new \RuntimeException('One or more selected products could not be updated.');
                }

                return $updatedCount;
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Bulk product update error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error updating products. No changes were saved.',
            ], 500);
        }

        $message = $updated === 1
            ? '1 product updated successfully.'
            : "{$updated} products updated successfully.";

        return response()->json([
            'success' => true,
            'message' => $message,
            'updated_count' => $updated,
        ]);
    }

    /**
     * Ensure a bulk category/sub-category change stays consistent with the category relationship.
     */
    private function validateBulkCategoryRelationship($products, Request $request): ?string
    {
        $updatingCategory = $request->exists('category_id');
        $updatingSubCategory = $request->exists('sub_category_id');

        if (! $updatingCategory && ! $updatingSubCategory) {
            return null;
        }

        if ($updatingCategory && $updatingSubCategory) {
            $subCategory = SubCategory::query()->find($request->input('sub_category_id'));
            if (! $subCategory || (int) $subCategory->category_id !== (int) $request->input('category_id')) {
                return 'The selected sub-category does not belong to the selected category.';
            }

            return null;
        }

        if ($updatingSubCategory) {
            $subCategory = SubCategory::query()->find($request->input('sub_category_id'));
            if (! $subCategory) {
                return 'The selected sub-category does not exist.';
            }

            $mismatch = $products->contains(function (Product $product) use ($subCategory) {
                return (int) $product->category_id !== (int) $subCategory->category_id;
            });

            if ($mismatch) {
                return 'The selected sub-category does not belong to the category of every selected product. Update the category as well, or select products that already use this category.';
            }

            return null;
        }

        $subCategoryIds = $products->pluck('sub_category_id')->filter()->unique()->values();
        if ($subCategoryIds->isEmpty()) {
            return null;
        }

        $invalid = SubCategory::query()
            ->whereIn('id', $subCategoryIds)
            ->where('category_id', '!=', (int) $request->input('category_id'))
            ->exists();

        if ($invalid) {
            return 'Some selected products have a sub-category that does not belong to the chosen category. Choose a sub-category as well so those products stay consistent.';
        }

        return null;
    }

    /**
     * Synchronously run AI specification enrichment for selected products.
     */
    public function bulkEnrichSpecifications(Request $request, InventorySpecificationEnrichmentService $enrichmentService)
    {
        $maxProducts = (int) config('inventory_ai.max_sync_product_enrich', 100);

        $validator = Validator::make($request->all(), [
            'product_ids' => 'required|array|min:1|max:' . $maxProducts,
            'product_ids.*' => 'integer|exists:inventory_master,id',
            'confirm_enrich' => 'accepted',
        ], [
            'confirm_enrich.accepted' => 'Please confirm you want to run synchronous AI enrichment.',
            'product_ids.max' => "You can enrich at most {$maxProducts} products at once.",
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!AiProviderFactory::isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'AI provider is not configured. Set OPENAI_API_KEY or GEMINI_API_KEY in .env.',
            ], 422);
        }

        @set_time_limit(0);

        $productIds = array_values(array_unique(array_map('intval', $request->input('product_ids', []))));

        try {
            $results = $enrichmentService->enrichProductsSynchronously($productIds);

            return response()->json($this->enrichmentResultPayload($results));
        } catch (\Throwable $e) {
            \Log::error('Bulk AI enrichment error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error running AI enrichment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Synchronously re-run AI specification enrichment for one product.
     * Existing dimensions are included so incorrect values can be replaced.
     */
    public function enrichSpecification(Request $request, Product $product, InventorySpecificationEnrichmentService $enrichmentService)
    {
        $validator = Validator::make($request->all(), [
            'confirm_enrich' => 'accepted',
        ], [
            'confirm_enrich.accepted' => 'Please confirm you want to run synchronous AI enrichment.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!AiProviderFactory::isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'AI provider is not configured. Set OPENAI_API_KEY or GEMINI_API_KEY in .env.',
            ], 422);
        }

        @set_time_limit(0);

        try {
            $results = $enrichmentService->enrichProductsSynchronously(
                [(int) $product->id],
                reevaluateExisting: true,
            );

            $product->refresh();
            $product->load(['linearUnit:id,code', 'weightUnit:id,code']);

            $payload = $this->enrichmentResultPayload($results);
            $payload['product'] = $this->productListSpecPayload($product);

            return response()->json($payload);
        } catch (\Throwable $e) {
            \Log::error('Product AI enrichment error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error running AI enrichment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @param  list<array{product_id: int, product_name: string, outcome: string, status: string, message: string}>  $results
     * @return array{success: bool, message: string, summary: array<string, int>, results: list<array<string, mixed>>}
     */
    private function enrichmentResultPayload(array $results): array
    {
        $summary = [
            'total' => count($results),
            'success' => 0,
            'skipped' => 0,
            'rejected' => 0,
            'errors' => 0,
        ];

        foreach ($results as $row) {
            match ($row['outcome']) {
                'Success' => $summary['success']++,
                'Skipped' => $summary['skipped']++,
                'Still Rejected', 'Failed' => $summary['rejected']++,
                default => $summary['errors']++,
            };
        }

        return [
            'success' => true,
            'message' => sprintf(
                'Enrichment complete: %d succeeded, %d skipped, %d rejected, %d errors.',
                $summary['success'],
                $summary['skipped'],
                $summary['rejected'],
                $summary['errors'],
            ),
            'summary' => $summary,
            'results' => $results,
        ];
    }

    /**
     * Dimensions and weight text shown in the product list.
     *
     * @return array{id: int, dimensions: ?string, weight: ?string}
     */
    private function productListSpecPayload(Product $product): array
    {
        $dimensions = null;
        if ($product->height !== null || $product->width !== null || $product->length !== null) {
            $h = $product->height ?? '—';
            $w = $product->width ?? '—';
            $l = $product->length ?? '—';
            $dimensions = "{$l} × {$w} × {$h}";
            if ($product->linearUnit) {
                $dimensions .= ' ' . $product->linearUnit->code;
            }
        }

        $weight = null;
        if ($product->weight !== null) {
            $weight = (string) $product->weight;
            if ($product->weightUnit) {
                $weight .= ' ' . $product->weightUnit->code;
            }
        }

        return [
            'id' => (int) $product->id,
            'dimensions' => $dimensions,
            'weight' => $weight,
        ];
    }

    public function storeMasterImage(Request $request, Product $product)
    {
        $validator = Validator::make($request->all(), [
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            'image_path' => 'nullable|string|max:512',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        if (!$request->hasFile('image') && !$request->filled('image_path')) {
            return redirect()->back()
                ->withErrors(['image' => 'Provide an image file or URL/path.'])
                ->withInput();
        }

        try {
            InventoryImageManagementService::addMasterImage(
                (int) $product->id,
                $request->file('image'),
                $request->input('image_path'),
                auth()->id()
            );
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['image_path' => $e->getMessage()])->withInput();
        }

        return redirect()->back()->with('success', 'Master image added.');
    }

    public function updateMasterImage(Request $request, Product $product, InventoryMasterImage $masterImage)
    {
        if ((int) $masterImage->inventory_master_id !== (int) $product->id) {
            abort(404);
        }

        $validator = Validator::make($request->all(), [
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            'image_path' => 'nullable|string|max:512',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator);
        }

        if (!$request->hasFile('image') && !$request->filled('image_path')) {
            return redirect()->back()->withErrors(['image' => 'Provide a file or URL/path to update.']);
        }

        try {
            if ($request->hasFile('image')) {
                InventoryImageManagementService::replaceMasterImageFile($masterImage, $request->file('image'));
            } else {
                InventoryImageManagementService::replaceMasterImagePath($masterImage, (string) $request->input('image_path'));
            }
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['image_path' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Master image updated.');
    }

    public function destroyMasterImage(Product $product, InventoryMasterImage $masterImage)
    {
        if ((int) $masterImage->inventory_master_id !== (int) $product->id) {
            abort(404);
        }

        InventoryImageManagementService::deleteMasterImage($masterImage);

        return redirect()->back()->with('success', 'Master image removed.');
    }

    public function setPrimaryMasterImage(Product $product, InventoryMasterImage $masterImage)
    {
        InventoryImageManagementService::setMasterPrimary((int) $product->id, $masterImage);

        return redirect()->back()->with('success', 'Primary master image updated.');
    }

    public function reorderMasterImages(Request $request, Product $product)
    {
        $request->validate([
            'order' => 'required|array|min:1',
            'order.*' => 'integer',
        ]);

        try {
            InventoryImageManagementService::reorderMasterImages(
                (int) $product->id,
                $request->input('order', [])
            );
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['order' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Image order saved.');
    }
}

