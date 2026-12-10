<?php

use Illuminate\Support\Facades\Schedule;

// The notifications (spec §15.7.4): every minute — the due messages of the
// queue and the morning block of the workspaces whose local time is 09:00.
// The command filters the workspaces by their time zone itself.
Schedule::command('notifications:dispatch')->everyMinute();
