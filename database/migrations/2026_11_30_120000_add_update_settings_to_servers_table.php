<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How the server installs updates by itself, as last set from the panel.
     * Null until someone changes it: Ubuntu's own default then applies.
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('update_settings')->nullable()->after('software');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('update_settings');
        });
    }
};
