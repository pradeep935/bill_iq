<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent two days before a trial or plan ends: asks the owner to renew or upgrade. */
class PlanExpiryMail extends Mailable
{
    public function __construct(
        public string $name,
        public string $company,
        public string $plan,
        public bool $trial,
        public string $endsOn,
        public int $daysLeft,
        public string $pricingUrl,
        public string $loginUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->trial ? 'Your Bill IQ free trial ends on ' : 'Your Bill IQ plan ends on ') . $this->endsOn);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.plan-expiry', text: 'emails.plan-expiry-text');
    }
}
