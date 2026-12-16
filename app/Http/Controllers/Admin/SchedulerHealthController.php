<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Monitoring\SchedulerHealthService;

class SchedulerHealthController extends Controller
{
    public function index(SchedulerHealthService $health)
    {
        return view('admin.monitoring.scheduler', [
            'snapshot' => $health->snapshot(),
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }
}
