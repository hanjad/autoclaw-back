<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// One layout for every order email: heading, message, items, optional delivery details and a button
class OrderUpdate extends Mailable
{
    public function __construct(
        public string $heading,
        public string $intro,
        public array $lines,
        public int $amount,
        public string $path,
        public ?array $delivery = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order-update',
            with: ['url' => rtrim(config('app.frontend_url'), '/') . $this->path],
        );
    }
}
