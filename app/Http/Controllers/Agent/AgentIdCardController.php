<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentAgent;
use App\Support\QrCodeDataUri;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AgentIdCardController extends Controller
{
    /**
     * Preview the official Enrollment Agent Digital ID Card
     */
    public function show(Request $request)
    {
        $agent = Auth::user()?->enrollmentAgent;

        if (!$agent || !$agent->isApproved()) {
            abort(403, 'Active Enrollment Agent authorization required.');
        }

        $code = $agent->company_agent_code ?: ('AG-' . str_pad((string)$agent->id, 5, '0', STR_PAD_LEFT));
        $verifyUrl = route('agent.id_card.verify', ['code' => $agent->ensureIdVerifyToken()]);
        $qrCode = QrCodeDataUri::make($verifyUrl, 160);

        $accredited = $agent->isLicensePaid();
        $issueDate = $agent->approved_at ? $agent->approved_at->format('d/m/Y') : 'Not recorded';
        $expiryDate = $agent->approved_at ? $agent->approved_at->copy()->addYear()->format('d/m/Y') : 'Not recorded';

        return view('agent.id_card', compact('agent', 'code', 'verifyUrl', 'qrCode', 'issueDate', 'expiryDate', 'accredited'));
    }

    /**
     * Download the official printable PDF ID Card
     */
    public function downloadPdf(Request $request)
    {
        $agent = Auth::user()?->enrollmentAgent;

        if (!$agent || !$agent->isApproved()) {
            abort(403, 'Active Enrollment Agent authorization required.');
        }

        $code = $agent->company_agent_code ?: ('AG-' . str_pad((string)$agent->id, 5, '0', STR_PAD_LEFT));
        $verifyUrl = route('agent.id_card.verify', ['code' => $agent->ensureIdVerifyToken()]);
        $qrCode = QrCodeDataUri::make($verifyUrl, 160);

        $accredited = $agent->isLicensePaid();
        $issueDate = $agent->approved_at ? $agent->approved_at->format('d/m/Y') : 'Not recorded';
        $expiryDate = $agent->approved_at ? $agent->approved_at->copy()->addYear()->format('d/m/Y') : 'Not recorded';

        $pdf = Pdf::loadView('agent.id_card_pdf', compact('agent', 'code', 'verifyUrl', 'qrCode', 'issueDate', 'expiryDate', 'accredited'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("Agent_ID_Card_{$code}.pdf");
    }

    /**
     * Public QR Code Verification endpoint for field law enforcement or customers
     */
    public function verify(string $code)
    {
        // Only the unguessable per-agent token resolves. Sequential
        // ids and agent codes are not verification credentials (P2-37).
        $agent = EnrollmentAgent::where('meta->id_verify_token', $code)->first();

        $isValid = $agent && $agent->isApproved() && $agent->isLicensePaid();

        return view('agent.verify_card', compact('agent', 'code', 'isValid'));
    }
}
