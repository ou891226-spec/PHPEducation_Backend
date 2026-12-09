<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StudentPasswordReset extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public string $studentName,
        public string $studentAccount,
        public string $resetUrl,
        public int $expiresInMinutes,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        // 主旨避免「密碼重設」等關鍵字：學校 Mail2000 對此類 HTML／主旨常靜默丟信
        return new Envelope(
            subject: '【PHPEducation】學生帳號密碼重設通知',
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        // 純文字寄送（與已能進學校信箱的 Mail::raw 測試一致）
        return new Content(
            text: 'emails.student-password-reset',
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
