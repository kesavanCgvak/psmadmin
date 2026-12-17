<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyReferral;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\AdminDashboardService;
use App\Services\ReferralService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReferralAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    private AdminDashboardService $dashboard;

    private ReferralService $referrals;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-06-30 12:00:00', 'UTC'));
        $this->dashboard = app(AdminDashboardService::class);
        $this->referrals = app(ReferralService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_counts_registered_referrals_without_counting_unused_links(): void
    {
        $this->referrals->getOrCreateActiveLink($this->createCompany('Unused Link Co', 'Unused', 'Link', 'unused-link@example.com')[1]);

        $northstar = $this->createCompany('Northstar Lighting', 'Jane', 'Referrer', 'jane.referrer@example.com');
        $south = $this->createCompany('South Audio', 'Alex', 'South', 'alex.south@example.com');
        $percent = $this->createCompany('Percent Referrer Co', 'Pat', 'Percent', 'pat.percent@example.com');

        $bright = $this->createCompany('Bright Stage', 'Sam', 'Referred', 'sam.referred@example.com');
        $other = $this->createCompany('Other Co', 'Olivia', 'Other', 'olivia.other@example.com');
        $third = $this->createCompany('Third Co', 'Taylor', 'Third', 'taylor.third@example.com');
        $power = $this->createCompany('100% Power', 'Power', 'User', 'power.user@example.com');
        $may = $this->createCompany('May Co', 'May', 'User', 'may.user@example.com');

        $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($northstar[1])->referral_code,
                $bright[1]
            ),
            '2026-06-20 15:00:00',
            '2026-06-19 09:00:00',
            $bright[1]
        );
        $cancelled = $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($northstar[1])->referral_code,
                $other[1]
            ),
            '2026-06-18 15:00:00',
            '2026-06-18 09:00:00',
            $other[1]
        );
        $cancelled->status = CompanyReferral::STATUS_CANCELLED;
        $cancelled->save();

        $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($south[1])->referral_code,
                $third[1]
            ),
            '2026-06-12 15:00:00',
            '2026-06-12 09:00:00',
            $third[1]
        );
        $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($percent[1])->referral_code,
                $power[1]
            ),
            '2026-06-05 15:00:00',
            '2026-06-05 09:00:00',
            $power[1]
        );
        $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($northstar[1])->referral_code,
                $may[1]
            ),
            '2026-05-15 15:00:00',
            '2026-05-15 09:00:00',
            $may[1]
        );
        $archive = $this->createCompany('Archive Lighting', 'Ari', 'Archive', 'ari.archive@example.com');
        $archiveReferred = $this->createCompany('Archive Client', 'Casey', 'Client', 'casey.client@example.com');
        $this->stampReferral(
            $this->referrals->createReferralForRegistration(
                $this->referrals->getOrCreateActiveLink($archive[1])->referral_code,
                $archiveReferred[1]
            ),
            '2026-05-10 15:00:00',
            '2026-05-10 09:00:00',
            $archiveReferred[1]
        );

        $june = $this->dashboard->referralAnalytics('this_month');
        $this->assertEqualsCanonicalizing(
            ['Archive Lighting', 'Northstar Lighting', 'Percent Referrer Co', 'South Audio'],
            collect($june['companies'])->pluck('name')->all()
        );

        $this->assertFalse($june['tracks_pending']);
        $this->assertSame(4, $june['kpis']['total']);
        $this->assertSame(3, $june['kpis']['successful']);
        $this->assertSame(3, $june['kpis']['referrers']);
        $this->assertSame(75.0, $june['kpis']['conversion']);
        $this->assertSame(4, array_sum($june['chart']['created']));
        $this->assertSame(3, array_sum($june['chart']['successful']));
        $this->assertFalse($june['chart']['empty']);

        $names = $june['history']->getCollection()->pluck('referred_company')->all();
        $this->assertSame(['Bright Stage', 'Other Co', 'Third Co', '100% Power'], $names);
        $this->assertSame('Jane Referrer', $june['history']->first()['referrer_name']);
        $this->assertSame('Northstar Lighting', $june['history']->first()['referrer_company']);
        $this->assertSame('Sam Referred', $june['history']->first()['referred_name']);
        $this->assertSame('sam.referred@example.com', $june['history']->first()['referred_email']);
        $this->assertSame('Jun 20, 2026', $june['history']->first()['referral_date']);
        $this->assertSame('Jun 19, 2026', $june['history']->first()['registration_date']);
        $this->assertSame('Registered', $june['history']->first()['status_label']);

        $this->assertSame('Northstar Lighting', $june['top'][0]['company_name']);
        $this->assertSame('Jane Referrer', $june['top'][0]['referrer_name']);
        $this->assertSame(2, $june['top'][0]['total']);
        $this->assertSame(1, $june['top'][0]['successful']);
        $this->assertSame(50.0, $june['top'][0]['conversion']);
        $this->assertNotNull($june['top'][0]['company_url']);
        $this->assertNotNull($june['top'][0]['referrer_url']);
        $this->assertSame(['South Audio', 'Percent Referrer Co'], [
            $june['top'][1]['company_name'],
            $june['top'][2]['company_name'],
        ]);

        $mayAnalytics = $this->dashboard->referralAnalytics('last_month');
        $this->assertSame(2, $mayAnalytics['kpis']['total']);
        $this->assertSame(2, $mayAnalytics['kpis']['successful']);
        $this->assertSame('May Co', $mayAnalytics['history']->first()['referred_company']);

        $searched = $this->dashboard->referralAnalytics('this_month', ['q' => 'sam.referred@example.com']);
        $this->assertSame(4, $searched['kpis']['total']);
        $this->assertSame(1, $searched['history']->total());
        $this->assertSame('Bright Stage', $searched['history']->first()['referred_company']);

        $byReferrer = $this->dashboard->referralAnalytics('this_month', ['q' => 'Jane Referrer']);
        $this->assertSame(2, $byReferrer['history']->total());
        $this->assertSame(4, $byReferrer['kpis']['total']);

        $literalPercent = $this->dashboard->referralAnalytics('this_month', ['q' => '%']);
        $this->assertSame(1, $literalPercent['history']->total());
        $this->assertSame('100% Power', $literalPercent['history']->first()['referred_company']);

        $cancelledOnly = $this->dashboard->referralAnalytics('this_month', ['status' => CompanyReferral::STATUS_CANCELLED]);
        $this->assertSame(1, $cancelledOnly['history']->total());
        $this->assertSame('Cancelled', $cancelledOnly['history']->first()['status_label']);
        $this->assertSame(3, $cancelledOnly['kpis']['successful']);

        $byCompany = $this->dashboard->referralAnalytics('this_month', ['company' => $south[1]->id]);
        $this->assertSame(1, $byCompany['history']->total());
        $this->assertSame('Third Co', $byCompany['history']->first()['referred_company']);

        $ignored = $this->dashboard->referralAnalytics('this_month', [
            'status' => 'pending',
            'company' => 999999,
            'q' => ['not-a-string'],
            'page' => 'nope',
        ]);
        $this->assertSame('', $ignored['filters']['status']);
        $this->assertNull($ignored['filters']['company']);
        $this->assertSame('', $ignored['filters']['q']);
        $this->assertSame(4, $ignored['history']->total());

        $bright[1]->default_contact_id = null;
        $bright[1]->save();
        $orphan = CompanyReferral::query()->where('referred_company_id', $bright[1]->id)->first();
        $orphan->referrer_user_id = null;
        $orphan->save();

        $missing = $this->dashboard->referralAnalytics('this_month');
        $row = $missing['history']->getCollection()->firstWhere('referred_company', 'Bright Stage');
        $this->assertNull($row['referrer_name']);
        $this->assertNull($row['referred_name']);
        $this->assertNull($row['referred_email']);
        $this->assertSame('Northstar Lighting', $row['referrer_company']);

        $html = view('dashboard.referrals', [
            'referrals' => $june,
            'range' => 'this_month',
        ])->render();

        $this->assertStringContainsString('Referral analytics', $html);
        $this->assertStringContainsString('Top referrers', $html);
        $this->assertStringContainsString('sam.referred@example.com', $html);
        $this->assertStringContainsString('Jane Referrer', $html);
        $this->assertStringContainsString('Bright Stage', $html);
        $this->assertStringNotContainsString('Pending referrals', $html);
    }

    public function test_history_is_paginated_with_the_newest_referral_first(): void
    {
        [$referrerUser, $referrer] = $this->createCompany('Paging Referrer', 'Page', 'Owner', 'page.owner@example.com');
        $link = $this->referrals->getOrCreateActiveLink($referrer);

        for ($i = 1; $i <= 16; $i++) {
            $referred = $this->createCompany('Paged Co '.$i, 'Person', (string) $i, 'paged'.$i.'@example.com');
            $this->stampReferral(
                $this->referrals->createReferralForRegistration($link->referral_code, $referred[1]),
                sprintf('2026-06-%02d 10:00:00', $i),
                sprintf('2026-06-%02d 09:00:00', $i),
                $referred[1]
            );
        }

        $page = $this->dashboard->referralAnalytics('this_month');
        $this->assertSame(16, $page['kpis']['total']);
        $this->assertSame(16, $page['kpis']['successful']);
        $this->assertSame(1, $page['kpis']['referrers']);
        $this->assertSame(100.0, $page['kpis']['conversion']);
        $this->assertCount(15, $page['history']->items());
        $this->assertSame('Paged Co 16', $page['history']->first()['referred_company']);
        $this->assertSame('Page Owner', $page['history']->first()['referrer_name']);
        $this->assertTrue($page['history']->hasPages());

        $second = $this->dashboard->referralAnalytics('this_month', ['page' => 2]);
        $this->assertCount(1, $second['history']->items());
        $this->assertSame('Paged Co 1', $second['history']->first()['referred_company']);
        $this->assertNotNull($referrerUser->id);
    }

    public function test_empty_period_does_not_invent_referral_counts(): void
    {
        $analytics = $this->dashboard->referralAnalytics('this_month');

        $this->assertSame(0, $analytics['kpis']['total']);
        $this->assertSame(0, $analytics['kpis']['successful']);
        $this->assertSame(0, $analytics['kpis']['referrers']);
        $this->assertNull($analytics['kpis']['conversion']);
        $this->assertSame([], $analytics['top']);
        $this->assertTrue($analytics['chart']['empty']);
        $this->assertSame(0, $analytics['history']->total());

        $html = view('dashboard.referrals', [
            'referrals' => $analytics,
            'range' => 'this_month',
        ])->render();

        $this->assertStringContainsString('No referrals in this period.', $html);
        $this->assertStringContainsString('No referrers in this period.', $html);
    }

    public function test_referral_details_are_limited_to_admins(): void
    {
        $referred = $this->createCompany('Hidden Co', 'Hidden', 'Person', 'hidden.person@example.com');
        [, $referrer] = $this->createCompany('Hidden Referrer', 'Hidden', 'Referrer', 'hidden.referrer@example.com');
        $this->referrals->createReferralForRegistration(
            $this->referrals->getOrCreateActiveLink($referrer)->referral_code,
            $referred[1]
        );

        $guest = $this->get(route('dashboard'));
        $guest->assertRedirect(route('login'));
        $guest->assertDontSee('hidden.person@example.com');

        $user = User::create([
            'account_type' => 'provider',
            'username' => 'member_'.uniqid(),
            'email' => 'member-'.uniqid().'@example.com',
            'password' => Hash::make('password'),
            'role' => 'user',
            'is_admin' => 0,
            'email_verified' => true,
            'email_verified_at' => now(),
        ]);

        $denied = $this->actingAs($user)->get(route('dashboard'));
        $denied->assertForbidden();
        $denied->assertDontSee('hidden.person@example.com');
    }

    public function test_admin_dashboard_renders_referral_analytics_inside_the_existing_page(): void
    {
        $referred = $this->createCompany('Visible Co', 'Visible', 'Person', 'visible.person@example.com');
        [, $referrer] = $this->createCompany('Visible Referrer', 'Visible', 'Referrer', 'visible.referrer@example.com');
        $this->referrals->createReferralForRegistration(
            $this->referrals->getOrCreateActiveLink($referrer)->referral_code,
            $referred[1]
        );

        $admin = User::create([
            'account_type' => 'provider',
            'username' => 'admin_'.uniqid(),
            'email' => 'admin-'.uniqid().'@example.com',
            'password' => Hash::make('password'),
            'role' => 'super_admin',
            'is_admin' => 1,
            'email_verified' => true,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', ['range' => 'this_month']));

        $response->assertOk();
        $response->assertSee('Referral analytics');
        $response->assertSee('Top referrers');
        $response->assertSee('visible.person@example.com');
        $response->assertSee('Visible Referrer');
        $response->assertSee('Visible Co');
        $response->assertSee('Subscription analytics');
        $response->assertSee('Marketplace performance');
        $response->assertSee('Top performing equipment');
        $response->assertSee('User and company analytics');
        $response->assertSee('Recent platform activity');
        $response->assertSee('Integration health');
        $response->assertSee('in this period registered', false);
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function createCompany(string $companyName, string $first, string $last, string $email): array
    {
        $company = Company::create([
            'name' => $companyName,
            'account_type' => 'provider',
            'subscription_mode' => 'free',
        ]);

        $user = User::create([
            'account_type' => 'provider',
            'username' => 'user_'.uniqid(),
            'email' => uniqid('u_', true).'@example.com',
            'password' => Hash::make('password'),
            'company_id' => $company->id,
            'is_admin' => 1,
            'is_company_default_contact' => 1,
            'role' => 'admin',
            'email_verified' => true,
            'email_verified_at' => now(),
        ]);

        UserProfile::create([
            'user_id' => $user->id,
            'first_name' => $first,
            'last_name' => $last,
            'full_name' => trim($first.' '.$last),
            'email' => $email,
        ]);

        $company->default_contact_id = $user->id;
        $company->save();

        return [$user, $company->fresh()];
    }

    private function stampReferral(CompanyReferral $referral, string $referralAt, string $registeredAt, Company $referred): CompanyReferral
    {
        $referral->forceFill([
            'created_at' => Carbon::parse($referralAt, 'UTC'),
            'updated_at' => Carbon::parse($referralAt, 'UTC'),
        ])->save();

        $referred->forceFill([
            'created_at' => Carbon::parse($registeredAt, 'UTC'),
            'updated_at' => Carbon::parse($registeredAt, 'UTC'),
        ])->save();

        return $referral->fresh();
    }
}
