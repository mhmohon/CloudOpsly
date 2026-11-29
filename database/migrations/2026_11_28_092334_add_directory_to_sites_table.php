<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The site's folder under /home/<user>. It is named after the first domain and
     * stays put when the domain changes, so releases and symlinks keep working.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('directory')->nullable()->after('domain');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('directory');
        });
    }
};
