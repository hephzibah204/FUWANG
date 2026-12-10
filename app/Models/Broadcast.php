<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Broadcast extends Model
{
    use HasFactory;

    protected $fillable = [
        'subject',
        'message',
        'target_audience',
        'meta',
        'scheduled_at',
        'sent_at',
        'status',
        'created_by',
    ];

    protected $casts = [
        'meta' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * A broadcast is visible to an agent only when it has actually
     * been dispatched, is due, and the agent is in its target group.
     * Drafts, future-scheduled broadcasts and messages targeted at
     * another status, state or single agent stay invisible (P1-44).
     */
    public function isVisibleToAgent(?EnrollmentAgent $agent): bool
    {
        $dispatchedAt = $this->sent_at
            ?? (isset($this->meta['queued_at']) ? \Illuminate\Support\Carbon::parse($this->meta['queued_at']) : null);
        if (!in_array($this->status, ['sent', 'queued'], true) || !$dispatchedAt || $dispatchedAt->isFuture()) {
            return false;
        }
        if ($this->scheduled_at && $this->scheduled_at->isFuture()) {
            return false;
        }
        if (!in_array($this->target_audience, ['all', 'enrollment_agents'], true)) {
            return false;
        }
        if (!$agent) {
            return false;
        }

        $meta = is_array($this->meta) ? $this->meta : [];

        if (!empty($meta['direct_agent_id'])) {
            return (int) $meta['direct_agent_id'] === (int) $agent->id;
        }

        $targetStatus = $meta['target_status'] ?? null;
        if ($targetStatus && $targetStatus !== 'all' && $targetStatus !== $agent->status) {
            return false;
        }

        $targetState = $meta['target_state'] ?? null;
        if ($targetState && $targetState !== 'all'
            && strcasecmp((string) $targetState, (string) $agent->state) !== 0) {
            return false;
        }

        return true;
    }

    public static function visibleToAgent(?EnrollmentAgent $agent, int $limit = 5): Collection
    {
        if (!$agent) {
            return collect();
        }

        return static::query()
            ->whereIn('target_audience', ['all', 'enrollment_agents'])
            ->whereIn('status', ['sent', 'queued'])
            ->where(function ($q) {
                $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now());
            })
            ->latest()
            ->take(100)
            ->get()
            ->filter(fn (Broadcast $broadcast) => $broadcast->isVisibleToAgent($agent))
            ->take($limit)
            ->values();
    }
}
