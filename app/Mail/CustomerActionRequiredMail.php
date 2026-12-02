<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

class CustomerActionRequiredMail extends Mailable
{
    /** @param list<array{title: string, detail: string, url: string, button: string, site: ?string}> $issues */
    public function __construct(public readonly array $issues, private readonly string $deliveryId) {}

    public function headers(): Headers
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'seoai.local';

        return new Headers(messageId: 'seo-action-'.$this->deliveryId.'@'.$host);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Action needed to keep SEO AI automation running');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.customer-action-required', text: 'emails.customer-action-required-text');
    }
}
