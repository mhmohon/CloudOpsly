<?php

namespace App\Enums;

/**
 * What a person may do in the panel. The panel is one workspace: its owner and the
 * people they invite all share its servers and sites.
 */
enum UserRole: string
{
    /** Set the panel up. Cannot be removed or demoted. */
    case Owner = 'owner';

    /** Everything, including adding and removing servers and managing the team. */
    case Admin = 'admin';

    /** Uses the servers and sites: deploys, commands, logs, environment and databases. */
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::User => 'User',
        };
    }

    public function isAdmin(): bool
    {
        return $this !== self::User;
    }

    /**
     * The roles a person can be invited as or changed to. There is only one owner.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [self::Admin, self::User];
    }
}
