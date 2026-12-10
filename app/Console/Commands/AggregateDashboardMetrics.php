<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\Ticket;
use App\Models\FeatureToggle;
use App\Models\CustomApi;
use App\Models\NotaryRequest;
use App\Models\LogisticsRequest;
use App\Models\ServiceInvoice;
use App\Models\Transaction;
use App\Models\VerificationResult;
use App\Models\SystemMetric;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class AggregateDashboardMetrics extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:aggregate-metrics';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Aggregate heavy dashboard metrics to reduce database load on admin page';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting metric aggregation...');

        $todayStart = \App\Services\Admin\RevenueService::lagosDayStartUtc();
        $revenue = app(\App\Services\Admin\RevenueService::class);
        
        $metrics = [
            'totalUsers' => User::count(),
            'onlineUsers' => User::where('online_status', 'online')->count(),
            'newUsersToday' => User::where('created_at', '>=', $todayStart)->count(),
            
            'totalRevenue' => $revenue->total(),
                
            'revenueToday' => $revenue->today(),
                
            'tx24h' => Transaction::where('created_at', '>=', now()->subDay())->count(),
            'failedTx24h' => Transaction::where('created_at', '>=', now()->subDay())->where('status', 'failed')->count(),
            
            'verificationsTotal' => VerificationResult::count(),
            'verifications24h' => VerificationResult::where('created_at', '>=', now()->subDay())->count(),
            'pendingVerifications' => VerificationResult::pendingLike()->count(),
            
            'openTickets' => Ticket::where('status', 'open')->count(),
            'answeredTickets' => Ticket::where('status', 'answered')->count(),
            
            'providersTotal' => CustomApi::count(),
            'providersDown' => CustomApi::where('status', false)->count(),
            
            'disabledFeatures' => FeatureToggle::where('is_active', false)->count(),
            
            'pendingNotary' => NotaryRequest::whereNotIn('status', ['completed'])->count(),
            'pendingShipments' => LogisticsRequest::whereNotIn('status', ['delivered', 'completed'])->count(),
            'openInvoices' => ServiceInvoice::whereIn('status', ['sent', 'overdue'])->count(),
        ];

        SystemMetric::updateOrCreate(
            ['metric_key' => 'dashboard_aggregates'],
            ['metric_value' => $metrics]
        );

        $this->info('Metrics aggregated successfully!');
    }
}
