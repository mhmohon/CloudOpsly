---
title: Monitoring and alerts
description: What the panel watches every five minutes, and when it tells you.
---

The panel checks every active server and site every five minutes.

| Check | Raises an alert when |
| --- | --- |
| Server reachable | SSH fails twice in a row. Skipped for ten minutes after a restart from the panel. |
| Disk | Any disk is at or above the limit (90% by default). Critical at 98%. |
| Memory, CPU | Above the limit (90% by default) for 15 minutes. |
| Services | Nginx, PHP-FPM, MySQL, PostgreSQL, Redis or Supervisor is not running. Skipped while a task runs, since deploys and updates restart services. |
| Site uptime | The home page fails twice in a row: no answer within 15 seconds, or a 5xx error. A 4xx still counts as up. |
| Certificates | A certificate has fewer days left than the limit (14 by default). |
| Backups | A backup fails or cannot start. |

## How alerts work

An alert opens once and stays open while the problem lasts. You are told when it opens, when it gets worse (warning to critical), and when it is resolved, on the channels under [Notifications](/operations/notifications/).

All open and recent alerts are on the **Alerts** page. **Settings → Monitoring** has the limits, and a switch to keep alerts in the panel only.

Readings are kept for 30 days and drive the charts on the server page. Resolved alerts are kept for 90 days.
