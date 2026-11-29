# Team

**Status: built.** Covered by tests, and checked in a browser: inviting, joining, and what each role sees.

The panel is one workspace. Its owner and the people they invite share all its servers and sites. It has one GitHub App, one Public URL and one set of SSH keys, which is why there are not separate workspaces per person.

## Roles

| Role  | Can                                                                                                                                                                            | Cannot                                                                                                                                     |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------ |
| Owner | Everything. Set the panel up                                                                                                                                                   | Be removed, demoted, or delete their own account                                                                                           |
| Admin | Everything: add, remove, wipe and restart servers, storage clean-ups, delete sites and databases, GitHub settings, SSH keys, invite and manage people                          | Change the owner, or their own role                                                                                                        |
| User  | See every server and site; create sites; deploy, roll back, retry; commands, logs, environment, domains, SSL, daemons, scheduler; databases and the SQL box; restart a service | Add, remove, wipe or restart servers; storage clean-ups and removing files; delete sites or databases; GitHub settings; SSH keys; the team |

SSH keys are admin-only because each key logs in as the server's login user (usually root) and as every site user.

Buttons a person may not use are hidden, and the server refuses the request anyway (403).

## Inviting

1. **Settings → Team → Invite someone**: an email address and a role.
2. The panel emails a link and also shows it once, to copy, since mail is often not set up on a local panel (`MAIL_MAILER=log`).
3. The person opens the link, chooses a name and password, and is signed in. The address counts as verified.

The link works once and expires after 7 days. **New link** replaces it; the old one stops working. Only a hash of the token is stored. The link uses the **Public URL** when one is set, so it works for people who cannot reach `localhost`.

Removing someone deletes their account. Their past tasks and deployments stay in the activity log, without a name.

## Users from the command line

`php artisan panel:user --role=admin` (or `--role=user`). The first user is always the owner, as is whoever registers first on a fresh panel.

## Seeding

`php artisan db:seed` adds the owner (`mhmosharrf@gmail.com`), `admin@example.com` and `user@example.com`. New accounts get the password in `SEED_PASSWORD`, or a random one printed once; there is no fixed default, since the panel can be reachable from the internet. Running it again keeps existing passwords, and anyone else who was owner becomes an admin.
