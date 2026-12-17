<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\HubSpotSyncLog;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use JeroenNoten\LaravelAdminLte\AdminLte;
use Tests\TestCase;

class MonitoringAdminTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('scheduler_heartbeats')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_15_180000_create_monitoring_tables.php',
                '--force' => true,
            ]);
        }

        if (Schema::hasTable('scheduled_task_runs') && ! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_16_160000_add_execution_metrics_to_scheduled_task_runs.php',
                '--force' => true,
            ]);
        }
    }

    public function test_monitoring_pages_require_an_admin(): void
    {
        $this->get(route('admin.monitoring.scheduler'))->assertRedirect(route('login'));
        $this->get(route('admin.monitoring.tasks.index'))->assertRedirect(route('login'));
        $this->get(route('admin.integrations.hubspot.index'))->assertRedirect(route('login'));

        $member = User::query()->create([
            'account_type' => 'user',
            'username' => 'member_'.uniqid(),
            'email' => uniqid('member_', true).'@example.com',
            'password' => 'password',
            'is_admin' => 0,
            'role' => 'user',
            'email_verified' => 1,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($member)->get(route('admin.monitoring.scheduler'))->assertForbidden();
        $this->actingAs($member)->get(route('admin.monitoring.tasks.index'))->assertForbidden();
        $this->actingAs($member)->get(route('admin.integrations.hubspot.index'))->assertForbidden();
    }

    public function test_task_log_filters_and_paginates(): void
    {
        ScheduledTaskRun::query()->create([
            'command' => 'supply-jobs:send-completion-reminders',
            'status' => ScheduledTaskRun::STATUS_FAILED,
            'started_at' => now()->subDay(),
            'finished_at' => now()->subDay(),
            'error_message' => 'failure-marker-visible',
        ]);
        ScheduledTaskRun::query()->create([
            'command' => 'subscriptions:evaluate-trial-incentives',
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now(),
            'finished_at' => now(),
            'error_message' => null,
        ]);

        for ($i = 1; $i <= 26; $i++) {
            ScheduledTaskRun::query()->create([
                'command' => 'queue:work --queue=default --stop-when-empty --tries=3 --max-time=50',
                'status' => ScheduledTaskRun::STATUS_SUCCESS,
                'started_at' => now()->subMinutes($i),
                'finished_at' => now()->subMinutes($i),
                'error_message' => 'page-marker-'.$i,
            ]);
        }

        $filtered = $this->actingAs($this->monitoringOwner())->get(route('admin.monitoring.tasks.index', [
            'status' => 'failed',
            'command' => 'supply-jobs:send-completion-reminders',
        ]));
        $filtered->assertOk();
        $filtered->assertSee('failure-marker-visible');
        $filtered->assertDontSee('page-marker-1');

        $page = $this->actingAs($this->monitoringOwner())->get(route('admin.monitoring.tasks.index', [
            'command' => 'queue:work --queue=default --stop-when-empty --tries=3 --max-time=50',
            'page' => 2,
        ]));
        $page->assertOk();
        $page->assertSee('page-marker-1');
        $page->assertDontSee('page-marker-26');
    }

    public function test_task_log_shows_the_execution_summary_and_metrics(): void
    {
        $owner = $this->monitoringOwner();
        $run = ScheduledTaskRun::query()->create([
            'command' => 'supply-jobs:send-completion-reminders',
            'status' => ScheduledTaskRun::STATUS_PARTIAL,
            'started_at' => now(),
            'finished_at' => now(),
            'duration_ms' => 1500,
            'summary' => 'Checked 4 jobs. 3 eligible reminders: 1 sent, 1 skipped, 1 failed.',
            'error_message' => 'Mail transport rejected the message.',
            'metrics' => [
                'records_checked' => 4,
                'eligible' => 3,
                'sent' => 1,
                'skipped' => 1,
                'failed' => 1,
                'errors' => ['Mail transport rejected the message.'],
            ],
        ]);

        $this->actingAs($owner)
            ->get(route('admin.monitoring.tasks.index', ['status' => ScheduledTaskRun::STATUS_PARTIAL]))
            ->assertOk()
            ->assertSee('Provider completion reminders')
            ->assertSee('Partial success')
            ->assertSee('Checked 4 jobs. 3 eligible reminders: 1 sent, 1 skipped, 1 failed.')
            ->assertSee('View details')
            ->assertSee('Mail transport rejected the message.');

        $this->actingAs($owner)
            ->get(route('admin.monitoring.tasks.show', $run))
            ->assertOk()
            ->assertSee('completion-reminders')
            ->assertSee('Ask the provider to complete a supply job')
            ->assertSee('Checked 4 jobs. 3 eligible reminders: 1 sent, 1 skipped, 1 failed.')
            ->assertSee('Successfully sent')
            ->assertSee('Mail transport rejected the message.');
    }

    public function test_scheduler_health_lists_every_registered_task_during_a_web_request(): void
    {
        $page = $this->actingAs($this->monitoringOwner())->get(route('admin.monitoring.scheduler'));

        $page->assertOk();
        $page->assertDontSee('No scheduled commands are registered.');
        foreach ([
            'Provider completion reminders' => 'completion-reminders',
            'Renter rating reminders' => 'renter-rating-reminders',
            'Stale email log cleanup' => 'stale-email-cleanup',
            'Trial incentive reconciliation' => 'trial-incentives',
            'Eligible supplier SMS' => 'supplier-sms-notifications',
            'Database queue worker' => 'queue-worker',
        ] as $name => $key) {
            $page->assertSee($name);
            $page->assertSee($key);
        }
        $page->assertSee('Daily at 00:00 UTC');
        $page->assertSee('Daily at 00:15 UTC');
        $page->assertSee('Hourly');
        $page->assertSee('Every minute');
        $page->assertSee('0 0 * * *');
        $page->assertSee('15 0 * * *');
        $page->assertSee('* * * * *');
    }

    public function test_historical_runs_resolve_names_and_unknown_commands_stay_literal(): void
    {
        $owner = $this->monitoringOwner();
        $historical = [
            'supply-jobs:send-completion-reminders' => 'completion-reminders',
            'supply-jobs:send-renter-rating-reminders' => 'renter-rating-reminders',
            'email-logs:mark-stale-failed --minutes=60' => 'stale-email-cleanup',
            'subscriptions:evaluate-trial-incentives' => 'trial-incentives',
            'sms:send-eligible-supplier-notifications' => 'supplier-sms-notifications',
            'queue:work --queue=default --stop-when-empty --tries=3 --max-time=50' => 'queue-worker',
        ];
        foreach ($historical as $command => $key) {
            ScheduledTaskRun::query()->create([
                'command' => $command,
                'status' => ScheduledTaskRun::STATUS_SUCCESS,
                'started_at' => now(),
                'finished_at' => now(),
                'summary' => 'Stored summary for '.$key,
            ]);
        }
        $unknown = ScheduledTaskRun::query()->create([
            'command' => 'custom:not-a-job',
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now(),
            'finished_at' => now(),
            'summary' => 'Unknown command summary',
            'metrics' => ['records_checked' => 1, 'sent' => 1],
        ]);
        $queue = ScheduledTaskRun::query()->create([
            'command' => 'queue:work --queue=default --stop-when-empty --tries=3 --max-time=50',
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now(),
            'finished_at' => now(),
            'summary' => 'Queue default. Processed 2 jobs successfully, 0 failed. Pending jobs remaining: 0.',
            'metrics' => [
                'jobs_processed' => 2,
                'jobs_failed' => 0,
                'pending_jobs_remaining' => 0,
                'queue' => 'default',
            ],
        ]);

        $page = $this->actingAs($owner)->get(route('admin.monitoring.tasks.index'));
        $page->assertOk();
        foreach ($historical as $key) {
            $page->assertSee($key);
            $page->assertSee('Stored summary for '.$key);
        }

        $unknownPage = $this->actingAs($owner)->get(route('admin.monitoring.tasks.show', $unknown));
        $unknownPage->assertOk();
        $unknownPage->assertSee('custom:not-a-job');
        $unknownPage->assertDontSee('completion-reminders');
        $unknownPage->assertDontSee('Job identifier');

        $queuePage = $this->actingAs($owner)->get(route('admin.monitoring.tasks.show', $queue));
        $queuePage->assertOk();
        $queuePage->assertSee('queue-worker');
        $queuePage->assertSee('Queue default. Processed 2 jobs successfully, 0 failed. Pending jobs remaining: 0.');
        $this->assertNull($queue->executionCounts()['eligible']);
    }

    public function test_hubspot_log_filters_by_user_status_and_paginates(): void
    {
        $admin = $this->admin();
        $company = Company::query()->create([
            'name' => 'Logged Co '.uniqid(),
            'account_type' => 'Provider',
        ]);
        $user = User::query()->create([
            'account_type' => 'provider',
            'username' => 'hubspot_filter_user',
            'email' => 'hubspot.filter@example.com',
            'password' => 'password',
            'company_id' => $company->id,
            'email_verified' => 1,
        ]);
        $other = User::query()->create([
            'account_type' => 'provider',
            'username' => 'other_hubspot_user',
            'email' => 'other.hubspot@example.com',
            'password' => 'password',
            'company_id' => $company->id,
            'email_verified' => 1,
        ]);

        HubSpotSyncLog::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'correlation_id' => 'corr-filter',
            'operation' => 'search',
            'status' => 'failed',
            'http_status' => 500,
            'error_message' => 'filter-error-marker',
            'created_at' => now(),
        ]);
        HubSpotSyncLog::query()->create([
            'user_id' => $other->id,
            'company_id' => $company->id,
            'correlation_id' => 'corr-other',
            'operation' => 'create',
            'status' => 'success',
            'hubspot_contact_id' => '123',
            'error_message' => 'other-user-marker',
            'created_at' => now(),
        ]);

        for ($i = 1; $i <= 26; $i++) {
            HubSpotSyncLog::query()->create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'correlation_id' => 'corr-page',
                'operation' => 'upsert',
                'status' => 'started',
                'hubspot_contact_id' => sprintf('mark-%02d', $i),
                'error_message' => 'hub-page-'.$i,
                'created_at' => now()->subMinutes($i),
            ]);
        }

        $filtered = $this->actingAs($admin)->get(route('admin.integrations.hubspot.index', [
            'user' => 'hubspot_filter_user',
            'status' => 'failed',
            'operation' => 'search',
        ]));
        $filtered->assertOk();
        $filtered->assertSee('hubspot_filter_user');
        $filtered->assertSee('Logged Co');
        $filtered->assertDontSee('other_hubspot_user');

        $detail = HubSpotSyncLog::query()->where('error_message', 'filter-error-marker')->first();
        $this->actingAs($admin)
            ->get(route('admin.integrations.hubspot.show', $detail))
            ->assertOk()
            ->assertSee('corr-filter')
            ->assertSee('filter-error-marker');

        $page = $this->actingAs($admin)->get(route('admin.integrations.hubspot.index', [
            'user' => 'hubspot_filter_user',
            'status' => 'started',
            'page' => 2,
        ]));
        $page->assertOk();
        $page->assertSee('mark-01');
        $page->assertDontSee('mark-26');
    }

    public function test_other_admins_cannot_open_scheduler_monitoring(): void
    {
        $admin = $this->admin();
        $run = ScheduledTaskRun::query()->create([
            'command' => 'supply-jobs:send-completion-reminders',
            'status' => ScheduledTaskRun::STATUS_SUCCESS,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('admin.monitoring.scheduler'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.monitoring.tasks.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.monitoring.tasks.show', $run))->assertForbidden();

        $this->app->forgetInstance(AdminLte::class);
        $this->actingAs($admin);
        $sidebar = collect(app(AdminLte::class)->menu('sidebar'));
        $this->assertFalse($sidebar->contains(fn (array $item) => ($item['text'] ?? '') === 'Monitoring'));
        $this->assertFalse($sidebar->contains(fn (array $item) => ($item['text'] ?? '') === 'Scheduler Health'));
        $this->assertFalse($sidebar->contains(fn (array $item) => ($item['text'] ?? '') === 'Cron Job Logs'));

        $this->app->forgetInstance(AdminLte::class);
        $this->actingAs($this->monitoringOwner());
        $ownerSidebar = collect(app(AdminLte::class)->menu('sidebar'));
        $monitoring = $ownerSidebar->first(fn (array $item) => ($item['text'] ?? '') === 'Monitoring');
        $this->assertIsArray($monitoring);
        $labels = collect($monitoring['submenu'] ?? [])->pluck('text');
        $this->assertTrue($labels->contains('Scheduler Health'));
        $this->assertTrue($labels->contains('Cron Job Logs'));
    }

    public function test_profile_email_grants_monitoring_access(): void
    {
        $admin = $this->admin();
        UserProfile::query()->create([
            'user_id' => $admin->id,
            'first_name' => 'Kesavan',
            'last_name' => 'Admin',
            'full_name' => 'Kesavan Admin',
            'email' => 'kesavan@cgvak.com',
        ]);

        $this->actingAs($admin->fresh('profile'))
            ->get(route('admin.monitoring.scheduler'))
            ->assertOk();
    }

    private function monitoringOwner(): User
    {
        return User::query()->create([
            'account_type' => 'provider',
            'username' => 'kesavan_monitor_'.uniqid(),
            'email' => 'kesavan@cgvak.com',
            'password' => 'password',
            'is_admin' => 1,
            'role' => 'super_admin',
            'email_verified' => 1,
            'email_verified_at' => now(),
        ]);
    }

    private function admin(): User
    {
        return User::query()->create([
            'account_type' => 'provider',
            'username' => 'monitor_admin_'.uniqid(),
            'email' => uniqid('monitor_admin_', true).'@example.com',
            'password' => 'password',
            'is_admin' => 1,
            'role' => 'super_admin',
            'email_verified' => 1,
            'email_verified_at' => now(),
        ]);
    }
}
