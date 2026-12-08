<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedVerifyEmail extends VerifyEmail
{
    // Execute synchronously to prevent emails getting stuck in unworked database queue

    public function toMail($notifiable)
    {
        $mail = parent::toMail($notifiable);
        $mail->line('If you do not see this email in your inbox, please check your spam or promotions folder.');

        return $mail;
    }
}
