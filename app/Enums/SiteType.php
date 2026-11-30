<?php

namespace App\Enums;

enum SiteType: string
{
    case Laravel = 'laravel';
    case Php = 'php';
    case Static = 'static';
    case Node = 'node';
    case WordPress = 'wordpress';

    public function label(): string
    {
        return match ($this) {
            self::Laravel => 'Laravel',
            self::Php => 'PHP',
            self::Static => 'Static',
            self::Node => 'Node.js',
            self::WordPress => 'WordPress',
        };
    }

    public function usesPhp(): bool
    {
        return in_array($this, [self::Laravel, self::Php, self::WordPress], true);
    }

    /** Whether code lives in release folders that can be switched and rolled back. */
    public function usesReleases(): bool
    {
        return $this !== self::WordPress;
    }

    /** Whether the site runs code that can use Redis. A static site has none. */
    public function supportsRedis(): bool
    {
        return $this !== self::Static;
    }

    /** Whether the site has a shared .env file the panel can edit. */
    public function hasEnvironment(): bool
    {
        return in_array($this, [self::Laravel, self::Php, self::Node], true);
    }

    public function defaultWebDirectory(): string
    {
        return match ($this) {
            self::Laravel => 'public',
            default => '',
        };
    }

    public function defaultDeployScript(bool $hasBuild = true): string
    {
        return match ($this) {
            self::Laravel => <<<'BASH'
                composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
                if [ -f package.json ]; then
                    if [ -f package-lock.json ]; then npm ci; else npm install; fi
                    npm run build
                fi
                php artisan migrate --force
                php artisan optimize
                php artisan storage:link
                BASH,
            self::Php => 'if [ -f composer.json ]; then composer install --no-dev --no-interaction --prefer-dist; fi',
            self::Static => $hasBuild ? "if [ -f package-lock.json ]; then npm ci; else npm install; fi\nnpm run build" : '# Nothing to build.',
            self::Node => "if [ -f package-lock.json ]; then npm ci; else npm install; fi\nnpm run build --if-present",
            self::WordPress => '# Runs inside the theme or plugin folder after each deploy.',
        };
    }
}
