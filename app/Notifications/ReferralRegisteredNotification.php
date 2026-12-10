<?php

namespace App\Notifications;

use App\Models\Referral;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReferralRegisteredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public function __construct(public Referral $referral)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->referral->referred?->fullname ?? ($this->referral->referred?->username ?? 'A new user');

        return (new MailMessage)
            ->subject('New referral signup')
            ->greeting('Hello ' . ($notifiable->fullname ?? $notifiable->username ?? ''))
            ->line($name . ' just registered using your referral code.')
            ->action('View referrals', route('referrals.index'));
    }
}

