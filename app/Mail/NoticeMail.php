<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A short plain message to a customer, e.g. an instalment reminder or a portal invitation. */
class NoticeMail extends Mailable
{
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $messageText,
        public readonly string $direction = 'ltr',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.document', text: 'mail.document-text');
    }
}
