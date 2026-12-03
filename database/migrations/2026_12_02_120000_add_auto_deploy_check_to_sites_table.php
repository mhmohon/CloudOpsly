<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // The last auto-deploy check: whether a push to the branch would reach the panel and deploy.
            $table->json('auto_deploy_check')->nullable()->after('deploy_hook_token');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('auto_deploy_check');
        });
    }
};
