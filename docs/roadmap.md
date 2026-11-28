# Roadmap

**Status:** phases 0 and 1 are built. Everything after that is design only.

Each phase ends with something usable and tested against a local Ubuntu machine before the next one starts.

| #   | Phase                 | Delivers                                                                                                          | Complexity | Main risk                                                                                |
| --- | --------------------- | ----------------------------------------------------------------------------------------------------------------- | ---------- | ---------------------------------------------------------------------------------------- |
| 0   | Scaffold              | Laravel 13 + React starter project with login                                                                     | Done       | —                                                                                        |
| 1   | Foundation            | SSH client, task runner with live output, locks, closed registration                                              | Done       | Getting streamed output and step tracking right, since every later phase depends on it   |
| 2   | Server connection     | One-click connect, preflight checks, provisioning, server page                                                    | High       | The provisioning script must work on a fresh Ubuntu 22.04 and 24.04 and survive a retry  |
| 3   | GitHub                | App creation from the panel, installations, repository and branch lists, type detection                           | Medium     | Details of GitHub's app manifest flow need checking against its docs                     |
| 4   | Sites and deploys     | Create & deploy for Laravel, PHP and static sites, releases, rollback, deploy script and environment editors, SSL | High       | The largest phase. Many moving parts on the server: users, Nginx, PHP pools, permissions |
| 5   | Deploy on push        | Webhook, signature check, queueing, public URL setting                                                            | Low        | Needs a tunnel to test                                                                   |
| 6   | Databases             | MySQL and PostgreSQL create, view, reset, delete, linking to sites                                                | Low        | —                                                                                        |
| 7   | Node.js and WordPress | Node.js sites behind a systemd service, one-click WordPress, theme and plugin deploys                             | Medium     | Node.js apps differ a lot in how they start                                              |
| 8   | Laravel extras        | Daemons, scheduler                                                                                                | Low        | —                                                                                        |
| 9   | Dashboard and polish  | Overview, server stats, delete flows, empty and error states                                                      | Low        | —                                                                                        |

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

| Feature                                | Why it waits                                                                                                    |
| -------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Database and file backups              | Most valuable missing feature. Needs storage (S3 or similar) and restore testing. First candidate after phase 9 |
| Monitoring and alerts                  | Server stats are shown on demand. Alerting when a disk fills or a site goes down is a separate system           |
| Creating servers through provider APIs | Connecting by IP already works for every provider                                                               |
| Teams and roles                        | Every panel user is a full administrator                                                                        |
| Cron jobs beyond the Laravel scheduler | Can be added as a small feature later                                                                           |
| Firewall rule editor, SSH key manager  | Rarely needed for internal use                                                                                  |
| Email sending, DNS management          | Outside the scope of servers, sites and databases                                                               |
| GitLab and Bitbucket                   | We use GitHub                                                                                                   |

## Open questions

1. **Where will the panel itself run in the end?** Deploy on push needs it on a public address. A small dedicated server is the simplest answer, and it should not be one of the servers it manages.
2. **Which SSH account do desktop database clients tunnel through?** See [databases.md](databases.md).
3. **Should migrations block a deploy when they fail?** The design says yes: the release is not switched to. Confirm this matches how we want to work.
