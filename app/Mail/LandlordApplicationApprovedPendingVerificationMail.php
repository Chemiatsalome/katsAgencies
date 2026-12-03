<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent instead of LandlordApplicationApprovedMail when an admin approves an
 * application whose email isn't verified yet — login is still blocked on
 * that, so this deliberately doesn't tell them to log in (see
 * Applications::approve()), it tells them to verify.
 */
class LandlordApplicationApprovedPendingVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $applicantName,
        public string $verificationUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Kats Agencies Account Is Approved — One Step Left');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.landlord-application-approved-pending-verification');
    }
}
