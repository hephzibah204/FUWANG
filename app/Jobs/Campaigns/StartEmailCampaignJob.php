<?php

namespace App\Jobs\Campaigns;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\User;
use App\Services\UserTargeting\UserSegment;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Throwable;

class StartEmailCampaignJob implements ShouldQueue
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

        // Claim the campaign once. A second start (double click,
        // job retry after queueing) must not delete recipients or
        // queue a second copy of every email.
        $claimed = EmailCampaign::query()
            ->whereKey($campaign->id)
            ->whereIn('status', ['draft', 'failed', 'queued'])
            ->update([
                'status' => 'sending',
                'recipient_count' => 0,
                'delivered_count' => 0,
                'failed_count' => 0,
                'sent_at' => null,
            ]);
        if ($claimed === 0) {
            return;
        }
        $campaign->refresh();

        EmailCampaignRecipient::query()->where('email_campaign_id', $campaign->id)->delete();

        $users = $this->buildAudienceQuery($campaign)->whereNotNull('email');

        $users->select(['id', 'email'])->chunkById(1000, function ($chunk) use ($campaign) {
            $rows = [];
            foreach ($chunk as $u) {
                $rows[] = [
                    'email_campaign_id' => $campaign->id,
                    'user_id' => $u->id,
                    'email' => $u->email,
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            if (!empty($rows)) {
                EmailCampaignRecipient::query()->insertOrIgnore($rows);
            }
        });

        // Recipient count is the rows that actually exist, not the
        // rows we attempted to insert.
        $recipientCount = EmailCampaignRecipient::query()
            ->where('email_campaign_id', $campaign->id)
            ->count();
        $campaign->update(['recipient_count' => $recipientCount]);

        if ($recipientCount === 0) {
            // Nothing was sent to anyone. That is a failure to
            // report, not a sent campaign.
            $campaign->update(['status' => 'failed', 'sent_at' => null]);
            return;
        }

        // Build every recipient job before dispatching the batch,
        // so an empty batch can never complete and mark the
        // campaign sent before the sends are even queued.
        $jobs = [];
        EmailCampaignRecipient::query()
            ->where('email_campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->chunkById(500, function ($recipients) use (&$jobs, $campaign) {
                foreach ($recipients as $r) {
                    $jobs[] = new SendEmailCampaignRecipientJob($campaign->id, $r->id);
                }
            });

        $campaignId = $campaign->id;
        $batch = Bus::batch($jobs)
            ->name('Email Campaign #' . $campaignId)
            ->onQueue('emails')
            ->allowFailures()
            ->finally(function (Batch $b) use ($campaignId) {
                // The batch has drained. Counts and status come
                // from the recipient rows the send jobs actually
                // updated, never from the recipient total (P1-33).
                // "Sent" requires every recipient proven sent; any
                // failure leaves the campaign failed with the true
                // delivered/failed counts beside it, so the admin
                // can retry the failed recipients.
                $delivered = EmailCampaignRecipient::query()
                    ->where('email_campaign_id', $campaignId)
                    ->where('status', 'sent')
                    ->count();
                $failed = EmailCampaignRecipient::query()
                    ->where('email_campaign_id', $campaignId)
                    ->where('status', 'failed')
                    ->count();
                $total = EmailCampaignRecipient::query()
                    ->where('email_campaign_id', $campaignId)
                    ->count();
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

    private function buildAudienceQuery(EmailCampaign $campaign): Builder
    {
        $users = User::query();

        if ($campaign->audience_type === 'emails') {
            $users->whereIn('email', $campaign->audience ?? []);
        } elseif ($campaign->audience_type === 'user_ids') {
            $ids = array_map('intval', $campaign->audience ?? []);
            $users->whereIn('id', $ids);
        } elseif ($campaign->audience_type === 'segment' && is_array($campaign->audience)) {
            UserSegment::apply($users, $campaign->audience);
        }

        return $users;
    }
}

