<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DeveloperPortalController;
use App\Models\ApiToken;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DeveloperApi\DeveloperApiCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Developer API inside the enrollment agent dashboard (owner request
 * 2026-11-30). Agents get the same developer API the public portal
 * offers (apply for access, generate and revoke nx_ tokens, wallet
 * backed billing) without leaving the agency dashboard.
 *
 * Apply / token creation / revocation delegate to
 * DeveloperPortalController so the rules, validation and token format
 * stay identical everywhere; this controller only adds the agent
 * presentation.
 */
class AgentDeveloperController extends Controller
{
    public function index(Request $request, DeveloperApiCatalog $catalog)
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        $tokens = ApiToken::query()
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        $baseUrl = url('/api/v1');
        $endpoints = $catalog->enabled()->groupBy(fn ($endpoint) => $endpoint->group_name ?: 'Other');
        $developerPricing = $this->resolveDeveloperPricing($user);
        $minBalance = (float) SystemSetting::get('api_min_wallet_balance', 100.0);
        $walletBalance = (float) ($user->wallet_balance ?? 0);

        return view('agent.developer', compact(
            'user', 'agent', 'tokens', 'baseUrl', 'endpoints',
            'developerPricing', 'minBalance', 'walletBalance'
        ));
    }

    public function apply(Request $request)
    {
        return app(DeveloperPortalController::class)->apply($request);
    }

    public function createToken(Request $request)
    {
        return app(DeveloperPortalController::class)->createToken($request);
    }

    public function revokeToken(Request $request, int $id)
    {
        return app(DeveloperPortalController::class)->revokeToken($request, $id);
    }

    /**
     * Same pricing resolution as the developer portal, so an agent sees
     * the exact prices their API calls will be billed at.
     */
    protected function resolveDeveloperPricing(?User $user): array
    {
        $defaults = [
            'developer_api_nin_price' => 80.0,
            'developer_api_nin_validation_price' => 500.0,
            'developer_api_ipe_clearance_price' => 700.0,
            'developer_api_bvn_basic_price' => 100.0,
            'developer_api_bvn_premium_price' => 500.0,
            'developer_api_cac_price' => 400.0,
            'developer_api_drivers_license_price' => 350.0,
            'developer_api_tin_price' => 200.0,
            'developer_api_voters_card_price' => 250.0,
            'developer_api_phone_price' => 100.0,
            'developer_api_share_code_price' => 80.0,
            'developer_api_selfie_price' => 150.0,
            'developer_api_vtu_airtime_discount' => 2.0,
            'developer_api_vtu_data_discount' => 3.0,
            'developer_api_vtu_cable_fee' => 0.0,
            'developer_api_vtu_electricity_fee' => 0.0,
        ];

        $pricing = [];
        foreach ($defaults as $key => $default) {
            $price = $user ? (float) $user->getDeveloperApiPrice($key, $default) : (float) SystemSetting::get($key, $default);
            if (! str_contains($key, 'fee') && $price <= 0 && $default > 0) {
                $price = $default;
            }
            $pricing[$key] = $price;
        }

        return $pricing;
    }
}
