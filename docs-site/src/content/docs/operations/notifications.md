---
title: Notifications
description: Send deploy results and alerts to Slack, Discord and email.
---

**Settings → Notifications** (admins) sends deploy results and alerts to Slack, Discord and email.

| Sent | For |
| --- | --- |
| **Always** | A failed deploy or rollback; a push not deployed because its checks failed or timed out; alerts opening, getting worse and resolving. |
| **When ticked** | Successful deploys. |
| **Never** | Deploys still running, and pushes replaced by a newer one. |

Slack and Discord use **incoming webhook URLs**. They are stored encrypted and never shown again. Email uses the panel's mail settings.

**Send a test message** tries every channel and names any that failed. A channel that fails never stops the others, or the deploy.
