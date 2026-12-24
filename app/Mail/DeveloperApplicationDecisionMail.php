<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DeveloperApplicationDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 5;
    public array $backoff = [60, 300, 900, 1800];

    public function __construct(
        public readonly User $user,
        public readonly string $decision, // approved|rejected
        public readonly ?string $reason = null,
    ) {
        $this->onQueue('emails');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->decision === 'approved'
            ? 'Your Fuwa Developer API application is approved'
            : 'Update on your Fuwa Developer API application');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user.developer_decision',
            text: 'emails.user.developer_decision_text',
            with: ['user' => $this->user, 'decision' => $this->decision, 'reason' => $this->reason],
        );
    }
}
