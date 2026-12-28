<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Nginx tells browsers to keep a site's built files. New sites start with it; sites
     * already on a server do not have it until it is turned on.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('browser_cache')->default(true)->after('compression');
        });

        DB::table('sites')->update(['browser_cache' => false]);
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('browser_cache');
        });
    }
};
