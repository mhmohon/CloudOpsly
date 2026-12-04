<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI agents (OpenClaw, Claude Code, Codex) installed on a server, each running as its
     * own Linux user, with the provider key it uses. People talk to them from the panel.
     */
    public function up(): void
    {
        Schema::create('ai_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('provider', 32);
            $table->text('api_key');
            $table->text('gateway_token')->nullable();
            $table->boolean('sudo')->default(false);
            $table->string('status', 16);
            $table->string('version', 64)->nullable();
            // Bumped by "New conversation": prompts carry the number they belong to.
            $table->unsignedInteger('conversation')->default(1);
            $table->timestamps();

            $table->unique(['server_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agents');
    }
};
