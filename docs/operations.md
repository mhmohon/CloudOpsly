# Updates, monitoring and backups

Three things that keep servers healthy after they are set up. All three need the scheduler running (`php artisan schedule:run` every minute), as deploys that wait for CI already do.

## Operating system updates

The server page's **Updates** panel shows how many updates are waiting (from Ubuntu's daily count) and can list the packages (`apt list --upgradable`).

- **Install security updates** runs `unattended-upgrade`, which installs only what comes from the security pocket.
- **Install all updates** runs `apt-get upgrade --with-new-pkgs`, keeping config files that were changed (`--force-confold`). `needrestart` restarts the services that use updated libraries.
- Both are refused while another task runs on the server, because updating PHP or Nginx restarts them in the middle of a deploy.
- **Automatic updates** writes `/etc/apt/apt.conf.d/20auto-upgrades` and the panel's own `52panel-unattended-upgrades`: security updates every day, and optionally a restart at a set time when one is needed. Ubuntu's defaults stay untouched beneath it.
- When Ubuntu asks for a restart (`/var/run/reboot-required`), the notice on the server page has a **Restart now** button.

Installing and the automatic settings are for owners and admins. Everyone can see what is waiting.

## Monitoring and alerts

`panel:monitor` runs every five minutes. It queues one job per active server and one for all sites.

| Check            | Raises an alert when                                                                                                                                                      |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Server reachable | SSH fails twice in a row (skipped for ten minutes after a restart from the panel)                                                                                         |
| Disk             | Any disk is at or above the limit (default 90%). Critical at 98%                                                                                                          |
| Memory, CPU      | Above the limit (default 90%) for three readings in a row, so 15 minutes                                                                                                  |
| Services         | A service the panel installed (Nginx, PHP-FPM, MySQL, PostgreSQL, Redis, Supervisor) is not active. Skipped while a task runs, since deploys and updates restart services |
| Site uptime      | The home page fails twice in a row: no answer within 15 seconds, or HTTP 5xx. A 4xx still counts as up                                                                    |
| Certificates     | A site with SSL has fewer days left than the limit (default 14). Read every six hours                                                                                     |
| Backups          | A backup run fails or cannot start                                                                                                                                        |

An alert opens once and is updated while it lasts. People are told when it opens, when it gets worse (warning to critical), and when it resolves, on the channels under **Settings → Notifications** (Slack, Discord, email), which are shared with deploy results. **Settings → Monitoring** has the limits and a switch to keep alerts in the panel only.

Every reading is kept for 30 days (`server_metrics`) and feeds the charts on the server page. Ranges longer than a day are averaged into 30 or 120 minute points; the disk shows the fullest it got. Resolved alerts are kept for 90 days.

## Backups

Backups go to an S3-compatible bucket (AWS S3, Cloudflare R2, Backblaze B2, DigitalOcean Spaces, Wasabi, MinIO), added under **Settings → Backup storage**. The panel writes, reads back and deletes a test file before it saves a bucket.

**The storage keys never leave the panel.** For each run the panel signs one upload link per file (AWS Signature Version 4, in the query string, valid for 12 hours), and the server uploads with `curl`. A restore gets a download link the same way. Downloads from the panel are links that last ten minutes.

A **backup plan** picks a server, its databases and sites, a schedule (hourly, daily or weekly, in the panel's time zone) and how many backups to keep. `panel:backups` runs every minute and starts the plans that are due.

| What                            | How it is backed up                                                   | How it is restored                                                                 |
| ------------------------------- | --------------------------------------------------------------------- | ---------------------------------------------------------------------------------- |
| MySQL database                  | `mysqldump --single-transaction`, gzipped                             | Loaded into the database: tables in the backup are replaced, others are left alone |
| PostgreSQL database             | `pg_dump --clean --if-exists`, gzipped                                | Loaded with `psql`, which drops each object first                                  |
| Site deployed from Git          | Its `shared` folder (.env, storage, uploads): the code comes from Git | Unpacked over the site's folder, owned by the site user                            |
| Other sites (WordPress, static) | The whole site folder except `acme`                                   | The same                                                                           |

Files are written to `<prefix>/<server>-<id>/plan-<id>/<date-time>/`. After a run works, older backups beyond the plan's count are removed from the bucket. A failed run raises an alert that the next working run resolves.

Limits: one file can be at most 5 GB, the most a single S3 upload allows. Backups are not encrypted by the panel, so use a bucket with encryption at rest. A restore replaces data: it asks for the database or site name to be typed.

Creating, running, downloading and restoring backups are for owners and admins. Everyone can see the plans and how they went.

## Updating the panel

`public/build` is not in Git, so pulling new code updates the PHP side only. The pages in the browser change once they are built again:

```bash
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize:clear
```

On shared hosting, `npm run build` may stop with "Vite+ panicked … The global thread pool has not been initialized … Resource temporarily unavailable". The account may only start a few threads, and the build starts one per CPU core. Use `npm run build:server` instead: the same build, limited to a few threads. If that still fails, check the limit with `ulimit -u`. Or build on your own machine from the same commit and upload `public/build` to the server.

### Deploying automatically

Every push to `master` runs `.github/workflows/deploy.yml`. It runs the tests (the same `tests.yml` that checks pull requests), and only if they pass:

1. builds the pages on GitHub's runner, so the host's thread limit does not matter
2. over SSH, moves the host's code to the exact commit that was tested (`git fetch` + `git merge --ff-only`)
3. runs `composer install --no-dev --optimize-autoloader`
4. replaces `public/build` with the build from step 1
5. runs `deploy/after-deploy.sh` on the host: `migrate --force`, `optimize:clear` and `horizon:terminate` (skipped when Redis is not reachable). Add any other commands that should run after each deploy to that file.

Deploys run one at a time. It can also be started by hand from the **Actions** tab (**deploy → Run workflow**).

Setup, once, under the GitHub repository's **Settings → Environments → production** (or **Secrets and variables → Actions**):

| Secret            | Value                                                                                                                                 |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| `SSH_HOST`        | The host's address                                                                                                                    |
| `SSH_USER`        | The account that owns the panel's folder                                                                                              |
| `SSH_PORT`        | Optional, defaults to 22                                                                                                              |
| `SSH_PRIVATE_KEY` | A private key made for this (`ssh-keygen -t ed25519 -N "" -f deploy_key`), its `.pub` added to the account's `~/.ssh/authorized_keys` |
| `SSH_KNOWN_HOSTS` | The output of `ssh-keyscan -p <port> <host>`                                                                                          |
| `DEPLOY_PATH`     | Absolute path of the panel's Git checkout on the host                                                                                 |

If `php` or `composer` on the host are not on the SSH session's `PATH` (common on shared hosting), set the **variables** `PHP_BIN` and `COMPOSER_BIN` to their full paths, for example `/opt/cpanel/ea-php84/root/usr/bin/php`.

The host's checkout must be able to `git fetch` from GitHub (a read-only deploy key on the host), and must not have local commits or changes to tracked files, or the fast-forward stops the deploy before anything changes.

The foot of the sidebar shows the commit the panel runs, linked to it on GitHub. `npm run build` writes the commit it built from into `public/build/version.json`. When that differs from the code's commit, or a build predates this file, owners and admins see a notice in the corner of every page. It is plain HTML, so it shows even while the old pages are still loaded. The sidebar marks it **old build**.
