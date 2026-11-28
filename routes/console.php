<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('panel:reap-tasks')->everyFiveMinutes()->withoutOverlapping();
