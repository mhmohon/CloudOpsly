<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Readings taken every few minutes, the alerts raised from them, and what the
     * last checks of each server and site found.
     */
    public function up(): void
    {
        Schema::create('server_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            // Percentages, except load, which is the one-minute load average.
            $table->float('cpu')->nullable();
            $table->float('memory');
            $table->float('disk');
            $table->float('load');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['server_id', 'created_at']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            // What the alert is about, such as "server:3:disk". One open alert per key.
            $table->string('key');
            $table->string('type');
            $table->string('severity');
            $table->foreignId('server_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('message');
            $table->timestamp('opened_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['key', 'resolved_at']);
            $table->index('resolved_at');
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedSmallInteger('monitor_failures')->default(0);
            $table->timestamp('last_seen_at')->nullable();
        });

        Schema::table('sites', function (Blueprint $table) {
            $table->string('uptime_status')->nullable();
            $table->unsignedSmallInteger('uptime_failures')->default(0);
            $table->unsignedInteger('uptime_response_ms')->nullable();
            $table->string('uptime_error')->nullable();
            $table->timestamp('uptime_checked_at')->nullable();
            $table->timestamp('ssl_expires_at')->nullable();
            $table->timestamp('ssl_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['uptime_status', 'uptime_failures', 'uptime_response_ms', 'uptime_error', 'uptime_checked_at', 'ssl_expires_at', 'ssl_checked_at']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['monitor_failures', 'last_seen_at']);
        });

        Schema::dropIfExists('alerts');
        Schema::dropIfExists('server_metrics');
    }
};
