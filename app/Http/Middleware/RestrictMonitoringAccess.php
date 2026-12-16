<?php

namespace App\Http\Middleware;

use App\Support\MonitoringAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictMonitoringAccess
{
    /**
     * Scheduler Health and Cron Job Logs are limited to the designated administrator.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user) {
            $user->loadMissing('profile');
        }

        if (! MonitoringAccess::allows($user)) {
            abort(403, 'You do not have access to scheduler monitoring.');
        }

        return $next($request);
    }
}
