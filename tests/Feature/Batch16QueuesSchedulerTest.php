<?php

namespace Tests\Feature;

use App\Jobs\Campaigns\RetryEmailCampaignFailedJob;
use App\Jobs\Campaigns\RetrySmsCampaignFailedJob;
use App\Jobs\Campaigns\SendEmailCampaignRecipientJob;
use App\Jobs\Campaigns\SendSmsCampaignRecipientJob;
use App\Jobs\Campaigns\StartEmailCampaignJob;
use App\Jobs\Campaigns\StartSmsCampaignJob;
use App\Models\Broadcast;
use App\Models\User;
use App\Services\BroadcastDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class Batch16QueuesSchedulerTest extends TestCase
{
    use RefreshDatabase;

    public function test_campaign_jobs_target_only_running_queues(): void
    {
        $running = ['default', 'emails'];
        foreach ([
            new StartEmailCampaignJob(1), new StartSmsCampaignJob(1),
            new RetryEmailCampaignFailedJob(1), new RetrySmsCampaignFailedJob(1),
            new SendEmailCampaignRecipientJob(1, 1), new SendSmsCampaignRecipientJob(1, 1),
        ] as $job) {
            $this->assertContains($job->queue, $running, get_class($job) . ' on unworked queue ' . $job->queue);
        }
        $this->assertSame('emails', (new SendEmailCampaignRecipientJob(1, 1))->queue);
    }

    public function test_queue_age_alert_fires_on_stale_job(): void
    {
        Mail::fake();
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subHour()->timestamp,
            'created_at' => now()->subHour()->timestamp,
        ]);
        $this->assertSame(0, Artisan::call('queue:age-alert'));
        $this->assertStringContainsString('waiting', Artisan::output());
    }

    public function test_broadcast_status_is_queued_not_sent(): void
    {
        Notification::fake();
        User::factory()->create();
        $broadcast = Broadcast::create([
            'subject' => 'Hi', 'message' => 'Body',
            'target_audience' => 'all', 'status' => 'draft',
        ]);
        $result = app(BroadcastDispatcher::class)->dispatch($broadcast);
        $this->assertTrue($result['ok']);
        $broadcast->refresh();
        $this->assertSame('queued', $broadcast->status);
        $this->assertNull($broadcast->sent_at);
        $this->assertSame($result['queued'], $broadcast->meta['queued_count']);
    }

    public function test_schedule_has_queue_age_and_backups(): void
    {
        Artisan::call('schedule:list');
        $out = Artisan::output();
        $this->assertStringContainsString('queue:age-alert', $out);
        $this->assertStringContainsString('backup:run', $out);
    }
}
