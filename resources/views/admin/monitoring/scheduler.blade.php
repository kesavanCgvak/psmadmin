@extends('adminlte::page')

@section('title', 'Scheduler Health')

@section('content_header')
    <h1>Scheduler Health</h1>
@stop

@section('css')
    @include('partials.responsive-css')
@stop

@php
    $statusTone = [
        'healthy' => 'success',
        'degraded' => 'warning',
        'down' => 'danger',
    ][$snapshot['status']] ?? 'secondary';
@endphp

@section('content')
    <div class="row">
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-{{ $statusTone }}">
                <div class="inner">
                    <h3>{{ ucfirst($snapshot['status']) }}</h3>
                    <p>Scheduler status</p>
                </div>
                <div class="icon"><i class="fas fa-heartbeat"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-info"><i class="far fa-clock"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Last heartbeat</span>
                    <span class="info-box-number" style="font-size: 1rem;">
                        {{ $snapshot['heartbeat_at'] ? $snapshot['heartbeat_at']->timezone(config('app.timezone'))->format($datetimeFormat) : 'Never' }}
                    </span>
                    <span class="progress-description">
                        {{ $snapshot['age_seconds'] === null ? 'No scheduler run recorded' : $snapshot['age_seconds'].' seconds ago' }}
                    </span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-secondary"><i class="fas fa-server"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Hostname</span>
                    <span class="info-box-number" style="font-size: 1rem;">{{ $snapshot['host'] ?: 'Unknown' }}</span>
                    <span class="progress-description">Expected every {{ $snapshot['expected_interval_seconds'] }} seconds</span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-warning"><i class="fas fa-tasks"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Queue</span>
                    <span class="info-box-number" style="font-size: 1rem;">
                        {{ $snapshot['queue']['pending_jobs'] === null ? 'n/a' : number_format($snapshot['queue']['pending_jobs']) }} pending
                    </span>
                    <span class="progress-description">
                        {{ $snapshot['queue']['failed_jobs'] === null ? 'Failed jobs unavailable' : number_format($snapshot['queue']['failed_jobs']).' failed jobs' }}
                    </span>
                </div>
            </div>
        </div>
    </div>

    <div class="alert alert-info">
        Healthy means the last <code>schedule:run</code> started within {{ $snapshot['healthy_within_seconds'] }} seconds.
        Down means that heartbeat is missing or older. Degraded means the heartbeat is fresh but a task is overdue, still marked started, or the queue worker is skipped or not draining.
        {{ $snapshot['queue']['note'] }}
        This page does not prove the server cron is installed. Confirm the cPanel cron and that this heartbeat time moves.
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Scheduled tasks</h3>
        </div>
        <div class="card-body table-responsive p-0">
            <table class="table table-striped table-hover mb-0">
                <thead>
                    <tr>
                        <th>Job</th>
                        <th>What it does</th>
                        <th>Command</th>
                        <th>Schedule</th>
                        <th>Last run</th>
                        <th>Last success</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($snapshot['tasks'] as $task)
                        <tr>
                            <td>
                                {{ $task['name'] }}
                                @if(! empty($task['key']))
                                    <div class="text-muted small">{{ $task['key'] }}</div>
                                @endif
                            </td>
                            <td>{{ $task['summary'] }}</td>
                            <td><code>{{ $task['command'] }}</code></td>
                            <td class="text-nowrap">{{ $task['schedule_label'] }}</td>
                            <td>{{ $task['last_run_at'] ? $task['last_run_at']->timezone(config('app.timezone'))->format($datetimeFormat) : 'No history' }}</td>
                            <td>{{ $task['last_success_at'] ? $task['last_success_at']->timezone(config('app.timezone'))->format($datetimeFormat) : '—' }}</td>
                            <td>
                                @if($task['overdue'])
                                    @include('admin.partials.status-badge', ['label' => 'Overdue', 'tone' => 'danger'])
                                @elseif($task['unknown'])
                                    @include('admin.partials.status-badge', ['label' => 'No history', 'tone' => 'secondary'])
                                @else
                                    @include('admin.partials.status-badge', ['label' => 'On schedule', 'tone' => 'success'])
                                @endif
                            </td>
                            <td class="text-nowrap">
                                <button type="button" class="btn btn-default btn-sm" data-toggle="collapse" data-target="#task-details-{{ $loop->index }}" aria-expanded="false">Details</button>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="8" class="p-0 border-0">
                                <div class="collapse" id="task-details-{{ $loop->index }}">
                                    <div class="p-3 bg-light border-bottom">
                                        @include('admin.monitoring.partials.job-description', ['job' => $task])
                                        <p class="mb-2"><strong>Cron expression:</strong> <code>{{ $task['expression'] }}</code></p>
                                        <a href="{{ route('admin.monitoring.tasks.index', ['command' => $task['command']]) }}" class="btn btn-default btn-sm">View log</a>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No scheduled commands are registered.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($snapshot['stale_runs'] !== [])
        <div class="card card-warning">
            <div class="card-header">
                <h3 class="card-title">Long-running or abandoned runs</h3>
            </div>
            <div class="card-body table-responsive p-0">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Command</th>
                            <th>Started</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($snapshot['stale_runs'] as $run)
                            <tr>
                                <td><a href="{{ route('admin.monitoring.tasks.show', $run) }}">{{ \App\Support\ScheduledTaskCatalog::name($run->command) }}</a></td>
                                <td>{{ $run->started_at?->timezone(config('app.timezone'))->format($datetimeFormat) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@stop
