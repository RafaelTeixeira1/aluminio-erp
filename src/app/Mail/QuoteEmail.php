<?php

namespace App\Mail;

use App\Models\Quote;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class QuoteEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(private readonly Quote $quote, private readonly string $pdfContent)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Orçamento '.$this->quote->display_number.' - '.config('app.company_name', config('app.name')),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.quote',
            with: [
                'quote' => $this->quote,
                'clientName' => $this->quote->client?->name,
                'contactEmail' => config('app.company_contact_email'),
                'phone' => config('app.company_phone'),
                'whatsapp' => config('app.company_whatsapp'),
            ],
        );
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdfContent, 'orcamento-'.$this->quote->id.'.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
