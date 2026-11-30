<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('wait_for_checks')->default(false)->after('auto_deploy');
            $table->text('deploy_hook_token')->nullable()->after('wait_for_checks');
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->text('note')->nullable()->after('commit_author');
            $table->unsignedBigInteger('github_deployment_id')->nullable()->after('note');
        });

        Schema::table('github_installations', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('repository_selection');
        });
    }

    public function down(): void
    {
        Schema::table('github_installations', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->dropColumn(['note', 'github_deployment_id']);
        });

        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['wait_for_checks', 'deploy_hook_token']);
        });
    }
};
