<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Internal operations alert: a customer refund could not be posted
 * automatically. The customer has been told plainly that the refund
 * is not done yet; an operator must complete it from the admin
 * panel. Queued so a mail outage never blocks the refund path.
 */
class AdminRefundFailureMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $customerEmail,
        public float $amount,
        public string $orderType,
        public string $transactionId,
        public string $error,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Fuwa.NG: refund of NGN ' . number_format($this->amount, 2) . ' could not be posted',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.admin.refund-failure',
        );
    }
}
