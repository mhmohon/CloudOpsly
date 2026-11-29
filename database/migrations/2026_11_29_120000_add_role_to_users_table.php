<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('user')->after('email');
        });

        // Everyone added before roles existed could do everything: keep it that way,
        // and make the first of them the owner.
        DB::table('users')->update(['role' => 'admin']);
        $first = DB::table('users')->min('id');
        if ($first !== null) {
            DB::table('users')->where('id', $first)->update(['role' => 'owner']);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
