<?php

namespace BooneStudios\Webhooks\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WebhookPermanentFailure extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Model $log) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Webhook Delivery Failed Permanently',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'webhooks::mail.permanent_failure',
            with: [
                'log' => $this->log,
            ],
        );
    }
}
