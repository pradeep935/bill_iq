<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the sales team that someone started a free trial from the website. Never holds the password. */
class NewSignupNoticeMail extends Mailable
{
    public function __construct(
        public string $name,
        public string $mobile,
        public string $email,
        public string $loginUrl,
        public string $interest = 'Free trial',
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Bill IQ website: new trial signup from ' . $this->name);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.new-signup-notice', text: 'emails.new-signup-notice-text');
    }
}
