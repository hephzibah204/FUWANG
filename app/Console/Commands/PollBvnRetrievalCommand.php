<?php

namespace App\Console\Commands;

use App\Models\BvnRetrievalRequest;
use App\Models\CustomApi;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\VerificationResultService;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PollBvnRetrievalCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bvn:poll-retrievals {--limit=50 : Maximum number of requests to check per run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Poll status of pending BVN retrieval requests from DataVerify and resolve outcomes';

    /**
     * Execute the console command.
     */
    public function handle(WalletService $wallet, VerificationResultService $vaultService): int
    {
        if (!Schema::hasTable('bvn_retrieval_requests')) {
            $this->warn('bvn_retrieval_requests table does not exist. Skipping poll.');
            return Command::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $pending = BvnRetrievalRequest::query()
            ->where('status', 'pending')
            ->orderBy('created_at', 'asc')
            ->limit($limit)
            ->get();

        if ($pending->isEmpty()) {
            $this->info('No pending BVN retrieval requests to process.');
            return Command::SUCCESS;
        }

        $this->info("Found {$pending->count()} pending BVN retrieval requests. Polling DataVerify...");

        $provider = CustomApi::where('service_type', 'bvn_retrieval')->where('status', true)->first()
            ?? CustomApi::where('provider_identifier', 'like', '%dataverify%')->where('status', true)->first();

        $client = new DataVerifyClient($provider);
        $completedCount = 0;
        $refundedCount = 0;
        $pendingCount = 0;

        foreach ($pending as $request) {
            $txToCheck = $request->provider_transaction_id ?: $request->transaction_id;
            // Deadline (P2-16): pending past 72 hours, or no
            // provider transaction id to poll, must not sit
            // forever holding the customer's money.
            $expired = $request->created_at && $request->created_at->lte(now()->subHours(72));
            if (!$txToCheck || $expired) {
                if ($expired || ($request->created_at && $request->created_at->lte(now()->subHours(24)))) {
                    $refund = ($request->user && (float) $request->amount > 0)
                        ? $wallet->failAndRefundDetailed($request->user, (float) $request->amount,
                            'BVN Retrieval Timed Out', (string) $request->transaction_id)
                        : ['ok' => false];
                    if ($refund['ok']) {
                        $request->update(['status' => 'refunded',
                            'failure_reason' => 'Provider did not complete this retrieval in time. Refunded automatically.',
                            'refunded_at' => now()]);
                        $refundedCount++;
                    } else {
                        Log::error("PollBvnRetrieval: deadline refund did not post for request #{$request->id}; left pending.");
                        $pendingCount++;
                    }
                } else {
                    $pendingCount++;
                }
                continue;
            }

            try {
                $statusRes = $client->checkBvnRetrievalStatus($txToCheck);

                if ($statusRes['status'] === 'completed' && !empty($statusRes['bvn'])) {
                    $bvn = (string) $statusRes['bvn'];
                    $request->update([
                        'status' => 'completed',
                        'retrieved_bvn' => $bvn,
                        'completed_at' => now(),
                        'provider_response' => $statusRes['data'] ?? [],
                    ]);

                    if ($request->user) {
                        try {
                            $vaultService->create(
                                $request->user,
                                'bvn_retrieval',
                                $bvn,
                                'DataVerify BVN Retrieval',
                                array_merge((array) ($statusRes['data'] ?? []), [
                                    'phone_number' => $request->phone_number,
                                    'full_name' => $request->full_name,
                                    'dob' => $request->dob,
                                    'bvn' => $bvn,
                                ]),
                                'success',
                                'BVNRET'
                            );
                        } catch (\Throwable $ve) {
                            Log::warning('PollBvnRetrieval: failed creating vault record: ' . $ve->getMessage());
                        }
                    }

                    $completedCount++;
                    $this->info("Request #{$request->id} completed.");
                    Log::info("PollBvnRetrieval: request #{$request->id} completed successfully.");
                } elseif ($statusRes['status'] === 'not_found' || !empty($statusRes['refund'])) {
                    // Only stamp refunded after a verified credit.
                    // Failure stays pending for the next poll and
                    // alerts admins through the wallet service.
                    $refund = ($request->user && (float) $request->amount > 0)
                        ? $wallet->failAndRefundDetailed(
                            $request->user,
                            (float) $request->amount,
                            'BVN Retrieval Not Found',
                            (string) $request->transaction_id
                        )
                        : ['ok' => false];

                    if (!$refund['ok']) {
                        $request->update([
                            'failure_reason' => $statusRes['message'] ?? 'BVN record not found for this phone and name.',
                            'provider_response' => $statusRes['data'] ?? [],
                        ]);
                        $pendingCount++;
                        $this->error("Request #{$request->id} not found but refund did not post. Left pending for retry.");
                        Log::error("PollBvnRetrieval: refund did not post for request #{$request->id}; left pending.");
                        continue;
                    }

                    $request->update([
                        'status' => 'refunded',
                        'failure_reason' => $statusRes['message'] ?? 'BVN record not found for this phone and name.',
                        'refunded_at' => now(),
                        'provider_response' => $statusRes['data'] ?? [],
                    ]);

                    $refundedCount++;
                    $this->warn("Request #{$request->id} not found. Auto-refunded.");
                    Log::info("PollBvnRetrieval: request #{$request->id} refunded (not found).");
                } else {
                    $pendingCount++;
                }
            } catch (\Throwable $e) {
                Log::warning("PollBvnRetrieval: error checking request #{$request->id}: " . $e->getMessage());
            }
        }

        $this->info("Poll completed: {$completedCount} completed, {$refundedCount} refunded, {$pendingCount} still pending.");
        return Command::SUCCESS;
    }
}
