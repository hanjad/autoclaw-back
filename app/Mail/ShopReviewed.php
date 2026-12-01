<?php

namespace App\Mail;

use App\Models\Shop;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// Tells a vendor the result of their shop review: approve, reject or suspend
class ShopReviewed extends Mailable
{
    public function __construct(
        public Shop $shop,
        public string $decision,
        public ?string $reason = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->decision) {
            'approve' => 'Your shop is verified',
            'reject' => 'Your shop verification needs attention',
            default => 'Your shop has been suspended',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.shop-reviewed',
            with: [
                'shop' => $this->shop,
                'decision' => $this->decision,
                'reason' => $this->reason,
                'url' => rtrim(config('app.frontend_url'), '/') . '/vendor/shop',
            ],
        );
    }
}
