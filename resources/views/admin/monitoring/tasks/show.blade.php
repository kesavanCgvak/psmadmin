@extends('adminlte::page')

@section('title', 'Cron Job Run')

@section('content_header')
    <h1>Cron Job Run</h1>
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
            <h3 class="card-title">{{ $taskName }}</h3>
        </div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">Command</dt>
                <dd class="col-sm-9"><code>{{ $run->command }}</code></dd>
                <dt class="col-sm-3">Status</dt>
                <dd class="col-sm-9">@include('admin.partials.status-badge', ['label' => ucfirst($run->status), 'tone' => $statusTones[$run->status] ?? 'secondary'])</dd>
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
        <div class="card-header"><h3 class="card-title">Error</h3></div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap;">{{ $run->error_message ?: 'No error recorded.' }}</pre>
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
