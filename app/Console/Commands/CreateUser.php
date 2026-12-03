<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('panel:user {--name=} {--email=} {--role=admin : admin or user; the first user is always the owner}')]
#[Description('Add a user who can log in to the panel')]
class CreateUser extends Command
{
    public function handle(): int
    {
        $name = $this->option('name') ?: text('Name', required: true);
        $email = $this->option('email') ?: text('Email', required: true);
        $password = password('Password', required: true);

        $role = UserRole::tryFrom((string) $this->option('role'));

        if (! in_array($role, UserRole::assignable(), true)) {
            $this->components->error('The role must be admin or user.');

            return self::FAILURE;
        }

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', Password::defaults()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create(['name' => $name, 'email' => $email, 'password' => $password]);
        $role = User::query()->whereKeyNot($user->id)->exists() ? $role : UserRole::Owner;
        // People added here join the primary workspace, the panel owner's.
        $user->forceFill(['email_verified_at' => now(), 'role' => $role, 'workspace_id' => Workspace::primaryId()])->save();

        $this->components->info("{$email} can now log in, as {$role->label()}.");

        return self::SUCCESS;
    }
}
