# Roadmap

**Status:** every phase below is built. What still needs a real VPS, domain or GitHub account is listed under "Not yet confirmed".

Each phase ends with something usable and tested against a local Ubuntu machine before the next one starts.

| #   | Phase                 | Delivers                                                                                                          | Complexity | Main risk                                                                                |
| --- | --------------------- | ----------------------------------------------------------------------------------------------------------------- | ---------- | ---------------------------------------------------------------------------------------- |
| 0   | Scaffold              | Laravel 13 + React starter project with login                                                                     | Done       | —                                                                                        |
| 1   | Foundation            | SSH client, task runner with live output, locks, closed registration                                              | Done       | Getting streamed output and step tracking right, since every later phase depends on it   |
| 2   | Server connection     | One-click connect, preflight checks, provisioning, server page                                                    | Done       | The provisioning script must work on a fresh Ubuntu 22.04 and 24.04 and survive a retry  |
| 3   | GitHub                | App creation from the panel, installations, repository and branch lists, type detection                           | Done       | Details of GitHub's app manifest flow need checking against its docs                     |
| 4   | Sites and deploys     | Create & deploy for Laravel, PHP and static sites, releases, rollback, deploy script and environment editors, SSL | Done       | The largest phase. Many moving parts on the server: users, Nginx, PHP pools, permissions |
| 5   | Deploy on push        | Webhook, signature check, queueing, public URL setting                                                            | Done       | Needs a tunnel to test                                                                   |
| 6   | Databases             | MySQL and PostgreSQL create, view, reset, delete, linking to sites                                                | Done       | —                                                                                        |
| 7   | Node.js and WordPress | Node.js sites behind a systemd service, one-click WordPress, theme and plugin deploys                             | Done       | Node.js apps differ a lot in how they start                                              |
| 8   | Laravel extras        | Daemons, scheduler                                                                                                | Done       | —                                                                                        |
| 9   | Dashboard and polish  | Overview, server stats, delete flows, empty and error states                                                      | Done       | —                                                                                        |

Built since: teams and roles, deploy notifications and checks, one-click AI agents ([ai-agents.md](ai-agents.md)), and phase 10 below.

| #   | Phase                        | Delivers                                                                                                                    | Status |
| --- | ---------------------------- | --------------------------------------------------------------------------------------------------------------------------- | ------ |
| 10  | Updates, monitoring, backups | OS updates and automatic restarts, readings and charts, alerts, S3 backups with restore. See [operations.md](operations.md) | Done   |

Phases 2 and 4 are where most of the effort goes. Together with phase 1 they make up roughly two thirds of the project.

## Order of dependencies

```
1 Foundation ─► 2 Servers ─► 4 Sites and deploys ─► 5 Deploy on push
                    │              ▲      │
                    │   3 GitHub ──┘      ├─► 7 Node.js and WordPress
                    │                     └─► 8 Laravel extras
                    └─► 6 Databases
```

Databases (6) can be built any time after servers (2). It is listed after deploys only because sites are more useful sooner.

## Size

Roughly 80–100 files and 7–9 thousand lines, split about evenly between the panel's backend, its React pages, and the server scripts with their tests.

## Left out on purpose

| Feature                                | Why it waits                                      |
| -------------------------------------- | ------------------------------------------------- |
| Creating servers through provider APIs | Connecting by IP already works for every provider |
| Cron jobs beyond the Laravel scheduler | Can be added as a small feature later             |
| Firewall rule editor, SSH key manager  | Rarely needed for internal use                    |
| Email sending, DNS management          | Outside the scope of servers, sites and databases |
| GitLab and Bitbucket                   | We use GitHub                                     |

## Not yet confirmed

Everything was tested end to end against Ubuntu 22.04 and 24.04 machines in OrbStack. These need real infrastructure:

| Item                                                      | Why it could not be tested locally                                                                                                                                                                                         |
| --------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Creating the GitHub App from the panel, and installing it | Needs a click on github.com. The API details were checked against GitHub's documentation, except the address GitHub returns to after installing; the panel syncs installations through the API so it does not depend on it |
| Deploy on push from GitHub                                | Needs the App and a public URL. The webhook handler, signature check and deploy queueing are covered by tests                                                                                                              |
| Let's Encrypt certificates                                | Needs a public domain pointing at the server. The Nginx HTTPS config is generated and syntax-checked in tests                                                                                                              |
| Backups to real S3-compatible storage                     | The link signing matches AWS's published example and is covered by tests; uploads, restores and pruning against a real bucket (R2, B2, S3) need a first run                                                                |
| Installing updates and automatic restarts                 | The scripts are covered by tests; apt and unattended-upgrades need a first run on a real server                                                                                                                            |
| Swap file creation                                        | OrbStack machines already have swap                                                                                                                                                                                        |

## Open questions

1. **Where will the panel itself run in the end?** Deploy on push needs it on a public address. A small dedicated server is the simplest answer, and it should not be one of the servers it manages.
2. ~~Which SSH account do desktop database clients tunnel through?~~ Settled: your own SSH login. See [databases.md](databases.md).
3. **Should migrations block a deploy when they fail?** Built as designed: the release is not switched to. Confirm this matches how we want to work.
