# Databases

**Status: design only, not built.**

## What is managed

| Engine     | Installed during provisioning | Managed per database                                   |
| ---------- | ----------------------------- | ------------------------------------------------------ |
| MySQL      | Yes                           | Yes                                                    |
| PostgreSQL | Yes                           | Yes                                                    |
| Redis      | Yes                           | No. One instance per server, used for cache and queues |

All three listen on localhost only. Nothing is reachable from the internet.

## Creating a database

There are two ways in, and both do the same thing:

- **Automatically**, when a site is created with **Create a database** ticked.
- **By hand**, from the Databases page: choose a server, an engine and a name.

The panel then:

1. Creates the database.
2. Creates a user with the same name and a generated 32-character password.
3. Gives that user full rights on that one database and nothing else.
4. Stores the password encrypted.

Each database has its own user. No two sites share credentials.

## How the panel talks to the database server

It runs commands over the existing SSH connection, as the server's root user. Ubuntu lets the system root user into MySQL, and the `postgres` system user into PostgreSQL, without a password. So the panel stores no database administrator password at all.

## Using a database from a site

When a database is linked to a Laravel or WordPress site, the panel writes the credentials into the site's environment file or `wp-config.php`. For other site types, the database page shows the host, port, name, username and password to copy.

## Actions

| Action           | Notes                                                                                                                     |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------- |
| View credentials | The password is hidden until revealed                                                                                     |
| Reset password   | Generates a new one and updates the linked site's environment file                                                        |
| Delete           | Drops the database and its user. Requires typing the name. Not possible while a site is linked, until the link is removed |

## Connecting from a desktop client

Because the databases only listen on localhost, a client such as TablePlus connects through an SSH tunnel to the server. Which SSH account that uses is not decided yet and will be settled when this phase is built.

## Not included

- Backups, scheduled or manual. This is the most important gap: until it is built, backups need to be handled outside the panel.
- Remote access from other servers
- Import and export through the panel
- A web database browser
