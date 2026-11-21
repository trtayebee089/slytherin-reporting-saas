<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Weekly / monthly business review sent to a client's team ("Send to client"). Replies go to the
 * person who sent it, not to the no-reply sender mailbox.
 */
class ClientReviewMail extends Mailable
{
    /**
     * @param  list<array{marketplace: string, currency: string, kpis: array, narrativeHtml: string}>  $sections
     */
    public function __construct(
        public string $subjectLine,
        public string $messageText,
        public string $typeLabel,
        public string $clientName,
        public string $periodLabel,
        public string $comparisonLabel,
        public array $sections,
        public string $senderName,
        public string $senderEmail,
        public string $reviewUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
            replyTo: [new Address($this->senderEmail, $this->senderName)],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-review',
            text: 'emails.client-review-text',
            with: ['ctaUrl' => $this->reviewUrl, 'ctaLabel' => 'Open the full review'],
        );
    }

    /** Narrative HTML as readable plain text for the text/plain part. */
    public static function plainText(string $html): string
    {
        $text = preg_replace(['~<li[^>]*>~i', '~</(p|li|h[1-6]|div)>|<br\s*/?>~i'], ['- ', "\n"], $html);

        return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5)));
    }
}
