<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_apps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('app_id');
            $table->string('slug');
            $table->string('name');
            $table->string('client_id');
            $table->text('client_secret');
            $table->text('private_key');
            $table->text('webhook_secret');
            $table->string('owner_login');
            $table->string('html_url');
            $table->timestamps();
        });

        Schema::create('github_installations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('installation_id')->unique();
            $table->string('account_login');
            $table->string('account_type');
            $table->string('avatar_url')->nullable();
            $table->string('repository_selection')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_installations');
        Schema::dropIfExists('github_apps');
    }
};
