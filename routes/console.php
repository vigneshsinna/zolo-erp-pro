<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->describe('Display an inspiring quote');

Schedule::command('ai:resume-plans')->everyMinute()->withoutOverlapping(10)
    ->when(fn () => config('erp_ai.enabled') && config('erp_ai.plan_checkpoints_enabled'));

Schedule::command('ai:run-schedules')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('ai:reconcile-media-tasks')
    ->everyMinute()
    ->withoutOverlapping();

