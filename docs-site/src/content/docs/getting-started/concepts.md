---
title: Key ideas
description: The words used throughout these docs.
---

| Term | Meaning |
| --- | --- |
| **Panel** | Cloud Panel itself, the web app you sign in to. |
| **Managed server** | An Ubuntu server the panel controls over SSH. |
| **Site user** | The Linux account created for one site. It owns that site's files and runs its processes. |
| **Task** | One script the panel runs on a server, with its output and result recorded. Every task is listed under **Activity**. |
| **Release** | One deployed copy of a site's code, in its own folder under `releases/`, so the site can switch to it or back. |
| **`current`** | A link that points at the live release. Switching it is the moment new code goes live. |
| **Shared files** | Files kept between releases: `.env`, `storage/` and uploads. |
| **Test domain** | A free domain such as `blog.203-0-113-10.sslip.io` that reaches the server without any DNS setup. |

## How the panel talks to servers

When you connect a server, the panel makes an SSH key just for that server and stores the private half encrypted. It also records the server's fingerprint and checks it on every connection, so it never sends anything to a server pretending to be yours.

Commands that change a site run as that **site user**, never as root, unless they have to change the system itself (such as writing Nginx configuration).

## Locks

Only one thing changes a site at a time. A deploy, a command and a settings change on the same site wait for each other. Server-wide work, such as installing updates or restarting, waits until no task is running on the server.
