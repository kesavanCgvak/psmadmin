<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rental_jobs')) {
            Schema::table('rental_jobs', function (Blueprint $table) {
                if (!Schema::hasColumn('rental_jobs', 'hirehop_job_id')) {
                    $table->string('hirehop_job_id', 100)->nullable();
                }
                if (!Schema::hasColumn('rental_jobs', 'hirehop_sync_status')) {
                    $table->string('hirehop_sync_status', 32)->nullable();
                }
            });
        }

        if (Schema::hasTable('supply_jobs')) {
            Schema::table('supply_jobs', function (Blueprint $table) {
                if (!Schema::hasColumn('supply_jobs', 'hirehop_job_id')) {
                    $table->string('hirehop_job_id', 100)->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_client_id')) {
                    $table->string('hirehop_client_id', 100)->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_sync_status')) {
                    $table->string('hirehop_sync_status', 32)->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_sync_error')) {
                    $table->text('hirehop_sync_error')->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_last_sync_attempt_at')) {
                    $table->timestamp('hirehop_last_sync_attempt_at')->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_synced_at')) {
                    $table->timestamp('hirehop_synced_at')->nullable();
                }
                if (!Schema::hasColumn('supply_jobs', 'hirehop_products_synced')) {
                    $table->json('hirehop_products_synced')->nullable();
                }
            });
        }

        if (Schema::hasTable('rental_request_provider_quotes')) {
            Schema::table('rental_request_provider_quotes', function (Blueprint $table) {
                if (!Schema::hasColumn('rental_request_provider_quotes', 'hirehop_job_id')) {
                    $table->string('hirehop_job_id', 100)->nullable();
                }
                if (!Schema::hasColumn('rental_request_provider_quotes', 'hirehop_client_id')) {
                    $table->string('hirehop_client_id', 100)->nullable();
                }
            });
        }

        if (!Schema::hasTable('hirehop_job_sync_logs')) {
            Schema::create('hirehop_job_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rental_job_id');
                $table->unsignedBigInteger('supply_job_id')->nullable();
                $table->unsignedBigInteger('provider_company_id');
                $table->string('status', 32)->default('pending');
                $table->string('hirehop_client_id', 100)->nullable();
                $table->string('hirehop_job_id', 100)->nullable();
                $table->json('products_attached')->nullable();
                $table->json('products_missing')->nullable();
                $table->text('error_message')->nullable();
                $table->json('steps')->nullable();
                $table->timestamps();

                $table->foreign('rental_job_id')->references('id')->on('rental_jobs')->onDelete('cascade');
                $table->foreign('supply_job_id')->references('id')->on('supply_jobs')->onDelete('set null');
                $table->foreign('provider_company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->index(['rental_job_id', 'supply_job_id'], 'hh_job_sync_logs_job_idx');
            });
        }

        if (!Schema::hasTable('hirehop_integration_logs')) {
            Schema::create('hirehop_integration_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rental_request_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('supply_job_id')->nullable();
                $table->string('action', 64);
                $table->string('status', 32);
                $table->text('request_url')->nullable();
                $table->json('request_payload')->nullable();
                $table->json('response_payload')->nullable();
                $table->text('error_message')->nullable();
                $table->string('hirehop_job_id', 100)->nullable();
                $table->string('hirehop_stock_id', 100)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('rental_request_id')->references('id')->on('rental_jobs')->onDelete('cascade');
                $table->foreign('provider_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('supply_job_id')->references('id')->on('supply_jobs')->onDelete('set null');
                $table->index(['rental_request_id', 'provider_id'], 'hh_int_logs_req_provider_idx');
                $table->index(['provider_id', 'action'], 'hh_int_logs_provider_action_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hirehop_integration_logs');
        Schema::dropIfExists('hirehop_job_sync_logs');

        if (Schema::hasTable('rental_request_provider_quotes')) {
            Schema::table('rental_request_provider_quotes', function (Blueprint $table) {
                foreach (['hirehop_client_id', 'hirehop_job_id'] as $col) {
                    if (Schema::hasColumn('rental_request_provider_quotes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('supply_jobs')) {
            Schema::table('supply_jobs', function (Blueprint $table) {
                foreach ([
                    'hirehop_products_synced',
                    'hirehop_synced_at',
                    'hirehop_last_sync_attempt_at',
                    'hirehop_sync_error',
                    'hirehop_sync_status',
                    'hirehop_client_id',
                    'hirehop_job_id',
                ] as $col) {
                    if (Schema::hasColumn('supply_jobs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('rental_jobs')) {
            Schema::table('rental_jobs', function (Blueprint $table) {
                foreach (['hirehop_sync_status', 'hirehop_job_id'] as $col) {
                    if (Schema::hasColumn('rental_jobs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
