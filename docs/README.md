# Cloud Control Panel — design docs

**Status:** phase 1 (the foundation) is built. Everything else in these docs is design. See [roadmap.md](roadmap.md).

## What this is

An internal panel for hosting our own websites on our own servers. It manages three things: servers, sites and databases. It connects to our GitHub account so a site can be created from a repository and redeployed on every push.

It is modelled on xCloud, limited to what we use ourselves. It is not a product for customers: there is no billing, no teams and no reseller features.

## The two flows everything is built around

| Flow                        | What the user does                                                                                      | Doc                                          |
| --------------------------- | ------------------------------------------------------------------------------------------------------- | -------------------------------------------- |
| One-click server connection | Enters the server's IP and root password, clicks **Connect server**                                     | [server-connection.md](server-connection.md) |
| One-click deployment        | Picks a repository, clicks **Create & deploy**. After that, clicks **Deploy**, or just pushes to GitHub | [deployment.md](deployment.md)               |

## All docs

| Doc                                            | Covers                                                                         |
| ---------------------------------------------- | ------------------------------------------------------------------------------ |
| [foundation.md](foundation.md)                 | **Built.** The task runner, SSH client and script templates: how to use them   |
| [architecture.md](architecture.md)             | The parts of the system, the data model, how commands run on servers, security |
| [server-connection.md](server-connection.md)   | Connecting and provisioning a server                                           |
| [deployment.md](deployment.md)                 | Creating sites, the deploy pipeline, rollback, the four site types             |
| [github-integration.md](github-integration.md) | The GitHub App, repository access, push webhooks                               |
| [databases.md](databases.md)                   | MySQL, PostgreSQL and Redis management                                         |
| [local-testing.md](local-testing.md)           | Running the panel on a Mac and testing against a local Ubuntu machine          |
| [roadmap.md](roadmap.md)                       | Build order, complexity of each phase, what is left out                        |

## Decisions already made

| Question              | Decision                                                                                             |
| --------------------- | ---------------------------------------------------------------------------------------------------- |
| Panel stack           | Laravel 13, Inertia, React 19, TypeScript, Tailwind 4, SQLite                                        |
| Site types            | Laravel / PHP, static / SPA, WordPress, Node.js                                                      |
| How servers are added | Connect any existing Ubuntu server over SSH. The panel does not create servers through provider APIs |
| GitHub connection     | One private GitHub App                                                                               |
| Database engines      | MySQL, PostgreSQL, Redis                                                                             |
| Server software       | Native packages (Nginx, PHP-FPM, systemd). No Docker on managed servers                              |

## Terms used in these docs

| Term           | Meaning                                                                                            |
| -------------- | -------------------------------------------------------------------------------------------------- |
| Panel          | This application                                                                                   |
| Managed server | An Ubuntu server the panel controls over SSH                                                       |
| Site user      | The Linux account created for one site. It owns that site's files and runs its processes           |
| Task           | One script run on a managed server, with its output and result recorded in the panel               |
| Release        | One deployed copy of a site's code, kept in its own folder so it can be switched to or rolled back |
