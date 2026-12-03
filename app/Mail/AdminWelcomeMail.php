<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once, only when UserSeeder actually creates the admin account for
 * the first time (not on a seed re-run against an existing one) — the
 * plaintext password is only ever known at that exact moment, never
 * stored or recoverable afterward. The account is already flagged
 * must_change_password, so this doubles as the notice that a real
 * password is required before anything else is reachable.
 */
class AdminWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $email,
        public string $temporaryPassword,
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
