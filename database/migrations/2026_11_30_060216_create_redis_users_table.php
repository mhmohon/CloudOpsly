<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A site's own Redis ACL user. It may only touch keys and channels under its prefix,
     * and it has two Redis databases of its own, so clearing its cache clears nothing else.
     */
    public function up(): void
    {
        Schema::create('redis_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('username');
            $table->text('password');
            $table->string('prefix');
            $table->unsignedSmallInteger('database');
            $table->unsignedSmallInteger('cache_database');
            $table->string('status')->default('creating');
            $table->timestamps();

            $table->unique(['server_id', 'username']);
            $table->unique(['server_id', 'database']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('redis_users');
    }
};
