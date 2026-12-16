<?php

namespace App\Providers;

use App\Console\Scheduling\HeartbeatScheduleRunCommand;
use App\Contracts\SmsProvider;
use App\Http\Middleware\ProviderApiKeyMiddleware;
use App\Listeners\LogEmailSending;
use App\Listeners\LogEmailSent;
use App\Services\Monitoring\QueueWorkerRunMetrics;
use App\Services\Monitoring\ScheduledTaskMonitor;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Equipment;
use App\Observers\EquipmentObserver;
use App\Policies\ChatConversationPolicy;
use App\Policies\ChatMessagePolicy;
use App\Support\MonitoringAccess;
use App\Models\User;
use App\Services\TextMagicService;
use App\Services\TwilioService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Pagination\Paginator;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use JeroenNoten\LaravelAdminLte\Events\DarkModeWasToggled;
use JeroenNoten\LaravelAdminLte\Events\ReadingDarkModePreference;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SmsProvider::class, function () {
            return config('services.sms.driver') === 'textmagic'
                ? new TextMagicService
                : new TwilioService;
        });

        $this->app->singleton(ScheduledTaskMonitor::class);

        // ArtisanServiceProvider is deferred and binds the framework command
        // when it is first resolved. Replace that binding before the instance
        // is built so both cron.php and `php artisan schedule:run` record a
        // heartbeat even when no task is due.
        $this->app->beforeResolving(ScheduleRunCommand::class, function ($command, $parameters, $app): void {
            if ($app->bound('monitoring.schedule_run_replaced')) {
                return;
            }

            $app->instance('monitoring.schedule_run_replaced', true);
            $app->singleton(ScheduleRunCommand::class, HeartbeatScheduleRunCommand::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // AdminLTE uses Bootstrap 4 — avoid Laravel's default Tailwind pagination
        // (Tailwind classes/SVGs are not loaded, which causes oversized chevrons).
        Paginator::useBootstrapFour();

        Event::listen(ReadingDarkModePreference::class, function (ReadingDarkModePreference $event) {
            $theme = request()->cookie('psm_theme');
            if ($theme === 'dark') {
                $event->darkMode->enable();
            } elseif ($theme === 'light') {
                $event->darkMode->disable();
            }
        });

        Event::listen(DarkModeWasToggled::class, function (DarkModeWasToggled $event) {
            cookie()->queue(cookie(
                'psm_theme',
                $event->darkMode->isEnabled() ? 'dark' : 'light',
                60 * 24 * 400
            ));
        });

        Equipment::observe(EquipmentObserver::class);

        Gate::policy(ChatConversation::class, ChatConversationPolicy::class);
        Gate::policy(ChatMessage::class, ChatMessagePolicy::class);
        Gate::define('view-scheduler-monitoring', function (?User $user): bool {
            if ($user) {
                $user->loadMissing('profile');
            }

            return MonitoringAccess::allows($user);
        });

        Event::listen(MessageSending::class, LogEmailSending::class);
        Event::listen(MessageSent::class, LogEmailSent::class);
        Event::listen(ScheduledTaskStarting::class, [ScheduledTaskMonitor::class, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [ScheduledTaskMonitor::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduledTaskMonitor::class, 'failed']);
        Event::listen(ScheduledTaskSkipped::class, [ScheduledTaskMonitor::class, 'skipped']);
        Event::listen(JobProcessed::class, [QueueWorkerRunMetrics::class, 'processed']);
        Event::listen(JobFailed::class, [QueueWorkerRunMetrics::class, 'failed']);
        Event::listen(WorkerStopping::class, [QueueWorkerRunMetrics::class, 'stopping']);

        RateLimiter::for('support-session-start', function (Request $request) {
            $bucket = $request->user()?->id
                ? 'support-session-start:user:'.$request->user()->id
                : 'support-session-start:ip:'.$request->ip();

            return Limit::perMinute(10)->by($bucket)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many support session requests. Try again shortly.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('support-session-end', function (Request $request) {
            $bucket = $request->user()?->id
                ? 'support-session-end:user:'.$request->user()->id
                : 'support-session-end:ip:'.$request->ip();

            return Limit::perMinute(30)->by($bucket)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many support session requests. Try again shortly.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('partner-chat', function (Request $request) {
            $limit = max(1, (int) config('chat.partner_rate_limit_per_minute', 60));
            $company = $request->attributes->get('provider_company');
            $companyId = $company?->id ?? ProviderApiKeyMiddleware::providerCompanyId($request);
            $bucket = $companyId
                ? 'partner-chat:company:'.$companyId
                : 'partner-chat:ip:'.$request->ip();

            return Limit::perMinute($limit)->by($bucket)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests.',
                ], 429, $headers);
            });
        });
    }
}
