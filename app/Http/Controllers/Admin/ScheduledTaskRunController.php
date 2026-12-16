<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ScheduledTaskRun;
use App\Support\ScheduledTaskCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ScheduledTaskRunController extends Controller
{
    public function index(Request $request)
    {
        $query = ScheduledTaskRun::query()->orderByDesc('id');

        if ($request->filled('command')) {
            $query->where('command', $request->string('command')->toString());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('date_from')) {
            $query->whereDate('started_at', '>=', $request->date('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('started_at', '<=', $request->date('date_to'));
        }

        $runs = $query->paginate(config('app.admin_list_per_page', 25))->withQueryString();

        $commandsOnPage = $runs->getCollection()->pluck('command')->unique()->filter()->values();
        $lastSuccess = ScheduledTaskRun::query()
            ->select('command', DB::raw('MAX(finished_at) as last_finished_at'))
            ->where('status', ScheduledTaskRun::STATUS_SUCCESS)
            ->when($commandsOnPage->isNotEmpty(), fn ($builder) => $builder->whereIn('command', $commandsOnPage))
            ->when($commandsOnPage->isEmpty(), fn ($builder) => $builder->whereRaw('1 = 0'))
            ->groupBy('command')
            ->pluck('last_finished_at', 'command');

        $commands = ScheduledTaskRun::query()
            ->select('command')
            ->distinct()
            ->orderBy('command')
            ->pluck('command');

        return view('admin.monitoring.tasks.index', [
            'runs' => $runs,
            'commands' => $commands,
            'lastSuccess' => $lastSuccess,
            'statuses' => [
                ScheduledTaskRun::STATUS_STARTED,
                ScheduledTaskRun::STATUS_SUCCESS,
                ScheduledTaskRun::STATUS_FAILED,
                ScheduledTaskRun::STATUS_SKIPPED,
            ],
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }

    public function show(ScheduledTaskRun $scheduledTaskRun)
    {
        $lastSuccess = ScheduledTaskRun::query()
            ->where('command', $scheduledTaskRun->command)
            ->where('status', ScheduledTaskRun::STATUS_SUCCESS)
            ->orderByDesc('finished_at')
            ->first();

        return view('admin.monitoring.tasks.show', [
            'run' => $scheduledTaskRun,
            'taskName' => ScheduledTaskCatalog::name($scheduledTaskRun->command),
            'lastSuccess' => $lastSuccess,
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }
}
