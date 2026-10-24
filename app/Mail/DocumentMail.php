<?php

namespace App\Mail;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A document sent by email, with its PDF attached (spec §4.7). */
class DocumentMail extends Mailable
{
    /** @param list<string> $cc */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $messageText,
        public readonly string $pdf,
        public readonly string $fileName,
        public readonly array $ccAddresses = [],
        public readonly string $direction = 'ltr',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine, cc: $this->ccAddresses);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.document', text: 'mail.document-text');
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->fileName)->withMime('application/pdf')];
    }
}
