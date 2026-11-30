# Architecture

**Status: built.** Everything described here exists, including every table in the data model below.

## The parts

```
 Browser ──► Panel (Laravel + React) ──► queue worker ──SSH──► Managed servers
                 ▲        │
   push webhook  │        └──HTTPS──► GitHub API
              GitHub
```

- **Panel web app.** Laravel serves the React pages through Inertia. It never runs a slow operation inside a web request. It records what should happen and hands it to the queue.
- **Queue worker.** [Laravel Horizon](https://laravel.com/docs/horizon) (`php artisan horizon`), which does the real work: opening SSH connections, running scripts, calling GitHub. The queue runs on Redis on the panel's own machine. Admins see the workers, pending jobs and failures at `/horizon` (**Queue** in the sidebar). Settings are in `config/horizon.php`. The worker timeout (1950 s) and Redis `retry_after` (2000 s) sit above the longest task, 1800 s plus the job's 120 s margin, so a long deploy is never handed to a second worker while it is still running.
- **Panel database.** SQLite. It holds servers, sites, databases, deployments, tasks and the GitHub App credentials.
- **Managed servers.** Plain Ubuntu servers. The panel installs no agent on them. Everything happens through SSH connections that the panel opens, so a managed server never needs to reach the panel.
- **GitHub.** The panel calls the GitHub API to list repositories and get short-lived tokens for cloning. GitHub calls the panel's webhook when code is pushed.

## Data model

| Table                  | One row is                                         | Key fields                                                                                                                                                              |
| ---------------------- | -------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `users`                | A person who can log in                            | From the starter kit, including two-factor login                                                                                                                        |
| `servers`              | A managed server                                   | name, IP, SSH port, SSH user, status, private key (encrypted), host key fingerprint, OS details                                                                         |
| `sites`                | A website on a server                              | server, domain, aliases, type, status, site user, repository, branch, PHP version, Node port, deploy script, environment file (encrypted), auto-deploy flag, SSL status |
| `deployments`          | One deploy of a site                               | site, commit, trigger (manual, push, rollback), status, release folder, output, timings                                                                                 |
| `databases`            | A database on a server                             | server, engine, name, username, password (encrypted), linked site                                                                                                       |
| `daemons`              | A long-running process for a site                  | site, command, process count, status. Used for queue workers, Horizon and Reverb                                                                                        |
| `tasks`                | One script run on a server                         | server, site, name, status, steps, output, exit code, timings                                                                                                           |
| `github_apps`          | Our GitHub App (one row)                           | app id, slug, private key, webhook secret, client secret (all secrets encrypted)                                                                                        |
| `github_installations` | An account or organisation the App is installed on | installation id, account name, avatar                                                                                                                                   |

## How a command runs on a server

Every change on a managed server goes through the same path. This is the core of the system.

1. A controller validates the request and dispatches a job.
2. The job renders a Bash script from a template in `resources/views/scripts/`. Every value inserted into a script has already been validated against a strict pattern and is shell-escaped.
3. The job creates a `tasks` row, uploads the script to `~/.panel/tasks/<id>.sh` in the SSH user's home over SFTP, runs it (through `sudo -n` when the user is not root), and deletes it afterwards, since scripts can contain secrets.
4. Output streams back over SSH and is saved to the task about once a second.
5. Scripts print marker lines such as `::step:: Installing Nginx`. The panel turns those into a checklist, so the user sees which step is running, done or failed.
6. The exit code decides success or failure. The job then updates the server, site or database status.
7. The page polls every two seconds while a task is running and stops when it finishes.

Scripts are written to be **idempotent**: running one twice gives the same result as running it once. That makes **Retry** safe after a failure. A retried site setup or deploy does not start over: it continues from the step that failed (see [deployment.md](deployment.md#retrying)).

**Locks.** Operations that change shared server state (packages, Nginx configuration, system users) take a per-server lock and run one at a time. Deploys take a per-site lock, so two sites can deploy at once but one site cannot run two deploys at once.

**SSH library.** phpseclib 3. It is pure PHP, so the panel does not depend on a local `ssh` binary, and it supports password login, key login, SFTP and streamed output.

## What a managed server looks like

```
/home/<site-user>/                     one Linux user per site
└── <domain>/
    ├── releases/20261128-153000/      one folder per deploy
    ├── current -> releases/...        symlink Nginx serves from
    └── shared/                        .env, storage/, uploads — kept across deploys

/etc/nginx/sites-available/<domain>            one Nginx config per site
/etc/php/<version>/fpm/pool.d/<site-user>.conf one PHP pool per site, running as the site user
/etc/systemd/system/site-<site-user>.service   Node.js sites only
/etc/supervisor/conf.d/<site-user>-*.conf      daemons (queue workers and similar)
~/.panel/                                      the panel's scripts, while they run
```

Each site gets its own Linux user, so a compromised site cannot read another site's files or `.env`.

## Security

The panel holds root access to every managed server. It is the most sensitive system we run and is designed that way.

| Risk                          | Control                                                                                                                                                                                          |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Someone reaches the panel     | Login required on every page. Registration closes after the first user. More users are added with an artisan command. Two-factor login is available from the starter kit and should be turned on |
| The panel database leaks      | Server private keys, database passwords, environment files and GitHub secrets are encrypted with the application key (`APP_KEY`)                                                                 |
| Root passwords                | Used once during connection, inside the web request, and never written to the database, the queue or a log                                                                                       |
| Someone impersonates a server | The server's host key fingerprint is saved on first connection and checked on every later one                                                                                                    |
| Shell injection               | Domains, database names, branches and repository names are validated against strict patterns, then shell-escaped when placed in a script                                                         |
| Forged webhooks               | Every GitHub webhook is checked against its HMAC signature before anything is queued                                                                                                             |
| GitHub token leaks            | Clone tokens last one hour, are requested fresh for each deploy, and are never saved on the managed server                                                                                       |
| One site attacks another      | One Linux user and one PHP pool per site, home folders not readable by other users                                                                                                               |
| Accidental deletion           | Deleting a server, site or database requires typing its name                                                                                                                                     |

**`APP_KEY` must be backed up.** If it is lost, every stored key and password becomes unreadable and each server has to be reconnected.
