<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('domain')->unique();
            $table->json('aliases')->nullable();
            $table->string('type');
            $table->string('status')->default('creating');
            $table->string('system_user')->unique();
            $table->string('repository')->nullable();
            $table->foreignId('github_installation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('branch')->nullable();
            $table->string('php_version')->nullable();
            $table->unsignedInteger('node_port')->nullable();
            $table->string('web_directory')->default('');
            $table->text('deploy_script')->nullable();
            $table->boolean('auto_deploy')->default(false);
            $table->boolean('spa_fallback')->default(false);
            $table->boolean('scheduler')->default(false);
            $table->string('ssl_status')->default('none');
            $table->text('ssl_error')->nullable();
            $table->string('current_release')->nullable();
            $table->string('wordpress_target')->nullable();
            $table->string('wordpress_admin_user')->nullable();
            $table->string('wordpress_admin_email')->nullable();
            $table->text('wordpress_admin_password')->nullable();
            $table->foreignId('setup_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sites');
    }
};
