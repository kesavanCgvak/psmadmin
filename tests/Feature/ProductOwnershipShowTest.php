<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductOwnershipShowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_show_displays_distinct_company_ownership_and_quantities(): void
    {
        $admin = $this->admin();
        $product = $this->createProduct();

        $companyA = Company::create([
            'name' => 'ABC Rentals '.uniqid(),
            'account_type' => 'provider',
        ]);
        $companyB = Company::create([
            'name' => 'XYZ Equipment Hire '.uniqid(),
            'account_type' => 'provider',
        ]);
        $companyC = Company::create([
            'name' => 'Soft Deleted Co '.uniqid(),
            'account_type' => 'provider',
        ]);

        // Marketplace visibility flags must not hide owners from the admin show page.
        if (Schema::hasColumn('companies', 'hide_from_gear_finder')) {
            $companyA->forceFill(['hide_from_gear_finder' => 1])->save();
        }
        if (Schema::hasColumn('companies', 'blocked_by_admin_at')) {
            $companyB->forceFill(['blocked_by_admin_at' => now()])->save();
        }

        $userA = $this->companyUser($companyA);
        $userB = $this->companyUser($companyB);
        $userC = $this->companyUser($companyC);

        Equipment::create([
            'user_id' => $userA->id,
            'company_id' => $companyA->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'rental_price' => 100,
        ]);
        Equipment::create([
            'user_id' => $userB->id,
            'company_id' => $companyB->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'rental_price' => 120,
        ]);
        $deleted = Equipment::create([
            'user_id' => $userC->id,
            'company_id' => $companyC->id,
            'product_id' => $product->id,
            'quantity' => 9,
            'rental_price' => 50,
        ]);
        $deleted->delete();

        $response = $this->actingAs($admin)->get(route('admin.products.show', $product));

        $response->assertOk();
        $response->assertViewHas('totalCompanies', 2);
        $response->assertViewHas('totalEquipmentQuantity', 5);
        $response->assertSee('Ownership Summary', false);
        $response->assertSee('Companies Owning This Equipment', false);
        $response->assertSee($companyA->name, false);
        $response->assertSee($companyB->name, false);
        $response->assertDontSee($companyC->name, false);
        $response->assertSee('>3</td>', false);
        $response->assertSee('>2</td>', false);
        $response->assertDontSee('>9</td>', false);
    }

    public function test_show_aggregates_duplicate_company_inventory_rows(): void
    {
        $admin = $this->admin();
        $product = $this->createProduct();
        $company = Company::create([
            'name' => 'Duplicate Owner '.uniqid(),
            'account_type' => 'provider',
        ]);
        $user = $this->companyUser($company);

        Equipment::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity' => 4,
            'rental_price' => 10,
        ]);
        Equipment::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity' => 6,
            'rental_price' => 15,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.products.show', $product));

        $response->assertOk();
        $response->assertViewHas('totalCompanies', 1);
        $response->assertViewHas('totalEquipmentQuantity', 10);
        $response->assertSee($company->name, false);
        $response->assertSee('>10</td>', false);
    }

    public function test_show_handles_equipment_with_no_owners(): void
    {
        $admin = $this->admin();
        $product = $this->createProduct();

        $response = $this->actingAs($admin)->get(route('admin.products.show', $product));

        $response->assertOk();
        $response->assertViewHas('totalCompanies', 0);
        $response->assertViewHas('totalEquipmentQuantity', 0);
        $response->assertSee('No companies currently own this equipment.', false);
        $response->assertSee('Ownership Summary', false);
    }

    private function admin(): User
    {
        return User::create([
            'account_type' => 'provider',
            'username' => 'ownership_admin_'.uniqid(),
            'email' => uniqid('ownership_admin_', true).'@example.com',
            'password' => Hash::make('password'),
            'is_admin' => 1,
            'role' => 'super_admin',
            'email_verified' => true,
        ]);
    }

    private function companyUser(Company $company): User
    {
        return User::create([
            'account_type' => 'provider',
            'username' => 'ownership_user_'.uniqid(),
            'email' => uniqid('ownership_user_', true).'@example.com',
            'password' => Hash::make('password'),
            'company_id' => $company->id,
            'is_admin' => 0,
            'role' => 'user',
            'email_verified' => true,
        ]);
    }

    private function createProduct(): Product
    {
        $brand = Brand::create(['name' => 'Sony '.uniqid()]);
        $category = Category::create(['name' => 'Cameras '.uniqid()]);
        $subCategory = SubCategory::create([
            'name' => 'Cinema '.uniqid(),
            'category_id' => $category->id,
        ]);

        return Product::create([
            'category_id' => $category->id,
            'sub_category_id' => $subCategory->id,
            'brand_id' => $brand->id,
            'model' => 'FX6 '.uniqid(),
            'psm_code' => 'OWN'.strtoupper(bin2hex(random_bytes(4))),
            'is_verified' => 1,
        ]);
    }
}
