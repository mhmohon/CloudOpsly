---
title: The server page
description: Resources, services, ports and processes, read live from the server.
---

The server page reads its details from the server in one SSH call, when they are more than ten minutes old or when you press **Refresh**.

## What it shows

- **Resources.** CPU use right now, load, memory, swap and every disk. CPU is split into apps, system, waiting for disk, and time taken by the host (*steal*), which is high when your provider's machine is overloaded.
- **System.** Ubuntu release, host name, kernel, processor, whether it is a virtual machine or container, time zone, when it started, waiting updates and the firewall.
- **Notices** when a restart is needed, security updates are waiting, or the firewall is off.
- **Services**, each with whether it runs and a **Restart** button. Only services the panel installed are listed. If one does not come back up, its log is shown.
- **Open ports**, with the program behind each and whether it listens on all addresses.
- **Processes**, by CPU or by memory.
- **Charts** of CPU, memory, disk and load, kept for 30 days.
- **Recent activity**: the server's last tasks, each linked to its full output.

## Connection details

The page also shows the IP address, SSH port and user, and the panel's public key for the server.
