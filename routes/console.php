<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('panel:reap-tasks')->everyFiveMinutes()->withoutOverlapping();

// Pushes to sites that wait for CI are deployed once their GitHub checks pass.
Schedule::command('panel:release-checked-deploys')->everyMinute()->withoutOverlapping();

// Server readings, site uptime and certificate checks, and the alerts raised from them.
Schedule::command('panel:monitor')->everyFiveMinutes()->withoutOverlapping();

// Starts the backup plans that are due.
Schedule::command('panel:backups')->everyMinute()->withoutOverlapping();

if (config('queue.default') === 'redis') {
    // Feeds the Metrics tab of the Horizon dashboard.
    Schedule::command('horizon:snapshot')->everyFiveMinutes();
}

if (config('queue.default') === 'database') {
    // Hosts without Supervisor, such as shared hosting, have no long-running worker,
    // so the scheduler starts one every minute. It stops taking new jobs after 50
    // seconds or when the queue is empty, but finishes a long task it has started,
    // so a server setup can run past the minute while the next worker handles the rest.
    Schedule::command('queue:work database --stop-when-empty --max-time=50')
        ->everyMinute()
        ->runInBackground();
}
