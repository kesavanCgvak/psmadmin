@extends('adminlte::page')

@section('title', 'Cron Job Logs')

@section('content_header')
    <h1>Cron Job Logs</h1>
@stop

@section('css')
    @include('partials.responsive-css')
@stop

@php
    $statusTones = [
        'started' => 'info',
        'success' => 'success',
        'failed' => 'danger',
        'skipped' => 'warning',
    ];
@endphp

@section('content')
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-clock"></i> Scheduled task runs</h3>
        </div>
        <div class="card-body">
            <x-admin.collapsible-filters>
                <form method="GET" action="{{ route('admin.monitoring.tasks.index') }}" class="mb-4">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="command">Task</label>
                                <select name="command" id="command" class="form-control">
                                    <option value="">All</option>
                                    @foreach($commands as $command)
                                        <option value="{{ $command }}" {{ request('command') === $command ? 'selected' : '' }}>{{ $command }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-group">
                                <label for="status">Status</label>
                                <select name="status" id="status" class="form-control">
                                    <option value="">All</option>
                                    @foreach($statuses as $status)
                                        <option value="{{ $status }}" {{ request('status') === $status ? 'selected' : '' }}>{{ ucfirst($status) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-group">
                                <label for="date_from">From</label>
                                <input type="date" name="date_from" id="date_from" class="form-control" value="{{ request('date_from') }}">
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-group">
                                <label for="date_to">To</label>
                                <input type="date" name="date_to" id="date_to" class="form-control" value="{{ request('date_to') }}">
                            </div>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <div class="form-group">
                                <button type="submit" class="btn btn-primary">Filter</button>
                                <a href="{{ route('admin.monitoring.tasks.index') }}" class="btn btn-default">Reset</a>
                            </div>
                        </div>
                    </div>
                </form>
            </x-admin.collapsible-filters>

            <div class="table-responsive">
                <table class="table table-bordered table-striped table-hover">
                    <thead>
                        <tr>
                            <th>Task</th>
                            <th>Command</th>
                            <th>Status</th>
                            <th>Started</th>
                            <th>Finished</th>
                            <th>Duration</th>
                            <th>Last success</th>
                            <th>Error</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($runs as $run)
                            <tr>
                                <td>{{ \App\Support\ScheduledTaskCatalog::name($run->command) }}</td>
                                <td><code>{{ $run->command }}</code></td>
                                <td>@include('admin.partials.status-badge', ['label' => ucfirst($run->status), 'tone' => $statusTones[$run->status] ?? 'secondary'])</td>
                                <td>{{ $run->started_at?->timezone(config('app.timezone'))->format($datetimeFormat) }}</td>
                                <td>{{ $run->finished_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</td>
                                <td>{{ $run->durationLabel() }}</td>
                                <td>{{ !empty($lastSuccess[$run->command]) ? \Illuminate\Support\Carbon::parse($lastSuccess[$run->command])->timezone(config('app.timezone'))->format($datetimeFormat) : '—' }}</td>
                                <td>{{ \Illuminate\Support\Str::limit((string) $run->error_message, 80) }}</td>
                                <td>
                                    <a href="{{ route('admin.monitoring.tasks.show', $run) }}" class="btn btn-info btn-sm">View</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">No scheduled task runs found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $runs->links() }}
        </div>
    </div>
@stop
