<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nairobi calendar days (api-contract section 13): sent estimates expire once valid_until has passed.
Schedule::command('estimates:expire')->dailyAt('00:10')->timezone('Africa/Nairobi');
