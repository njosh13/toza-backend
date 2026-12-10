<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nairobi calendar days (api-contract section 13): sent estimates expire once valid_until has passed.
Schedule::command('estimates:expire')->dailyAt('00:10')->timezone('Africa/Nairobi');

// Rule 6: issued bills past their deemed-agreement date become agreed. After the estimate expiry job.
Schedule::command('bills:deem-agreed')->dailyAt('00:20')->timezone('Africa/Nairobi');


// Reminders (api-contract section 13): deemed-agreement and estimate-expiry countdowns, interest and unbilled-matter nudges.
// After the jobs above, so a bill that has just become agreed is not also warned about.
Schedule::command('reminders:send')->dailyAt('00:30')->timezone('Africa/Nairobi');