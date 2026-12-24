<?php

namespace App\Modules\Commerce\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/** A check-in some days after delivery, with a way to stop getting them. */
class FollowUpMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{title: string, image: string|null, price: string, url: string}>  $products
     */
    public function __construct(
        public string $mailSubject,
        public string $mailMessage,
        public string $storeName,
        public string $unsubscribeUrl,
        public ?string $replyEmail = null,
        public array $products = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->storeName),
            replyTo: $this->replyEmail ? [new Address($this->replyEmail, $this->storeName)] : [],
            subject: $this->mailSubject,
        );
    }

    /** Lets Gmail, Yahoo and Apple Mail show their own one-tap unsubscribe button. */
    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
    }

    public function content(): Content
    {
        return new Content(view: 'commerce::emails.follow-up');
    }
}
