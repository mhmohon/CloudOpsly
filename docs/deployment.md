# One-click deployment

**Status: built and tested** against Ubuntu 24.04 in OrbStack with a Laravel app (MySQL), a static site, a Node.js app and WordPress. See "As built" at the end for where the build differs from this design.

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

Four triggers run the same pipeline:

| Trigger                                                 | Clicks |
| ------------------------------------------------------- | ------ |
| **Deploy** button on the site page                      | One    |
| Push to the site's branch on GitHub                     | None   |
| A CI job calling the site's [deploy hook](#deploy-hook) | None   |
| **Rollback** button on an earlier deployment            | One    |

### Waiting for CI

**Settings → Wait for GitHub checks to pass before deploying a push** holds each push back until its checks have finished. It is for sites on the GitHub App, with deploy on push turned on.

- The deployment shows as **Waiting for checks**. Every minute the scheduler reads the commit's check runs (GitHub Actions and most CI apps) and commit statuses (older CI services). A finished check suite or status sent by GitHub makes it look straight away.
- **All passed** (success, neutral or skipped): the deploy starts and builds **that commit**, even if the branch has moved on since.
- **Any failed** (failure, cancelled, timed out, action required): the push is **Not deployed**, with the failing checks named. This is notified like a failed deploy.
- **Still running after an hour**: not deployed.
- **No checks at all after two minutes**: the repository is taken to have no CI, and the push deploys.
- A newer push replaces one still waiting, and so does deploying by button or hook, since both deploy the branch as it is.

The Deploy button and the deploy hook never wait: pressing or calling them is the decision to deploy.

### Deploy hook

**Settings → Deploy hook → Make a deploy hook URL** gives the site a secret URL. A `POST` to it deploys the newest commit on the site's branch, and answers `202` with the deployment's id:

```yaml
# The last step of a GitHub Actions job, with the URL saved as a repository secret
- run: curl -fsS -X POST "${{ secrets.DEPLOY_HOOK_URL }}"
```

- Anyone with the URL can deploy, so it belongs in CI secrets. **New URL** replaces it and the old one stops working. **Turn off** removes it.
- A wrong token, an unknown site and a hook that is turned off all answer `404`. A site that is still being set up answers `409`.
- The token is stored encrypted. Calls are limited to 30 a minute.

### Deploy results on GitHub

Every deploy of a site on the GitHub App shows on GitHub:

- **A commit status** named `deploy: <domain>` on the deployed commit: pending while it waits or deploys, then a tick or a cross. It links to the deploy's log in the panel.
- **A deployment** in the repository's **Environments**, named after the domain, linking to the log and, once live, to the site.

This needs the App's _Commit statuses_ and _Deployments_ permissions. Apps made before these were added are asked for them on **Settings → GitHub**; see [github-integration.md](github-integration.md#permissions-requested). Without them, deploys work as before and nothing is written to GitHub.

### Notifications

**Settings → Notifications** (admins) sends deploy results to Slack, Discord and email:

- **Always:** a deploy or rollback that failed, and a push that was not deployed because its checks failed or timed out.
- **When ticked:** successful deploys.
- **Never:** deploys still running, and pushes replaced by a newer one.

Slack and Discord use incoming webhook URLs. They are secrets, so they are stored encrypted and never sent back to the page. Email uses the panel's mail settings. **Send a test message** checks every channel and names any that failed. A channel that fails never stops the others, or the deploy.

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

### When the first setup fails

A first deploy often stops because the app needs something the panel cannot know, such as an API key the app insists on in production. The site is then marked **Setup failed** and its page shows the full output, with the reason at the end.

Next to **Try again**, the failure notice has a button for each of the two things that usually need changing:

- **Edit .env.** The `.env` the setup already wrote (from `.env.example`, plus the app key and database credentials). Add the missing values and save.
- **Edit deploy script.** The same settings as on a live site. They are only saved: nothing runs on the server until the retry.

**Try again** then continues from the step that failed, as described under [Retrying](#retrying). The saved `.env` is kept as it is. If the setup stopped before the code was fetched, there is no `.env` yet and the editor says so.

### Retrying

**Try again** on a failed setup, and **Retry** on a failed deploy, continue from the step that failed. The steps before it are not run again and show in the checklist as done in the last run. So a deploy script that failed is run again in the release that was already fetched, without downloading the code a second time.

To make that possible, a release that fails stays in `releases/` until the site's next deployment. The next run that does not continue it removes it, so failed releases never count against the five kept for rollback.

A retry starts earlier than the failed step in these cases:

| Case                                                                               | The retry starts from     |
| ---------------------------------------------------------------------------------- | ------------------------- |
| The branch has new commits since the failed run, or the branch was changed         | Fetching the code         |
| The failed release is no longer on the server                                      | Fetching the code         |
| The health check failed                                                            | Running the deploy script |
| A setting the first setup steps use was changed (PHP version, domains, web folder) | The top                   |
| Another deploy of the site has run since                                           | The top, in a new release |

Editing the deploy script or the `.env` does not move the starting point: both are read again by the step that uses them.

### Running commands

The site page has a **Commands** tab for one-off commands such as `php artisan migrate:status` or `wp plugin list`. A command:

- runs as the site's own Linux user, never as root, with the site's PHP and Node.js first on `PATH`;
- runs in the live release (`current/`), in `public/` for WordPress, or in the site folder for other types;
- shares the site's lock, so it waits for a running deploy to finish and a deploy waits for it;
- is recorded as a task with its full output, and stops after 15 minutes. Commands that wait for input get none.

The newest command's output is shown live on the tab, with the earlier ones listed below it.

### Finding out why a live site fails

The site page has a **Logs** tab that reads the end of the site's logs live from the server (the last 300 lines):

| Site type | Logs                                                                                      |
| --------- | ----------------------------------------------------------------------------------------- |
| Laravel   | The newest file in `shared/storage/logs/`, then the Nginx error log                       |
| Node.js   | The app's output from `journalctl`, then the Nginx error log                              |
| WordPress | `wp-content/debug.log` (only written when `WP_DEBUG_LOG` is on), then the Nginx error log |
| Others    | The Nginx error log                                                                       |

For Laravel, the errors from the newest moment in the log are listed above it without their stack traces. One failing request often logs its cause and then follow-on errors, so they are shown in the order they happened.

Laravel Passport needs a key pair in `storage/` that no repository contains. A Laravel deploy creates it once in the shared storage when the app uses Passport and has neither the key files nor `PASSPORT_PRIVATE_KEY` in `.env`.

### Fetching the code

The code is fetched with a shallow clone, and the output shows its progress (percent, size and speed), because a large repository or a slow connection to GitHub can take minutes. A download that is cut off cannot be continued, so it is started again, up to three times, with the later attempts over HTTP/1.1. A branch that does not exist fails at once.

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

### Compression

With compression on, a site's Nginx config compresses HTML, CSS, JavaScript, JSON, SVG and other text of 1 KB or more with gzip. A response the app already compressed is passed through as it is. With it off, Ubuntu's own default applies, which compresses HTML only.

New sites start with it on. Sites created before it was added start with it off: press **Turn on** under **Compression** in the site list, and the panel updates Nginx. **Update Nginx** beside it rewrites the config from the panel's current template without changing the setting, as does `php artisan panel:update-nginx` for every live site. Each of these replaces manual edits to the site's Nginx file.

### Browser cache

With the browser cache on, a site's Nginx config tells browsers how long to keep its files, so returning visitors do not download them again:

| Files                                                                                                                                                           | Kept for |
| --------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------- |
| Build folders where every file name changes with its content: `/build/assets/` (Laravel with Vite), `/_next/static/`, `/_nuxt/`, `/_astro/`, `/_app/immutable/` | 1 year   |
| JavaScript, CSS and fonts in an `/assets/` folder whose name ends in a content hash, such as `index-BQglRoO5.js`                                                | 1 year   |
| WordPress images and fonts under `/wp-content/` and `/wp-includes/`                                                                                             | 7 days   |
| WordPress CSS and JavaScript under the same folders                                                                                                             | 1 day    |

Every other file keeps the headers it had. An app that sends its own `Cache-Control` header keeps it. Pages, errors and redirects are never kept, not even under these paths. After changing a WordPress theme file by hand, a visitor may see the old one for up to a day.

It is turned on and off like compression, under **Browser cache** in the site list: on for new sites, off for sites created before it was added.

### Laravel extras

- **Environment editor.** Edits the shared `.env`. Saving reloads the configuration cache.
- **Daemons.** Long-running commands kept alive by Supervisor, such as `php artisan queue:work`, `php artisan horizon` or `php artisan reverb:start`. They restart after each deploy.
- **Scheduler.** A switch that adds the `schedule:run` cron entry for the site user.

### WordPress

WordPress does not come from a repository, so it has its own flow: **New WordPress site** asks for a domain, site title and admin login, then creates a database, downloads WordPress with WP-CLI, installs it and issues SSL. That is also one click.

A theme or plugin kept in GitHub can be attached to a WordPress site. It deploys into `wp-content/themes/<name>` or `wp-content/plugins/<name>` with a plain pull, without release folders, because WordPress itself and its uploads are not in the repository.

## DNS

The site page's DNS row says where the domain points, who hosts its DNS (named from the nameservers: Cloudflare, Hostinger, Namecheap, GoDaddy, Route 53 and others) and, when the two differ, where the domain is registered.

When nothing on the domain resolves, the panel asks the domain's registry over RDAP, which needs no key and still answers when the nameservers do not, and says why:

| Problem        | Shown as                                                                                              |
| -------------- | ----------------------------------------------------------------------------------------------------- |
| Not answering  | The nameservers at the DNS host don't answer for the domain, usually because it was never added there |
| No nameservers | None are set at the registrar                                                                         |
| Suspended      | The registrar or registry holds the domain, often an email address that was never confirmed           |

To tell, the panel asks the domain's nameservers for its SOA record directly, with a 2-second limit, so a broken domain is diagnosed in about a second. Through the system resolver the same answer can take minutes. Some networks answer every DNS query themselves; the panel checks once a day that asking directly works (on example.com) and otherwise uses the resolver.

**Update DNS** sets the A records of the site's domain and aliases to the server, and removes other A, AAAA and CNAME records for those names. It works through the provider that hosts the domain's DNS, once connected under **Settings → DNS** (checked before saving, stored encrypted):

| Provider   | Needs                                                                       | Notes                                                                                                                                                |
| ---------- | --------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| Cloudflare | An API token with Edit zone DNS                                             | Shows where a proxied domain goes; the proxy can be switched on or off                                                                               |
| Hostinger  | An API token (hPanel → Dev tools → API)                                     | The domain needs DNS settings in that account. Only the A set of each name is replaced; mail and other records stay                                  |
| Namecheap  | API access turned on, the API key, and the panel's IPv4 address whitelisted | Namecheap only allows API access with 20 domains, a $50 balance or $50 spent in two years. Every record is sent back unchanged apart from the site's |

For a domain registered at Namecheap whose nameservers don't answer, Namecheap can also move it back to its own DNS (BasicDNS) and set the records in the same step. The dialog says so first, since records kept at the old DNS host stop counting.

Without a connected provider, the dialog lists the records to add by hand and links to the DNS host.

## SSL

Certificates come from Let's Encrypt through Certbot and renew automatically. Issuing one needs the domain to resolve to the server first. The site page shows whether DNS is pointing correctly, and the **Issue SSL** button is there for when it was not ready at creation time.

## Test domains and going live

A site can start on a **live domain** (your real one) or a **test domain** that the panel makes up, such as `shop.203-0-113-10.sslip.io`. sslip.io is a free public DNS service that answers with the IP written in the name, so a test domain reaches the server straight away with no DNS setup. The name before it defaults to the repository or WordPress title, and a number is added if it is taken. Site user and database names come from that short name only (`shop`), not the whole test domain.

- Test domains need a server with an IPv4 address.
- On a public IP the panel issues an SSL certificate for the test domain during setup. On a private IP (such as a local VM) it skips SSL, since Let's Encrypt cannot reach it.

**Go live** (shown as **Change domain** for sites already on a live domain) moves a site to another domain. It is in the page header and the Domain panel once the site's setup has finished. Before it moves anything, **Check DNS** looks up the new domain's A, AAAA and CNAME records and says what they mean: it points to this server, to this server and another, to another server (such as the old host), only to Cloudflare's proxy, or nowhere yet. IPv6 records are flagged, since Let's Encrypt tries them first. **Go live** is the main button only when the domain points here; otherwise it reads **Go live anyway**, and SSL waits until DNS reaches the server. Then:

1. Nginx is written for the new domain and the old config is removed. The old domain stops working.
2. Laravel: `APP_URL` is updated in the shared `.env` and the config is cached again. WordPress: `wp search-replace` rewrites links in the database, then `home` and `siteurl` are set.
3. The old domain's certificate is deleted, and the site is checked on the new domain.
4. The panel saves the new domain only after the server has switched. If DNS already points at the server, SSL is issued right away; otherwise use **Issue SSL** later.

The site's folder keeps its first name (the `directory` column), so releases, symlinks, the PHP pool, daemons and the scheduler are untouched.

## One panel per site

Setup writes `.panel-site` in the site's folder: this panel's id (`panel_id` setting, made once), the site's id, and the panel's address. Every site script (deploys, environment, domain, delete and the rest) stops before changing anything when the marker names another panel or another site, and says which panel set it up. Two panels managing the same server would otherwise share the site user, folder and database user, and each setup would give the database user a new password the other's `.env` does not have. Sites made before the marker are claimed by their next deploy.

On the first deploy the database settings (`DB_HOST` to `DB_PASSWORD`) and, for a site with Redis, the Redis settings (`REDIS_USERNAME`, `REDIS_PASSWORD`, `CACHE_STORE`, …) are written into the site's `.env` even when one exists, such as one copied from the app's `.env.example`, since setup has just set those users' passwords. Later deploys leave the `.env` alone.

## Deleting a site

Requires typing the domain. The dialog lists what goes, and the deletion removes:

- the whole folder `/home/<site user>`: code, every release, uploads, `.env` and the app's logs;
- the site's Linux user, after stopping anything it runs;
- the Nginx configuration, PHP pool or Node.js service, daemons, scheduler entry and certificate;
- the Nginx logs in `/var/log/nginx/`, including rotated copies and the logs of domains the site had before.

The database is kept, and stays on the Databases page, unless the user also ticks the box to delete it.

## Not included

- Deploying from GitLab, Bitbucket or a plain Git URL
- Preview sites for pull requests
- More than one server per site

## As built

### What was tested on a real machine

| Scenario                                   | Result                                                                                                                                     |
| ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------ |
| Laravel (`laravel/laravel`) with MySQL     | Live in 289 s on first deploy (Composer and npm downloads), redeploys in about 20 s. Migrations ran; `.env` written with production values |
| Static site (`mdn/beginner-html-site`)     | Live in 6 s                                                                                                                                |
| Node.js (`heroku/node-js-getting-started`) | Live in 15 s behind its own systemd service                                                                                                |
| WordPress                                  | Installed in 82–144 s, including from the New site form                                                                                    |
| Deploy script fails                        | Live site untouched, failed release kept for a retry                                                                                       |
| New release answers 500                    | Switched back to the previous release automatically                                                                                        |
| Rollback                                   | 2 s                                                                                                                                        |
| `.env` from the web                        | Refused (403). Nginx's user cannot read it either                                                                                          |
| Another site's Linux user                  | Cannot read this site's files                                                                                                              |

### Differences from the design above

- **Health check.** A release counts as working when its home page answers 2xx, 3xx or 401. Node.js apps may also answer 404, since API-only apps often have nothing at `/`. Anything else, including 403 and 404 for PHP sites, fails the deploy and switches back.
- **Default deploy scripts** run `npm ci` only when `package-lock.json` exists, and `npm install` otherwise. The stock Laravel skeleton has no lockfile.
- **Public repositories without the GitHub App** can be deployed by typing `owner/name`. They are read anonymously, which GitHub limits to 60 requests an hour per IP; inspecting one repository costs about five. The panel says so when the limit is reached.
- **Changing a site's PHP version** re-runs the site's setup (new PHP pool) and redeploys it.
- **WordPress themes and plugins in GitHub** are attached by picking such a repository on the New site page: WordPress is installed first, then the repository is deployed into `wp-content`.
- **Laravel sites without a database** use SQLite in `shared/database.sqlite`, outside the release folders.
- **A waiting deploy is reused** when another push or click arrives before it starts, since it fetches the branch's newest commit when it runs.

- Test domain and Go live were checked on Ubuntu 26.04: a WordPress site on `wpdemo.<ip>.sslip.io` moved to a new domain (5 links rewritten, old domain stopped answering), and a Laravel site moved there and back with `APP_URL` updated each time.

### Not yet confirmed

- Let's Encrypt certificates for sslip.io test domains on a public IP were not tried here (the test servers all had private IPs).

- Let's Encrypt issuance and renewal (needs a public domain). The HTTPS Nginx config is generated and checked.
- Deploy on push from a real GitHub push (needs the GitHub App and a public URL).
- Cloning private repositories with an installation token on a real server. The token handling is covered by tests.
