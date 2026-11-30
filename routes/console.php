<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('panel:reap-tasks')->everyFiveMinutes()->withoutOverlapping();

// Feeds the Metrics tab of the Horizon dashboard.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
