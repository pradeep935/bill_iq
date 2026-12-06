<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Address;

class PaymentReminderMail extends Mailable
{
    public function __construct(public string $business, public string $body, public ?string $contactEmail = null)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Payment reminder from ' . $this->business,
            replyTo: $this->contactEmail && filter_var($this->contactEmail, FILTER_VALIDATE_EMAIL) ? [new Address($this->contactEmail, $this->business)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#1f2937;max-width:560px">'
            . nl2br(e($this->body)) . '</div>', text: 'emails.payment-reminder-text');
    }
}
