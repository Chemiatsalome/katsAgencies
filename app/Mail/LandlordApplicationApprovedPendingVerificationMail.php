<?php

namespace App\Mail;

use App\Services\CommunicationTemplateService;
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

    public string $renderedSubject;

    public string $renderedBody;

    public function __construct(
        public string $applicantName,
        public string $verificationUrl,
    ) {
        $rendered = app(CommunicationTemplateService::class)->resolve('landlord_application_approved_pending_verification', 'email', [
            'applicant_name' => $applicantName, 'verification_url' => $verificationUrl,
        ]);
        $this->renderedSubject = $rendered['subject'];
        $this->renderedBody = $rendered['content'];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->renderedSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.landlord-application-approved-pending-verification', with: ['bodyHtml' => $this->renderedBody]);
    }
}
