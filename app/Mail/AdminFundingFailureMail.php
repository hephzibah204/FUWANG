<?php

namespace App\Mail;

use App\Models\PaymentWebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Internal operations alert: a wallet funding payment arrived but
 * could not be credited automatically. Sent immediately (not queued)
 * so a stuck payment is seen by an operator before the customer
 * complains.
 */
class AdminFundingFailureMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public PaymentWebhookEvent $event,
        public string $error,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Fuwa.NG: wallet funding of NGN ' . number_format((float) $this->event->amount, 2) . ' could not be credited',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.admin.funding-failure',
        );
    }
}
