<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Warning email for an admin `warn_user` decision (BE-5.6, decision MOD4).
 * A notification system will replace this later; for now it goes directly to users.email.
 */
class UserWarnedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $recipientName,
        public readonly ?string $adminNote = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your AgriConnect account has been warned');
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.user-warned',
            with: [
                'recipientName' => $this->recipientName,
                'adminNote' => $this->adminNote,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
