<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PasswordLink extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    public function __construct(public string $url, public string $purpose, public string $company, public string $validFor)
    {
        $this->onQueue('notifications');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->purpose === 'INVITE' ? "Your $this->company account" : 'Set a new password');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.password-link', text: 'mail.password-link-text');
    }
}
