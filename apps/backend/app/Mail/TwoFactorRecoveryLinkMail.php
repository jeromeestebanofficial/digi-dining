<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TwoFactorRecoveryLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $recoveryLink,
        public readonly int $ttlMinutes = 20,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'DigiDining 2FA recovery link');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.two-factor-recovery-link');
    }
}
