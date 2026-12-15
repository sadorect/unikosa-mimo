<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Queued, so asking for a code takes the same time whether or not the
 * address has an account. The code stays out of the subject line, where
 * phone lock screens would show it.
 */
class LoginCodeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public User $user,
        public string $code,
        public int $minutes,
        public ?string $ip,
        public ?string $device,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your sign-in code for '.config('app.name', 'UNIKOSA'));
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->buildHtml());
    }

    protected function buildHtml(): string
    {
        $e = fn (?string $value) => e((string) $value);
        $name = $e(\Illuminate\Support\Str::before($this->user->name, ' ') ?: $this->user->name);
        $app = $e(config('app.name', 'UNIKOSA'));
        $code = $e($this->code);
        $requested = $e(now()->timezone('Africa/Lagos')->format('j M Y, g:i a').' (Lagos time)');
        $from = $e(trim(($this->device ?: 'Unknown browser').($this->ip ? ' · IP '.$this->ip : '')));

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head><meta charset="utf-8"></head>
        <body style="font-family: Arial, sans-serif; padding: 20px; color: #111827;">
            <p>Hello {$name},</p>
            <p>Use this code to sign in to {$app}. It works once, only in the browser where you asked for it, and expires in {$this->minutes} minutes.</p>
            <div style="background: #f59e0b; color: #ffffff; font-size: 32px; font-weight: bold; text-align: center; padding: 18px; border-radius: 8px; letter-spacing: 8px; margin: 20px 0;">
                {$code}
            </div>
            <p style="font-size: 14px;"><strong>Never share this code.</strong> {$app} will never ask you for it by phone, WhatsApp or email.</p>
            <p style="font-size: 13px; color: #6b7280;">Requested {$requested} from: {$from}</p>
            <p style="font-size: 13px; color: #6b7280;">Didn't ask for this? You can ignore this email: nobody can sign in without the code. If it keeps happening, let an administrator know.</p>
        </body>
        </html>
        HTML;
    }
}
