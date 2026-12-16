<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduler_heartbeats')) {
            Schema::create('scheduler_heartbeats', function (Blueprint $table) {
                $table->id();
                $table->timestamp('last_started_at')->nullable();
                $table->timestamp('last_finished_at')->nullable();
                $table->string('host')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('scheduled_task_runs')) {
            Schema::create('scheduled_task_runs', function (Blueprint $table) {
                $table->id();
                $table->string('command', 191);
                $table->string('status', 32);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->integer('exit_code')->nullable();
                $table->text('error_message')->nullable();
                $table->text('output')->nullable();
                $table->timestamps();

                $table->index('command');
                $table->index('status');
                $table->index('started_at');
                $table->index('finished_at');
                $table->index(['command', 'status', 'finished_at'], 'scheduled_task_runs_cmd_status_fin_idx');
            });
        }

        if (! Schema::hasTable('hubspot_sync_logs')) {
            Schema::create('hubspot_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('correlation_id', 64)->nullable();
                $table->string('operation', 32);
                $table->string('status', 32);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->string('hubspot_contact_id', 64)->nullable();
                $table->unsignedSmallInteger('retry_attempt')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index('user_id');
                $table->index('company_id');
                $table->index('correlation_id');
                $table->index('operation');
                $table->index('status');
                $table->index('created_at');
                $table->index(['correlation_id', 'status', 'retry_attempt'], 'hubspot_sync_logs_corr_status_try_idx');

                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hubspot_sync_logs');
        Schema::dropIfExists('scheduled_task_runs');
        Schema::dropIfExists('scheduler_heartbeats');
    }
};
