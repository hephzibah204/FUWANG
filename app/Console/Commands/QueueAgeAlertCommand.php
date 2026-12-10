<?php

namespace App\Console\Commands;

use App\Models\SystemSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Hourly queue-age alert (P2-17/P2-18, D9).
 *
 * Production runs two workers: default and emails. A job older
 * than the threshold on any queue means a worker is down or a
 * job landed on a queue nobody drains. Admins are emailed once
 * per hour while the condition persists, never once-ever.
 * Failed jobs in the last hour are included so failures are
 * visible and retryable instead of silently dropped.
 */
class QueueAgeAlertCommand extends Command
{
    protected $signature = 'queue:age-alert {--minutes=15 : Age threshold in minutes}';

    protected $description = 'Alert admins when queued jobs are older than the threshold or jobs failed in the last hour';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes)->timestamp;
        $lines = [];

        if (Schema::hasTable('jobs')) {
            $stale = DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as total, MIN(created_at) as oldest')
                ->where('created_at', '<=', $cutoff)
                ->groupBy('queue')
                ->get();
            foreach ($stale as $row) {
                $age = (int) round((now()->timestamp - (int) $row->oldest) / 60);
                $lines[] = "Queue '{$row->queue}': {$row->total} job(s) waiting, oldest {$age} minutes old.";
            }
        }

        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subHour())
                ->count();
            if ($failed > 0) {
                $lines[] = "{$failed} job(s) failed in the last hour. Review and retry them from the failed jobs list.";
            }
        }

        if ($lines === []) {
            $this->info('Queues healthy.');
            return self::SUCCESS;
        }

        $body = "Fuwa.NG queue alert:\n\n" . implode("\n", $lines)
            . "\n\nWorkers expected: default and emails. A stale queue usually means a worker is down or a job was queued where no worker runs.";
        Log::warning('Queue age alert', ['lines' => $lines]);
        $this->warn($body);

        // Re-alert hourly while unresolved; cache only stops
        // duplicate alerts inside the same hour.
        if (!Cache::add('queue-age-alert:' . now()->format('YmdH'), true, 3600)) {
            return self::SUCCESS;
        }

        $recipients = collect();
        if (Schema::hasTable('admins')) {
            $recipients = $recipients->merge(
                DB::table('admins')->where('is_super_admin', 1)->pluck('email')
            );
        }
        $recipients->push((string) SystemSetting::get('agent_support_email', 'support@fuwa.ng'));
        $recipients = $recipients
            ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()->values();

        if ($recipients->isNotEmpty()) {
            try {
                Mail::raw($body, function ($message) use ($recipients) {
                    $message->to($recipients->all())
                        ->subject('Fuwa.NG queue alert: jobs waiting too long');
                });
            } catch (\Throwable $e) {
                Log::error('Queue age alert email failed: ' . $e->getMessage());
                Cache::forget('queue-age-alert:' . now()->format('YmdH'));
            }
        }

        return self::SUCCESS;
    }
}
