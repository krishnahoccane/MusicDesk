<?php

namespace LabelDesk\Addons\EnterpriseConnect\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The email one-time code for issuing Enterprise Connect API credentials.
 */
class CredentialOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code, public string $purpose) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your Enterprise Connect verification code'));
    }

    public function content(): Content
    {
        return new Content(
            text: 'enterprise-connect::mail.otp',
            with: ['code' => $this->code],
        );
    }
}
