<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentAgent;
use App\Support\CredentialRevocation;
use Illuminate\Http\Request;

class AdminAgentController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $query = EnrollmentAgent::with('user')->latest();

        if (in_array($status, ['pending', 'approved', 'rejected', 'suspended'], true)) {
            $query->where('status', $status);
        }

        $licenseStatus = $request->query('license_status');
        if (in_array($licenseStatus, ['paid', 'pending_review', 'unpaid'], true)) {
            if ($licenseStatus === 'unpaid') {
                $query->where(function($q) {
                    $q->whereNull('license_status')->orWhere('license_status', 'unpaid');
                });
            } else {
                $query->where('license_status', $licenseStatus);
            }
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                  ->orWhere('phone_number', 'like', "%{$search}%")
                  ->orWhere('nin', 'like', "%{$search}%")
                  ->orWhere('bvn', 'like', "%{$search}%")
                  ->orWhere('machine_imei', 'like', "%{$search}%")
                  ->orWhere('company_agent_code', 'like', "%{$search}%")
                  ->orWhere('license_payment_reference', 'like', "%{$search}%");
            });
        }

        $agents = $query->paginate(20)->withQueryString();

        $counts = [
            'total' => EnrollmentAgent::count(),
            'pending' => EnrollmentAgent::where('status', 'pending')->count(),
            'approved' => EnrollmentAgent::where('status', 'approved')->count(),
            'rejected' => EnrollmentAgent::where('status', 'rejected')->count(),
            'suspended' => EnrollmentAgent::where('status', 'suspended')->count(),
            'licensed_paid' => EnrollmentAgent::whereIn('license_status', ['paid', 'waived'])->count(),
            'licensed_pending' => EnrollmentAgent::where('license_status', 'pending_review')->count(),
            'licensed_unpaid' => EnrollmentAgent::where(function($q) {
                $q->whereNull('license_status')->orWhere('license_status', 'unpaid');
            })->count(),
        ];

        return view('admin.agents.index', compact('agents', 'counts', 'status', 'licenseStatus'));
    }

    public function overview()
    {
        $totalAgents = EnrollmentAgent::count();
        $approvedAgents = EnrollmentAgent::where('status', 'approved')->count();
        $pendingAgents = EnrollmentAgent::where('status', 'pending')->count();
        $suspendedAgents = EnrollmentAgent::where('status', 'suspended')->count();
        $rejectedAgents = EnrollmentAgent::where('status', 'rejected')->count();

        $totalEnrollments = EnrollmentAgent::sum('total_enrollments');
        $monthlyEnrollments = EnrollmentAgent::sum('monthly_enrollments');
        $totalTerminals = EnrollmentAgent::whereNotNull('machine_imei')->where('machine_imei', '!=', '')->count();

        $openIssuesCount = \App\Models\Ticket::whereNotNull('agent_id')->where('status', 'open')->count();
        $inProgressIssuesCount = \App\Models\Ticket::whereNotNull('agent_id')->where('status', 'in_progress')->count();

        $rosterTotal = \App\Models\PreApprovedAgent::count();
        $rosterClaimed = \App\Models\PreApprovedAgent::where('is_claimed', true)->count();
        $rosterUnclaimed = \App\Models\PreApprovedAgent::where('is_claimed', false)->count();

        $recentAgents = EnrollmentAgent::with('user')->latest()->take(6)->get();
        $recentIssues = \App\Models\Ticket::with(['agent', 'user'])->whereNotNull('agent_id')->latest()->take(5)->get();
        $mva = EnrollmentAgent::recalculateMva();
        $topAgents = EnrollmentAgent::where('status', 'approved')->orderByDesc('total_enrollments')->orderByDesc('monthly_enrollments')->take(5)->get();

        $stateDistribution = EnrollmentAgent::selectRaw('state, count(*) as count')
            ->whereNotNull('state')
            ->where('state', '!=', '')
            ->groupBy('state')
            ->orderByDesc('count')
            ->take(6)
            ->get();

        return view('admin.agents.overview', compact(
            'totalAgents',
            'approvedAgents',
            'pendingAgents',
            'suspendedAgents',
            'rejectedAgents',
            'totalEnrollments',
            'monthlyEnrollments',
            'totalTerminals',
            'openIssuesCount',
            'inProgressIssuesCount',
            'rosterTotal',
            'rosterClaimed',
            'rosterUnclaimed',
            'recentAgents',
            'recentIssues',
            'topAgents',
            'mva',
            'stateDistribution'
        ));
    }

    public function edit($id)
    {
        $agent = EnrollmentAgent::with('user')->findOrFail($id);

        return view('admin.agents.edit', compact('agent'));
    }

    public function update(Request $request, $id)
    {
        $agent = EnrollmentAgent::findOrFail($id);

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'max:30'],
            'state' => ['nullable', 'string', 'max:100'],
            'residential_address' => ['nullable', 'string', 'max:500'],
            'office_address' => ['nullable', 'string', 'max:500'],
            'machine_imei' => ['nullable', 'string', 'max:100'],
            'has_machine' => ['nullable', 'boolean'],
            'company_agent_code' => ['required', 'string', 'max:100', \Illuminate\Validation\Rule::unique('enrollment_agents', 'company_agent_code')->ignore($agent->id)],
            'status' => ['required', 'in:pending,approved,rejected,suspended'],
            'rejection_reason' => ['nullable', 'string', 'max:1000'],
            'monthly_enrollments' => ['nullable', 'integer', 'min:0'],
            'total_enrollments' => ['nullable', 'integer', 'min:0'],
            'is_mva_of_month' => ['nullable', 'boolean'],
        ]);

        if ($validated['status'] === 'approved' && $agent->status !== 'approved') {
            if ($blocker = $this->approvalBlocker($agent)) {
                return back()->with('error', $blocker);
            }
        }
        if (in_array($validated['status'], ['suspended', 'rejected'], true) && $agent->status !== $validated['status']) {
            $this->revokeAgentAccess($agent);
        }
        $validated['has_machine'] = $request->boolean('has_machine');
        $validated['is_mva_of_month'] = $request->boolean('is_mva_of_month');

        if ($validated['status'] === 'approved' && $agent->status !== 'approved' && !$agent->approved_at) {
            $validated['approved_at'] = now();
        }

        $agent->update($validated);
        EnrollmentAgent::recalculateMva();

        return redirect()->route('admin.agents.show', $agent->id)->with('success', "Agent profile for {$agent->full_name} updated successfully.");
    }

    public function show($id)
    {
        $agent = EnrollmentAgent::with(['user', 'licenseVerifiedBy', 'licenseTransactions'])->findOrFail($id);

        return view('admin.agents.show', compact('agent'));
    }

    /**
     * Anti-scam activation check (owner question 2026-11-28): the admin
     * pastes the activation code from the agent's WhatsApp message. It
     * must match the code stored on this agent's record (the code exists
     * only inside the agent's logged-in account) before the activation
     * is approved. A copied message from a different number still has to
     * match this record's code, registered phone and IMEI.
     */
    public function verifyActivation(Request $request, $id)
    {
        $agent = EnrollmentAgent::findOrFail($id);

        $request->validate([
            'activation_code' => ['required', 'string', 'max:32'],
        ]);

        $expected = $agent->activationCode();
        $given = strtoupper(trim((string) $request->input('activation_code')));

        if (!$expected || !hash_equals(strtoupper($expected), $given)) {
            return back()->with('error', 'That activation code does NOT match this agent\'s record. Do not process the request; it may not be from the real agent.');
        }

        if (!$agent->isApproved() || !$agent->isLicensePaid() || empty(data_get($agent->meta, 'activation_requested_at'))) {
            return back()->with('error', 'Activation can only be approved for an approved, licence-paid agent who has requested activation.');
        }

        if ($agent->activationStatus() === 'approved') {
            return back()->with('info', 'This agent\'s activation was already approved.');
        }

        $meta = (array) ($agent->meta ?? []);
        $meta['activation_status'] = 'approved';
        $meta['activation_approved_at'] = now()->toDateTimeString();
        $meta['activation_approved_by'] = auth('admin')->id();
        $agent->update(['meta' => $meta]);
        $agent->rotateActivationCode();

        return back()->with('success', "Activation verified and approved for {$agent->full_name}. You can now send the workflow number to NIMC.");
    }

    /**
     * Onboarding status tracking (owner request 2026-11-28): staff set
     * the agent to Onboarded, Onboarding Ongoing or Pending Review as
     * the NIMC onboarding process progresses. The agent sees the same
     * status on their onboarding page.
     */
    public function updateOnboardingStatus(Request $request, $id)
    {
        $agent = EnrollmentAgent::findOrFail($id);

        $validated = $request->validate([
            'onboarding_status' => ['required', 'string', 'in:' . implode(',', array_keys(EnrollmentAgent::ONBOARDING_STATUSES))],
        ]);

        if ($validated['onboarding_status'] === 'onboarded' && (!$agent->isApproved() || !$agent->isLicensePaid())) {
            return back()->with('error', 'An agent can only be marked onboarded after approval and licence payment.');
        }
        $meta = (array) ($agent->meta ?? []);
        $meta['onboarding_status'] = $validated['onboarding_status'];
        $meta['onboarding_status_at'] = now()->toDateTimeString();
        $meta['onboarding_status_by'] = auth('admin')->id();
        $agent->update(['meta' => $meta]);

        return back()->with('success', "Onboarding status for {$agent->full_name} set to " . EnrollmentAgent::ONBOARDING_STATUSES[$validated['onboarding_status']] . '.');
    }

    private function approvalBlocker(EnrollmentAgent $agent): ?string
    {
        $missing = $agent->missingRequiredDocuments();
        if (!empty($missing)) {
            return 'Cannot approve: missing ' . implode(', ', $missing) . '.';
        }
        if (!$agent->accepted_terms) {
            return 'Cannot approve: compliance terms have not been accepted.';
        }
        return null;
    }

    private function revokeAgentAccess(EnrollmentAgent $agent): void
    {
        $user = $agent->user;
        if ($user) {
            CredentialRevocation::revokeAll($user);
            $user->forceFill(['api_access_status' => 'suspended'])->saveQuietly();
        }
    }

    public function approve($id)
    {
        $agent = EnrollmentAgent::findOrFail($id);
        if ($blocker = $this->approvalBlocker($agent)) {
            return back()->with('error', $blocker);
        }
        $agent->update([
            'status' => 'approved',
            'approved_at' => now(),
            'rejection_reason' => null,
        ]);
        EnrollmentAgent::recalculateMva();

        return back()->with('success', "Agent {$agent->full_name} has been approved successfully.");
    }

    public function reject(Request $request, $id)
    {
        $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $agent = EnrollmentAgent::findOrFail($id);
        $this->revokeAgentAccess($agent);
        $agent->update([
            'status' => 'rejected',
            'rejection_reason' => $request->input('rejection_reason'),
        ]);

        return back()->with('success', "Agent {$agent->full_name} application has been rejected.");
    }

    public function suspend($id)
    {
        $agent = EnrollmentAgent::findOrFail($id);
        $this->revokeAgentAccess($agent);
        $agent->update(['status' => 'suspended']);

        return back()->with('success', "Agent {$agent->full_name} has been suspended.");
    }

    public function reactivate($id)
    {
        $agent = EnrollmentAgent::findOrFail($id);
        if ($agent->status !== 'suspended') {
            return back()->with('error', 'Only a suspended agent can be reactivated. Use approve for pending applications.');
        }
        if ($blocker = $this->approvalBlocker($agent)) {
            return back()->with('error', $blocker);
        }
        $agent->update(['status' => 'approved', 'approved_at' => $agent->approved_at ?: now()]);

        return back()->with('success', "Agent {$agent->full_name} status reactivated to approved.");
    }

    public function destroy($id)
    {
        $agent = EnrollmentAgent::findOrFail($id);
        $agentName = $agent->full_name;

        // Never delete an agent with licence payments: the ledger is
        // revenue history (P2-33). Suspend instead.
        $hasLicencePayments = \App\Models\AgentLicenseTransaction::where('agent_id', $agent->id)->exists()
            || ($agent->user_id && \App\Models\AgentLicenseTransaction::where('user_id', $agent->user_id)->exists());
        if ($hasLicencePayments) {
            return back()->with('error', 'This agent has licence payments on record and cannot be deleted. Suspend the agent instead.');
        }

        $agent->delete();

        return redirect()->route('admin.agents.index')->with('success', "Enrollment Agent profile for {$agentName} has been deleted. Their main user account remains active.");
    }

    public function updateEnrollments(Request $request, $id)
    {
        $agent = EnrollmentAgent::findOrFail($id);

        $validated = $request->validate([
            'total_enrollments' => ['required', 'integer', 'min:0'],
            'monthly_enrollments' => ['nullable', 'integer', 'min:0'],
        ]);

        $validated['monthly_enrollments'] = $validated['monthly_enrollments'] ?? 0;

        $agent->update($validated);

        // Automatically recalculate MVP/MVA across all agents based on total enrollments
        $mvp = EnrollmentAgent::recalculateMva();
        $mvpNotice = ($mvp && $mvp->id === $agent->id)
            ? " {$agent->full_name} is currently the #1 MVP on the network!"
            : ($mvp ? " Current #1 MVP is {$mvp->full_name} (" . number_format($mvp->total_enrollments) . " total captures)." : "");

        return back()->with('success', "Enrollment statistics for {$agent->full_name} updated successfully! (Total: " . number_format($agent->total_enrollments) . ", Monthly: " . number_format($agent->monthly_enrollments) . ").{$mvpNotice}");
    }

    public function bulkAction(Request $request)
    {
        $action = $request->input('action');
        $agentIds = $request->input('agent_ids', []);

        if (empty($agentIds) || !is_array($agentIds)) {
            return back()->with('error', 'Please select at least one agent to perform this action.');
        }

        switch ($action) {
            case 'approve':
                $count = 0; $skipped = 0;
                foreach (EnrollmentAgent::whereIn('id', $agentIds)->get() as $candidate) {
                    if ($this->approvalBlocker($candidate)) { $skipped++; continue; }
                    $candidate->update(['status' => 'approved', 'approved_at' => now(), 'rejection_reason' => null]);
                    $count++;
                }
                return back()->with('success', "Approved {$count} agent(s)." . ($skipped ? " {$skipped} skipped: documents or terms incomplete." : ''));

            case 'suspend':
                $count = 0;
                foreach (EnrollmentAgent::whereIn('id', $agentIds)->get() as $candidate) {
                    $this->revokeAgentAccess($candidate);
                    $candidate->update(['status' => 'suspended']);
                    $count++;
                }
                return back()->with('success', "Successfully suspended {$count} enrollment agent(s).");

            case 'delete':
                $count = EnrollmentAgent::whereIn('id', $agentIds)->delete();
                return back()->with('success', "Successfully deleted {$count} enrollment agent profile(s). User accounts remain intact.");

            case 'export':
                $agents = EnrollmentAgent::with('user')->whereIn('id', $agentIds)->get();
                $filename = 'enrollment_agents_export_' . date('Y_m_d_His') . '.csv';

                $headers = [
                    'Content-Type' => 'text/csv',
                    'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                ];

                $callback = function () use ($agents) {
                    $handle = fopen('php://output', 'w');
                    fputcsv($handle, [
                        'ID',
                        'Full Name',
                        'Phone Number',
                        'Email',
                        'NIN',
                        'BVN',
                        'State',
                        'Machine IMEI',
                        'Status',
                        'License Status',
                        'Total Enrollments',
                        'Monthly Enrollments',
                        'Created At',
                    ]);

                    foreach ($agents as $agent) {
                        fputcsv($handle, [
                            $agent->id,
                            $agent->full_name,
                            $agent->phone_number,
                            $agent->user?->email ?? ($agent->meta['email'] ?? ''),
                            $agent->nin,
                            $agent->bvn,
                            $agent->state,
                            $agent->machine_imei,
                            $agent->status,
                            $agent->license_status ?? 'unpaid',
                            $agent->total_enrollments,
                            $agent->monthly_enrollments,
                            $agent->created_at?->format('Y-m-d H:i:s'),
                        ]);
                    }
                    fclose($handle);
                };

                return response()->stream($callback, 200, $headers);

            default:
                return back()->with('error', 'Invalid bulk action requested.');
        }
    }

    public function leaderboard()
    {
        // Automatically calculate and crown MVP/MVA based on total enrollments recorded
        $currentMva = EnrollmentAgent::recalculateMva();

        $approvedAgents = EnrollmentAgent::where('status', 'approved')
            ->orderByDesc('total_enrollments')
            ->orderByDesc('monthly_enrollments')
            ->get();

        return view('admin.agents.leaderboard', compact('approvedAgents', 'currentMva'));
    }

    public function publishLeaderboard(Request $request)
    {
        $request->validate([
            'mva_agent_id' => ['nullable', 'exists:enrollment_agents,id'],
        ]);

        if ($mvaId = $request->input('mva_agent_id')) {
            EnrollmentAgent::query()->update(['is_mva_of_month' => false]);
            $mvaAgent = EnrollmentAgent::where('status', 'approved')->find($mvaId);
            if ($mvaAgent) {
                $mvaAgent->update(['is_mva_of_month' => true]);
            }
        } else {
            // Automatically calculate MVP based on highest total enrollments
            EnrollmentAgent::recalculateMva();
        }

        return back()->with('success', 'Agent Leaderboard & MVP status synchronized successfully based on total numbers of enrollment!');
    }

    public function showUploadPreApproved()
    {
        $preApprovedCount = \App\Models\PreApprovedAgent::count();
        $claimedCount = \App\Models\PreApprovedAgent::where('is_claimed', true)->count();
        $unclaimedCount = \App\Models\PreApprovedAgent::where('is_claimed', false)->count();

        $recent = \App\Models\PreApprovedAgent::latest()->take(20)->get();

        return view('admin.agents.upload_preapproved', compact('preApprovedCount', 'claimedCount', 'unclaimedCount', 'recent'));
    }

    public function processUploadPreApproved(Request $request)
    {
        $request->validate([
            'agent_file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $file = $request->file('agent_file');
        $path = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());

        $data = [];

        // Check if python is available
        $hasPython = false;
        @exec('python --version 2>&1', $pyOutput, $pyStatus);
        if ($pyStatus === 0) {
            $hasPython = true;
        }

        if ($hasPython) {
            try {
                $pythonScript = <<<PYTHON
import openpyxl, json, sys, csv

filePath = r"{$path}"
output = []

if filePath.endswith('.csv'):
    with open(filePath, mode='r', encoding='utf-8-sig') as f:
        reader = csv.reader(f)
        rows = list(reader)
else:
    wb = openpyxl.load_workbook(filePath)
    sheet = wb.active
    rows = list(sheet.iter_rows(values_only=True))

header_idx = -1
for idx, row in enumerate(rows[:10]):
    row_str = " ".join([str(c) for c in row if c is not None]).lower()
    if 'agent code' in row_str or 'phone' in row_str or 'email' in row_str:
        header_idx = idx
        break

start_row = header_idx + 1 if header_idx != -1 else 0

for row in rows[start_row:]:
    if not row or len(row) < 3:
        continue
    
    first_name = str(row[1]).strip() if len(row) > 1 and row[1] else ''
    last_name = str(row[2]).strip() if len(row) > 2 and row[2] else ''
    email = str(row[3]).strip().lower() if len(row) > 3 and row[3] else ''
    phone = str(row[4]).strip() if len(row) > 4 and row[4] else ''
    code = str(row[5]).strip() if len(row) > 5 and row[5] else ''

    if code and code.lower() != 'agent code':
        output.append({
            'first_name': first_name,
            'last_name': last_name,
            'email': email,
            'phone_number': phone,
            'agent_code': code
        })

print(json.dumps(output))
PYTHON;

                $tmpScript = sys_get_temp_dir() . '/parse_upload_' . time() . '.py';
                file_put_contents($tmpScript, $pythonScript);

                $output = shell_exec("python " . escapeshellarg($tmpScript));
                @unlink($tmpScript);

                $data = json_decode($output, true);
            } catch (\Throwable $e) {
                $data = [];
            }
        }

        // Native PHP CSV fallback
        if (empty($data) && $extension === 'csv') {
            if (($handle = fopen($path, 'r')) !== false) {
                $headerSeen = false;
                while (($row = fgetcsv($handle, 1000, ',')) !== false) {
                    if (!$row || count($row) < 3) continue;
                    $rowStr = implode(' ', $row);
                    if (str_contains(strtolower($rowStr), 'agent code')) {
                        $headerSeen = true;
                        continue;
                    }
                    $code = str_replace('"', '', trim($row[5] ?? ''));
                    if (!empty($code)) {
                        $data[] = [
                            'first_name' => str_replace('"', '', trim($row[1] ?? '')),
                            'last_name' => str_replace('"', '', trim($row[2] ?? '')),
                            'email' => str_replace('"', '', trim($row[3] ?? '')),
                            'phone_number' => str_replace('"', '', trim($row[4] ?? '')),
                            'agent_code' => $code,
                        ];
                    }
                }
                fclose($handle);
            }
        }

        if (!is_array($data) || empty($data)) {
            return back()->with('error', 'Could not parse records from uploaded file. Ensure headers match agent code layout.');
        }

        $count = 0;
        foreach ($data as $item) {
            $fullName = trim(($item['first_name'] ?? '') . ' ' . ($item['last_name'] ?? ''));

            \App\Models\PreApprovedAgent::updateOrCreate(
                ['agent_code' => $item['agent_code']],
                [
                    'first_name' => $item['first_name'],
                    'last_name' => $item['last_name'],
                    'full_name' => $fullName,
                    'email' => $item['email'],
                    'phone_number' => $item['phone_number'],
                ]
            );
            $count++;
        }

        return back()->with('success', "Successfully imported {$count} pre-approved existing enrollment agents.");
    }
}
