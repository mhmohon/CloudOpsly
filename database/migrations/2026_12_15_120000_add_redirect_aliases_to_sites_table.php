<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a site's aliases (such as www.example.com) answer with a 301 to its main domain
     * instead of serving the same pages. Existing sites keep serving them until it is turned on.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('redirect_aliases')->default(false)->after('aliases');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('redirect_aliases');
        });
    }
};
