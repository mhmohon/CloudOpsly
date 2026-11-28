# One-click server connection

**Status: design only, not built.**

## Goal

The user creates an Ubuntu server at any provider, then in the panel enters its IP address and root password and clicks **Connect server**. Nothing is typed on the server itself. A few minutes later the server is ready to host sites.

## The form

| Field               | Default      | Notes                                                                     |
| ------------------- | ------------ | ------------------------------------------------------------------------- |
| Name                | —            | A label for the panel only                                                |
| IP address          | —            | IPv4                                                                      |
| Root password       | —            | Used once, never stored. Optional: see "Servers without a password" below |
| SSH port            | 22           | Under "Advanced"                                                          |
| SSH user            | root         | Under "Advanced". A non-root user works if it has passwordless sudo       |
| Software to install | All selected | PHP versions, Node.js, MySQL, PostgreSQL, Redis. Unticking one skips it   |

## What happens after the click

### 1. Connect (inside the web request, 2–5 seconds)

1. The panel generates an SSH key pair for this server. The private key is stored encrypted.
2. It logs in with the root password and adds the public key to `/root/.ssh/authorized_keys`.
3. It logs in again with the key to prove key access works.
4. It saves the server's host key fingerprint. Every later connection is checked against it.
5. The password is discarded. It never reaches the database, the queue or a log, which is why this step runs inside the request and not as a queued job.

If login fails, the form shows the reason (wrong password, port closed, host unreachable) and no server is created.

### 2. Preflight checks (a few seconds)

| Check                                       | If it fails                                                     |
| ------------------------------------------- | --------------------------------------------------------------- |
| Ubuntu 22.04 or 24.04                       | Stop. Other systems are not supported                           |
| Root or passwordless sudo                   | Stop                                                            |
| At least 1 GB RAM                           | Warn, and add swap                                              |
| At least 10 GB free disk                    | Warn                                                            |
| No web server or database already installed | Warn and ask for confirmation. The panel expects a fresh server |

### 3. Provision (3–8 minutes, as a queued task)

The server page shows a live checklist. Each line is one step of a single script.

1. Update packages, set timezone, add a swap file when RAM is low
2. Firewall: allow only SSH, HTTP and HTTPS. Install fail2ban
3. Nginx
4. PHP 8.2, 8.3 and 8.4 with FPM and common extensions, plus Composer
5. Node.js LTS
6. MySQL
7. PostgreSQL
8. Redis
9. Certbot, for SSL certificates
10. Supervisor, for background processes
11. WP-CLI, for WordPress installs
12. Automatic security updates
13. Final check: every installed service is running

MySQL, PostgreSQL and Redis listen on localhost only.

### 4. Ready

The server's status changes to **Active**. The page shows what is installed, with disk, memory and load figures.

## Server statuses

```
connecting ──► provisioning ──► active
                    │
                    └──► failed ──(Retry)──► provisioning
```

The provisioning script is idempotent, so **Retry** runs it again from the top and already-finished steps complete in seconds.

## Servers without a password

Some servers are created with an SSH key and have no root password. For those, the user leaves the password blank. The panel then shows one command to paste on the server, which adds the panel's public key:

```
mkdir -p ~/.ssh && echo "ssh-ed25519 AAAA... panel" >> ~/.ssh/authorized_keys
```

The panel tries to log in every few seconds and continues automatically as soon as it gets in. This path is one paste instead of one click, and exists so no server is excluded.

## After connection

| Action            | What it does                                                                                             |
| ----------------- | -------------------------------------------------------------------------------------------------------- |
| Restart a service | Nginx, PHP-FPM, MySQL, PostgreSQL or Redis                                                               |
| Refresh stats     | Reads disk, memory, load and uptime over SSH                                                             |
| View activity     | Every task run on the server, with its full output                                                       |
| Remove server     | Deletes it from the panel only. The server and its sites keep running. Requires typing the server's name |

## Not included

- Creating servers through provider APIs (DigitalOcean, Hetzner and others). This would make it one click with no IP or password, and could be added later without changing anything above.
- Operating systems other than Ubuntu 22.04 and 24.04.
- Taking over a server that already hosts sites.
