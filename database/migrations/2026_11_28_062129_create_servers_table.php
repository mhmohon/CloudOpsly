<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('ip_address');
            $table->unsignedSmallInteger('ssh_port')->default(22);
            $table->string('ssh_user')->default('root');
            $table->string('status')->default('connecting');
            $table->text('private_key');
            $table->text('public_key');
            $table->string('host_key_fingerprint')->nullable();
            $table->string('os_name')->nullable();
            $table->string('os_version')->nullable();
            $table->timestamp('provisioned_at')->nullable();
            $table->timestamps();

            $table->unique(['ip_address', 'ssh_port']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
