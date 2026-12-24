<?php

namespace App\Modules\Commerce\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** An email a team member writes to a customer from Live Chat, with the products they picked. */
class LiveChatMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{title: string, image: string|null, price: string, url: string}>  $products
     */
    public function __construct(
        public string $mailSubject,
        public string $mailMessage,
        public string $agentEmail,
        public string $storeName,
        public string $customerName,
        public array $products = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->storeName),
            replyTo: [new Address($this->agentEmail, $this->storeName)],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'commerce::emails.live-chat');
    }
}
