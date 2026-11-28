# One-click deployment

**Status: design only, not built.**

## Goal

- **New site:** pick a server and a repository, click **Create & deploy**. The site ends up live with a database, an environment file and SSL, without any further input.
- **Every later deploy:** click **Deploy**, or push to GitHub and click nothing.
- **A failed deploy never takes the live site down.**

## Creating a site

### 1. Pick a server and a repository

The repository list comes from the GitHub App (see [github-integration.md](github-integration.md)) and is searchable.

### 2. The panel inspects the repository

It reads the root file list, `composer.json` and `package.json` through the GitHub API and works out the site type.

| What the repository contains                                                                         | Detected type             |
| ---------------------------------------------------------------------------------------------------- | ------------------------- |
| `composer.json` requiring `laravel/framework`                                                        | Laravel                   |
| `composer.json` or `index.php`, no Laravel                                                           | PHP                       |
| `package.json` with a server framework (`next`, `nuxt`, `express`, and similar) and a `start` script | Node.js                   |
| `package.json` with a `build` script and no server framework                                         | Static, with a build step |
| `index.html` at the root, no `package.json`                                                          | Static, no build          |
| `style.css` with a `Theme Name` header, or a plugin header file                                      | WordPress theme or plugin |
| None of the above                                                                                    | The user chooses          |

From the same files it pre-fills the branch (the repository's default), PHP version, Node version, web folder, build output folder and deploy script.

### 3. Review and click

The form arrives filled in. The only field that cannot be guessed is the domain. Everything else can be changed but does not need to be.

| Field                                         | Pre-filled with                                                                   |
| --------------------------------------------- | --------------------------------------------------------------------------------- |
| Domain                                        | —                                                                                 |
| Type, branch, PHP or Node version, web folder | Detected values                                                                   |
| Create a database                             | On for Laravel and WordPress. The engine is read from `.env.example` when present |
| Deploy on push                                | On                                                                                |
| Deploy script                                 | The default for the type, shown below                                             |

### 4. The pipeline

One click starts these steps. Each appears on the site page as it runs.

1. Create the site user and folders
2. Create the database and its user, when selected
3. Clone the repository into the first release folder
4. Write the environment file. For Laravel: copy `.env.example`, then set `APP_KEY`, `APP_URL`, `APP_ENV=production`, `APP_DEBUG=false` and the database credentials
5. Create the PHP pool, or the systemd service for Node.js
6. Write the Nginx configuration
7. Run the deploy script
8. Point `current` at the release and reload services
9. Health check: request the site locally and expect a response that is not a server error
10. Issue the SSL certificate when the domain's DNS already points at the server. When it does not, skip this step and show an **Issue SSL** button

## Deploying again

Three triggers run the same pipeline:

| Trigger                                      | Clicks |
| -------------------------------------------- | ------ |
| **Deploy** button on the site page           | One    |
| Push to the site's branch on GitHub          | None   |
| **Rollback** button on an earlier deployment | One    |

### Deploy steps

1. Take the site's deploy lock. When a deploy is already running, the new one waits. When several pushes arrive while waiting, only the newest is deployed.
2. Get a one-hour token from GitHub.
3. Fetch the commit into a new folder under `releases/`.
4. Link the shared files into it (`.env`, `storage/`, uploads).
5. Run the deploy script as the site user.
6. Switch the `current` symlink to the new release. This is the moment the new code goes live.
7. Reload PHP-FPM, or restart the Node.js service and daemons.
8. Health check.
9. Delete old releases, keeping the last five.

### When a deploy fails

| Fails at                                   | Result                                                                                                         |
| ------------------------------------------ | -------------------------------------------------------------------------------------------------------------- |
| Steps 2–5 (fetch, install, build, migrate) | `current` was never switched. The live site is untouched. The deployment is marked failed with its full output |
| Step 8 (health check)                      | `current` is switched back to the previous release and services are reloaded. The deployment is marked failed  |

One limit to know: a database migration that already ran is not undone by switching the code back. Migrations should stay backward compatible with the previous release.

### Rollback

Each of the last five deployments has a **Rollback** button. It switches `current` to that release and reloads services. It takes seconds because nothing is rebuilt.

## Default deploy scripts

Each site has its own copy, editable on the site page. The script runs inside the new release folder as the site user.

**Laravel**

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
if [ -f package.json ]; then npm ci && npm run build; fi
php artisan migrate --force
php artisan optimize
php artisan storage:link
```

**Static with a build step**

```bash
npm ci && npm run build
```

**Node.js**

```bash
npm ci
npm run build --if-present
```

**PHP**

```bash
if [ -f composer.json ]; then composer install --no-dev --no-interaction --prefer-dist; fi
```

## The four site types

|                       | Laravel / PHP                          | Static / SPA                        | Node.js                                                          | WordPress                       |
| --------------------- | -------------------------------------- | ----------------------------------- | ---------------------------------------------------------------- | ------------------------------- |
| Served by             | Nginx + a PHP pool for the site        | Nginx                               | Nginx proxying to the app                                        | Nginx + a PHP pool for the site |
| Web folder            | `current/public`                       | `current/<build output>`            | —                                                                | Site root                       |
| Process               | PHP-FPM                                | None                                | systemd service running `npm start`, on a port the panel assigns | PHP-FPM                         |
| Releases and rollback | Yes                                    | Yes                                 | Yes                                                              | No (see below)                  |
| Extras                | Environment editor, daemons, scheduler | SPA fallback to `index.html` option | Environment editor                                               | One-click install               |

### Laravel extras

- **Environment editor.** Edits the shared `.env`. Saving reloads the configuration cache.
- **Daemons.** Long-running commands kept alive by Supervisor, such as `php artisan queue:work`, `php artisan horizon` or `php artisan reverb:start`. They restart after each deploy.
- **Scheduler.** A switch that adds the `schedule:run` cron entry for the site user.

### WordPress

WordPress does not come from a repository, so it has its own flow: **New WordPress site** asks for a domain, site title and admin login, then creates a database, downloads WordPress with WP-CLI, installs it and issues SSL. That is also one click.

A theme or plugin kept in GitHub can be attached to a WordPress site. It deploys into `wp-content/themes/<name>` or `wp-content/plugins/<name>` with a plain pull, without release folders, because WordPress itself and its uploads are not in the repository.

## SSL

Certificates come from Let's Encrypt through Certbot and renew automatically. Issuing one needs the domain to resolve to the server first. The site page shows whether DNS is pointing correctly, and the **Issue SSL** button is there for when it was not ready at creation time.

## Deleting a site

Removes the Nginx configuration, PHP pool, services, daemons, certificate, site user and files. The database is kept unless the user also ticks **Delete database**. Requires typing the domain.

## Not included

- Deploying from GitLab, Bitbucket or a plain Git URL
- Preview sites for pull requests
- Deploy notifications (Slack, email)
- More than one server per site
