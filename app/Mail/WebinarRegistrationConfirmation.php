<?php

namespace App\Mail;

use App\Models\WebinarRegistration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WebinarRegistrationConfirmation extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public WebinarRegistration $registration;

    public function __construct(WebinarRegistration $registration)
    {
        $this->registration = $registration->load('webinar');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Registration Confirmed: ' . $this->registration->webinar->title,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.webinars.registration_confirmation',
            with: [
                'registration' => $this->registration,
                'webinar' => $this->registration->webinar,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
