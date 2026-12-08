<?php

namespace App\Modules\Identity\Presentation\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class ContextualWelcomeMail extends Mailable
{
    public function __construct(public readonly string $login, public readonly string $setupUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'MSKBA — добро пожаловать!');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.identity.contextual-welcome');
    }
}
