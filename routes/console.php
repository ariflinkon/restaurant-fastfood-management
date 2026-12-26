<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('resto:messages')->everyMinute()->withoutOverlapping(10);
Schedule::command('resto:night')->dailyAt('02:40')->withoutOverlapping(60);
Schedule::command('resto:backup')->dailyAt('03:10')->withoutOverlapping(120);
