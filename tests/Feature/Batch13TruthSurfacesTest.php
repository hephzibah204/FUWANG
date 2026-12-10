<?php

namespace Tests\Feature;

use App\Mail\WalletRefundMail;
use App\Mail\WalletTransactionMail;
use App\Models\Broadcast;
use App\Models\EnrollmentAgent;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Webinar;
use App\Models\WebinarRegistration;
use App\Notifications\GeneralBroadcast;
use App\Services\BroadcastDispatcher;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batch 13 truth surfaces: P1-30, P1-31, P1-34, P1-44, P1-45, D12.
 * Copy must only claim what the state proves.
 */
class Batch13TruthSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private function viewText(string $relative): string
    {
        return file_get_contents(base_path($relative));
    }

    #[Test]
    public function invented_marketing_claims_are_absent_from_views(): void
    {
        $claims = [
            '50K+', '99.9%', '10,000+ Businesses', 'NIMC Accredited',
            'Chioma Adeyemi', 'Yusuf Ibrahim', 'Amaka Okafor',
            'Tunde A.', 'Fatima O.', 'Chukwuemeka E.',
            '250+', 'Active Enrollment Agents', 'Gateway Availability',
            'credit automatically within seconds', 'instant crediting',
            'Refund guarantee', '₦2.4M', 'Projected Revenue',
            'All Systems Operational', 'Sub-second',
        ];

        $files = [
            'resources/views/auth/login.blade.php',
            'resources/views/welcome.blade.php',
            'resources/views/marketing/home.blade.php',
            'resources/views/agent/landing.blade.php',
            'resources/views/agent/register.blade.php',
            'resources/views/public/logistics/index.blade.php',
            'resources/views/dashboard.blade.php',
            'resources/views/services/invoicing.blade.php',
            'resources/views/emails/agent/claim_verification.blade.php',
            'resources/views/emails/agent/claim_verification_text.blade.php',
            'public/help.html',
        ];

        foreach ($files as $file) {
            $text = $this->viewText($file);
            foreach ($claims as $claim) {
                $this->assertStringNotContainsString($claim, $text, "{$claim} still in {$file}");
            }
        }
    }

    #[Test]
    public function false_success_copy_is_gone(): void
    {
        $this->assertStringNotContainsString('Invoice Sent!', $this->viewText('resources/views/services/invoicing.blade.php'));
        $this->assertStringContainsString('Invoice Created', $this->viewText('resources/views/services/invoicing.blade.php'));
        $this->assertStringNotContainsString('team has been notified', $this->viewText('resources/views/errors/500.blade.php'));
        $this->assertStringNotContainsString('team has been notified', $this->viewText('app/Exceptions/ServerException.php'));
        $this->assertStringNotContainsString('transferred to a human agent', $this->viewText('app/Http/Controllers/Api/ChatbotController.php'));
        $this->assertStringNotContainsString('We sent a verification link', $this->viewText('resources/views/auth/verify-email.blade.php'));
        $this->assertStringNotContainsString('We sent confirmation details', $this->viewText('resources/views/public/webinars/show.blade.php'));
        $this->assertStringNotContainsString('activates your agent account', $this->viewText('app/Http/Controllers/Agent/AgentOnboardingController.php'));
        $this->assertStringContainsString('Fee Waived', $this->viewText('resources/views/agent/onboarding/index.blade.php'));
    }

    private function renderWalletMail(string $status, float $delta): string
    {
        $user = User::factory()->create();
        $tx = new Transaction([
            'user_email' => $user->email,
            'order_type' => 'Test Service',
            'balance_before' => 1000,
            'balance_after' => 1000 + $delta,
            'transaction_id' => 'TX-TEST-1',
            'status' => $status,
        ]);
        $tx->created_at = now();

        return view('emails.wallet-transaction', [
            'user' => $user, 'tx' => $tx, 'amountDelta' => $delta,
        ])->render();
    }

    #[Test]
    public function wallet_email_past_tense_only_when_money_moved(): void
    {
        $this->assertStringContainsString('has been', $this->renderWalletMail('success', -500));
        $this->assertStringContainsString('debited', $this->renderWalletMail('success', -500));
        $this->assertStringContainsString('credited', $this->renderWalletMail('refunded', 500));

        foreach (['failed', 'cancelled'] as $status) {
            $html = $this->renderWalletMail($status, -500);
            $this->assertStringNotContainsString('has been', $html, $status);
            $this->assertStringNotContainsString('debited', $html, $status);
            $this->assertStringContainsString('did not complete', $html, $status);
        }

        $zero = $this->renderWalletMail('success', 0);
        $this->assertStringContainsString('No money moved', $zero);
        $this->assertStringNotContainsString('has been', $zero);
    }

    #[Test]
    public function refund_sends_one_notice_not_three(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $wallet = app(WalletService::class);

        $wallet->credit($user, 1000, 'Wallet Funding', 'FUND-B13-1');
        $debit = $wallet->debit($user, 400, 'Test Service');
        $this->assertTrue($debit['ok']);

        $this->assertTrue($wallet->failAndRefund($user, 400, 'Test Service', $debit['txId']));

        // One dedicated refund notice. The only wallet-transaction
        // mail is the original funding credit.
        $this->assertSame(1, Mail::queued(WalletRefundMail::class)->count());
        $this->assertSame(1, Mail::queued(WalletTransactionMail::class)->count());
    }

    private function makeAgent(string $state, string $status = 'approved'): EnrollmentAgent
    {
        $user = User::factory()->create();

        return EnrollmentAgent::create([
            'user_id' => $user->id,
            'full_name' => 'Agent ' . $user->id,
            'phone_number' => '080' . random_int(10000000, 99999999),
            'residential_address' => 'Sample 1',
            'office_address' => 'Sample 1',
            'bvn' => '12345678901',
            'nin' => '12345678901',
            'state' => $state,
            'status' => $status,
        ]);
    }

    private function makeBroadcast(array $overrides): Broadcast
    {
        return Broadcast::create(array_merge([
            'subject' => 'Notice ' . uniqid(),
            'message' => 'Hello agents.',
            'target_audience' => 'enrollment_agents',
            'status' => 'sent',
            'sent_at' => now(),
        ], $overrides));
    }

    #[Test]
    public function draft_scheduled_and_targeted_broadcasts_are_invisible_to_other_agents(): void
    {
        $lagos = $this->makeAgent('Lagos');
        $kano = $this->makeAgent('Kano');

        $draft = $this->makeBroadcast(['status' => 'draft', 'sent_at' => null]);
        $future = $this->makeBroadcast([
            'status' => 'scheduled', 'sent_at' => null,
            'scheduled_at' => now()->addDay(),
        ]);
        $lagosOnly = $this->makeBroadcast(['meta' => ['target_status' => 'all', 'target_state' => 'Lagos']]);
        $suspendedOnly = $this->makeBroadcast(['meta' => ['target_status' => 'suspended', 'target_state' => 'all']]);
        $directToKano = $this->makeBroadcast(['meta' => ['direct_agent_id' => $kano->id, 'target_status' => 'direct']]);
        $everyone = $this->makeBroadcast(['meta' => ['target_status' => 'all', 'target_state' => 'all']]);

        $lagosIds = Broadcast::visibleToAgent($lagos, 20)->pluck('id')->all();
        $this->assertContains($lagosOnly->id, $lagosIds);
        $this->assertContains($everyone->id, $lagosIds);
        $this->assertNotContains($draft->id, $lagosIds);
        $this->assertNotContains($future->id, $lagosIds);
        $this->assertNotContains($suspendedOnly->id, $lagosIds);
        $this->assertNotContains($directToKano->id, $lagosIds);

        $kanoIds = Broadcast::visibleToAgent($kano, 20)->pluck('id')->all();
        $this->assertContains($directToKano->id, $kanoIds);
        $this->assertContains($everyone->id, $kanoIds);
        $this->assertNotContains($lagosOnly->id, $kanoIds);
        $this->assertNotContains($draft->id, $kanoIds);
    }

    #[Test]
    public function scheduled_broadcast_dispatches_when_due_and_never_twice(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $broadcast = $this->makeBroadcast([
            'target_audience' => 'all',
            'status' => 'scheduled',
            'sent_at' => null,
            'scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('broadcasts:dispatch-due')->assertExitCode(0);

        $broadcast->refresh();
        // Queued is not sent (Batch 16): delivery is only known
        // when the queued notifications run.
        $this->assertSame('queued', $broadcast->status);
        $this->assertNull($broadcast->sent_at);
        Notification::assertSentTo($user, GeneralBroadcast::class);

        // Retry must not queue a second copy.
        $result = app(BroadcastDispatcher::class)->dispatch($broadcast);
        $this->assertFalse($result['ok']);
        Notification::assertSentToTimes($user, GeneralBroadcast::class, 1);
    }

    private function makeWebinar(float $price): Webinar
    {
        return Webinar::create([
            'title' => 'Batch 13 Webinar ' . uniqid(),
            'presenter_name' => 'Presenter',
            'scheduled_at' => now()->addDay(),
            'status' => 'upcoming',
            'price' => $price,
        ]);
    }

    #[Test]
    public function webinar_registration_failure_does_not_charge_the_wallet(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        app(WalletService::class)->credit($user, 5000, 'Wallet Funding', 'FUND-B13-WEB');
        $webinar = $this->makeWebinar(1000);

        WebinarRegistration::creating(function () {
            throw new \RuntimeException('forced insert failure');
        });

        $this->actingAs($user)
            ->post(route('webinars.register', $webinar->slug), [
                'full_name' => 'Test Person',
                'email' => $user->email,
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, WebinarRegistration::count());
        $balance = (float) \App\Models\AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertSame(5000.0, $balance, 'failed registration must not keep the debit');
    }

    #[Test]
    public function webinar_success_queues_confirmation_and_says_so(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        app(WalletService::class)->credit($user, 5000, 'Wallet Funding', 'FUND-B13-WEB2');
        $webinar = $this->makeWebinar(1000);

        $response = $this->actingAs($user)
            ->post(route('webinars.register', $webinar->slug), [
                'full_name' => 'Test Person',
                'email' => $user->email,
            ]);

        $response->assertSessionHas('success');
        $this->assertStringContainsString('confirmation email is on its way', session('success'));
        $this->assertSame(1, WebinarRegistration::count());
        $balance = (float) \App\Models\AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertSame(4000.0, $balance);
        Mail::assertQueued(\App\Mail\WebinarRegistrationConfirmation::class);
    }
}
