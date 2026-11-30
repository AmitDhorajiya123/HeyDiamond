<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CSV imports: two commands, one import at a time.
// User runs these manually (or via scheduler); never pass an ID.
Schedule::command('import:parse-pending')
    ->everyMinute()
    ->withoutOverlapping(60);

Schedule::command('import:process-pending')
    ->everyMinute()
    ->withoutOverlapping(60);

Schedule::command('diamonds:expire-reservations')
    ->everyMinute()
    ->withoutOverlapping(60);
