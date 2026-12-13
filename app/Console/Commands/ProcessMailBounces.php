<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\BounceParser;
use Illuminate\Console\Command;

/**
 * Reads new messages in the bounce mailbox. A hard bounce stops non-essential
 * email to that address; a spam complaint stops all non-essential email to
 * that member. Reports are moved to a "Processed" folder; anything else (a
 * reply to noreply@, say) is only marked read and left for a person.
 */
class ProcessMailBounces extends Command
{
    protected $signature = 'mail:process-bounces';

    protected $description = 'Read returned mail and complaints from the bounce mailbox and stop emailing dead addresses';

    public function handle(): int
    {
        $config = config('mail.bounce_imap');

        if (! $config['username'] || ! $config['password']) {
            $this->info('No bounce mailbox configured; nothing to do.');

            return self::SUCCESS;
        }

        if (! function_exists('imap_open')) {
            $this->error('The PHP imap extension is not installed.');

            return self::FAILURE;
        }

        $box = @imap_open($config['mailbox'].'INBOX', $config['username'], $config['password'], 0, 1);
        if (! $box) {
            $this->error('Could not open the bounce mailbox: '.imap_last_error());

            return self::FAILURE;
        }

        $processed = $this->processedFolder($box, $config['mailbox']);

        $counts = ['hard' => 0, 'soft' => 0, 'complaint' => 0, 'other' => 0];
        $uids = imap_search($box, 'UNSEEN', SE_UID) ?: [];

        foreach ($uids as $uid) {
            $raw = imap_fetchheader($box, $uid, FT_UID).imap_body($box, $uid, FT_UID | FT_PEEK);
            $report = BounceParser::parse($raw);
            // Read first, so a failed move never means handling it twice.
            imap_setflag_full($box, (string) $uid, '\\Seen', ST_UID);

            if ($report['kind'] === 'other') {
                $counts['other']++;

                continue;
            }

            foreach ($report['recipients'] as $recipient) {
                $counts[$report['kind'] === 'complaint' ? 'complaint' : ($recipient['hard'] ? 'hard' : 'soft')]++;
                $this->apply($report['kind'], $recipient);
            }

            if ($processed !== null) {
                imap_mail_move($box, (string) $uid, $processed, CP_UID);
            }
        }

        imap_expunge($box);
        imap_close($box);

        $this->info(sprintf('Hard bounces %d, soft %d, complaints %d, other messages %d.', $counts['hard'], $counts['soft'], $counts['complaint'], $counts['other']));

        return self::SUCCESS;
    }

    /** The "Processed" folder's name as this server spells it (some keep folders under "INBOX."), made if missing. */
    private function processedFolder($box, string $server): ?string
    {
        $find = function () use ($box, $server) {
            foreach (imap_list($box, $server, '*') ?: [] as $folder) {
                $name = substr($folder, strlen($server));
                if (preg_match('/^(INBOX[.\/])?Processed$/i', $name)) {
                    return $name;
                }
            }

            return null;
        };

        if ($name = $find()) {
            return $name;
        }

        @imap_createmailbox($box, imap_utf7_encode($server.'Processed'))
            || @imap_createmailbox($box, imap_utf7_encode($server.'INBOX.Processed'));
        imap_errors();

        return $find();
    }

    private function apply(string $kind, array $recipient): void
    {
        if ($kind === 'bounce' && ! $recipient['hard']) {
            return;
        }

        $column = $kind === 'complaint' ? 'email_opt_out_at' : 'email_bounced_at';

        User::whereRaw('LOWER(email) = ?', [$recipient['email']])
            ->whereNull($column)
            ->each(function (User $user) use ($column, $kind, $recipient) {
                $user->forceFill([$column => now()])->saveQuietly();

                activity('members')
                    ->performedOn($user)
                    ->withProperties(['status' => $recipient['status']])
                    ->log($kind === 'complaint' ? 'Marked our email as spam: all non-essential email stopped' : 'Email address bounced: non-essential email stopped');
            });
    }
}
