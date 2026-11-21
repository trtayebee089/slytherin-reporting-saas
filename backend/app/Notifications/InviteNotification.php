<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Invitation email: the new user sets their first password through the same /reset-password
 * page, with a token from the longer-lived "invites" broker.
 */
class InviteNotification extends ResetPassword
{
    /** @param  User  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        $app = (string) config('app.name');

        return (new MailMessage)
            ->subject("You're invited to $app")
            ->view(['emails.invite', 'emails.invite-text'], [
                'app' => $app,
                'email' => $notifiable->email,
                'role' => $notifiable->role->label(),
                'clients' => $notifiable->clients()->orderBy('name')->pluck('name')->all(),
                'ctaUrl' => ResetPasswordNotification::linkFor($notifiable, $this->token),
                'ctaLabel' => 'Set your password',
                'expires' => ResetPasswordNotification::minutesLabel((int) config('auth.passwords.invites.expire', 4320)),
            ]);
    }
}
