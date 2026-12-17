<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ScheduledTaskRun;
use App\Support\ScheduledTaskCatalog;
use App\Support\ScheduledTaskMetrics;
use Illuminate\Http\Request;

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

        $commands = ScheduledTaskRun::query()
            ->select('command')
            ->distinct()
            ->orderBy('command')
            ->pluck('command');

        $names = $commands->mapWithKeys(fn (string $command) => [$command => ScheduledTaskCatalog::name($command)]);
        $duplicateNames = $names->countBy()->filter(fn (int $count) => $count > 1);

        return view('admin.monitoring.tasks.index', [
            'runs' => $runs,
            'commands' => $commands,
            'commandOptions' => $commands->map(function (string $command) use ($names, $duplicateNames) {
                $name = $names[$command];
                $label = isset($duplicateNames[$name]) ? $name.' ('.$command.')' : $name;

                return ['value' => $command, 'label' => $label];
            })->all(),
            'statuses' => [
                ScheduledTaskRun::STATUS_STARTED,
                ScheduledTaskRun::STATUS_SUCCESS,
                ScheduledTaskRun::STATUS_PARTIAL,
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

        $job = ScheduledTaskCatalog::resolve(
            $scheduledTaskRun->command,
            is_array($scheduledTaskRun->metrics) ? $scheduledTaskRun->metrics : null
        );

        return view('admin.monitoring.tasks.show', [
            'run' => $scheduledTaskRun,
            'job' => $job,
            'taskName' => $job['name'],
            'lastSuccess' => $lastSuccess,
            'detailRows' => ScheduledTaskMetrics::detailRows($scheduledTaskRun->command, $scheduledTaskRun->metrics),
            'metricErrors' => ScheduledTaskMetrics::errors($scheduledTaskRun->metrics),
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }
}
