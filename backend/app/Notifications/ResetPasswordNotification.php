<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/** "Forgot password" email: branded template, link to the front end's /reset-password page. */
class ResetPasswordNotification extends ResetPassword
{
    /** @param  User  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your '.config('app.name').' password')
            ->view(['emails.reset-password', 'emails.reset-password-text'], [
                'name' => trim((string) $notifiable->name),
                'email' => $notifiable->email,
                'ctaUrl' => self::linkFor($notifiable, $this->token),
                'ctaLabel' => 'Choose a new password',
                'expires' => self::minutesLabel((int) config('auth.passwords.users.expire', 60)),
            ]);
    }

    /** Password reset and invitation links point at the front end, not at this API. */
    public static function linkFor(User $user, string $token): string
    {
        return sprintf('%s?token=%s&email=%s', config('zonalytics.password_reset_url'), $token, urlencode($user->email));
    }

    /** 60 → "60 minutes", 4320 → "3 days" */
    public static function minutesLabel(int $minutes): string
    {
        if ($minutes % 1440 === 0) {
            $n = intdiv($minutes, 1440);

            return $n.' '.($n === 1 ? 'day' : 'days');
        }
        if ($minutes > 60 && $minutes % 60 === 0) {
            return intdiv($minutes, 60).' hours';
        }

        return $minutes.' minutes';
    }
}
