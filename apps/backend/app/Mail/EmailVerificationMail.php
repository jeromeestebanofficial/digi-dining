<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmailVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $verificationUrl;

    public function __construct(
        public readonly User $user,
        string $token,
    ) {
        $appUrl = config('app.url', 'http://localhost:8000');
        $this->verificationUrl = "{$appUrl}/api/v1/auth/verify-email/{$token}";
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify your DigiDining account');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.verify-email');
    }
}
