<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The panel's owner and one teammate of each role. Safe to run again: people are
 * matched by email, and an existing person keeps their password.
 *
 * New accounts get the password in SEED_PASSWORD, or a random one that is printed
 * once. The panel can be reachable from the internet, so there is no fixed default.
 */
class UserSeeder extends Seeder
{
    /** @var list<array{name: string, email: string, role: UserRole}> */
    public const PEOPLE = [
        ['name' => 'Mosharrf', 'email' => 'mhmosharrf@gmail.com', 'role' => UserRole::Owner],
        ['name' => 'Demo Admin', 'email' => 'admin@example.com', 'role' => UserRole::Admin],
        ['name' => 'Demo User', 'email' => 'user@example.com', 'role' => UserRole::User],
    ];

    public function run(): void
    {
        foreach (self::PEOPLE as $person) {
            $user = User::query()->where('email', $person['email'])->first();

            if ($user === null) {
                $password = (string) (config('app.seed_password') ?: Str::password(16, symbols: false));
                $user = User::create(['name' => $person['name'], 'email' => $person['email'], 'password' => $password]);
                $user->forceFill(['email_verified_at' => now()]);
                $this->command?->line("  {$person['email']} ({$person['role']->label()}): password {$password}");
            } else {
                $this->command?->line("  {$person['email']} ({$person['role']->label()}): already there, password unchanged");
            }

            $user->forceFill(['role' => $person['role']])->save();
        }

        // There is one owner: anyone else who was owner stays on as admin.
        User::query()
            ->where('role', UserRole::Owner)
            ->where('email', '!=', self::PEOPLE[0]['email'])
            ->update(['role' => UserRole::Admin]);
    }
}
