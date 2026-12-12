<?php

namespace App\Mail;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StaffInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $acceptUrl;
    public string $inviterName;
    public string $tenantName;

    public function __construct(
        public readonly Invitation $invitation,
        string $rawToken,
        User $inviter,
    ) {
        $frontendUrl = rtrim(config('services.tenant.frontend_url', 'http://localhost:5173'), '/');
        $this->acceptUrl = "{$frontendUrl}/accept-invite?token={$rawToken}";
        $this->inviterName = $inviter->name;
        $this->tenantName = $inviter->tenant?->name ?? 'DigiDining';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "You're invited to join {$this->tenantName} on DigiDining",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.staff-invitation');
    }
}
