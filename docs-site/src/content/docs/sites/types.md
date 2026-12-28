---
title: Site types
description: Laravel and PHP, static sites and SPAs, Node.js apps, and WordPress.
---

| | Laravel / PHP | Static / SPA | Node.js | WordPress |
| --- | --- | --- | --- | --- |
| Served by | Nginx and the site's own PHP pool | Nginx | Nginx in front of the app | Nginx and the site's own PHP pool |
| Web folder | `current/public` | `current/<build folder>` | — | The site folder |
| Runs as | PHP-FPM | Nothing | A service running `npm start`, on a port the panel picks | PHP-FPM |
| Releases and rollback | Yes | Yes | Yes | No |
| Extras | Environment editor, daemons, scheduler | Send every path to `index.html` (for SPAs) | Environment editor | One-click install |

## Compression

Nginx can compress CSS, JavaScript, JSON and SVG as well as HTML, so pages load faster. New sites have it on from the start. For an older site, press **Turn on** under **Compression** in the **Sites** list; the panel updates Nginx for you. This replaces any manual edits to the site's Nginx file.

## Laravel extras

- **Environment editor.** Edits the shared `.env`. Saving caches the configuration again.
- **Daemons.** Long-running commands kept alive by Supervisor, such as `php artisan queue:work`, `php artisan horizon` or `php artisan reverb:start`. They restart after each deploy.
- **Scheduler.** A switch that runs `php artisan schedule:run` every minute as the site user.
- **Passport keys** are created once in shared storage when the app uses Laravel Passport and has none.

## Changing the PHP version

Changing a site's PHP version sets up its PHP pool again and deploys the site.
