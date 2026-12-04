<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist structured HireHop product-level failures on the provider supply job
 * for API visibility and safe retries (complements hirehop_products_synced).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supply_jobs')) {
            return;
        }

        Schema::table('supply_jobs', function (Blueprint $table) {
            if (!Schema::hasColumn('supply_jobs', 'hirehop_products_missing')) {
                $table->json('hirehop_products_missing')->nullable()->after('hirehop_products_synced');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('supply_jobs')) {
            return;
        }

        Schema::table('supply_jobs', function (Blueprint $table) {
            if (Schema::hasColumn('supply_jobs', 'hirehop_products_missing')) {
                $table->dropColumn('hirehop_products_missing');
            }
        });
    }
};
