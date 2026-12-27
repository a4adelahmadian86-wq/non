<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class StoreReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public int $orderId,
        public int $amountRials,
        public string $paidAt,
        public string $libraryUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'رسید خرید از فروشگاه فراست #'.$this->orderId);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.store-receipt');
    }
}
