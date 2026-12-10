<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\SystemSetting;
use App\Models\User;
use App\Notifications\GeneralBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Dispatches a broadcast exactly once (P1-44).
 *
 * The broadcast is claimed with an atomic status transition before
 * anything is queued, so a retry, a double click or the scheduler
 * racing an admin can never queue a second copy. If queueing fails
 * part-way the broadcast is marked failed with the count that was
 * queued; it is not silently re-sent, because the queued part
 * cannot be recalled.
 *
 * Counts are queued recipients, never "delivered": delivery is only
 * known when the queued notification actually runs.
 */
class BroadcastDispatcher
{
    /** @return array{ok: bool, queued: int, message: string} */
    public function dispatch(Broadcast $broadcast): array
    {
        $claimed = Broadcast::query()
            ->whereKey($broadcast->id)
            ->whereIn('status', ['draft', 'scheduled'])
            ->update(['status' => 'sending']);

        if ($claimed === 0) {
            return ['ok' => false, 'queued' => 0,
                'message' => 'This broadcast has already been dispatched or is being dispatched. It will not be sent again.'];
        }

        $broadcast->refresh();
        $queued = 0;

        try {
            $this->audienceQuery($broadcast)->chunkById(100, function ($users) use ($broadcast, &$queued) {
                Notification::send($users, new GeneralBroadcast($broadcast));
                $queued += $users->count();
            });
        } catch (\Throwable $e) {
            Log::error('Broadcast dispatch failed part-way', [
                'broadcast_id' => $broadcast->id,
                'queued_before_failure' => $queued,
                'error' => $e->getMessage(),
            ]);
            $broadcast->update([
                'status' => 'failed',
                'meta' => array_merge($broadcast->meta ?? [], [
                    'recipient_count' => $queued,
                    'queued_count' => $queued,
                    'dispatch_error' => 'Queueing failed part-way. The queued part cannot be recalled, so this broadcast will not be re-sent. Create a new broadcast for anyone who missed it.',
                ]),
            ]);

            return ['ok' => false, 'queued' => $queued,
                'message' => "Broadcast queueing failed after {$queued} recipient(s). It has been marked failed and will not be re-sent, to avoid duplicates."];
        }

        // Queued is not sent. Delivery happens when the queued
        // notifications run; sent_at stays null until then and
        // no code may claim delivery from queueing alone.
        $broadcast->update([
            'status' => 'queued',
            'sent_at' => null,
            'meta' => array_merge($broadcast->meta ?? [], [
                'recipient_count' => $queued,
                'queued_count' => $queued,
                'queued_at' => now()->toIso8601String(),
            ]),
        ]);

        return ['ok' => true, 'queued' => $queued,
            'message' => "Broadcast queued for {$queued} recipient(s)."];
    }

    /** Dispatch every scheduled broadcast whose time has come. */
    public function dispatchDue(): int
    {
        $due = Broadcast::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->get();

        $dispatched = 0;
        foreach ($due as $broadcast) {
            if ($this->dispatch($broadcast)['ok']) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    private function audienceQuery(Broadcast $broadcast)
    {
        $query = User::query();

        switch ($broadcast->target_audience) {
            case 'enrollment_agents':
                $query->whereHas('enrollmentAgent', function ($q) {
                    $q->where('status', 'approved');
                });
                break;
            case 'active':
                $query->where('updated_at', '>=', now()->subDays(30));
                break;
            case 'inactive':
                $query->where('updated_at', '<', now()->subDays(30));
                break;
            case 'vip':
                // VIP = paid license holder OR total successful wallet
                // funding reaching the broadcast_vip_min_funding
                // setting. Integer binding matters under SQLite.
                $threshold = (int) round((float) SystemSetting::get('broadcast_vip_min_funding', 50000));
                $bigFunderEmails = DB::table('fundings')
                    ->select('email')
                    ->groupBy('email')
                    ->havingRaw('SUM(amount) >= ?', [$threshold])
                    ->pluck('email');
                $query->where(function ($q) use ($bigFunderEmails) {
                    $q->whereHas('enrollmentAgent', function ($a) {
                        $a->where('license_status', 'paid');
                    })->orWhereIn('email', $bigFunderEmails);
                });
                break;
            case 'all':
            default:
                break;
        }

        return $query;
    }
}
