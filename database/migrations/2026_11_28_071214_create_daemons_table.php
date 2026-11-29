<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daemons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('command');
            $table->unsignedTinyInteger('processes')->default(1);
            $table->string('status')->default('installing');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daemons');
    }
};
