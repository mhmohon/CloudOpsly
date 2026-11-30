<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where backups are kept (S3-compatible buckets), what is backed up when, and each run.
     */
    public function up(): void
    {
        Schema::create('backup_storages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('endpoint');
            $table->string('region');
            $table->string('bucket');
            $table->string('path_prefix')->nullable();
            $table->text('access_key');
            $table->text('secret_key');
            $table->boolean('path_style')->default(true);
            $table->timestamps();
        });

        Schema::create('backup_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_storage_id')->constrained()->restrictOnDelete();
            $table->json('databases');
            $table->json('sites');
            $table->string('frequency');
            $table->string('time', 5);
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->unsignedSmallInteger('keep');
            $table->boolean('enabled')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['enabled', 'next_run_at']);
        });

        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status');
            $table->json('files');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
        Schema::dropIfExists('backup_plans');
        Schema::dropIfExists('backup_storages');
    }
};
