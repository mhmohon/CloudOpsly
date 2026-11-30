<?php

namespace App\Mail;

use App\Notifications\DeploymentMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DeploymentNotification extends Mailable
{
    use Queueable;

    public function __construct(public DeploymentMessage $notice) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->notice->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.deployment', with: [
            'lines' => explode("\n", $this->notice->body),
        ]);
    }
}
