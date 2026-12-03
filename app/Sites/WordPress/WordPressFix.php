<?php

namespace App\Sites\WordPress;

/**
 * A one-click repair or upkeep job for a WordPress site. Each one is a step of the
 * fix script, in resources/views/scripts/sites/wordpress, and they run in case order.
 */
enum WordPressFix: string
{
    case HealthCheck = 'health-check';
    case Maintenance = 'maintenance';
    case Permissions = 'permissions';
    case Cache = 'cache';
    case Database = 'database';
    case CoreFiles = 'core-files';
    case SafeMode = 'safe-mode';
    case RestorePlugins = 'restore-plugins';
    case DebugOn = 'debug-on';
    case DebugOff = 'debug-off';
    case UpdateCore = 'update-core';
    case UpdatePlugins = 'update-plugins';
    case UpdateThemes = 'update-themes';

    /** The jobs of "Repair kit": each is safe to run on a working site and changes nothing it does not need to. */
    public const REPAIR_KIT = [self::Maintenance, self::Permissions, self::Cache, self::Database, self::CoreFiles];

    public function label(): string
    {
        return match ($this) {
            self::HealthCheck => 'Run a health check',
            self::Maintenance => 'End maintenance mode',
            self::Permissions => 'Fix file permissions',
            self::Cache => 'Clear caches',
            self::Database => 'Repair the database',
            self::CoreFiles => 'Restore core files',
            self::SafeMode => 'Turn off all plugins',
            self::RestorePlugins => 'Turn plugins back on',
            self::DebugOn => 'Turn on debug logging',
            self::DebugOff => 'Turn off debug mode',
            self::UpdateCore => 'Update WordPress',
            self::UpdatePlugins => 'Update all plugins',
            self::UpdateThemes => 'Update all themes',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::HealthCheck => 'Checks core files, plugins, the database and the home page. Changes nothing.',
            self::Maintenance => 'Removes a .maintenance file left behind by an update that stopped half-way.',
            self::Permissions => 'Gives every file back to the site user, so uploads and updates work again.',
            self::Cache => 'Empties the object cache and transients, rebuilds permalinks and resets PHP OPcache.',
            self::Database => 'Repairs crashed tables and optimizes the rest.',
            self::CoreFiles => 'Compares core files with WordPress.org and downloads them again if any were changed.',
            self::SafeMode => 'For a blank page or a 500 error. Remembers which plugins were on so they can come back.',
            self::RestorePlugins => 'Turns back on the plugins that "Turn off all plugins" switched off.',
            self::DebugOn => 'Writes PHP errors to wp-content/debug.log without showing them to visitors.',
            self::DebugOff => 'Stops logging PHP errors. Keep it off on a live site.',
            self::UpdateCore => 'Backs up the database, then updates WordPress and its database.',
            self::UpdatePlugins => 'Backs up the database, then updates every plugin with an update.',
            self::UpdateThemes => 'Backs up the database, then updates every theme with an update.',
        };
    }

    /** Whether the job can change how the site behaves, so the page asks before running it. */
    public function needsConfirmation(): bool
    {
        return in_array($this, [self::SafeMode, self::UpdateCore, self::UpdatePlugins, self::UpdateThemes, self::CoreFiles], true);
    }

    /** Whether the job changes the site's code or data, so a database backup is made first. */
    public function backsUpFirst(): bool
    {
        return in_array($this, [self::UpdateCore, self::UpdatePlugins, self::UpdateThemes], true);
    }

    public function group(): string
    {
        return match ($this) {
            self::HealthCheck, self::Maintenance, self::Permissions, self::Cache, self::Database, self::CoreFiles => 'repair',
            self::SafeMode, self::RestorePlugins, self::DebugOn, self::DebugOff => 'troubleshoot',
            self::UpdateCore, self::UpdatePlugins, self::UpdateThemes => 'update',
        };
    }

    /**
     * @return array{key: string, label: string, description: string, confirm: bool, group: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->value,
            'label' => $this->label(),
            'description' => $this->description(),
            'confirm' => $this->needsConfirmation(),
            'group' => $this->group(),
        ];
    }
}
