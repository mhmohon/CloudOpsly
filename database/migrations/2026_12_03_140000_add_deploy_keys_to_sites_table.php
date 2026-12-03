<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A site can read a private repository through a deploy key added to that repository on
 * GitHub, instead of through the workspace's GitHub App.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->text('deploy_key_public')->nullable()->after('github_installation_id');
            // Encrypted by the model.
            $table->text('deploy_key_private')->nullable()->after('deploy_key_public');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['deploy_key_public', 'deploy_key_private']);
        });
    }
};
