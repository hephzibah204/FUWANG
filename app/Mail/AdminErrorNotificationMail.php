<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Internal operations alert: an unhandled server error reached a
 * customer. Queued on the emails queue so the failing request is
 * never slowed or broken further by mail delivery. Carries no
 * request payload, credentials or customer PII; the exception
 * message is sanitised by AdminErrorNotifier before it gets here.
 */
class AdminErrorNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $context,
        public string $exceptionClass,
        public string $sanitisedMessage,
        public string $location,
        public string $referenceId,
        public string $occurredAt,
    ) {
        $this->onQueue('emails');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Fuwa.NG server error: ' . $this->context,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.admin.error-notification',
            text: 'emails.admin.error-notification-text',
        );
    }
}
