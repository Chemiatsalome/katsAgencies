<?php

namespace App\Mail;

use App\Services\CommunicationTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LandlordApplicationReceivedMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $renderedSubject;

    public string $renderedBody;

    public function __construct(
        public string $applicantName,
    ) {
        $rendered = app(CommunicationTemplateService::class)->resolve('landlord_application_received', 'email', [
            'applicant_name' => $applicantName,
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
        return new Content(view: 'emails.landlord-application-received', with: ['bodyHtml' => $this->renderedBody]);
    }
}
