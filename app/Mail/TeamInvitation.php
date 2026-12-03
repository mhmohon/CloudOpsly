<?php

namespace App\Mail;

use App\Models\Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TeamInvitation extends Mailable
{
    use Queueable;

    public function __construct(public Invitation $invitation, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You are invited to '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.team-invitation', with: [
            'inviter' => $this->invitation->inviter->name ?? 'An admin',
            'role' => $this->invitation->role->label(),
            'newWorkspace' => $this->invitation->new_workspace,
            'days' => Invitation::VALID_DAYS,
        ]);
    }
}
