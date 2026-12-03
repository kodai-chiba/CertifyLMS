<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Invitation;
use App\Services\InvitationTokenService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;

class InvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public Invitation $invitation)
    {
        $this->afterCommit();
    }

    /**
     * メール配信失敗時のリトライ間隔（秒）。
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    /**
     * 配信時点で無効になっている招待メールは送信しない。
     */
    public function send($mailer): ?SentMessage
    {
        $invitation = Invitation::find($this->invitation->id);

        if ($invitation === null || ! $invitation->isUsable()) {
            return null;
        }

        $this->invitation = $invitation;

        return parent::send($mailer);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            to: [$this->invitation->email],
            subject: 'Certify LMS への招待',
        );
    }

    public function content(): Content
    {
        $url = app(InvitationTokenService::class)->generateUrl($this->invitation);

        return new Content(
            markdown: 'emails.invitation',
            with: [
                'invitation' => $this->invitation,
                'invitedBy' => $this->invitation->invitedBy,
                'roleLabel' => $this->invitation->role->label(),
                'expiresAt' => $this->invitation->expires_at,
                'url' => $url,
            ],
        );
    }
}
