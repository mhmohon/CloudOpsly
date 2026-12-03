---
title: Team and roles
description: Invite people and choose what they can do.
---

The panel is one workspace. Everyone you invite shares all of its servers and sites.

## Roles

| Role | Can | Cannot |
| --- | --- | --- |
| **Owner** | Everything. | Be removed or demoted. |
| **Admin** | Everything: add, remove, wipe and restart servers, clean up disks, delete sites and databases, GitHub settings, SSH keys, invite and manage people. | Change the owner, or their own role. |
| **User** | See every server and site; create sites; deploy, roll back and retry; commands, logs, environment, domains, SSL, daemons, scheduler; databases and the SQL box; restart a service. | Add, remove, wipe or restart servers; clean up disks; delete sites or databases; GitHub settings; SSH keys; the team. |

SSH keys are for admins only, because a key logs in to every server as its login user and as every site user.

Buttons a person may not use are hidden, and the panel refuses the request anyway.

## Invite someone

1. **Settings → Team → Invite someone**, with an email address and a role.
2. The panel emails a link, and also shows it once for you to copy.
3. The person opens it, chooses a name and password, and is signed in.

The link works once and expires after 7 days. **New link** replaces it.

Removing someone deletes their account. Their past deploys stay in the activity log, without a name.
