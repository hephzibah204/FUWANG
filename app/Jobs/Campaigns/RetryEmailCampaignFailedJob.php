<?php

namespace App\Jobs\Campaigns;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Throwable;

class RetryEmailCampaignFailedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $campaignId)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $campaign = EmailCampaign::find($this->campaignId);
        if (!$campaign) {
            return;
        }
        $claimed = EmailCampaign::query()->whereKey($campaign->id)
            ->whereNotIn('status', ['queued', 'sending'])
            ->update(['status' => 'sending']);
        if ($claimed === 0) {
            return;
        }

        EmailCampaignRecipient::query()
            ->where('email_campaign_id', $campaign->id)
            ->where('status', 'failed')
            ->update(['status' => 'pending', 'updated_at' => now()]);

        $pendingCount = EmailCampaignRecipient::query()
            ->where('email_campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->count();

        if ($pendingCount <= 0) {
            $campaign->update(['status' => 'failed']);
            return;
        }


        $jobs = [];
        EmailCampaignRecipient::query()->where('email_campaign_id', $campaign->id)->where('status', 'pending')
            ->orderBy('id')->chunkById(500, function ($recipients) use (&$jobs, $campaign) {
                foreach ($recipients as $r) {
                    $jobs[] = new SendEmailCampaignRecipientJob($campaign->id, $r->id);
                }
            });
        $campaignId = $campaign->id;
        $batch = Bus::batch($jobs)
            ->name('EmailCampaign Retry #' . $campaignId)
            ->onQueue('emails')
            ->allowFailures()
            ->finally(function (Batch $b) use ($campaignId) {
                $delivered = EmailCampaignRecipient::query()->where('email_campaign_id', $campaignId)->where('status', 'sent')->count();
                $failed = EmailCampaignRecipient::query()->where('email_campaign_id', $campaignId)->where('status', 'failed')->count();
                $total = EmailCampaignRecipient::query()->where('email_campaign_id', $campaignId)->count();
                $allSent = $total > 0 && $delivered === $total && $failed === 0;
                EmailCampaign::where('id', $campaignId)->update([
                    'status' => $allSent ? 'sent' : 'failed',
                    'recipient_count' => $total,
                    'delivered_count' => $delivered,
                    'failed_count' => $failed,
                    'sent_at' => $allSent ? now() : null,
                ]);
            })
            ->dispatch();
        $campaign->update(['batch_id' => $batch->id]);
    }

    public function failed(?Throwable $e): void
    {
        EmailCampaign::query()->whereKey($this->campaignId)
            ->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'failed']);
    }
}
