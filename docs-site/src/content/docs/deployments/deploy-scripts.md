---
title: Deploy scripts
description: The default script for each site type, and how to change it.
---

Each site has its own deploy script, editable on the site's **Settings** tab. It runs inside the new release folder, as the site user, before the release goes live. If any command fails, the deploy stops and the live site is left alone.

`npm ci` runs only when `package-lock.json` exists; otherwise `npm install` runs.

## Laravel

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
if [ -f package.json ]; then npm ci && npm run build; fi
php artisan migrate --force
php artisan optimize
php artisan storage:link
```

## Static, with a build step

```bash
npm ci && npm run build
```

## Node.js

```bash
npm ci
npm run build --if-present
```

## PHP

```bash
if [ -f composer.json ]; then composer install --no-dev --no-interaction --prefer-dist; fi
```

## Tips

- The site's PHP and Node.js versions are first on the path, so `php` and `node` are the right ones.
- Commands get no input. Pass `--force`, `--no-interaction` or `-y` where a tool would ask.
- Daemons such as queue workers restart after the release goes live, so they do not need restarting in the script.
