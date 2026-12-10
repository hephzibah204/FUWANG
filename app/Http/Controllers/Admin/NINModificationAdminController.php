<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VerificationResult;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Http\Request;

class NINModificationAdminController extends Controller
{
    public function index()
    {
        $requests = VerificationResult::with('user')
            ->where('service_type', 'nin_modification')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return view('admin.verifications.nin_modifications.index', compact('requests'));
    }

    public function show($id)
    {
        $request = VerificationResult::with('user')->where('service_type', 'nin_modification')->findOrFail($id);
        return view('admin.verifications.nin_modifications.show', compact('request'));
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:pending,waiting_for_review,successful,failed',
            'admin_note' => 'nullable|string|max:1000'
        ]);

        $verification = VerificationResult::where('service_type', 'nin_modification')->findOrFail($id);
        $user = User::findOrFail($verification->user_id);
        $oldStatus = $verification->status;
        
        $verification->update([
            'status' => $request->status,
            'admin_note' => $request->admin_note,
        ]);

        // Refund on failure, including retry when already failed
        // but the refund never posted. Flash tells the truth.
        if ($request->status === 'failed' && empty(data_get($verification->response_data, 'refunded'))) {
            $price = data_get($verification->response_data, 'amount_paid', \App\Models\SystemSetting::get('nin_modification_price', 2500));
            $wallet = app(WalletService::class);
            $txId = data_get($verification->response_data, 'wallet_transaction_id')
                ?: data_get($verification->response_data, 'transaction_id', $verification->reference_id);
            $refund = $wallet->failAndRefundDetailed($user, (float)$price, 'NIN Modification Rejected', (string) $txId);
            if ($refund['ok']) {
                $data = is_array($verification->response_data) ? $verification->response_data : [];
                $data['refunded'] = true;
                $data['refunded_amount'] = (float) $price;
                $verification->response_data = $data;
                $verification->save();
                return back()->with('success', 'NIN Modification marked failed and the customer wallet refunded.');
            }
            return back()->with('error', 'NIN Modification marked failed, but the refund did not post. Admins have been alerted. Save failed again to retry the refund.');
        }

        return back()->with('success', 'NIN Modification status updated to ' . ucfirst($request->status));
    }
}
