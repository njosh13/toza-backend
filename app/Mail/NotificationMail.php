<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** One email per notification (api-contract section 13), queued. Only sent to users who opted in. */
final class NotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $firmName,
        public readonly string $heading,
        public readonly ?string $text,
        public readonly ?string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "[{$this->firmName}] {$this->heading}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.notification');
    }
}