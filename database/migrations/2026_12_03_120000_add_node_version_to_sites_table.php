<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Node.js major version a Node.js site runs. Sites from before servers could hold
     * several versions have none, and run the server's default.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('node_version', 8)->nullable()->after('node_port');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('node_version');
        });
    }
};
