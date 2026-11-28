<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('retry_of_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('name');
            $table->string('status')->default('pending')->index();
            $table->string('lock_key');
            $table->longText('script');
            $table->json('steps');
            $table->longText('output')->nullable();
            $table->integer('exit_code')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('timeout')->default(1800);
            $table->string('on_finish')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
