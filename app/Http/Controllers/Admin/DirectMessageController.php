<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DirectMessage;
use App\Models\User;
use App\Notifications\DirectMessageNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

class DirectMessageController extends Controller
{
    public function __construct()
    {
        $this->middleware('super_admin');
    }

    public function index()
    {
        $messages = DirectMessage::query()->latest()->paginate(30);
        return view('admin.direct_messages.index', compact('messages'));
    }

    public function create()
    {
        return view('admin.direct_messages.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
            'audience_type' => ['required', 'in:all,emails,user_ids'],
            'audience_value' => ['nullable', 'string'],
            'channel_in_app' => ['nullable'],
            'channel_email' => ['nullable'],
        ]);

        $channels = [];
        if ($request->boolean('channel_in_app')) $channels[] = 'database';
        if ($request->boolean('channel_email')) $channels[] = 'mail';
        if (empty($channels)) $channels = ['database'];

        $audience = null;
        if ($request->audience_type !== 'all') {
            $list = preg_split('/[\s,;]+/', (string) $request->audience_value, -1, PREG_SPLIT_NO_EMPTY);
            $audience = array_values(array_unique($list ?: []));
        }

        $dm = DirectMessage::create([
            'admin_id' => Auth::guard('admin')->id(),
            'title' => $request->title,
            'message' => $request->message,
            'channels' => $channels,
            'audience_type' => $request->audience_type,
            'audience' => $audience,
            'status' => 'draft',
        ]);

        if ($request->has('send_now')) {
            return $this->send($dm);
        }

        return redirect()->route('admin.direct_messages.index')->with('success', 'Message created as draft.');
    }

    public function send(DirectMessage $directMessage)
    {
        // Claim the message once. A queued or failed dispatch is
        // never re-sent from here: the queued part cannot be
        // recalled, and re-sending would duplicate it (P1-33).
        $claimed = DirectMessage::query()
            ->whereKey($directMessage->id)
            ->where('status', 'draft')
            ->update(['status' => 'sending']);

        if ($claimed === 0) {
            return back()->with('error', 'This message has already been queued or sent. It will not be sent again.');
        }

        $directMessage->refresh();

        $users = User::query();
        if ($directMessage->audience_type === 'emails') {
            $users->whereIn('email', $directMessage->audience ?? []);
        } elseif ($directMessage->audience_type === 'user_ids') {
            $ids = array_map('intval', $directMessage->audience ?? []);
            $users->whereIn('id', $ids);
        }

        $recipientCount = (clone $users)->count();
        $directMessage->update([
            'recipient_count' => $recipientCount,
            'delivered_count' => 0,
            'sent_at' => null,
        ]);

        if ($recipientCount === 0) {
            $directMessage->update(['status' => 'failed']);
            return back()->with('error', 'No recipients matched this audience. Nothing was sent.');
        }

        // The notification is queued, so queueing is all this
        // request can prove. Status stays "sending" and
        // delivered_count stays 0 until a delivery job records
        // actual sends; neither is set to the recipient count.
        $queued = 0;
        try {
            $users->chunkById(200, function ($chunk) use ($directMessage, &$queued) {
                Notification::send($chunk, new DirectMessageNotification($directMessage, $directMessage->channels ?? ['database']));
                $queued += $chunk->count();
            });
        } catch (\Throwable $e) {
            $directMessage->update(['status' => 'failed']);
            return back()->with('error', "Queueing failed after {$queued} of {$recipientCount} recipient(s). The queued part cannot be recalled, so this message will not be re-sent. Create a new message for anyone who missed it.");
        }

        return back()->with('success', "Message queued for {$queued} recipient(s). Delivery is not confirmed yet.");
    }
}

