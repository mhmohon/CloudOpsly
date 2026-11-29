# Databases

**Status: built and tested** on Ubuntu 24.04: MySQL and PostgreSQL databases created, logged into, re-keyed and deleted on the server.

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

| Action           | Notes                                                                                                                                                                        |
| ---------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| View credentials | The password is hidden until revealed                                                                                                                                        |
| Reset password   | Generates a new one and updates the linked site's `.env` (re-caching Laravel's config) or `wp-config.php`. The panel keeps the new password only once the server accepted it |
| Delete           | Drops the database and its user. Requires typing the name. Not possible while a site is linked, until the link is removed                                                    |

## Connecting from a desktop client

Because the databases only listen on localhost, a client such as TablePlus connects through an SSH tunnel to the server. Use your own SSH login to the server for the tunnel, then `127.0.0.1` and the credentials from the panel. The panel's own key is not shared.

## Not included

- Backups, scheduled or manual. This is the most important gap: until it is built, backups need to be handled outside the panel.
- Remote access from other servers
- Import and export through the panel
- Editing data in the browser. The data browser and SQL box below are read-only.

## Browsing data

**Browse data**, on the Databases page and on a site's page, opens a read-only view of a database: its tables with estimated row counts and sizes, and each table's columns and rows, 50 at a time, newest first when the table has a primary key.

The data is read live from the server over SSH. Only SQL the panel builds itself is run, and each query runs in a read-only session (`SET SESSION TRANSACTION READ ONLY` for MySQL, `default_transaction_read_only` for PostgreSQL), so the view cannot change data. The SQL reaches the server base64-encoded, so nothing in a table name can reach the shell, and a table name is used only once the database has confirmed the table exists. Values longer than 300 characters are cut.

### Read-only SQL

The **SQL query** view runs SQL you type and shows the result of its last statement, up to 500 rows, stopping after 30 seconds.

A session setting such as "read only" can be switched back by the SQL itself, so typed SQL runs differently from browsing. It runs as `panelreader`, a database account that is only granted `SELECT` (MySQL also `SHOW VIEW`) on the database being viewed. The account is created on first use and signs in through a Linux user of the same name, which has no shell and no password. So `DELETE`, `DROP`, `SET ROLE` and the like are refused by the database itself, and other databases cannot be read.

The database clients also have commands of their own that run a shell (`\!`). They are turned off: MySQL runs with `--binary-mode`, PostgreSQL receives the SQL through `psql -c` behind a leading comment, and SQL that starts with a backslash is refused before it reaches the server.

To change data, use a database client through an SSH tunnel with the credentials on the Databases page, or a site's **Commands** tab (for example `php artisan tinker`).
