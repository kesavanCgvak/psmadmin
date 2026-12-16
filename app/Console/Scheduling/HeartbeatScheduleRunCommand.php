<?php

namespace App\Console\Scheduling;

use App\Services\Monitoring\SchedulerHeartbeatRecorder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;

class HeartbeatScheduleRunCommand extends ScheduleRunCommand
{
    public function handle(Schedule $schedule, Dispatcher $dispatcher, Cache $cache, ExceptionHandler $handler)
    {
        $recorder = app(SchedulerHeartbeatRecorder::class);
        $recorder->markStarted();

        try {
            parent::handle($schedule, $dispatcher, $cache, $handler);
        } finally {
            $recorder->markFinished();
        }
    }
}
