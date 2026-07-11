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

    /**
     * Create a new mailable instance for a permanently failed webhook delivery.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $log  The WebhookLog row that has exhausted its retries.
     */
    public function __construct(public Model $log) {}

    /**
     * Build the message content definition.
     *
     * @return \Illuminate\Mail\Mailables\Content
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'webhooks::mail.permanent_failure',
            with: [
                'log' => $this->log,
            ],
        );
    }

    /**
     * Build the message envelope.
     *
     * @return \Illuminate\Mail\Mailables\Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Webhook Delivery Failed Permanently',
        );
    }
}
