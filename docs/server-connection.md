# One-click server connection

**Status: built and tested (phase 2).** Tested end to end against fresh Ubuntu 22.04, 24.04 and 26.04 machines in OrbStack, including sites on 26.04. Not yet tested on a real VPS: see "Not yet confirmed" at the end.

## Goal

The user creates an Ubuntu server at any provider, then in the panel enters its IP address and root password and clicks **Connect server**. Nothing is typed on the server itself. A few minutes later the server is ready to host sites.

## The form

**Servers → Connect server.**

| Field         | Default     | Notes                                                                        |
| ------------- | ----------- | ---------------------------------------------------------------------------- |
| Name          | —           | A label. Letters, numbers, spaces, dots, dashes, underscores                 |
| IP address    | —           | IPv4 or IPv6                                                                 |
| Root password | —           | Used once, never stored. Optional: see "Servers without a password" below    |
| SSH port      | 22          | Under "SSH port and user"                                                    |
| SSH user      | root        | Under "SSH port and user". A non-root user works if it has passwordless sudo |
| PHP versions  | 8.4 and 8.5 | 8.2 to 8.6 offered. The newest one selected becomes the command-line default |
| Node.js 26    | On          | Current LTS, from NodeSource                                                 |
| MySQL         | On          | Ubuntu's package (8.0; 8.4 on 26.04)                                         |
| PostgreSQL    | On          | Ubuntu's package (14 on 22.04, 16 on 24.04, 18 on 26.04)                     |
| Redis         | On          | Ubuntu's package                                                             |

Always installed: Nginx, Certbot, Supervisor, UFW firewall, fail2ban, automatic security updates. Composer and WP-CLI come with PHP.

## What happens after the click

### 1. Connect (inside the web request, 1–5 seconds)

1. The panel generates an Ed25519 key pair for this server. The private key is stored encrypted.
2. It logs in with the password and adds the public key to the SSH user's `~/.ssh/authorized_keys`.
3. It saves the server's host key fingerprint. Every later connection is checked against it before any credentials are sent.
4. The password is discarded. It never reaches the database, the queue or a log, which is why this step runs inside the request and not as a queued job.

If login fails, the form shows the reason and no server is kept:

| Problem          | Shown on         | Message                                                               |
| ---------------- | ---------------- | --------------------------------------------------------------------- |
| Wrong password   | Password field   | The password was rejected, with a pointer to the paste-a-command path |
| Unreachable host | IP address field | The connection error, such as a timeout                               |

### 2. Preflight checks (a few seconds)

The panel logs in again **with its key**, which also proves key access works, and runs read-only checks.

| Check                                                                   | Result                                                                     |
| ----------------------------------------------------------------------- | -------------------------------------------------------------------------- |
| Ubuntu 22.04, 24.04 or 26.04                                            | Anything else stops. Newer releases get their own message (see below)      |
| amd64 or arm64                                                          | Anything else stops                                                        |
| Root, or passwordless sudo                                              | Otherwise stops                                                            |
| Memory                                                                  | Under 900 MB warns. Under 3.5 GB notes that a 2 GB swap file will be added |
| At least 10 GB free disk                                                | Warns                                                                      |
| No Nginx, Apache, Caddy, MySQL, MariaDB, PostgreSQL or Docker installed | Warns and asks: the server page shows **Set up anyway**                    |

When everything passes, provisioning starts immediately. When something stops it, the server page lists every check with the reason, and the server can be removed.

**Existing software.** When the server already has a web server or database, the page offers two choices (admins only):

- **Set up anyway** installs over what is there, changing those packages' configuration.
- **Wipe and set up fresh** first removes the software and its data, then provisions as on a new server, in one task. It runs the same removal steps as **Wipe** (see below), plus Apache, Caddy and MariaDB, but keeps the panel's SSH key. It deletes every MySQL, MariaDB, PostgreSQL and Redis database, so it needs the server's name typed and a tick. Files in home folders and `/var/www`, Docker and its containers, and the login user are kept. A retry repeats the removal only when the last run stopped before it finished.

**PHP packages.** Ubuntu 22.04 and 24.04 get PHP from the ondrej/php PPA on Launchpad. That PPA has nothing for 26.04, so 26.04 gets it from the same maintainer's repository at packages.sury.org, which has PHP 8.0–8.6 for amd64 and arm64. A server that already has either source keeps it. Releases newer than 26.04 are stopped until they have been tested.

### 3. Provision (about 3 minutes locally, as a queued task)

The server page shows a live checklist and output. The script is [resources/views/scripts/provision.blade.php](../resources/views/scripts/provision.blade.php).

1. **Preparing the system:** waits for cloud-init, updates and upgrades packages, installs base tools, sets UTC
2. **Adding swap:** a 2 GB swap file when memory is under 3.5 GB and no swap exists
3. **Configuring the firewall:** UFW allows only the SSH port, 80 and 443. fail2ban watches SSH
4. **Enabling automatic security updates**
5. **Installing Nginx:** hides its version (set in `nginx.conf`, since 26.04 already sets `server_tokens` there), and adds a catch-all server that drops requests for unknown domains
6. **Installing PHP:** each selected version with FPM and common extensions, from ondrej/php
7. **Installing Composer:** installer checksum verified
8. **Installing WP-CLI:** checksum verified
9. **Installing Node.js**
10. **Installing MySQL**
11. **Installing PostgreSQL**
12. **Installing Redis**
13. **Installing Certbot and Supervisor**
14. **Checking services:** every installed service must be running, then installed versions are recorded

Steps for unselected software are left out of the checklist. MySQL, PostgreSQL and Redis listen on localhost only.

### 4. Ready

The status changes to **Active**. The page shows resources (memory, disk, load, uptime), installed versions, services with a **Restart** button each, connection details and recent activity.

## Server statuses

```
connecting ──► provisioning ──► active
     │              │
     │              └──► failed ──(Retry setup)──► provisioning
     └── stays here while waiting for a pasted key, or when preflight stops or asks
```

The provisioning script is idempotent. Running it again on a provisioned server took 16 seconds and changed nothing, so **Retry setup** is safe. Retrying the provisioning task from the Activity page does the same thing.

## Servers without a password

The user leaves the password blank. The server page shows one command to paste on the server, with a **Copy** button:

```
mkdir -p ~/.ssh && chmod 700 ~/.ssh && echo 'ssh-ed25519 AAAA... cloud-panel@name' >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys
```

While the page is open it tries the key every 5 seconds and moves on to preflight and provisioning by itself as soon as the key works. **Check now** tries immediately and says why it failed.

## After connection

| Action            | What it does                                                                                                                                              |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Restart a service | Only services the panel installed. Runs as a task, so it appears in Activity. Shows the service's log if it does not come back up                         |
| Refresh resources | Reads memory, disk, load and uptime over SSH                                                                                                              |
| Recent activity   | The server's last tasks, linked to their full output                                                                                                      |
| Remove            | Requires typing the server's name. Removes the panel's key from the server when reachable, then forgets the server. The server and its sites keep running |

## The server page

The page reads its details from the server in one SSH call, when they are older than ten minutes or on **Refresh**. On a server far away (200 ms) that takes about four seconds, nearly all of it the SSH handshake.

- **Resources:** CPU use right now, load, memory, swap and every disk. CPU is measured over half a second with `top` and split into apps, system, waiting for disk, and time taken by the host (steal), which is high when a VPS host is overloaded.
- **System:** Ubuntu release, host name, kernel, processor, whether it is a virtual machine or container, time zone, when it started, waiting updates and the firewall. The update count is the one Ubuntu shows at login (refreshed daily), because counting afresh takes seconds.
- **Notices** when a restart is needed, security updates are waiting, or the firewall is off.
- **Services** with whether each is running, **open ports** with the program behind each and whether it listens on all addresses, and **processes**, either by CPU use over that half second or by memory. (`ps` only gives CPU averaged since a program started, so it is used for the memory list only.)
- **Uptime** counts from when the system's first process started. In a container, `/proc/uptime` is the host's and does not reset when the container restarts.

### Restarting the server

**Restart**, next to Remove, reboots the server after its name is typed. It is refused while any task on the server is queued or running: a deploy uses its site's lock rather than the server's, so the lock alone would not stop a restart from cutting it off.

The task schedules the reboot five seconds ahead with `systemd-run`, so it can finish and report back before the connection drops. The page then shows that the server is down, asks every ten seconds whether it answers, and says when it is back: when it has answered and its first process started after the restart. Tested on an Ubuntu 24.04 machine, which was back about 20 seconds after going down.

### Storage

**Scan disk** measures the folders that usually hold a server's data, lists files over 10 MB, and measures four clean-ups. A scan takes from about a second to a minute on a large disk.

- **Large files** are only looked for, and can only be removed, under `/home`, `/root`, `/var/log`, `/var/cache`, `/var/backups`, `/tmp`, `/var/tmp`, `/srv`, `/opt` and `/var/www`. System folders such as `/usr`, `/etc` and `/var/lib` (database data) are never touched.
- Files a site depends on are listed but kept: `.env`, SQLite and other database files, SSH keys and the site's tools.
- **Delete** removes a file. **Empty** (logs only) removes a log's contents and keeps the file, because a deleted log still holds its space until the program writing to it restarts.
- The server checks the path again before removing anything: a path through a symbolic link, or one that is not a regular file, is refused.
- **Clean-ups:** downloaded update packages (`apt-get clean`), the system journal beyond its newest 100 MB, rotated logs in `/var/log`, and Composer and npm download caches.
- Every removal and clean-up is recorded in Recent activity.

### Wiping the server

**Remove** only makes the panel forget a server: its sites, databases and software keep running. **Wipe**, next to it, asks what to remove:

| Choice                 | Removes                                                                                                                        | Afterwards                                                                           |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------ |
| Sites only             | Every site: code, uploads, `.env`, Linux user, Nginx config, PHP pool, certificate, logs, background processes, scheduled jobs | Databases and software stay; the panel keeps the databases, no longer tied to a site |
| Databases only         | The databases the panel created, with their users and data                                                                     | Sites stay, but stop working if they used one                                        |
| Sites and databases    | Both of the above                                                                                                              | The software stays and the server stays connected, ready for new sites               |
| Everything (full wipe) | See below                                                                                                                      | The server shows as **Wiped** and the panel can no longer log in                     |

A full wipe is for a server that is being retired or handed back:

| Deleted                                                                                                                                 | Kept                                                                                    |
| --------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| Every site, as above                                                                                                                    | Ubuntu itself                                                                           |
| All MySQL, PostgreSQL and Redis data, including databases the panel did not create                                                      | The login user and your own SSH keys, so you can still log in                           |
| Nginx, PHP, Composer, WP-CLI, Node.js and npm, MySQL, PostgreSQL, Redis, Certbot, Supervisor and fail2ban, with their settings and logs | Files outside the sites, and basic tools such as git, curl and unzip                    |
| The PHP and Node.js package sources, the panel's swap file, the firewall's rules (it is off afterwards, as on a fresh Ubuntu)           | Automatic security updates and the UTC time zone, which Ubuntu cloud images have anyway |
| The panel's own SSH key, last                                                                                                           |                                                                                         |

Every choice needs the server's name typed and a tick confirming the data loss, and waits until no task is queued or running on the server. Packages are removed by their exact installed names, so nothing outside these families is touched. Site users are only removed when they are ordinary users (uid 1000 or more), never the login user or a system account.

After a full wipe, its sites and databases are gone from the panel, and **Remove** takes the server off the panel without trying to log in. When any choice fails part-way, the server stays usable and it can be run again: every step skips what is already gone.

For a completely fresh system the provider's "Reinstall" or "Rebuild" is still more thorough.

## Not yet confirmed

These need one pass on a real, small VPS:

- **Swap file creation.** OrbStack machines already have swap, so that branch has not run.
- **Firewall on a real network.** UFW was enabled and checked, but only on a local machine.
- **Timing.** Local provisioning took about 3 minutes; a VPS with slower disk and network will take longer.

## Not included

- Creating servers through provider APIs (DigitalOcean, Hetzner and others).
- Operating systems other than Ubuntu 22.04, 24.04 and 26.04.
- Taking over a server that already hosts sites.
- Changing a server's software after provisioning, such as adding a PHP version.
