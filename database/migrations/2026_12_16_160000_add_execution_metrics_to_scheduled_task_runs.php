<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_task_runs')) {
            return;
        }

        Schema::table('scheduled_task_runs', function (Blueprint $table) {
            if (! Schema::hasColumn('scheduled_task_runs', 'summary')) {
                $table->text('summary')->nullable()->after('output');
            }
            if (! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
                $table->json('metrics')->nullable()->after('summary');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('scheduled_task_runs')) {
            return;
        }

        Schema::table('scheduled_task_runs', function (Blueprint $table) {
            if (Schema::hasColumn('scheduled_task_runs', 'metrics')) {
                $table->dropColumn('metrics');
            }
            if (Schema::hasColumn('scheduled_task_runs', 'summary')) {
                $table->dropColumn('summary');
            }
        });
    }
};
