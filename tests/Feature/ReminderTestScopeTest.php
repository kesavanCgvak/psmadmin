<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\RentalJob;
use App\Models\ScheduledTaskRun;
use App\Models\SupplyJob;
use App\Models\SupplyJobCompletionReminder;
use App\Models\SupplyJobRatingReminder;
use App\Models\User;
use App\Models\UserProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReminderTestScopeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('supply_jobs') && Schema::hasColumn('supply_jobs', 'status')) {
            DB::statement("ALTER TABLE supply_jobs MODIFY COLUMN status VARCHAR(50) NOT NULL DEFAULT 'pending'");
        }

        if (Schema::hasTable('scheduled_task_runs') && ! Schema::hasColumn('scheduled_task_runs', 'metrics')) {
            $this->artisan('migrate', [
                '--path' => 'database/migrations/2026_12_16_160000_add_execution_metrics_to_scheduled_task_runs.php',
                '--force' => true,
            ]);
        }
    }

    public function test_simulated_completion_reminder_targets_one_job_and_does_not_repeat(): void
    {
        Mail::fake();
        $unpackDate = Carbon::today()->toDateString();
        $asOf = Carbon::today()->addDays(2)->toDateString();
        $target = $this->acceptedJob($unpackDate, 'target.provider@example.com');
        $other = $this->acceptedJob(Carbon::today()->subDays(30)->toDateString(), 'other.provider@example.com');

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $target->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();

        $target->refresh();
        $this->assertSame($unpackDate, $target->unpacking_date->toDateString());
        $this->assertSame(1, SupplyJobCompletionReminder::query()->where('supply_job_id', $target->id)->count());
        $this->assertSame(2, SupplyJobCompletionReminder::query()->where('supply_job_id', $target->id)->value('days_after_unpack'));
        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $other->id)->count());

        $run = $this->latestRun('supply-jobs:send-completion-reminders --supply-job='.$target->id.' --as-of='.$asOf);
        $this->assertSame(1, $run->metrics['records_checked']);
        $this->assertSame(1, $run->metrics['sent']);
        $this->assertTrue($run->metrics['simulated_eligibility']);
        $this->assertSame($asOf, $run->metrics['evaluation_date']);
        $this->assertSame(Carbon::today()->toDateString(), $run->metrics['system_date']);
        $this->assertSame($target->id, $run->metrics['supply_job_id']);
        $this->assertStringContainsString('Simulated eligibility', (string) $run->summary);

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $target->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();

        $this->assertSame(1, SupplyJobCompletionReminder::query()->where('supply_job_id', $target->id)->count());
        $repeat = ScheduledTaskRun::query()
            ->where('command', 'supply-jobs:send-completion-reminders --supply-job='.$target->id.' --as-of='.$asOf)
            ->orderByDesc('id')
            ->first();
        $this->assertSame(0, $repeat->metrics['sent']);
        $this->assertGreaterThan(0, $repeat->metrics['already_sent']);
    }

    public function test_simulated_rating_reminder_uses_the_evaluation_date_without_changing_completion(): void
    {
        Mail::fake();
        $completedAt = Carbon::today()->setTime(9, 30);
        $asOf = Carbon::today()->addDays(7)->toDateString();
        $job = $this->completedJob($completedAt, 'renter.scope@example.com');

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
        ])->assertSuccessful();
        $this->assertSame(0, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();

        $job->refresh();
        $this->assertSame($completedAt->toDateTimeString(), $job->completed_at->toDateTimeString());
        $this->assertSame(1, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());
        $this->assertSame(7, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->value('days_after_completed'));

        $run = $this->latestRun('supply-jobs:send-renter-rating-reminders --supply-job='.$job->id.' --as-of='.$asOf);
        $this->assertSame(1, $run->metrics['sent']);
        $this->assertTrue($run->metrics['simulated_eligibility']);
        $this->assertStringContainsString('Simulated eligibility', (string) $run->summary);

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => $asOf,
        ])->assertSuccessful();
        $this->assertSame(1, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());
    }

    public function test_as_of_without_a_supply_job_is_refused(): void
    {
        Mail::fake();
        $job = $this->acceptedJob(Carbon::today()->subDays(10)->toDateString(), 'refused.provider@example.com');

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertFailed();

        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $job->id)->count());
        $run = ScheduledTaskRun::query()
            ->where('command', 'like', 'supply-jobs:send-completion-reminders%')
            ->orderByDesc('id')
            ->first();
        $this->assertSame(ScheduledTaskRun::STATUS_FAILED, $run->status);
        $this->assertSame(0, $run->metrics['records_checked']);
        $this->assertStringContainsString('requires --supply-job', (string) $run->summary);
    }

    public function test_scope_options_are_refused_in_production(): void
    {
        Mail::fake();
        config(['app.env' => 'production']);
        $job = $this->acceptedJob(Carbon::today()->subDays(10)->toDateString(), 'production.provider@example.com');

        $this->artisan('supply-jobs:send-renter-rating-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => Carbon::today()->addDays(7)->toDateString(),
        ])->assertFailed();

        $this->artisan('supply-jobs:send-completion-reminders', [
            '--supply-job' => $job->id,
            '--as-of' => Carbon::today()->toDateString(),
        ])->assertFailed();

        $this->assertSame(0, SupplyJobCompletionReminder::query()->where('supply_job_id', $job->id)->count());
        $this->assertSame(0, SupplyJobRatingReminder::query()->where('supply_job_id', $job->id)->count());
        $run = ScheduledTaskRun::query()->orderByDesc('id')->first();
        $this->assertSame(ScheduledTaskRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('disabled when the application environment is production', (string) $run->summary);
    }

    private function acceptedJob(string $unpackDate, string $email): SupplyJob
    {
        [$rental, $provider] = $this->parties($email);

        return SupplyJob::query()->create([
            'rental_job_id' => $rental->id,
            'provider_id' => $provider->id,
            'status' => 'accepted',
            'unpacking_date' => $unpackDate,
        ]);
    }

    private function completedJob(Carbon $completedAt, string $email): SupplyJob
    {
        [$rental, $provider] = $this->parties($email);

        return SupplyJob::query()->create([
            'rental_job_id' => $rental->id,
            'provider_id' => $provider->id,
            'status' => 'completed_pending_rating',
            'completed_at' => $completedAt,
        ]);
    }

    /**
     * @return array{0: RentalJob, 1: Company}
     */
    private function parties(string $email): array
    {
        $provider = Company::query()->create([
            'name' => 'Scope Provider '.uniqid(),
            'account_type' => 'provider',
        ]);
        $contact = User::query()->create([
            'account_type' => 'provider',
            'username' => 'scope_provider_'.uniqid(),
            'email' => $email,
            'password' => 'password',
            'company_id' => $provider->id,
            'role' => 'user',
            'email_verified' => 1,
            'is_company_default_contact' => 1,
        ]);
        UserProfile::query()->create([
            'user_id' => $contact->id,
            'first_name' => 'Scope',
            'last_name' => 'Provider',
            'full_name' => 'Scope Provider',
            'email' => $email,
        ]);
        $provider->default_contact_id = $contact->id;
        $provider->save();

        $renter = User::query()->create([
            'account_type' => 'user',
            'username' => 'scope_renter_'.uniqid(),
            'email' => 'renter.'.uniqid().'@example.com',
            'password' => 'password',
            'role' => 'user',
            'email_verified' => 1,
        ]);
        UserProfile::query()->create([
            'user_id' => $renter->id,
            'first_name' => 'Scope',
            'last_name' => 'Renter',
            'full_name' => 'Scope Renter',
            'email' => $renter->email,
        ]);
        $rental = RentalJob::query()->create([
            'user_id' => $renter->id,
            'name' => 'Scope Rental '.uniqid(),
            'from_date' => Carbon::today()->addDays(10)->toDateString(),
            'to_date' => Carbon::today()->addDays(12)->toDateString(),
            'status' => 'accepted',
        ]);

        return [$rental, $provider];
    }

    private function latestRun(string $command): ScheduledTaskRun
    {
        $run = ScheduledTaskRun::query()->where('command', $command)->orderByDesc('id')->first();
        $this->assertNotNull($run, 'Expected a scheduled task run for '.$command);

        return $run;
    }
}
