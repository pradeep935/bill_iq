<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class WelcomeAccountMail extends Mailable
{
    public function __construct(
        public string $name,
        public string $email,
        public string $password,
        public string $loginUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bill IQ login is ready');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.welcome-account', text: 'emails.welcome-account-text');
    }
}
