<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Goes to the old address, so that the owner of the account learns about it. */
final class EmailChanged extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    public function __construct(public string $company)
    {
        $this->onQueue('notifications');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'The email of your account was changed');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.email-changed-text');
    }
}
