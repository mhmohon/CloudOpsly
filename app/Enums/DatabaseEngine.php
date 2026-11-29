<?php

namespace App\Enums;

enum DatabaseEngine: string
{
    case MySql = 'mysql';
    case PostgreSql = 'postgresql';

    public function label(): string
    {
        return match ($this) {
            self::MySql => 'MySQL',
            self::PostgreSql => 'PostgreSQL',
        };
    }

    public function port(): int
    {
        return match ($this) {
            self::MySql => 3306,
            self::PostgreSql => 5432,
        };
    }

    /** The DB_CONNECTION value Laravel expects. */
    public function laravelDriver(): string
    {
        return match ($this) {
            self::MySql => 'mysql',
            self::PostgreSql => 'pgsql',
        };
    }

    /** The key in a server's installed software that says this engine is present. */
    public function softwareKey(): string
    {
        return $this->value;
    }
}
