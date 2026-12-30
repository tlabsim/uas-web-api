<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\MainSiteFeed;

Artisan::command('main-site:programs', function (MainSiteFeed $feed) {
    $this->info('Units with active programs: '.$feed->refreshPrograms());
})->purpose('Refresh public IMS degree levels for the university website');

Schedule::command('main-site:programs')->everySixHours()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
