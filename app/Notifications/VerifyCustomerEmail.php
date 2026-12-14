<?php

namespace App\Notifications;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class VerifyCustomerEmail extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    private string $emailHash;

    public function __construct(string $email)
    {
        $this->emailHash = hash('sha256', $email);
        $this->afterCommit();
    }

    public function shouldSend(User $notifiable): bool
    {
        return ! $notifiable->trashed()
            && $notifiable->role === UserRole::Customer
            && ! $notifiable->hasVerifiedEmail()
            && hash_equals($this->emailHash, hash('sha256', $notifiable->getEmailForVerification()));
    }

    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage)
            ->subject('Verifikasi alamat email')
            ->line('Verifikasi alamat email untuk mengakses akun Anda.')
            ->action('Verifikasi Email', $url)
            ->line('Abaikan email ini jika Anda tidak mengenali akun ini.');
    }
}
