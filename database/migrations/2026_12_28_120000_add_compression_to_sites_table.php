<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Nginx compresses a site's CSS, JavaScript and other text files. New sites start
     * with it; sites already on a server do not have it until it is turned on.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('compression')->default(true)->after('redirect_aliases');
        });

        DB::table('sites')->update(['compression' => false]);
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('compression');
        });
    }
};
