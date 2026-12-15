<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'hubspot_contact_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('hubspot_contact_id')->nullable();
            $table->string('hubspot_sync_status', 32)->nullable();
            $table->timestamp('hubspot_synced_at')->nullable();
            $table->text('hubspot_sync_error')->nullable();
            $table->index('hubspot_contact_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'hubspot_contact_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['hubspot_contact_id']);
            $table->dropColumn([
                'hubspot_contact_id',
                'hubspot_sync_status',
                'hubspot_synced_at',
                'hubspot_sync_error',
            ]);
        });
    }
};
