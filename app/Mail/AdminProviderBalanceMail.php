<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Internal operations alert: our wallet with a verification provider
 * is too low and customer verifications are failing or failing over.
 * Sent immediately (not queued), throttled by the caller.
 */
class AdminProviderBalanceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $providerName,
        public string $error,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Fuwa.NG: verification provider wallet is low (' . $this->providerName . ')',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.admin.provider-balance',
        );
    }
}
