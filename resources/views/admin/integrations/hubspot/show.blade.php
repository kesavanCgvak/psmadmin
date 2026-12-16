@extends('adminlte::page')

@section('title', 'HubSpot Log')

@section('content_header')
    <h1>HubSpot Log</h1>
@stop

@section('css')
    @include('partials.responsive-css')
@stop

@php
    $statusTones = [
        'requested' => 'secondary',
        'started' => 'info',
        'success' => 'success',
        'failed' => 'danger',
        'retrying' => 'warning',
        'skipped' => 'secondary',
    ];
@endphp

@section('content')
    <div class="card">
        <div class="card-header"><h3 class="card-title">Synchronization attempt</h3></div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">User</dt>
                <dd class="col-sm-9">{{ $log->user?->username ?? '—' }} @if($log->user?->email)<span class="text-muted">{{ $log->user->email }}</span>@endif</dd>
                <dt class="col-sm-3">Company</dt>
                <dd class="col-sm-9">{{ $log->company?->name ?? '—' }}</dd>
                <dt class="col-sm-3">Correlation</dt>
                <dd class="col-sm-9"><code>{{ $log->correlation_id ?: '—' }}</code></dd>
                <dt class="col-sm-3">Operation</dt>
                <dd class="col-sm-9">{{ ucfirst($log->operation) }}</dd>
                <dt class="col-sm-3">Status</dt>
                <dd class="col-sm-9">@include('admin.partials.status-badge', ['label' => ucfirst($log->status), 'tone' => $statusTones[$log->status] ?? 'secondary'])</dd>
                <dt class="col-sm-3">HubSpot contact</dt>
                <dd class="col-sm-9">{{ $log->hubspot_contact_id ?: '—' }}</dd>
                <dt class="col-sm-3">HTTP status</dt>
                <dd class="col-sm-9">{{ $log->http_status ?? '—' }}</dd>
                <dt class="col-sm-3">Attempt</dt>
                <dd class="col-sm-9">{{ $log->retry_attempt ?? '—' }}</dd>
                <dt class="col-sm-3">Duration</dt>
                <dd class="col-sm-9">{{ $log->durationLabel() }}</dd>
                <dt class="col-sm-3">Time</dt>
                <dd class="col-sm-9">{{ $log->created_at?->timezone(config('app.timezone'))->format($datetimeFormat) }}</dd>
            </dl>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Error</h3></div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap;">{{ $log->error_message ?: 'No error recorded.' }}</pre>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Related attempts</h3></div>
        <div class="card-body table-responsive p-0">
            <table class="table table-sm table-striped mb-0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Operation</th>
                        <th>Status</th>
                        <th>Attempt</th>
                        <th>HTTP</th>
                        <th>Contact</th>
                        <th>Error</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($related as $row)
                        <tr @if($row->id === $log->id) class="table-active" @endif>
                            <td><a href="{{ route('admin.integrations.hubspot.show', $row) }}">{{ $row->created_at?->timezone(config('app.timezone'))->format($datetimeFormat) }}</a></td>
                            <td>{{ ucfirst($row->operation) }}</td>
                            <td>{{ ucfirst($row->status) }}</td>
                            <td>{{ $row->retry_attempt ?? '—' }}</td>
                            <td>{{ $row->http_status ?? '—' }}</td>
                            <td>{{ $row->hubspot_contact_id ?: '—' }}</td>
                            <td>{{ \Illuminate\Support\Str::limit((string) $row->error_message, 120) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <a href="{{ route('admin.integrations.hubspot.index') }}" class="btn btn-default">Back to logs</a>
@stop
