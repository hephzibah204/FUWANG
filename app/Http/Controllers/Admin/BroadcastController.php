<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Broadcast;
use App\Models\User;
use App\Models\SystemSetting;
use App\Services\BroadcastDispatcher;
use App\Support\RichText;

class BroadcastController extends Controller
{
    public function index()
    {
        $broadcasts = Broadcast::latest()->paginate(20);
        return view('admin.broadcasts.index', compact('broadcasts'));
    }

    public function create()
    {
        $vipThreshold = (float) SystemSetting::get('broadcast_vip_min_funding', 50000);

        return view('admin.broadcasts.create', compact('vipThreshold'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'subject' => 'required|string|max:255',
            'message' => 'required|string',
            'target_audience' => 'required|in:all,active,inactive,vip,enrollment_agents',
            'scheduled_at' => 'nullable|date|after:now',
        ]);

        $broadcast = Broadcast::create([
            'subject' => $request->subject,
            // Word-style formatting from the rich editor, allowlist-sanitised.
            'message' => RichText::sanitize($request->message),
            'target_audience' => $request->target_audience,
            'scheduled_at' => $request->scheduled_at,
            'status' => $request->scheduled_at ? 'scheduled' : 'draft',
            // broadcasts.created_by is a foreign key to USERS, but the
            // author here is an admin: writing the admin id pointed the
            // column at an unrelated user and broke creation entirely
            // (FK failure) whenever no user shared the admin's id.
            'created_by' => null,
        ]);

        if (!$request->scheduled_at && $request->has('send_now')) {
            $result = app(BroadcastDispatcher::class)->dispatch($broadcast);
            return redirect()->route('admin.broadcasts.index')
                ->with($result['ok'] ? 'success' : 'error', $result['message']);
        }

        $message = $request->scheduled_at
            ? 'Broadcast scheduled. It will be dispatched automatically at the scheduled time.'
            : 'Broadcast saved as a draft. It is not visible to anyone until you send it.';

        return redirect()->route('admin.broadcasts.index')->with('success', $message);
    }

    public function send(Broadcast $broadcast)
    {
        $result = app(BroadcastDispatcher::class)->dispatch($broadcast);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    public function destroy(Broadcast $broadcast)
    {
        $broadcast->delete();
        return back()->with('success', 'Broadcast deleted.');
    }
}
