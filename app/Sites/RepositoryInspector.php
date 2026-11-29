<?php

namespace App\Sites;

use App\Enums\DatabaseEngine;
use App\Enums\SiteType;
use App\GitHub\GitHubClient;
use App\Models\GithubInstallation;

/**
 * Reads a repository's root files through the GitHub API and works out how to host it.
 */
class RepositoryInspector
{
    /** Dependencies that mean the app runs its own server process. */
    private const NODE_SERVERS = [
        'next', 'nuxt', 'express', 'fastify', 'koa', '@nestjs/core', 'hono',
        '@remix-run/serve', '@react-router/serve', '@sveltejs/adapter-node', '@astrojs/node',
    ];

    public function __construct(private GitHubClient $github) {}

    /**
     * @return array{
     *     type: SiteType|null,
     *     branch: string,
     *     private: bool,
     *     php_minimum: string|null,
     *     web_directory: string,
     *     deploy_script: string,
     *     database: DatabaseEngine|null,
     *     wordpress_target: string|null,
     *     reason: string,
     * }
     */
    public function inspect(string $fullName, ?string $branch, ?GithubInstallation $installation): array
    {
        $repo = $this->github->repository($fullName, $installation);
        $branch = $branch ?: $repo['default_branch'];
        $files = $this->github->rootFiles($fullName, $branch, $installation);

        $read = fn (string $path) => in_array($path, $files, true)
            ? $this->github->file($fullName, $path, $branch, $installation)
            : null;

        $composer = json_decode((string) $read('composer.json'), true) ?: null;
        $package = json_decode((string) $read('package.json'), true) ?: null;

        $result = self::classify(
            files: $files,
            composer: $composer,
            package: $package,
            envExample: $composer !== null ? $read('.env.example') : null,
            styleCss: in_array('style.css', $files, true) ? $read('style.css') : null,
            pluginFile: $read(basename($fullName).'.php'),
            repositoryName: basename($fullName),
        );

        return [...$result, 'branch' => $branch, 'private' => $repo['private']];
    }

    /**
     * The decision itself, kept free of I/O so it can be tested directly.
     *
     * @param  list<string>  $files
     * @param  array<string, mixed>|null  $composer
     * @param  array<string, mixed>|null  $package
     * @return array{type: SiteType|null, php_minimum: string|null, web_directory: string, deploy_script: string, database: DatabaseEngine|null, wordpress_target: string|null, reason: string}
     */
    public static function classify(
        array $files,
        ?array $composer,
        ?array $package,
        ?string $envExample,
        ?string $styleCss,
        ?string $pluginFile,
        string $repositoryName,
    ): array {
        $phpMinimum = self::phpMinimum($composer['require']['php'] ?? null);
        $dependencies = [...($package['dependencies'] ?? []), ...($package['devDependencies'] ?? [])];
        $scripts = $package['scripts'] ?? [];
        $hasBuild = isset($scripts['build']);

        $make = fn (?SiteType $type, string $reason, ?string $webDirectory = null, ?DatabaseEngine $database = null, ?string $wordpressTarget = null) => self::result($type, $reason, $phpMinimum, $hasBuild, $webDirectory, $database, $wordpressTarget);

        if ($styleCss !== null && preg_match('/^\s*\*?\s*Theme Name:/mi', $styleCss)) {
            return $make(SiteType::WordPress, 'style.css has a WordPress theme header.', wordpressTarget: 'theme:'.$repositoryName);
        }

        if ($pluginFile !== null && preg_match('/^\s*\*?\s*Plugin Name:/mi', $pluginFile)) {
            return $make(SiteType::WordPress, "{$repositoryName}.php has a WordPress plugin header.", wordpressTarget: 'plugin:'.$repositoryName);
        }

        if (isset($composer['require']['laravel/framework'])) {
            return $make(SiteType::Laravel, 'composer.json requires laravel/framework.', database: self::databaseFromEnv($envExample));
        }

        if ($package !== null && isset($scripts['start']) && array_intersect(array_keys($dependencies), self::NODE_SERVERS) !== []) {
            $framework = implode(', ', array_intersect(array_keys($dependencies), self::NODE_SERVERS));

            return $make(SiteType::Node, "package.json uses {$framework} and has a start script.");
        }

        if ($composer !== null || in_array('index.php', $files, true)) {
            return $make(SiteType::Php, $composer !== null ? 'composer.json without Laravel.' : 'index.php at the root.');
        }

        if ($package !== null && $hasBuild) {
            return $make(SiteType::Static, 'package.json has a build script.', webDirectory: self::buildOutput($dependencies));
        }

        if (in_array('index.html', $files, true)) {
            return $make(SiteType::Static, 'index.html at the root, nothing to build.');
        }

        return $make(null, 'Could not tell what this repository is. Choose a type.');
    }

    /**
     * @return array{type: SiteType|null, php_minimum: string|null, web_directory: string, deploy_script: string, database: DatabaseEngine|null, wordpress_target: string|null, reason: string}
     */
    private static function result(?SiteType $type, string $reason, ?string $phpMinimum, bool $hasBuild, ?string $webDirectory, ?DatabaseEngine $database, ?string $wordpressTarget): array
    {
        return [
            'type' => $type,
            'php_minimum' => $phpMinimum,
            'web_directory' => $webDirectory ?? $type?->defaultWebDirectory() ?? '',
            'deploy_script' => $type?->defaultDeployScript($hasBuild) ?? '',
            'database' => $database,
            'wordpress_target' => $wordpressTarget,
            'reason' => $reason,
        ];
    }

    /**
     * "^8.3" or ">=8.2.0" becomes "8.3" / "8.2".
     */
    public static function phpMinimum(mixed $constraint): ?string
    {
        if (! is_string($constraint) || ! preg_match('/(\d+)\.(\d+)/', $constraint, $match)) {
            return null;
        }

        return $match[1].'.'.$match[2];
    }

    private static function databaseFromEnv(?string $envExample): ?DatabaseEngine
    {
        if ($envExample === null || ! preg_match('/^DB_CONNECTION=(\w+)/m', $envExample, $match)) {
            return DatabaseEngine::MySql;
        }

        return match ($match[1]) {
            'mysql', 'mariadb' => DatabaseEngine::MySql,
            'pgsql' => DatabaseEngine::PostgreSql,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $dependencies
     */
    private static function buildOutput(array $dependencies): string
    {
        return match (true) {
            isset($dependencies['react-scripts']) => 'build',
            isset($dependencies['@angular/core']) => 'dist',
            isset($dependencies['next']) => 'out',
            default => 'dist',
        };
    }
}
