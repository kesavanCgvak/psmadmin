@extends('adminlte::page')

@section('title', 'Cron Job Run')

@section('content_header')
    <h1>Cron Job Run</h1>
@stop

@section('css')
    @include('partials.responsive-css')
@stop

@section('content')
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">{{ $taskName }}</h3>
        </div>
        <div class="card-body">
            @include('admin.monitoring.partials.job-description', ['job' => $job])
            <dl class="row mb-0">
                <dt class="col-sm-3">Command</dt>
                <dd class="col-sm-9"><code>{{ $run->command }}</code></dd>
                <dt class="col-sm-3">Status</dt>
                <dd class="col-sm-9">@include('admin.partials.status-badge', ['label' => $run->statusLabel(), 'tone' => $run->statusTone()])</dd>
                <dt class="col-sm-3">What happened</dt>
                <dd class="col-sm-9">{{ $run->summary ?: 'No execution summary was recorded.' }}</dd>
                <dt class="col-sm-3">Started</dt>
                <dd class="col-sm-9">{{ $run->started_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</dd>
                <dt class="col-sm-3">Finished</dt>
                <dd class="col-sm-9">{{ $run->finished_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</dd>
                <dt class="col-sm-3">Duration</dt>
                <dd class="col-sm-9">{{ $run->durationLabel() }}</dd>
                <dt class="col-sm-3">Exit code</dt>
                <dd class="col-sm-9">{{ $run->exit_code === null ? '—' : $run->exit_code }}</dd>
                <dt class="col-sm-3">Last success</dt>
                <dd class="col-sm-9">{{ $lastSuccess?->finished_at?->timezone(config('app.timezone'))->format($datetimeFormat) ?: '—' }}</dd>
            </dl>
            @if($run->isQueueWorker())
                <div class="alert alert-warning mt-3 mb-0">
                    A successful worker row means the <code>queue:work</code> process exited. It does not mean every job in the queue succeeded. Check failed jobs and HubSpot logs for individual results.
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Execution metrics</h3></div>
        <div class="card-body">
            @php $counts = $run->executionCounts(); @endphp
            <div class="row mb-3">
                <div class="col-sm-2"><strong>Processed</strong><div>{{ $counts['processed'] === null ? '—' : number_format($counts['processed']) }}</div></div>
                <div class="col-sm-2"><strong>Eligible</strong><div>{{ $counts['eligible'] === null ? '—' : number_format($counts['eligible']) }}</div></div>
                <div class="col-sm-3"><strong>Sent / completed</strong><div>{{ $counts['successful'] === null ? '—' : number_format($counts['successful']) }}</div></div>
                <div class="col-sm-2"><strong>Skipped</strong><div>{{ $counts['skipped'] === null ? '—' : number_format($counts['skipped']) }}</div></div>
                <div class="col-sm-2"><strong>Failed</strong><div>{{ $counts['failed'] === null ? '—' : number_format($counts['failed']) }}</div></div>
            </div>
            @if($detailRows !== [])
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0">
                        <tbody>
                            @foreach($detailRows as $detail)
                                <tr>
                                    <th class="w-25">{{ $detail['label'] }}</th>
                                    <td style="white-space: pre-wrap;">{{ $detail['value'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-muted mb-0">No execution metrics were recorded.</p>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Error</h3></div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap;">{{ $run->error_message ?: 'No error recorded.' }}</pre>
            @if($metricErrors !== [])
                <ul class="mt-3 mb-0">
                    @foreach($metricErrors as $metricError)
                        <li>{{ $metricError }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Output</h3></div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap;">{{ $run->output ?: 'No output recorded.' }}</pre>
        </div>
    </div>

    <a href="{{ route('admin.monitoring.tasks.index') }}" class="btn btn-default">Back to logs</a>
@stop
