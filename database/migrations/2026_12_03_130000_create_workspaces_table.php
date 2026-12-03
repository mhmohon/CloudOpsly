<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Workspaces keep people apart: each has its own servers, sites, GitHub App, SSH keys,
 * backup storage, notifications and monitoring. Everything made before them goes into
 * the primary workspace, the one the panel's owner set up.
 */
return new class extends Migration
{
    /** Tables whose rows belong to a workspace directly. Everything else belongs through its server. */
    private const OWNED = ['users', 'servers', 'github_apps', 'github_installations', 'ssh_keys', 'backup_storages', 'invitations'];

    /** Workspace settings, which were panel-wide before. */
    private const SETTINGS = ['notify_slack_url', 'notify_discord_url', 'notify_emails', 'notify_on_success', 'monitoring'];

    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // The panel owner's workspace. Its owner may create other workspaces.
            $table->boolean('primary')->default(false);
            $table->timestamps();
        });

        foreach (self::OWNED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('workspace_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
        }

        Schema::table('invitations', function (Blueprint $table) {
            // The person gets a workspace of their own instead of joining the inviter's.
            $table->boolean('new_workspace')->default(false)->after('role');
        });

        // The same key may be added by two workspaces.
        Schema::table('ssh_keys', function (Blueprint $table) {
            $table->dropUnique(['fingerprint']);
            $table->unique(['workspace_id', 'fingerprint']);
        });

        if (! DB::table('users')->exists()) {
            return;
        }

        $owner = DB::table('users')->where('role', 'owner')->orderBy('id')->value('name')
            ?? DB::table('users')->orderBy('id')->value('name');
        $id = DB::table('workspaces')->insertGetId([
            'name' => $owner !== null ? "{$owner}'s workspace" : 'Main workspace',
            'primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (self::OWNED as $name) {
            DB::table($name)->update(['workspace_id' => $id]);
        }

        foreach (self::SETTINGS as $key) {
            DB::table('settings')->where('key', $key)->update(['key' => "workspace:{$id}:{$key}"]);
        }
    }

    public function down(): void
    {
        $primary = DB::table('workspaces')->where('primary', true)->value('id');

        if ($primary !== null) {
            foreach (self::SETTINGS as $key) {
                DB::table('settings')->where('key', "workspace:{$primary}:{$key}")->update(['key' => $key]);
            }
        }

        Schema::table('ssh_keys', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'fingerprint']);
            $table->unique(['fingerprint']);
        });

        Schema::table('invitations', function (Blueprint $table) {
            $table->dropColumn('new_workspace');
        });

        foreach (self::OWNED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('workspace_id');
            });
        }

        Schema::dropIfExists('workspaces');
    }
};
