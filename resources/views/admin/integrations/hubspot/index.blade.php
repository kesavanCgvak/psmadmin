@extends('adminlte::page')

@section('title', 'HubSpot Logs')

@section('content_header')
    <h1>HubSpot Logs</h1>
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
    <div class="row">
        <div class="col-md-2 col-6">
            <div class="info-box"><span class="info-box-icon bg-info"><i class="fas fa-list"></i></span><div class="info-box-content"><span class="info-box-text">Attempts</span><span class="info-box-number">{{ number_format($summary['attempts']) }}</span></div></div>
        </div>
        <div class="col-md-2 col-6">
            <div class="info-box"><span class="info-box-icon bg-success"><i class="fas fa-check"></i></span><div class="info-box-content"><span class="info-box-text">Successful</span><span class="info-box-number">{{ number_format($summary['successful']) }}</span></div></div>
        </div>
        <div class="col-md-2 col-6">
            <div class="info-box"><span class="info-box-icon bg-danger"><i class="fas fa-times"></i></span><div class="info-box-content"><span class="info-box-text">Failed</span><span class="info-box-number">{{ number_format($summary['failed']) }}</span></div></div>
        </div>
        <div class="col-md-3 col-6">
            <div class="info-box"><span class="info-box-icon bg-warning"><i class="fas fa-redo"></i></span><div class="info-box-content"><span class="info-box-text">Retrying</span><span class="info-box-number">{{ number_format($summary['retrying']) }}</span></div></div>
        </div>
        <div class="col-md-3 col-6">
            <div class="info-box"><span class="info-box-icon bg-primary"><i class="fas fa-percentage"></i></span><div class="info-box-content"><span class="info-box-text">Success</span><span class="info-box-number">{{ $summary['success_percent'] === null ? '—' : $summary['success_percent'].'%' }}</span></div></div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-address-book"></i> Synchronization history</h3>
        </div>
        <div class="card-body">
            <x-admin.collapsible-filters>
                <form method="GET" action="{{ route('admin.integrations.hubspot.index') }}" class="mb-4">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label for="user">User</label>
                                <input type="text" name="user" id="user" class="form-control" value="{{ request('user') }}" placeholder="Name, email, or ID">
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-group">
                                <label for="operation">Operation</label>
                                <select name="operation" id="operation" class="form-control">
                                    <option value="">All</option>
                                    @foreach($operations as $operation)
                                        <option value="{{ $operation }}" {{ request('operation') === $operation ? 'selected' : '' }}>{{ ucfirst($operation) }}</option>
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
                        <div class="col-md-1 d-flex align-items-end">
                            <div class="form-group">
                                <button type="submit" class="btn btn-primary">Filter</button>
                            </div>
                        </div>
                    </div>
                </form>
            </x-admin.collapsible-filters>

            <div class="table-responsive">
                <table class="table table-bordered table-striped table-hover">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Company</th>
                            <th>Contact ID</th>
                            <th>Operation</th>
                            <th>Status</th>
                            <th>Attempt</th>
                            <th>HTTP</th>
                            <th>Time</th>
                            <th>Duration</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($logs as $log)
                            <tr>
                                <td>{{ $log->user?->username ?? ($log->user_id ? 'User #'.$log->user_id : '—') }}</td>
                                <td>{{ $log->company?->name ?? '—' }}</td>
                                <td>{{ $log->hubspot_contact_id ?: '—' }}</td>
                                <td>{{ ucfirst($log->operation) }}</td>
                                <td>@include('admin.partials.status-badge', ['label' => ucfirst($log->status), 'tone' => $statusTones[$log->status] ?? 'secondary'])</td>
                                <td>{{ $log->retry_attempt ?? '—' }}</td>
                                <td>{{ $log->http_status ?? '—' }}</td>
                                <td>{{ $log->created_at?->timezone(config('app.timezone'))->format($datetimeFormat) }}</td>
                                <td>{{ $log->durationLabel() }}</td>
                                <td><a href="{{ route('admin.integrations.hubspot.show', $log) }}" class="btn btn-info btn-sm">View</a></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="text-center text-muted py-4">No HubSpot logs found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $logs->links() }}
        </div>
    </div>
@stop
