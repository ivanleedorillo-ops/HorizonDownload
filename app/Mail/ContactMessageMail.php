<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContactMessageMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $name;
    public string $email;
    public string $contactSubject;
    public string $messageContent;
    public string $submittedAt;

    /**
     * Create a new message instance.
     */
    public function __construct(array $data)
    {
        $this->name = (string) ($data['name'] ?? 'Anonymous');
        $this->email = (string) ($data['email'] ?? 'unknown@example.com');
        $this->contactSubject = (string) ($data['subject'] ?? 'General Inquiry');
        $this->subject = '[HorizonDownload Support] ' . $this->contactSubject;
        $this->messageContent = (string) ($data['message'] ?? '');
        $this->submittedAt = (string) ($data['submitted_at'] ?? now()->toDayDateTimeString());
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[HorizonDownload Support] ' . $this->contactSubject,
            replyTo: [
                new Address($this->email, $this->name),
            ],
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.contact-message',
            with: [
                'name' => $this->name,
                'email' => $this->email,
                'subject' => $this->contactSubject,
                'messageContent' => $this->messageContent,
                'submittedAt' => $this->submittedAt,
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
