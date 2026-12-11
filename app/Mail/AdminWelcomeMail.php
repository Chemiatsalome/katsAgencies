<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent only from the `admin:create` console command, when it actually
 * creates a new administrator account — never carries a password. The
 * operator who ran the command already set the real password directly
 * via its interactive secret prompt, so there is nothing to deliver here
 * beyond notice that the account exists.
 */
class AdminWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $email,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Kats Agencies Admin Account');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-welcome');
    }
}
