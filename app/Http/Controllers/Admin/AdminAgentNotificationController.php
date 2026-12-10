<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AgentBroadcastMail;
use App\Models\Broadcast;
use App\Models\EnrollmentAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdminAgentNotificationController extends Controller
{
    public function index()
    {
        $broadcasts = Broadcast::whereIn('target_audience', ['enrollment_agents', 'all'])
            ->latest()
            ->paginate(15);

        $counts = [
            'total_agents' => EnrollmentAgent::count(),
            'approved_agents' => EnrollmentAgent::where('status', 'approved')->count(),
            'pending_agents' => EnrollmentAgent::where('status', 'pending')->count(),
        ];

        $states = EnrollmentAgent::whereNotNull('state')
            ->where('state', '!=', '')
            ->distinct()
            ->orderBy('state')
            ->pluck('state');

        return view('admin.agents.notifications.index', compact('broadcasts', 'counts', 'states'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            // Rich text from the Word-style editor: tags inflate length,
            // so the cap is generous; content is sanitised before use.
            'message' => ['required', 'string', 'max:20000'],
            'target_status' => ['required', 'string', 'in:all,approved,pending,suspended'],
            'target_state' => ['nullable', 'string', 'max:100'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        $validated['message'] = \App\Support\RichText::sanitize($validated['message']);

        $admin = Auth::guard('admin')->user();
        $targetStatus = $validated['target_status'];
        $targetState = $validated['target_state'] ?? 'all';
        $sendEmail = !empty($validated['send_email']);

        // Build target agents query
        $query = EnrollmentAgent::with('user');
        if ($targetStatus !== 'all') {
            $query->where('status', $targetStatus);
        }
        if (!empty($targetState) && $targetState !== 'all') {
            $query->where('state', $targetState);
        }

        $agents = $query->get();

        // Record the broadcast before any email is queued, so a
        // failure part-way still leaves a record and a retry is a
        // visible new broadcast, not a silent duplicate (P1-44).
        $broadcast = Broadcast::create([
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'target_audience' => 'enrollment_agents',
            'status' => 'sent',
            'sent_at' => now(),
            // broadcasts.created_by references USERS; the author is an admin, so leave it null (writing the admin id pointed at an unrelated user and could fail the FK).
            'created_by' => null,
            'meta' => [
                'target_status' => $targetStatus,
                'target_state' => $targetState,
                'send_email' => $sendEmail,
                'emails_queued' => 0,
                'emails_failed_to_queue' => 0,
                'agents_targeted' => $agents->count(),
            ],
        ]);

        $queued = 0;
        $failedToQueue = 0;

        if ($sendEmail) {
            foreach ($agents as $agent) {
                $recipientEmail = $agent->user?->email;
                if (empty($recipientEmail) && !empty($agent->meta['email'])) {
                    $recipientEmail = $agent->meta['email'];
                }

                if (empty($recipientEmail) || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    $failedToQueue++;
                    continue;
                }

                try {
                    Mail::to($recipientEmail)->queue(new AgentBroadcastMail(
                        $agent->full_name,
                        $validated['subject'],
                        $validated['message']
                    ));
                    $queued++;
                } catch (\Throwable $e) {
                    $failedToQueue++;
                    Log::warning("Failed to queue broadcast email to agent {$agent->id} ({$recipientEmail}): " . $e->getMessage());
                }
            }

            // Queued is not delivered. The count only ever claims
            // what was handed to the queue (P1-44).
            $broadcast->update(['meta' => array_merge($broadcast->meta ?? [], [
                'emails_queued' => $queued,
                'emails_failed_to_queue' => $failedToQueue,
            ])]);
        }

        $feedback = "Broadcast posted to the targeted agents' dashboards.";
        if ($sendEmail) {
            $feedback .= " Email queued for {$queued} agent(s).";
            if ($failedToQueue > 0) {
                $feedback .= " {$failedToQueue} agent(s) had no usable email address or could not be queued.";
            }
        }

        return back()->with('success', $feedback);
    }

    public function sendDirectNotification(Request $request, $id)
    {
        $agent = EnrollmentAgent::with('user')->findOrFail($id);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:20000'],
            'send_email' => ['nullable', 'boolean'],
        ]);
        $validated['message'] = \App\Support\RichText::sanitize($validated['message']);

        $sendEmail = !empty($validated['send_email']);
        $emailQueued = false;
        $recipientEmail = $agent->user?->email ?? ($agent->meta['email'] ?? null);

        if ($sendEmail && !empty($recipientEmail) && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($recipientEmail)->queue(new AgentBroadcastMail(
                    $agent->full_name,
                    $validated['subject'],
                    $validated['message']
                ));
                $emailQueued = true;
            } catch (\Throwable $e) {
                Log::warning("Failed to queue direct email to agent {$agent->id}: " . $e->getMessage());
            }
        }

        Broadcast::create([
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'target_audience' => 'enrollment_agents',
            'status' => 'sent',
            'sent_at' => now(),
            // broadcasts.created_by references USERS; the author is an admin, so leave it null (writing the admin id pointed at an unrelated user and could fail the FK).
            'created_by' => null,
            'meta' => [
                'direct_agent_id' => $agent->id,
                'agent_name' => $agent->full_name,
                'target_status' => 'direct',
                'send_email' => $sendEmail,
                'email_queued' => $emailQueued,
            ],
        ]);

        $msg = "Direct notification posted to {$agent->full_name}'s dashboard.";
        if ($sendEmail) {
            $msg .= $emailQueued
                ? " Email queued for {$recipientEmail}."
                : " The email could not be queued.";
        }

        return back()->with('success', $msg);
    }

    public function destroy($id)
    {
        $broadcast = Broadcast::findOrFail($id);
        $broadcast->delete();

        return back()->with('success', 'Broadcast notice deleted successfully.');
    }
}
