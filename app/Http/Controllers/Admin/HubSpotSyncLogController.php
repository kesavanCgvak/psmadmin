<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HubSpotSyncLog;
use Illuminate\Http\Request;

class HubSpotSyncLogController extends Controller
{
    public function index(Request $request)
    {
        $query = HubSpotSyncLog::query()
            ->with(['user:id,username,email', 'company:id,name'])
            ->orderByDesc('id');

        if ($request->filled('user')) {
            $search = $request->string('user')->toString();
            $query->where(function ($builder) use ($search) {
                $builder->where('user_id', $search)
                    ->orWhereHas('user', function ($users) use ($search) {
                        $users->where('username', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%');
                    });
            });
        }

        if ($request->filled('operation')) {
            $query->where('operation', $request->string('operation')->toString());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date('date_to'));
        }

        $logs = $query->paginate(config('app.admin_list_per_page', 25))->withQueryString();

        $summaryQuery = HubSpotSyncLog::query();
        $this->applyFilters($summaryQuery, $request);
        $successful = (clone $summaryQuery)->where('status', HubSpotSyncLog::STATUS_SUCCESS)->count();
        $failed = (clone $summaryQuery)->where('status', HubSpotSyncLog::STATUS_FAILED)->count();
        $retrying = (clone $summaryQuery)->where('status', HubSpotSyncLog::STATUS_RETRYING)->count();
        $attempts = (clone $summaryQuery)->count();
        $completed = $successful + $failed;

        return view('admin.integrations.hubspot.index', [
            'logs' => $logs,
            'summary' => [
                'attempts' => $attempts,
                'successful' => $successful,
                'failed' => $failed,
                'retrying' => $retrying,
                'success_percent' => $completed > 0 ? round(($successful / $completed) * 100, 1) : null,
            ],
            'operations' => [
                HubSpotSyncLog::OPERATION_SEARCH,
                HubSpotSyncLog::OPERATION_CREATE,
                HubSpotSyncLog::OPERATION_UPDATE,
                HubSpotSyncLog::OPERATION_UPSERT,
            ],
            'statuses' => [
                HubSpotSyncLog::STATUS_REQUESTED,
                HubSpotSyncLog::STATUS_STARTED,
                HubSpotSyncLog::STATUS_SUCCESS,
                HubSpotSyncLog::STATUS_FAILED,
                HubSpotSyncLog::STATUS_RETRYING,
                HubSpotSyncLog::STATUS_SKIPPED,
            ],
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }

    public function show(HubSpotSyncLog $hubSpotSyncLog)
    {
        $hubSpotSyncLog->load(['user:id,username,email', 'company:id,name']);

        $related = HubSpotSyncLog::query()
            ->where('correlation_id', $hubSpotSyncLog->correlation_id)
            ->orderBy('id')
            ->get();

        return view('admin.integrations.hubspot.show', [
            'log' => $hubSpotSyncLog,
            'related' => $related,
            'datetimeFormat' => config('app.datetime_format', 'M d, Y H:i'),
        ]);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($request->filled('user')) {
            $search = $request->string('user')->toString();
            $query->where(function ($builder) use ($search) {
                $builder->where('user_id', $search)
                    ->orWhereHas('user', function ($users) use ($search) {
                        $users->where('username', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%');
                    });
            });
        }

        if ($request->filled('operation')) {
            $query->where('operation', $request->string('operation')->toString());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date('date_to'));
        }
    }
}
