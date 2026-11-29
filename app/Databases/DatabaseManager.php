<?php

namespace App\Databases;

use App\Enums\DatabaseEngine;
use App\Models\Database;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Sites\SiteScripts;

/**
 * Creates, re-keys and drops databases on a server. Each change runs as a task.
 */
class DatabaseManager
{
    public function create(Server $server, DatabaseEngine $engine, string $name, ?User $user = null): Database
    {
        $database = Database::create([
            'server_id' => $server->id,
            'engine' => $engine,
            'name' => $name,
            'username' => $name,
            'password' => Database::generatePassword(),
            'status' => Database::STATUS_CREATING,
        ]);

        Task::queue(
            server: $server,
            name: "Create {$engine->label()} database {$name}",
            script: Script::render('scripts.databases.create', SiteScripts::database($database)),
            onFinish: DatabaseTaskFinished::class,
            meta: ['kind' => 'database-create', 'database_id' => $database->id],
            timeout: 120,
            user: $user,
        );

        return $database;
    }

    /**
     * Generate a new password and write it into the linked site, when there is one.
     */
    public function resetPassword(Database $database, ?User $user = null): Task
    {
        $password = Database::generatePassword();
        $site = $database->site;

        return Task::queue(
            server: $database->server,
            name: "Reset password for {$database->name}",
            script: Script::render('scripts.databases.password', [
                ...SiteScripts::database($database),
                'password' => $password,
                'site' => $site !== null ? ['user' => $site->system_user, 'domain' => $site->domain, 'type' => $site->type->value] : null,
            ]),
            onFinish: DatabaseTaskFinished::class,
            // The new password is stored only once the server has accepted it.
            meta: ['kind' => 'database-password', 'database_id' => $database->id, 'password' => encrypt($password)],
            timeout: 120,
            user: $user,
        );
    }

    public function delete(Database $database, ?User $user = null): Task
    {
        $database->update(['status' => Database::STATUS_DELETING]);

        return Task::queue(
            server: $database->server,
            name: "Delete database {$database->name}",
            script: Script::render('scripts.databases.delete', SiteScripts::database($database)),
            onFinish: DatabaseTaskFinished::class,
            meta: ['kind' => 'database-delete', 'database_id' => $database->id],
            timeout: 120,
            user: $user,
        );
    }
}
