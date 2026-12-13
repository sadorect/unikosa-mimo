<?php

namespace App\Http\Controllers;

use App\Models\EmailJourneyLog;
use App\Models\User;
use App\Support\MemberMail;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Links inside emails. Both are signed, so nobody can unsubscribe someone
 * else or walk the click log by changing a number.
 */
class EmailLinkController extends Controller
{
    /** Opening the link only asks: mail scanners follow links, and must not unsubscribe anyone. */
    public function showUnsubscribe(Request $request, User $user, string $category)
    {
        abort_unless(isset(MemberMail::CATEGORIES[$category]), 404);

        return Inertia::render('Email/Unsubscribe', [
            'firstName' => strtok((string) $user->name, ' ') ?: $user->name,
            'category' => $category,
            'label' => MemberMail::CATEGORIES[$category],
            'canChoose' => $category !== 'claim',
            'action' => $request->fullUrl(),
            'done' => null,
        ]);
    }

    /** The page's button, and mail apps' one-click unsubscribe (RFC 8058), which posts with no session. */
    public function unsubscribe(Request $request, User $user, string $category)
    {
        abort_unless(isset(MemberMail::CATEGORIES[$category]), 404);

        $scope = $request->input('scope') === 'all' || $category === 'claim' ? 'all' : 'category';

        if ($scope === 'all') {
            $user->forceFill(['email_opt_out_at' => $user->email_opt_out_at ?? now()])->save();
        } else {
            $user->profilePrivacy()->updateOrCreate([], [MemberMail::SWITCHES[$category] => false]);
        }

        activity('members')
            ->performedOn($user)
            ->withProperties(['category' => $category, 'scope' => $scope])
            ->log('Unsubscribed from email');

        if (! $request->header('X-Inertia')) {
            return response()->noContent();
        }

        return Inertia::render('Email/Unsubscribe', [
            'firstName' => strtok((string) $user->name, ' ') ?: $user->name,
            'category' => $category,
            'label' => MemberMail::CATEGORIES[$category],
            'canChoose' => $category !== 'claim',
            'action' => $request->fullUrl(),
            'done' => $scope,
        ]);
    }

    public function click(EmailJourneyLog $log)
    {
        if ($log->clicked_at === null) {
            $log->forceFill(['clicked_at' => now()])->save();
        }

        $path = (string) $log->target_url;

        // Only ever a path on this site.
        return redirect(str_starts_with($path, '/') && ! str_starts_with($path, '//') ? $path : '/dashboard');
    }
}
