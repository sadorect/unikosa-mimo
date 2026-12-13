<?php

namespace App\Support;

/**
 * Reads a returned-mail report (RFC 3464) or a spam complaint (RFC 5965) and
 * says which addresses it is about.
 *
 * Only a permanent "this address does not exist" (status 5.1.x, or 5.2.1 for
 * a disabled mailbox) counts as a hard bounce. A full mailbox, a temporary
 * failure or a spam-policy refusal (5.7.x) says nothing about the address,
 * so those are reported as soft and change nothing.
 */
class BounceParser
{
    /** @return array{kind: 'bounce'|'complaint'|'other', recipients: array<int, array{email: string, hard: bool, status: ?string}>} */
    public static function parse(string $raw): array
    {
        $headerEnd = strpos($raw, "\r\n\r\n") ?: strpos($raw, "\n\n") ?: strlen($raw);
        $headers = substr($raw, 0, $headerEnd);

        if (preg_match('/report-type\s*=\s*"?feedback-report/i', $raw)) {
            $emails = [];
            if (preg_match_all('/^Original-Rcpt-To:\s*(?:rfc822;\s*)?<?([^\s<>]+@[^\s<>]+)>?/mi', $raw, $m)) {
                $emails = $m[1];
            }

            return [
                'kind' => 'complaint',
                'recipients' => array_map(fn ($e) => ['email' => strtolower($e), 'hard' => false, 'status' => null], array_values(array_unique($emails))),
            ];
        }

        $looksLikeBounce = preg_match('/report-type\s*=\s*"?delivery-status/i', $raw)
            || preg_match('/^Subject:.*(undeliver|delivery status notification|mail delivery failed|returned mail|failure notice)/mi', $headers);

        if (! $looksLikeBounce) {
            return ['kind' => 'other', 'recipients' => []];
        }

        $recipients = [];
        // Each recipient's block starts at its Final-Recipient line.
        $blocks = preg_split('/^(?=Final-Recipient:)/mi', $raw);
        foreach ($blocks as $block) {
            if (! preg_match('/^Final-Recipient:\s*(?:rfc822;\s*)?<?([^\s<>;]+@[^\s<>;]+)>?/mi', $block, $m)) {
                continue;
            }
            $action = preg_match('/^Action:\s*(\S+)/mi', $block, $a) ? strtolower($a[1]) : null;
            $status = preg_match('/^Status:\s*([245]\.\d{1,3}\.\d{1,3})/mi', $block, $st) ? $st[1] : null;

            if ($action !== null && $action !== 'failed') {
                continue;
            }

            $recipients[] = [
                'email' => strtolower(trim($m[1])),
                'hard' => $status !== null && (str_starts_with($status, '5.1.') || $status === '5.2.1'),
                'status' => $status,
            ];
        }

        return ['kind' => 'bounce', 'recipients' => $recipients];
    }
}
