<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('options')->nullable()->after('status');
            $table->json('preflight')->nullable()->after('options');
            $table->json('software')->nullable()->after('preflight');
            $table->json('stats')->nullable()->after('software');
            $table->timestamp('stats_updated_at')->nullable()->after('stats');
            $table->foreignId('provision_task_id')->nullable()->after('stats_updated_at')
                ->constrained('tasks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('provision_task_id');
            $table->dropColumn(['options', 'preflight', 'software', 'stats', 'stats_updated_at']);
        });
    }
};
