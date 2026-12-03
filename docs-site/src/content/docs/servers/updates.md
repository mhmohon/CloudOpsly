---
title: Updates
description: Install Ubuntu updates from the panel, or let the server install security updates by itself.
---

The server page's **Updates** panel shows how many updates are waiting and can list the packages.

| Button | What it does |
| --- | --- |
| **Install security updates** | Installs only security updates. |
| **Install all updates** | Installs every waiting update and keeps any configuration files you changed. Services that use updated libraries are restarted. |

Both wait until no other task runs on the server, because updating PHP or Nginx restarts them, which would cut off a deploy.

## Automatic updates

**Automatic updates** installs security updates every day. You can also let the server restart itself at a set time when an update needs it.

When Ubuntu asks for a restart, a notice on the server page has a **Restart now** button.

Installing updates and changing the automatic settings are for owners and admins. Everyone can see what is waiting.
