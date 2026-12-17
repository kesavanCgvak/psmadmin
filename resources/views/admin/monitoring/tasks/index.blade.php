@extends('adminlte::page')

@section('title', 'Cron Job Logs')

@section('content_header')
    <h1>Cron Job Logs</h1>
@stop

@section('css')
    @include('partials.responsive-css')
    <style>
        .cron-summary { max-width: 280px; white-space: normal; }
        .cron-counts { white-space: nowrap; }
    </style>
@stop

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
                                    @foreach($commandOptions as $option)
                                        <option value="{{ $option['value'] }}" {{ request('command') === $option['value'] ? 'selected' : '' }}>{{ $option['label'] }}</option>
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
                                        <option value="{{ $status }}" {{ request('status') === $status ? 'selected' : '' }}>{{ \App\Models\ScheduledTaskRun::labelFor($status) }}</option>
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
                            <th>Cron job</th>
                            <th>When</th>
                            <th>Duration</th>
                            <th>Status</th>
                            <th>Summary</th>
                            <th>Processed</th>
                            <th>Eligible</th>
                            <th>Sent / completed</th>
                            <th>Skipped</th>
                            <th>Failed</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($runs as $run)
                            @php
                                $job = \App\Support\ScheduledTaskCatalog::resolve($run->command, is_array($run->metrics) ? $run->metrics : null);
                                $counts = $run->executionCounts();
                                $detailRows = \App\Support\ScheduledTaskMetrics::detailRows($run->command, $run->metrics);
                                $metricErrors = \App\Support\ScheduledTaskMetrics::errors($run->metrics);
                            @endphp
                            <tr>
                                <td>
                                    {{ $job['name'] }}
                                    @if($job['key'])
                                        <div class="text-muted small">{{ $job['key'] }}</div>
                                    @endif
                                    <div class="text-muted small"><code>{{ $run->command }}</code></div>
                                </td>
                                <td class="text-nowrap">{{ $run->started_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</td>
                                <td class="text-nowrap">{{ $run->durationLabel() }}</td>
                                <td>@include('admin.partials.status-badge', ['label' => $run->statusLabel(), 'tone' => $run->statusTone()])</td>
                                <td class="cron-summary">{{ $run->summary ?: 'No execution summary was recorded.' }}</td>
                                <td class="cron-counts">{{ $counts['processed'] === null ? '—' : number_format($counts['processed']) }}</td>
                                <td class="cron-counts">{{ $counts['eligible'] === null ? '—' : number_format($counts['eligible']) }}</td>
                                <td class="cron-counts">{{ $counts['successful'] === null ? '—' : number_format($counts['successful']) }}</td>
                                <td class="cron-counts">{{ $counts['skipped'] === null ? '—' : number_format($counts['skipped']) }}</td>
                                <td class="cron-counts">{{ $counts['failed'] === null ? '—' : number_format($counts['failed']) }}</td>
                                <td class="text-nowrap">
                                    <button type="button" class="btn btn-info btn-sm" data-toggle="collapse" data-target="#run-details-{{ $run->id }}" aria-expanded="false" aria-controls="run-details-{{ $run->id }}">View details</button>
                                </td>
                            </tr>
                            <tr>
                                <td colspan="11" class="p-0 border-0">
                                    <div class="collapse" id="run-details-{{ $run->id }}">
                                        <div class="p-3 bg-light border-bottom">
                                            @include('admin.monitoring.partials.job-description', ['job' => $job])
                                            <p class="mb-2"><strong>Command:</strong> <code>{{ $run->command }}</code></p>
                                            <p class="mb-2"><strong>Finished:</strong> {{ $run->finished_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</p>
                                            <p class="mb-2"><strong>Summary:</strong> {{ $run->summary ?: 'No execution summary was recorded.' }}</p>
                                            @if($detailRows !== [])
                                                <div class="table-responsive">
                                                    <table class="table table-sm table-bordered bg-white mb-2">
                                                        <tbody>
                                                            @foreach($detailRows as $detail)
                                                                <tr>
                                                                    <th class="w-25">{{ $detail['label'] }}</th>
                                                                    <td>{{ $detail['value'] }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @else
                                                <p class="text-muted mb-2">No execution metrics were recorded.</p>
                                            @endif
                                            <p class="mb-2"><strong>Error:</strong> {{ $run->error_message ?: 'No error recorded.' }}</p>
                                            @if($metricErrors !== [])
                                                <ul class="mb-2">
                                                    @foreach($metricErrors as $metricError)
                                                        <li>{{ $metricError }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                            @if($run->output)
                                                <p class="mb-2"><strong>Note:</strong> {{ $run->output }}</p>
                                            @endif
                                            <a href="{{ route('admin.monitoring.tasks.show', $run) }}" class="btn btn-default btn-sm">Open full record</a>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-center text-muted py-4">No scheduled task runs found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $runs->links() }}
        </div>
    </div>
@stop
